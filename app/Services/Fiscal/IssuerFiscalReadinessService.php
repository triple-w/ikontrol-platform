<?php
declare(strict_types=1);

namespace App\Services\Fiscal;

use App\Services\Fiscal\Cfdi40\CfdiXmlTextValidator;

/** Current-data issuer readiness shared by issuer screens and invoice preflight. */
final class IssuerFiscalReadinessService
{
    public function __construct(private mixed $db = null)
    {
        $this->db ??= db_connect();
    }

    public function evaluate(?int $issuerProfileId, ?int $companyId = null): array
    {
        $result = ['issuer_profile_id'=>$issuerProfileId,'status'=>'not_configured','is_ready'=>false,
            'errors'=>[],'warnings'=>[],'missing_fields'=>[],'issues'=>[]];
        if (!$issuerProfileId) {
            $this->add($result, 'issuer_profile_id', 'ISSUER_REQUIRED', 'error', 'No se ha seleccionado una razón social emisora.', 'Seleccionar o crear un emisor fiscal.');
            return $result;
        }

        $profile = $this->db->table('fiscal_profiles')->where(['id'=>$issuerProfileId,'profile_type'=>'issuer'])->get(1)->getRow();
        if (!$profile || ($companyId && (int)$profile->company_id !== $companyId)) {
            $this->add($result, 'issuer_profile_id', 'ISSUER_NOT_FOUND', 'error', 'El perfil emisor no existe para la empresa seleccionada.', 'Seleccionar un emisor perteneciente a la empresa actual.');
            return $result;
        }
        if (($profile->status ?? '') === 'inactive') {
            $result['status'] = 'inactive';
            $this->add($result, 'status', 'ISSUER_INACTIVE', 'error', 'El perfil emisor está inactivo.', 'Activar el emisor antes de facturar.');
            return $result;
        }

        foreach ([
            'rfc'=>'RFC del emisor','legal_name'=>'razón social del emisor','tax_regime_id'=>'régimen fiscal',
            'fiscal_postal_code'=>'código postal fiscal','expedition_postal_code'=>'código postal de expedición',
        ] as $field=>$label) {
            $value = $profile->$field ?? null;
            if ($value === null || trim((string)$value) === '' || (str_ends_with($field, '_id') && (int)$value < 1)) {
                $result['missing_fields'][] = $field;
                $this->add($result, $field, 'ISSUER_FIELD_REQUIRED', 'error', "Falta {$label}.", "Completar {$label} en el perfil del emisor.");
            }
        }

        $rfc = strtoupper(trim((string)($profile->rfc ?? '')));
        $personType = null;
        if ($rfc !== '' && !preg_match('/^(?:[A-ZÑ&]{3}[0-9]{6}[A-Z0-9]{3}|[A-ZÑ&]{4}[0-9]{6}[A-Z0-9]{3})$/D', $rfc)) {
            $this->add($result, 'rfc', 'ISSUER_RFC_FORMAT_INVALID', 'error', 'El RFC del emisor no tiene el formato fiscal esperado.', 'Verificar el RFC en la constancia de situación fiscal.');
        } elseif ($rfc !== '') {
            $personType = strlen($rfc) === 12 ? 'company' : 'individual';
            $this->add($result, 'rfc', 'ISSUER_RFC_EXTERNAL_VERIFICATION_PENDING', 'warning', 'El formato del RFC es correcto, pero su existencia y correspondencia con el nombre no se han verificado ante el SAT.', 'Confirmar RFC y nombre con la constancia fiscal.', 'external_check');
        }

        foreach (['fiscal_postal_code'=>'código postal fiscal','expedition_postal_code'=>'código postal de expedición'] as $field=>$label) {
            $value = trim((string)($profile->$field ?? ''));
            if ($value !== '' && !preg_match('/^[0-9]{5}$/D', $value)) {
                $this->add($result, $field, 'ISSUER_POSTAL_CODE_INVALID', 'error', "El {$label} debe contener cinco dígitos.", "Capturar el {$label} correspondiente a los datos fiscales del emisor.");
            }
        }

        $name = trim((string)($profile->legal_name ?? ''));
        if ($name !== '') {
            $text = (new CfdiXmlTextValidator())->inspect('Nombre', $name);
            if (!$text['valid']) $this->add($result, 'legal_name', (string)$text['code'], 'error', (string)$text['message'], 'Corregir la razón social sin alterar su identidad fiscal.');
        }

        $regime = null;
        if ((int)($profile->tax_regime_id ?? 0) > 0) {
            $regime = $this->db->table('sat_tax_regimes')->where('id', (int)$profile->tax_regime_id)->get(1)->getRow();
            if (!$regime || !(int)($regime->is_active ?? 0)) {
                $this->add($result, 'tax_regime_id', 'ISSUER_TAX_REGIME_INACTIVE', 'error', 'El régimen fiscal del emisor no existe o está inactivo.', 'Seleccionar un régimen vigente del catálogo SAT.');
            } elseif ($personType !== null) {
                $applies = $personType === 'individual' ? (int)($regime->applies_to_individual ?? 0) : (int)($regime->applies_to_company ?? 0);
                if (!$applies) $this->add($result, 'tax_regime_id', 'ISSUER_TAX_REGIME_PERSON_MISMATCH', 'error', 'El régimen fiscal seleccionado no corresponde al tipo de persona del RFC del emisor.', 'Verificar el RFC y régimen en la constancia de situación fiscal.');
            }
        }

        foreach ([
            'fiscal_street'=>'Falta calle del domicilio fiscal.','fiscal_neighborhood'=>'Falta colonia.',
            'fiscal_municipality'=>'Falta municipio.','fiscal_state'=>'Falta estado.','trade_name'=>'El nombre comercial no está definido.',
        ] as $field=>$message) {
            if (trim((string)($profile->$field ?? '')) === '') $this->add($result, $field, 'ISSUER_ADDRESS_COMPLEMENTARY', 'warning', $message, 'Completarlo si se requiere en otros documentos o procesos comerciales.');
        }

        $csd = (new FiscalCsdReadinessService($this->db))->inspect($profile);
        if (!$csd['ready']) $this->add($result, 'certificate', (string)$csd['code'], 'error', (string)$csd['label'], 'Configurar un CSD vigente y correspondiente al RFC del emisor.');
        $result['certificate'] = $csd;
        $result['errors'] = array_values(array_unique(array_column(array_filter($result['issues'], static fn(array $i):bool=>$i['severity']==='error'), 'message')));
        $result['warnings'] = array_values(array_unique(array_column(array_filter($result['issues'], static fn(array $i):bool=>$i['severity']==='warning'), 'message')));
        $result['status'] = $result['errors'] ? 'incomplete' : 'ready';
        $result['is_ready'] = !$result['errors'];
        return $result;
    }

    private function add(array &$result, string $field, string $code, string $severity, string $message, string $action, string $source = 'local_rule'): void
    {
        $result['issues'][] = compact('field','code','severity','message','action','source');
    }
}
