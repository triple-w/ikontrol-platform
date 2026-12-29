<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
helper(['plugin', 'general', 'currency', 'date_time', 'form']);
$GLOBALS['hooks'] = new class {
    public function apply_filters(string $hook, mixed $value): mixed { return $value; }
};
$testSettings = config('Rise');
$testSettings->app_settings_array['timezone'] = 'UTC';
$testSettings->app_settings_array['default_currency'] = 'MXN';
$testSettings->app_settings_array['currency_symbol'] = '$';
$testSettings->app_settings_array['paid_status_tolarance'] = '0.01';

use App\Models\Crud_model;
use App\Models\Invoices_model;
use Config\Database;

$db = Database::connect([
    'DSN' => '', 'hostname' => '127.0.0.1', 'username' => '', 'password' => '', 'database' => ':memory:',
    'DBDriver' => 'SQLite3', 'DBPrefix' => 'rc5_', 'pConnect' => false, 'DBDebug' => true,
    'charset' => 'utf8', 'DBCollat' => 'utf8_general_ci', 'swapPre' => '', 'encrypt' => false,
    'compress' => false, 'strictOn' => false, 'failover' => [], 'port' => 0,
], false);
$db->query('SELECT 1');
$db->connID->createFunction('TRUNCATE', static function (float $value, int $places): float {
    $factor = 10 ** $places;
    return ($value < 0 ? ceil($value * $factor) : floor($value * $factor)) / $factor;
}, 2);
$db->query('CREATE TABLE rc5_clients (id INTEGER PRIMARY KEY,currency TEXT,currency_symbol TEXT,company_name TEXT,vat_number TEXT,gst_number TEXT,deleted INTEGER)');
$db->query('CREATE TABLE rc5_invoices (id INTEGER PRIMARY KEY,client_id INTEGER,type TEXT,invoice_total REAL,status TEXT,commercial_status TEXT,due_date TEXT,deleted INTEGER,main_invoice_id INTEGER DEFAULT 0,display_id TEXT,recurring_invoice_id INTEGER DEFAULT 0,project_id INTEGER,cancelled_by INTEGER,tax_id INTEGER,tax_id2 INTEGER,tax_id3 INTEGER,labels TEXT)');
$db->query('CREATE TABLE rc5_invoice_payments (id INTEGER PRIMARY KEY,client_id INTEGER,status TEXT,deleted INTEGER)');
$db->query('CREATE TABLE rc5_payment_allocations (id INTEGER PRIMARY KEY,invoice_id INTEGER,invoice_payment_id INTEGER,amount_applied REAL,status TEXT,deleted INTEGER)');
$db->query('CREATE TABLE rc5_fiscal_documents (id INTEGER PRIMARY KEY,invoice_id INTEGER,status TEXT,deleted INTEGER,cancelled_at TEXT)');
$db->query('CREATE TABLE rc5_fiscal_credit_notes (id INTEGER PRIMARY KEY,source_invoice_id INTEGER,fiscal_document_id INTEGER,total REAL,status TEXT,deleted INTEGER)');
$db->query('CREATE TABLE rc5_fiscal_cancellation_requests (id INTEGER PRIMARY KEY,fiscal_document_id INTEGER,status TEXT)');
$db->query('CREATE TABLE rc5_projects (id INTEGER PRIMARY KEY,title TEXT)');
$db->query('CREATE TABLE rc5_taxes (id INTEGER PRIMARY KEY,percentage REAL)');
$db->query('CREATE TABLE rc5_users (id INTEGER PRIMARY KEY,first_name TEXT,last_name TEXT)');
$db->query('CREATE TABLE rc5_labels (id INTEGER PRIMARY KEY,title TEXT,color TEXT)');

$db->table('clients')->insert(['id'=>8,'currency'=>'MXN','currency_symbol'=>'$','company_name'=>'QA CLIENT','deleted'=>0]);
$tomorrow = (new DateTimeImmutable('+1 day'))->format('Y-m-d');
$db->table('invoices')->insertBatch([
    ['id'=>1,'client_id'=>8,'type'=>'invoice','invoice_total'=>1160,'status'=>'partially_paid','commercial_status'=>'closed','due_date'=>$tomorrow,'deleted'=>0],
    ['id'=>2,'client_id'=>8,'type'=>'invoice','invoice_total'=>580,'status'=>'paid','commercial_status'=>'closed','due_date'=>$tomorrow,'deleted'=>0],
    ['id'=>3,'client_id'=>8,'type'=>'invoice','invoice_total'=>4641.74,'status'=>'not_paid','commercial_status'=>'closed','due_date'=>$tomorrow,'deleted'=>0],
    ['id'=>4,'client_id'=>8,'type'=>'invoice','invoice_total'=>116,'status'=>'not_paid','commercial_status'=>'closed','due_date'=>$tomorrow,'deleted'=>0],
    ['id'=>5,'client_id'=>8,'type'=>'invoice','invoice_total'=>0,'status'=>'draft','commercial_status'=>'open','due_date'=>$tomorrow,'deleted'=>0],
]);
$db->table('invoice_payments')->insertBatch([
    ['id'=>1,'client_id'=>8,'status'=>'active','deleted'=>0],
    ['id'=>2,'client_id'=>8,'status'=>'active','deleted'=>0],
]);
$db->table('payment_allocations')->insertBatch([
    ['id'=>1,'invoice_id'=>1,'invoice_payment_id'=>1,'amount_applied'=>1044,'status'=>'active','deleted'=>0],
    ['id'=>2,'invoice_id'=>2,'invoice_payment_id'=>2,'amount_applied'=>580,'status'=>'active','deleted'=>0],
]);
$db->table('fiscal_documents')->insertBatch([
    ['id'=>10,'invoice_id'=>1,'status'=>'stamped','deleted'=>0,'cancelled_at'=>null],
    ['id'=>11,'invoice_id'=>4,'status'=>'stamped','deleted'=>0,'cancelled_at'=>null],
]);
$db->table('fiscal_credit_notes')->insert(['id'=>1,'source_invoice_id'=>1,'fiscal_document_id'=>10,'total'=>116,'status'=>'stamped','deleted'=>0]);
$db->table('fiscal_cancellation_requests')->insert(['id'=>1,'fiscal_document_id'=>11,'status'=>'unknown']);

$assertions = 0;
$check = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException('[FAIL] ' . $label);
    echo '[PASS] ' . $label . PHP_EOL;
};

try {
    $modelReflection = new ReflectionClass(Invoices_model::class);
    /** @var Invoices_model $model */
    $model = $modelReflection->newInstanceWithoutConstructor();
    $dbProperty = new ReflectionProperty(Crud_model::class, 'db');
    $dbProperty->setAccessible(true);
    $dbProperty->setValue($model, $db);

    $info = $model->get_invoices_total_and_paymnts(['currency'=>'MXN','client_id'=>8]);
    $check(abs((float)$info->invoices_total - 6497.74) < 0.001 && abs((float)$info->payments_total - 1624) < 0.001
        && abs((float)$info->credit_notes_total - 116) < 0.001 && abs((float)$info->net_invoices_total - 6381.74) < 0.001
        && abs((float)$info->due - 4757.74) < 0.001, 'Real invoice summary method returns gross 6497.74, payments 1624, credits 116, net 6381.74, due 4757.74.');
    $check((int)$info->fully_paid_count === 2 && (int)$info->not_paid_count === 2
        && (int)$info->partially_paid_count === 0 && (int)$info->draft_count === 1 && (int)$info->invoices_count === 5,
        'Synthetic sales classify as 2 unpaid, 2 paid, 0 partial, 1 draft; unknown fiscal cancellation does not remove D.');

    $login_user = (object)['user_type'=>'staff','id'=>1];
    $viewData = [
        'total_invoices'=>$info->invoices_count,
        'overdue_invoices'=>$info->overdue_count,
        'not_paid_invoices'=>$info->not_paid_count,
        'partially_paid_invoices'=>$info->partially_paid_count,
        'fully_paid_invoices'=>$info->fully_paid_count,
        'draft_invoices'=>$info->draft_count,
        'invoices_info'=>$info,
        'invoice_currency'=>'MXN',
        'currency_symbol'=>'$',
        'client_id'=>8,
        'client_wallet_summary'=>(object)['balance'=>0],
        'currencies'=>[],
        'login_user'=>$login_user,
        'ticks'=>json_encode([]),
        'invoices'=>json_encode([]),
    ];
    ob_start();
    try {
        $rendered = view('invoices/invoice_overview_widget', $viewData);
        $html = (is_string($rendered) ? $rendered : '') . (string) ob_get_clean();
    } catch (Throwable $exception) {
        ob_end_clean();
        throw $exception;
    }
    $check(str_contains($html, 'Notas de crédito aplicadas') && str_contains($html, 'Facturación neta'), 'Rendered client widget exposes applied credits and net invoiced amount.');
    foreach ([6497.74,1624,116,6381.74,4757.74] as $amount) {
        $formatted = to_currency($amount, '$');
        $check(str_contains($html, $formatted), 'Rendered client widget includes ' . $formatted . '.');
    }
    echo "TOTAL EXECUTED={$assertions} PASS={$assertions} FAIL=0" . PHP_EOL;
} catch (Throwable $exception) {
    echo '[FAIL] ' . get_class($exception) . ': ' . $exception->getMessage() . ' at ' . $exception->getFile() . ':' . $exception->getLine() . PHP_EOL;
    echo "TOTAL EXECUTED=" . ($assertions + 1) . ' PASS=' . $assertions . ' FAIL=1' . PHP_EOL;
    exit(1);
}
