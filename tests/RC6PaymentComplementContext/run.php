<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Services\PaymentComplementFiscalSnapshotService;
use Config\Database;

$db = Database::connect([
    'DSN' => '', 'hostname' => '127.0.0.1', 'username' => '', 'password' => '', 'database' => ':memory:',
    'DBDriver' => 'SQLite3', 'DBPrefix' => 'rc6_', 'pConnect' => false, 'DBDebug' => true,
    'charset' => 'utf8', 'DBCollat' => 'utf8_general_ci', 'swapPre' => '', 'encrypt' => false,
    'compress' => false, 'strictOn' => false, 'failover' => [], 'port' => 0,
], false);
$db->query('CREATE TABLE rc6_fiscal_profiles (id INTEGER PRIMARY KEY,profile_type TEXT,client_id INTEGER,company_id INTEGER,rfc TEXT,legal_name TEXT,tax_regime_id INTEGER,fiscal_postal_code TEXT,default_cfdi_use_id INTEGER,environment TEXT,is_default INTEGER,valid_from TEXT,valid_to TEXT,status TEXT,created_at TEXT,updated_at TEXT)');
$db->query('CREATE TABLE rc6_sat_tax_regimes (id INTEGER PRIMARY KEY,code TEXT,is_active INTEGER,applies_to_individual INTEGER,applies_to_company INTEGER)');
$db->query('CREATE TABLE rc6_sat_cfdi_uses (id INTEGER PRIMARY KEY,code TEXT,is_active INTEGER,applies_to_individual INTEGER,applies_to_company INTEGER)');
$db->query('CREATE TABLE rc6_fiscal_documents (id INTEGER PRIMARY KEY,receiver_profile_id INTEGER)');
$db->query('CREATE TABLE rc6_fiscal_document_receivers (id INTEGER PRIMARY KEY,fiscal_document_id INTEGER,rfc TEXT)');
$db->query('CREATE TABLE rc6_payment_complements (id INTEGER PRIMARY KEY,status TEXT,deleted INTEGER,fiscal_document_id INTEGER)');
$db->query('CREATE TABLE rc6_payment_complement_payments (id INTEGER PRIMARY KEY,payment_complement_id INTEGER,source_invoice_payment_id INTEGER,deleted INTEGER)');
$db->query('CREATE TABLE rc6_payment_complement_documents (id INTEGER PRIMARY KEY,payment_complement_payment_id INTEGER,fiscal_document_id INTEGER,deleted INTEGER)');

$environment = App\Services\Fiscal\FiscalRuntimeContext::fiscalEnvironment(config('Fiscal'));
$db->table('sat_tax_regimes')->insert(['id'=>1,'code'=>'601','is_active'=>1,'applies_to_individual'=>1,'applies_to_company'=>1]);
$db->table('sat_cfdi_uses')->insert(['id'=>1,'code'=>'CP01','is_active'=>1,'applies_to_individual'=>1,'applies_to_company'=>1]);
$db->table('fiscal_profiles')->insertBatch([
    ['id'=>1,'profile_type'=>'receiver','client_id'=>8,'rfc'=>'AAA010101AAA','legal_name'=>'CLIENTE COMPATIBLE','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>$environment,'is_default'=>0,'valid_from'=>null,'valid_to'=>null,'status'=>'active'],
    ['id'=>2,'profile_type'=>'receiver','client_id'=>8,'rfc'=>'BBB010101BBB','legal_name'=>'RFC PREDETERMINADO','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>$environment,'is_default'=>1,'valid_from'=>null,'valid_to'=>null,'status'=>'ready'],
    ['id'=>3,'profile_type'=>'receiver','client_id'=>9,'rfc'=>'CCC010101CCC','legal_name'=>'PERFIL NO DISPONIBLE','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>$environment,'is_default'=>1,'valid_from'=>null,'valid_to'=>null,'status'=>'draft'],
    ['id'=>4,'profile_type'=>'receiver','client_id'=>10,'rfc'=>'DDD010101DDD','legal_name'=>'RFC INCOMPATIBLE','tax_regime_id'=>1,'fiscal_postal_code'=>'06000','default_cfdi_use_id'=>1,'environment'=>$environment,'is_default'=>1,'valid_from'=>null,'valid_to'=>null,'status'=>'active'],
]);
$db->table('fiscal_documents')->insertBatch([
    ['id'=>100,'receiver_profile_id'=>1], ['id'=>101,'receiver_profile_id'=>3], ['id'=>102,'receiver_profile_id'=>4],
]);
$db->table('fiscal_document_receivers')->insertBatch([
    ['id'=>100,'fiscal_document_id'=>100,'rfc'=>'AAA010101AAA'],
    ['id'=>101,'fiscal_document_id'=>101,'rfc'=>'CCC010101CCC'],
    ['id'=>102,'fiscal_document_id'=>102,'rfc'=>'NOPE010101XXX'],
]);
$db->table('payment_complements')->insertBatch([
    ['id'=>1,'status'=>'draft','deleted'=>0,'fiscal_document_id'=>null],
    ['id'=>2,'status'=>'stamped','deleted'=>0,'fiscal_document_id'=>200],
    ['id'=>3,'status'=>'complete_draft','deleted'=>0,'fiscal_document_id'=>null],
    ['id'=>4,'status'=>'draft','deleted'=>0,'fiscal_document_id'=>null],
]);
$db->table('payment_complement_payments')->insertBatch([
    ['id'=>11,'payment_complement_id'=>1,'source_invoice_payment_id'=>501,'deleted'=>0],
    ['id'=>12,'payment_complement_id'=>2,'source_invoice_payment_id'=>502,'deleted'=>0],
    ['id'=>13,'payment_complement_id'=>3,'source_invoice_payment_id'=>503,'deleted'=>0],
    ['id'=>14,'payment_complement_id'=>4,'source_invoice_payment_id'=>504,'deleted'=>0],
]);
$db->table('payment_complement_documents')->insertBatch([
    ['id'=>21,'payment_complement_payment_id'=>11,'fiscal_document_id'=>100,'deleted'=>0],
    ['id'=>22,'payment_complement_payment_id'=>12,'fiscal_document_id'=>100,'deleted'=>0],
    ['id'=>23,'payment_complement_payment_id'=>13,'fiscal_document_id'=>100,'deleted'=>0],
    ['id'=>24,'payment_complement_payment_id'=>14,'fiscal_document_id'=>102,'deleted'=>0],
]);

$service = new PaymentComplementFiscalSnapshotService($db);
$checks = 0;
$fails = 0;
$check = static function (bool $passed, string $message) use (&$checks, &$fails): void {
    $checks++;
    if (!$passed) { $fails++; echo '[FAIL] '.$message.PHP_EOL; return; }
    echo '[PASS] '.$message.PHP_EOL;
};

try {
    $receiver = $service->resolveReceiver(8, 1);
    $check(($receiver->rfc ?? null) === 'AAA010101AAA', 'A/B: active compatible receiver resolves despite another active default RFC.');
    $check((int)($receiver->id ?? 0) === 1, 'B: resolution prioritizes the profile referenced by the related stamped CFDI.');
    $check($service->resolveReceiver(9) === null, 'C: draft receiver profile is excluded as unavailable.');
    $check($service->resolveReceiver(10, 4) === null, 'D: no matching RFC returns a controlled no-profile result.');
    $historical = $service->resolveReceiver(8, 2);
    $check(($historical->rfc ?? null) === 'AAA010101AAA', 'E: existing stamped complement context resolves without changing its fiscal document.');
    $check($service->resolveReceiver(8, 3)?->rfc === 'AAA010101AAA', 'F: existing draft and its administrative payment relation remain recoverable without adding rows.');
    $check((int)$db->table('payment_complement_payments')->countAllResults() === 4, 'Recovery creates no additional payment-complement payment records.');
    $check((int)$db->table('payment_complement_documents')->countAllResults() === 4, 'Recovery creates no additional related-document records.');
    $check((int)$db->table('fiscal_documents')->where('id',100)->countAllResults() === 1, 'Historical fiscal document remains present and unchanged.');
    echo "TOTAL EXECUTED={$checks} PASS=".($checks-$fails)." FAIL={$fails}".PHP_EOL;
    exit($fails === 0 ? 0 : 1);
} catch (Throwable $exception) {
    $fails++;
    echo '[FAIL] '.get_class($exception).': '.$exception->getMessage().PHP_EOL;
    echo "TOTAL EXECUTED=".($checks+1).' PASS='.($checks-$fails+1)." FAIL={$fails}".PHP_EOL;
    exit(1);
}
