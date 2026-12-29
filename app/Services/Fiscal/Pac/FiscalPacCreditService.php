<?php
declare(strict_types=1);

namespace App\Services\Fiscal\Pac;

use App\Services\Fiscal\FiscalRuntimeContext;
use App\Services\Fiscal\FiscalIssuerResolver;
use Config\Fiscal;
use Config\TimbradorXpress;
use RuntimeException;
use Throwable;

final class FiscalPacCreditService
{
    private mixed $client;

    public function __construct(
        private mixed $db = null,
        private ?TimbradorXpress $configuration = null,
        mixed $client = null,
        private ?Fiscal $fiscal = null
    ) {
        $this->db ??= db_connect();
        $this->client = $client ?? service('curlrequest');
    }

    public function consult(int $issuerProfileId, ?int $userId = null): array
    {
        $config = $this->configuration ?? config('TimbradorXpress');
        $context = FiscalRuntimeContext::assertPacOperational($this->fiscal ?? config('Fiscal'), $config);
        $environment = $context['fiscal_environment'];
        $issuer = (new FiscalIssuerResolver($this->db))->resolveById($issuerProfileId, null, $environment);
        if (!$issuer) throw new RuntimeException('El emisor no pertenece al ambiente PAC activo.');

        $response = $this->client->post($config->baseUrl . 'consultarCreditosDisponibles', [
            'form_params' => ['apikey' => $config->apiKey],
            'connect_timeout' => $config->connectTimeout,
            'timeout' => $config->requestTimeout,
            'verify' => true,
            'http_errors' => false,
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'],
        ]);
        $body = (string) $response->getBody();
        $httpStatus = (int) $response->getStatusCode();
        $parsed = $this->parse($body, $httpStatus);
        $consultedAt = get_current_utc_time();
        $this->db->table('fiscal_pac_credit_consultations')->insert([
            'issuer_profile_id' => $issuerProfileId,
            'provider' => 'timbradorxpress',
            'environment' => $environment,
            'available_credits' => $parsed['available_credits'],
            'provider_code' => $parsed['provider_code'],
            'provider_message' => $parsed['provider_message'],
            'http_status' => $httpStatus,
            'response_sha256' => hash('sha256', $body),
            'consulted_at' => $consultedAt,
            'created_by' => $userId,
        ]);
        $consultationId=(int)$this->db->insertID();
        if($this->db->tableExists('fiscal_pac_credit_snapshots'))$this->db->table('fiscal_pac_credit_snapshots')->insert(['provider'=>'timbradorxpress','environment'=>$environment,'available_credits'=>$parsed['available_credits'],'consulted_at'=>$consultedAt,'provider_code'=>$parsed['provider_code'],'created_at'=>$consultedAt]);
        return $parsed + [
            'provider' => 'timbradorxpress',
            'environment' => $environment,
            'http_status' => $httpStatus,
            'consulted_at' => $consultedAt,
            'consultation_id' => $consultationId,
        ];
    }

    public function parse(string $body, int $httpStatus): array
    {
        if ($body === '' || strlen($body) > 1048576) {
            throw new RuntimeException("TimbradorXpress DEV respondió HTTP {$httpStatus} con cuerpo vacío o excesivo.");
        }
        try {$outer = json_decode($body, true, 16, JSON_THROW_ON_ERROR);} catch (Throwable) {
            throw new RuntimeException("TimbradorXpress DEV respondió HTTP {$httpStatus} con un cuerpo que no es JSON válido.");
        }
        if (!is_array($outer)) throw new RuntimeException("TimbradorXpress DEV respondió HTTP {$httpStatus} con una estructura inválida.");
        $code = isset($outer['code']) && is_scalar($outer['code']) ? trim((string) $outer['code']) : null;
        $message = isset($outer['message']) && is_scalar($outer['message']) ? $this->sanitize((string) $outer['message']) : '';
        if ($httpStatus < 200 || $httpStatus >= 300 || !in_array($code, ['200', '210'], true)) {
            throw new RuntimeException('TimbradorXpress DEV respondió HTTP ' . $httpStatus
                . ', código ' . ($code ?? 'ausente') . ': '
                . ($message !== '' ? $message : 'el proveedor rechazó la consulta de créditos.'));
        }
        $data = $outer['data'] ?? null;
        if (is_string($data)) {
            $trimmed = trim($data);
            if (ctype_digit($trimmed)) $data = (int) $trimmed;
            elseif ($trimmed !== '') {
                try {$data = json_decode($trimmed, true, 8, JSON_THROW_ON_ERROR);} catch (Throwable) {}
            }
        }
        $credits = is_int($data) ? $data : null;
        if (is_array($data)) {
            foreach (['creditos', 'creditosDisponibles', 'credits', 'available_credits', 'disponibles'] as $key) {
                if (isset($data[$key]) && is_numeric($data[$key]) && (string)(int)$data[$key] === trim((string)$data[$key])) {
                    $credits = (int) $data[$key]; break;
                }
            }
        }
        if ($credits === null || $credits < 0) throw new RuntimeException('TimbradorXpress DEV devolvió HTTP '
            . $httpStatus . ', código ' . ($code ?? 'ausente') . ', pero no un saldo entero reconocible: '
            . ($message !== '' ? $message : 'respuesta incompleta.'));
        return ['available_credits' => $credits, 'provider_code' => $code, 'provider_message' => $message];
    }

    private function sanitize(string $value): string
    {
        return mb_substr(trim(strip_tags((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value))), 0, 500);
    }
}
