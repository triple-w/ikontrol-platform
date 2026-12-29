<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
$GLOBALS['hooks'] = new class {
    public function apply_filters(string $name, mixed $value): mixed { return $value; }
};
helper(['general', 'date_time', 'currency', 'plugin']);

use App\Services\FiscalDocumentHistoricalTaxResolver;
use App\Services\Fiscal\FiscalDecimal;
use App\Services\Sales\SalePaymentStatusService;
use Config\Database;

$db = Database::connect([
    'DSN' => '', 'hostname' => '127.0.0.1', 'username' => '', 'password' => '', 'database' => ':memory:',
    'DBDriver' => 'SQLite3', 'DBPrefix' => 'rc3_', 'pConnect' => false, 'DBDebug' => true,
    'charset' => 'utf8', 'DBCollat' => 'utf8_general_ci', 'swapPre' => '', 'encrypt' => false,
    'compress' => false, 'strictOn' => false, 'failover' => [], 'port' => 0,
], false);
$db->query('CREATE TABLE rc3_fiscal_documents (id INTEGER PRIMARY KEY,total TEXT,currency_code TEXT,deleted INTEGER,status TEXT,cancelled_at TEXT,receiver_profile_id INTEGER)');
$db->query('CREATE TABLE rc3_fiscal_document_items (id INTEGER PRIMARY KEY,fiscal_document_id INTEGER,tax_object_code TEXT,line_number INTEGER)');
$db->query('CREATE TABLE rc3_fiscal_document_item_taxes (id INTEGER PRIMARY KEY,fiscal_document_item_id INTEGER,tax_code TEXT,tax_type TEXT,factor_type TEXT,rate_or_quota TEXT,taxable_base TEXT,amount TEXT,sort_order INTEGER)');
$db->query('CREATE TABLE rc3_fiscal_document_stamps (id INTEGER PRIMARY KEY,fiscal_document_id INTEGER,uuid TEXT)');
$db->query('CREATE TABLE rc3_fiscal_profiles (id INTEGER PRIMARY KEY,client_id INTEGER,profile_type TEXT,environment TEXT,status TEXT,is_default INTEGER,rfc TEXT,legal_name TEXT,tax_regime_id INTEGER,default_cfdi_use_id INTEGER,fiscal_postal_code TEXT,deleted INTEGER)');
$db->query('CREATE TABLE rc3_sat_tax_regimes (id INTEGER PRIMARY KEY,code TEXT,is_active INTEGER,applies_to_individual INTEGER,applies_to_company INTEGER)');
$db->query('CREATE TABLE rc3_sat_cfdi_uses (id INTEGER PRIMARY KEY,code TEXT,is_active INTEGER,applies_to_individual INTEGER,applies_to_company INTEGER)');
$db->query('CREATE TABLE rc3_fiscal_document_receivers (id INTEGER PRIMARY KEY,fiscal_document_id INTEGER,rfc TEXT)');
$db->query('CREATE TABLE rc3_sat_tax_codes (id INTEGER PRIMARY KEY,code TEXT,is_active INTEGER)');
$db->query('CREATE TABLE rc3_invoices (id INTEGER PRIMARY KEY,client_id INTEGER,invoice_total TEXT,status TEXT,commercial_status TEXT,deleted INTEGER)');
$db->query('CREATE TABLE rc3_payment_allocations (id INTEGER PRIMARY KEY,invoice_id INTEGER,amount_applied TEXT,status TEXT,deleted INTEGER)');
$db->query('CREATE TABLE rc3_payment_complements (id INTEGER PRIMARY KEY,status TEXT,deleted INTEGER,fiscal_document_id INTEGER)');
$db->query('CREATE TABLE rc3_payment_complement_payments (id INTEGER PRIMARY KEY,payment_complement_id INTEGER,deleted INTEGER)');
$db->query('CREATE TABLE rc3_payment_complement_documents (id INTEGER PRIMARY KEY,payment_complement_payment_id INTEGER,fiscal_document_id INTEGER,deleted INTEGER)');
$db->query('CREATE TABLE rc3_payment_complement_fiscal_snapshots (id INTEGER PRIMARY KEY,payment_complement_id INTEGER,version INTEGER,payload_json TEXT)');
$db->query('CREATE TABLE rc3_fiscal_credit_notes (id INTEGER PRIMARY KEY,source_fiscal_document_id INTEGER,source_invoice_id INTEGER,fiscal_document_id INTEGER,total TEXT,deleted INTEGER,status TEXT)');

$db->table('fiscal_documents')->insertBatch([
    ['id'=>10,'total'=>'1160.000000','currency_code'=>'MXN','deleted'=>0,'status'=>'stamped','cancelled_at'=>null],
    ['id'=>20,'total'=>'0.000000','currency_code'=>'XXX','deleted'=>0,'status'=>'stamped','cancelled_at'=>null],
    ['id'=>30,'total'=>'116.000000','currency_code'=>'MXN','deleted'=>0,'status'=>'stamped','cancelled_at'=>null],
]);
$environment = App\Services\Fiscal\FiscalRuntimeContext::fiscalEnvironment(config('Fiscal'));
$db->table('sat_tax_regimes')->insert(['id'=>1,'code'=>'601','is_active'=>1,'applies_to_individual'=>1,'applies_to_company'=>1]);
$db->table('sat_cfdi_uses')->insert(['id'=>1,'code'=>'CP01','is_active'=>1,'applies_to_individual'=>1,'applies_to_company'=>1]);
$db->table('fiscal_profiles')->insertBatch([
    ['id'=>8,'client_id'=>8,'profile_type'=>'receiver','environment'=>$environment,'status'=>'ready','is_default'=>0,'rfc'=>'AAA010101AAA','legal_name'=>'CLIENTE CORRECTO','tax_regime_id'=>1,'default_cfdi_use_id'=>1,'fiscal_postal_code'=>'06000','deleted'=>0],
    ['id'=>9,'client_id'=>8,'profile_type'=>'receiver','environment'=>$environment,'status'=>'ready','is_default'=>1,'rfc'=>'BBB010101BBB','legal_name'=>'OTRO RFC','tax_regime_id'=>1,'default_cfdi_use_id'=>1,'fiscal_postal_code'=>'06000','deleted'=>0],
]);
$db->table('fiscal_documents')->where('id',10)->update(['receiver_profile_id'=>8]);
$db->table('fiscal_document_receivers')->insert(['id'=>10,'fiscal_document_id'=>10,'rfc'=>'AAA010101AAA']);
$db->table('fiscal_document_items')->insert(['id'=>100,'fiscal_document_id'=>10,'tax_object_code'=>'02','line_number'=>1]);
$db->table('fiscal_document_item_taxes')->insert(['id'=>1000,'fiscal_document_item_id'=>100,'tax_code'=>'002','tax_type'=>'transferred','factor_type'=>'Tasa','rate_or_quota'=>'0.160000','taxable_base'=>'1000.000000','amount'=>'160.000000','sort_order'=>1]);
$db->table('fiscal_document_stamps')->insertBatch([
    ['id'=>10,'fiscal_document_id'=>10,'uuid'=>'11111111-1111-4111-8111-111111111111'],
    ['id'=>20,'fiscal_document_id'=>20,'uuid'=>'22222222-2222-4222-8222-222222222222'],
    ['id'=>30,'fiscal_document_id'=>30,'uuid'=>'33333333-3333-4333-8333-333333333333'],
]);
$db->table('payment_complements')->insert(['id'=>1,'status'=>'stamped','deleted'=>0,'fiscal_document_id'=>20]);
$db->table('payment_complement_payments')->insert(['id'=>1,'payment_complement_id'=>1,'deleted'=>0]);
$db->table('payment_complement_documents')->insert(['id'=>1,'payment_complement_payment_id'=>1,'fiscal_document_id'=>10,'deleted'=>0]);
$payload = ['payments'=>[['DoctoRelacionado'=>[['IdDocumento'=>'11111111-1111-4111-8111-111111111111','ImpuestosDR'=>['TrasladosDR'=>[['ImpuestoDR'=>'002','TipoFactorDR'=>'Tasa','TasaOCuotaDR'=>'0.160000','BaseDR'=>'500.000000','ImporteDR'=>'80.000000']],'RetencionesDR'=>[]]]]]]];
$db->table('payment_complement_fiscal_snapshots')->insert(['id'=>1,'payment_complement_id'=>1,'version'=>1,'payload_json'=>json_encode($payload)]);
$db->table('fiscal_credit_notes')->insert(['id'=>1,'source_fiscal_document_id'=>10,'fiscal_document_id'=>30,'deleted'=>0,'status'=>'stamped']);
$db->table('fiscal_document_items')->insert(['id'=>300,'fiscal_document_id'=>30,'tax_object_code'=>'02','line_number'=>1]);
$db->table('fiscal_document_item_taxes')->insert(['id'=>3000,'fiscal_document_item_id'=>300,'tax_code'=>'002','tax_type'=>'transferred','factor_type'=>'Tasa','rate_or_quota'=>'0.160000','taxable_base'=>'100.000000','amount'=>'16.000000','sort_order'=>1]);
$db->table('sat_tax_codes')->insert(['id'=>1,'code'=>'002','is_active'=>1]);

$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException('[FAIL] '.$message); echo '[PASS] '.$message.PHP_EOL; };
$resolver = new FiscalDocumentHistoricalTaxResolver($db);
$receiver = (new App\Services\PaymentComplementFiscalSnapshotService($db))->resolveReceiver(8, 1);
$assert($receiver && $receiver->rfc === 'AAA010101AAA', 'REP receiver resolver follows the related stamped invoice RFC rather than the client default RFC.');
$remaining = $resolver->remainingForDocument($resolver->resolve(10), 10);
$assert(count($remaining) === 1 && $remaining[0]['base'] === '400.000000' && $remaining[0]['amount'] === '64.000000', 'REP1 stamped taxes and the stamped credit note reconcile to the REP2 remainder 400/64.');
$rep2 = $resolver->prorateTaxes($remaining, '464.000000', '464.000000');
$assert($rep2[0]['base'] === '400.000000' && $rep2[0]['amount'] === '64.000000', 'REP2 full remaining payment keeps the reconciled taxes instead of reusing 1000/160.');

$pricing = new App\Services\Fiscal\FiscalDraftTaxSnapshotService($db);
$concept = ['quantity'=>'1.000000','subtotal'=>'1000.000000','discount'=>'0.000000','snapshot'=>['tax_object_code'=>'02','taxes'=>[['tax_type'=>'transfer','tax_code'=>'002','factor_type'=>'Tasa','rate_or_quota'=>'0.160000']]]];
$exclusive = $pricing->calculate($concept + ['total'=>'1000.000000'], 'tax_exclusive');
$inclusive = $pricing->calculate($concept + ['total'=>'1000.000000'], 'tax_inclusive');
$assert($exclusive['base']==='1000.000000' && $exclusive['transferred']==='160.000000' && $exclusive['total']==='1160.000000', 'Precio sin impuestos conserva base 1000, IVA 160 y total 1160.');
$assert($inclusive['base']==='862.068966' && $inclusive['transferred']==='137.931034' && $inclusive['total']==='1000.000000', 'Precio con impuestos incluidos conserva total 1000 y desglosa base e IVA.');

$db->table('invoices')->insertBatch([
    ['id'=>41,'client_id'=>8,'invoice_total'=>'1160.000000','status'=>'partially_paid','commercial_status'=>'closed','deleted'=>0],
    ['id'=>42,'client_id'=>8,'invoice_total'=>'1160.000000','status'=>'not_paid','commercial_status'=>'closed','deleted'=>0],
    ['id'=>43,'client_id'=>8,'invoice_total'=>'1160.000000','status'=>'not_paid','commercial_status'=>'closed','deleted'=>0],
]);
$db->table('payment_allocations')->insertBatch([
    ['id'=>41,'invoice_id'=>41,'amount_applied'=>'1044.000000','status'=>'active','deleted'=>0],
    ['id'=>43,'invoice_id'=>43,'amount_applied'=>'580.000000','status'=>'active','deleted'=>0],
]);
$db->table('fiscal_documents')->insert(['id'=>44,'total'=>'116.000000','currency_code'=>'MXN','deleted'=>0,'status'=>'stamped','cancelled_at'=>null]);
$db->table('fiscal_credit_notes')->insert(['id'=>44,'source_invoice_id'=>41,'source_fiscal_document_id'=>10,'fiscal_document_id'=>44,'total'=>'116.000000','deleted'=>0,'status'=>'stamped']);
$states = new SalePaymentStatusService($db);
$liquidated = $states->calculate(41);
$partial = $states->calculate(43);
$pending = $states->calculate(42);
$assert($liquidated['status']==='paid' && $liquidated['paid']==='1044.000000' && $liquidated['credited']==='116.000000' && $liquidated['balance']==='0.000000', 'Pago 1044 más nota autorizada 116 liquida administrativamente la venta.');
$assert($partial['status']==='partially_paid' && $partial['balance']==='580.000000' && $pending['status']==='not_paid', 'Estados financiero parcial y pendiente siguen separados del estado fiscal.');
$labelInput = static fn(string $status, string $paid, string $credit): object => (object) ['status'=>$status,'due_date'=>date('Y-m-d', strtotime('+1 year')),'invoice_value'=>'1160.000000','payment_received'=>$paid,'credit_note_applied'=>$credit];
$riseConfig = config('Rise');
$riseConfig->app_settings_array['timezone'] = 'UTC';
$settledLabel = get_invoice_status_label($labelInput('partially_paid','1044.000000','116.000000'), false);
$partialLabel = get_invoice_status_label($labelInput('partially_paid','580.000000','0.000000'), false);
$assert($settledLabel==='fully_paid' && $partialLabel==='partially_paid', 'La etiqueta compartida usa pagos más notas autorizadas y conserva REP como estado independiente.');

echo "TOTAL PASS=8 FAIL=0".PHP_EOL;
