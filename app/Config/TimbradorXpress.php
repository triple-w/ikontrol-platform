<?php
declare(strict_types=1);
namespace Config;

use App\Services\Fiscal\FiscalRuntimeContext;
use CodeIgniter\Config\BaseConfig;
use RuntimeException;

final class TimbradorXpress extends BaseConfig
{
    public const SANDBOX_URL='https://dev.timbradorxpress.mx/api/rest/servicio/';
    public const PRODUCTION_URL='https://app.timbradorxpress.mx/api/rest/servicio/';
    public const SANDBOX_SOAP_WSDL='https://dev.timbradorxpress.mx/ws/servicio.do?wsdl';
    public const PRODUCTION_SOAP_WSDL='https://app.timbradorxpress.mx/ws/servicio.do?wsdl';
    public string $environment;
    public string $apiKey;
    public string $baseUrl;
    public string $soapWsdl;
    public int $connectTimeout;
    public int $requestTimeout;
    public bool $productionEnabled;
    public int $maxSignedXmlBytes=2097152;
    public int $maxResponseBytes=8388608;
    public int $maxPdfBytes=10485760;
    public string $pdfTemplate='Principal';

    public function __construct()
    {
        parent::__construct();
        $this->environment = (string) env('TIMBRADORXPRESS_ENVIRONMENT', '');
        $flag = env('TIMBRADORXPRESS_PRODUCTION_ENABLED', null);
        $mode = env('fiscal.environment', '');
        $sandbox = $this->environment === 'sandbox'
            && in_array($mode, ['development', 'sandbox'], true)
            && in_array($flag, [false, 'false', '0', 0], true)
            && trim((string) env('TIMBRADORXPRESS_APIKEY_PRODUCTION', '')) === '';
        $production = $this->environment === 'production' && $mode === 'production'
            && defined('ENVIRONMENT') && ENVIRONMENT === 'production'
            && env('fiscal.runtimeMode', '') === 'production'
            && in_array($flag, [true, 'true', '1', 1], true)
            && PHP_SAPI !== 'cli-server'
            && !in_array($_SERVER['SERVER_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
        if (!$sandbox && !$production) {
            throw new RuntimeException('PAC_CONFIGURATION_MISMATCH');
        }
        $this->productionEnabled=filter_var(env('TIMBRADORXPRESS_PRODUCTION_ENABLED',false),FILTER_VALIDATE_BOOL);
        $sandbox=(string)env('TIMBRADORXPRESS_BASE_URL_SANDBOX',self::SANDBOX_URL);
        $production=(string)env('TIMBRADORXPRESS_BASE_URL_PRODUCTION',self::PRODUCTION_URL);
        if($sandbox!==self::SANDBOX_URL||$production!==self::PRODUCTION_URL)throw new RuntimeException('Los endpoints TimbradorXpress no pertenecen a la lista permitida.');
        $this->baseUrl=$this->environment==='sandbox'?$sandbox:$production;
        $this->soapWsdl=$this->environment==='sandbox'?self::SANDBOX_SOAP_WSDL:self::PRODUCTION_SOAP_WSDL;
        $this->apiKey=trim((string)env($this->environment==='sandbox'?'TIMBRADORXPRESS_APIKEY_SANDBOX':'TIMBRADORXPRESS_APIKEY_PRODUCTION',''));
        $this->connectTimeout=max(2,min(30,(int)env('TIMBRADORXPRESS_CONNECT_TIMEOUT',10)));
        $this->requestTimeout=max(5,min(120,(int)env('TIMBRADORXPRESS_REQUEST_TIMEOUT',60)));
    }
    public function isConfigured():bool{return $this->apiKey!=='';}
    public function assertTransport(): void
    {
        if (!$this->isConfigured() || $this->environment !== env('TIMBRADORXPRESS_ENVIRONMENT', '')) {
            throw new RuntimeException('PAC_CONFIGURATION_MISSING');
        }
        if ($this->environment === 'sandbox') {
            $this->assertSandbox();
            if ($this->baseUrl === self::SANDBOX_URL && $this->soapWsdl === self::SANDBOX_SOAP_WSDL) return;
        } elseif ($this->environment === 'production' && $this->productionEnabled
            && defined('ENVIRONMENT') && ENVIRONMENT === 'production'
            && $this->baseUrl === self::PRODUCTION_URL && $this->soapWsdl === self::PRODUCTION_SOAP_WSDL) {
            return;
        }
        throw new RuntimeException('PAC_ENDPOINT_MISMATCH');
    }

    public function assertSandbox():void
    {
        if($this->environment!=='sandbox'||$this->productionEnabled||!str_starts_with($this->baseUrl,'https://dev.timbradorxpress.mx/'))throw new RuntimeException('La primera prueba sólo está permitida en sandbox con producción deshabilitada.');
    }
}
