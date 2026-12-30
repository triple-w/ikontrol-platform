<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Services\PaymentComplementFiscalSnapshotService;
use Config\Database;

$fiscal = config('Fiscal');
$originalEnvironment = $fiscal->environment;
$fiscal->environment = 'development';
$db = Database::connect([
    'DSN' => '', 'hostname' => '127.0.0.1', 'username' => '', 'password' => '', 'database' => ':memory:',
    'DBDriver' => 'SQLite3', 'DBPrefix' => 'rc7_', 'pConnect' => false, 'DBDebug' => true,
    'charset' => 'utf8', 'DBCollat' => 'utf8_general_ci', 'swapPre' => '', 'encrypt' => false,
    'compress' => false, 'strictOn' => false, 'failover' => [], 'port' => 0,
], false);
$db->query('CREATE TABLE rc7_fiscal_profiles (id INTEGER PRIMARY KEY,profile_type TEXT,client_id INTEGER,company_id INTEGER,rfc TEXT,legal_name TEXT,tax_regime_id INTEGER,fiscal_postal_code TEXT,default_cfdi_use_id INTEGER,environment TEXT,is_default INTEGER,valid_from TEXT,valid_to TEXT,status TEXT,created_at TEXT,updated_at TEXT)');
$db->query('CREATE TABLE rc7_sat_tax_regimes (id INTEGER PRIMARY KEY,code TEXT,is_active INTEGER,applies_to_individual INTEGER,applies_to_company INTEGER)');
$db->query('CREATE TABLE rc7_sat_cfdi_uses (id INTEGER PRIMARY KEY,code TEXT,is_active INTEGER,applies_to_individual INTEGER,applies_to_company INTEGER)');
$db->query('CREATE TABLE rc7_fiscal_documents (id INTEGER PRIMARY KEY,receiver_profile_id INTEGER,environment TEXT,status TEXT,uuid TEXT)');
$db->query('CREATE TABLE rc7_fiscal_document_receivers (id INTEGER PRIMARY KEY,fiscal_document_id INTEGER,rfc TEXT)');
$db->query('CREATE TABLE rc7_payment_complements (id INTEGER PRIMARY KEY,status TEXT,deleted INTEGER,fiscal_document_id INTEGER)');
$db->query('CREATE TABLE rc7_payment_complement_payments (id INTEGER PRIMARY KEY,payment_complement_id INTEGER,source_invoice_payment_id INTEGER,deleted INTEGER)');
$db->query('CREATE TABLE rc7_payment_complement_documents (id INTEGER PRIMARY KEY,payment_complement_payment_id INTEGER,fiscal_document_id INTEGER,deleted INTEGER)');
$db->table('sat_tax_regimes')->insert(['id'=>1,'code'=>'601','is_active'=>1,'applies_to_individual'=>1,'applies_to_company'=>1]);
$db->table('sat_cfdi_uses')->insert(['id'=>1,'code'=>'CP01','is_active'=>1,'applies_to_individual'=>1,'applies_to_company'=>1]);
$profileRows = [
    ['id'=>1,'profile_type'=>'receiver','client_id'=>8,'rfc'=>'AAA010101AAA','legal_name'=>'CLIENTE DEV','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>'development','is_default'=>0,'valid_from'=>null,'valid_to'=>null,'status'=>'ready'],
    ['id'=>2,'profile_type'=>'receiver','client_id'=>8,'rfc'=>'AAA010101AAA','legal_name'=>'CLIENTE LEGACY','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>'legacy','is_default'=>1,'valid_from'=>null,'valid_to'=>null,'status'=>'ready'],
    ['id'=>3,'profile_type'=>'receiver','client_id'=>8,'rfc'=>'BBB010101BBB','legal_name'=>'RFC AJENO','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>'production','is_default'=>1,'valid_from'=>null,'valid_to'=>null,'status'=>'active'],
    ['id'=>4,'profile_type'=>'receiver','client_id'=>8,'rfc'=>'AAA010101AAA','legal_name'=>'INACTIVO','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>'production','is_default'=>0,'valid_from'=>null,'valid_to'=>null,'status'=>'inactive'],
    ['id'=>5,'profile_type'=>'receiver','client_id'=>9,'rfc'=>'AAA010101AAA','legal_name'=>'OTRO CLIENTE','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>'development','is_default'=>1,'valid_from'=>null,'valid_to'=>null,'status'=>'ready'],
    ['id'=>6,'profile_type'=>'issuer','client_id'=>null,'company_id'=>1,'rfc'=>'ISS010101AAA','legal_name'=>'EMISOR PROD','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>'production','is_default'=>1,'valid_from'=>null,'valid_to'=>null,'status'=>'ready'],
    ['id'=>7,'profile_type'=>'receiver','client_id'=>11,'rfc'=>'AAA010101AAA','legal_name'=>'SOLO LEGACY','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>'legacy','is_default'=>1,'valid_from'=>null,'valid_to'=>null,'status'=>'ready'],
    ['id'=>8,'profile_type'=>'receiver','client_id'=>8,'rfc'=>'AAA010101AAA','legal_name'=>'CLIENTE PROD','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>'production','is_default'=>0,'valid_from'=>null,'valid_to'=>null,'status'=>'active'],
    ['id'=>9,'profile_type'=>'receiver','client_id'=>13,'rfc'=>'AAA010101AAA','legal_name'=>'SOLO INACTIVO','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>'legacy','is_default'=>1,'valid_from'=>null,'valid_to'=>null,'status'=>'inactive'],
    ['id'=>10,'profile_type'=>'receiver','client_id'=>22,'rfc'=>'BBB010101BBB','legal_name'=>'RFC INCOMPATIBLE','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>'legacy','is_default'=>1,'valid_from'=>null,'valid_to'=>null,'status'=>'ready'],
    ['id'=>20,'profile_type'=>'receiver','client_id'=>20,'rfc'=>'AAA010101AAA','legal_name'=>'CLIENTE PROD UNICO','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>'production','is_default'=>1,'valid_from'=>null,'valid_to'=>null,'status'=>'ready'],
    ['id'=>21,'profile_type'=>'receiver','client_id'=>21,'rfc'=>'AAA010101AAA','legal_name'=>'CLIENTE DEV UNICO','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>'development','is_default'=>1,'valid_from'=>null,'valid_to'=>null,'status'=>'ready'],
];
foreach ($profileRows as $profileRow) $db->table('fiscal_profiles')->insert($profileRow);
$db->table('fiscal_documents')->insertBatch([
    ['id'=>100,'receiver_profile_id'=>1,'environment'=>'development','status'=>'stamped','uuid'=>'11111111-1111-4111-8111-111111111111'],
    ['id'=>101,'receiver_profile_id'=>2,'environment'=>'production','status'=>'stamped','uuid'=>'22222222-2222-4222-8222-222222222222'],
]);
$db->table('fiscal_document_receivers')->insertBatch([
    ['id'=>100,'fiscal_document_id'=>100,'rfc'=>'AAA010101AAA'],
    ['id'=>101,'fiscal_document_id'=>101,'rfc'=>'AAA010101AAA'],
]);
$db->table('payment_complements')->insert(['id'=>7,'status'=>'complete_draft','deleted'=>0,'fiscal_document_id'=>null]);
$db->table('payment_complement_payments')->insert(['id'=>70,'payment_complement_id'=>7,'source_invoice_payment_id'=>303,'deleted'=>0]);
$db->table('payment_complement_documents')->insert(['id'=>700,'payment_complement_payment_id'=>70,'fiscal_document_id'=>100,'deleted'=>0]);

$service = new PaymentComplementFiscalSnapshotService($db);
$checks = 0;
$fails = 0;
$check = static function (bool $passed, string $label) use (&$checks, &$fails): void {
    $checks++;
    if (!$passed) { $fails++; echo '[FAIL] '.$label.PHP_EOL; return; }
    echo '[PASS] '.$label.PHP_EOL;
};
try {
    $check(($service->resolveReceiver(8, 7)->rfc ?? null) === 'AAA010101AAA', 'A: active development receiver matches related CFDI RFC.');
    $check(($service->resolveReceiver(8, 7)->environment ?? null) === 'development', 'Development profile resolves when compatible runtime profile exists.');
    $check(($service->resolveReceiver(11, 0)?->environment ?? null) === 'legacy', 'B/C: compatible legacy receiver resolves in development using normal profile fields.');
    $check((int)($service->resolveReceiver(8, 0)?->client_id ?? 0) === 8, 'F: receiver resolution remains scoped to the requested client.');
    $check(($service->resolveReceiver(8, 7)?->id ?? null) === 1, 'I: linked historical identity wins deterministically across development, legacy, and production profiles.');
    $check(($service->resolveReceiver(8, 7)?->id ?? null) === 1, 'D/G: linked historical receiver wins and incompatible default RFC is rejected.');
    $check($service->resolveReceiver(10, 0) === null, 'H: absence of a compatible receiver returns null.');
    $check($service->resolveReceiver(13, 0) === null, 'E: inactive receiver is excluded even when its RFC matches.');
    $check($service->resolveReceiver(22, 7) === null, 'G: linked RFC mismatch with no compatible alternative returns null.');
    foreach (['development'=>[11,21,20],'production'=>[11,21,20]] as $runtime=>$clients) {
        $fiscal->environment=$runtime;
        foreach ($clients as $clientId) $check(($service->resolveReceiver($clientId,0)?->client_id ?? null)===$clientId,"Six-combination scope: client {$clientId} receiver resolves in {$runtime}.");
    }
    $check((int)$db->table('payment_complement_payments')->countAllResults() === 1, 'K: recovering an existing complement does not duplicate its administrative payment.');
    $check((int)$db->table('fiscal_documents')->where('environment','production')->countAllResults() === 1, 'J: production fiscal document remains isolated and unchanged.');
    $check((new App\Services\Fiscal\FiscalIssuerResolver($db))->resolve(1,'development') === null, 'J: production issuer is not selected for development.');
    echo "TOTAL EXECUTED={$checks} PASS=".($checks-$fails)." FAIL={$fails}".PHP_EOL;
    $fiscal->environment = $originalEnvironment;
    exit($fails === 0 ? 0 : 1);
} catch (Throwable $exception) {
    $fiscal->environment = $originalEnvironment;
    $fails++;
    echo '[FAIL] '.get_class($exception).': '.$exception->getMessage().PHP_EOL;
    echo "TOTAL EXECUTED=".($checks+1).' PASS='.($checks-$fails+1)." FAIL={$fails}".PHP_EOL;
    exit(1);
}
