<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
helper(['general', 'plugin']);
$GLOBALS['hooks'] = new class {
    public function apply_filters(string $name, mixed $value): mixed { return $value; }
};
$rise = config('Rise');
$rise->app_settings_array = ['module_invoice' => '1', 'hidden_client_menus' => ''];
helper(['general']);

use App\Controllers\Fiscal\Stamping;
use Config\Database;

if (($argv[1] ?? '') === '--deny-action') {
    $guardController = (new ReflectionClass(Stamping::class))->newInstanceWithoutConstructor();
    $guardController->login_user = (object) ['is_admin' => false, 'permissions' => []];
    $guard = new ReflectionMethod(Stamping::class, 'guardDocumentAny');
    $guard->setAccessible(true);
    echo 'BEFORE_GUARD';
    $guard->invoke($guardController, 9, ['fiscal_pdf_view']);
    echo 'AFTER_GUARD';
    exit(7);
}

$db = Database::connect([
    'DSN' => '', 'hostname' => '127.0.0.1', 'username' => '', 'password' => '',
    'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => 'qa_artaccess_',
    'pConnect' => false, 'DBDebug' => true, 'charset' => 'utf8', 'cacheOn' => false, 'port' => 0,
], false);
foreach ([
    'fiscal_documents' => 'id INTEGER,invoice_id INTEGER,deleted INTEGER,document_type TEXT,environment TEXT,issuer_profile_id INTEGER,receiver_profile_id INTEGER',
    'fiscal_credit_notes' => 'id INTEGER,fiscal_document_id INTEGER,source_kind TEXT,deleted INTEGER,source_environment TEXT,source_external_uuid TEXT,source_snapshot_json TEXT,issuer_profile_id INTEGER,receiver_profile_id INTEGER,source_invoice_id INTEGER,source_fiscal_document_id INTEGER,client_id INTEGER,created_by INTEGER',
    'fiscal_document_issuers' => 'fiscal_document_id INTEGER,rfc TEXT,legal_name TEXT',
    'fiscal_document_receivers' => 'fiscal_document_id INTEGER,rfc TEXT,legal_name TEXT',
    'fiscal_document_relations' => 'id INTEGER,source_document_id INTEGER,related_document_id INTEGER,relation_type TEXT,related_uuid TEXT',
    'payment_complements' => 'id INTEGER,fiscal_document_id INTEGER,deleted INTEGER',
    'clients' => 'id INTEGER,owner_id INTEGER',
] as $name => $columns) $db->query('CREATE TABLE qa_artaccess_' . $name . ' (' . $columns . ')');

$pass = 0;
$fail = 0;
$check = static function (bool $condition, string $label) use (&$pass, &$fail): void {
    echo ($condition ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
    $condition ? $pass++ : $fail++;
};
$controller = (new ReflectionClass(Stamping::class))->newInstanceWithoutConstructor();
$method = new ReflectionMethod(Stamping::class, 'canAccessFiscalDocument');
$method->setAccessible(true);
$uuid = 'A1B2C3D4-1234-4123-8123-123456789ABC';
$snapshot = [
    'uuid' => $uuid, 'environment' => 'development', 'source_issuer_rfc' => 'AAA010101AAA',
    'receiver_rfc' => 'BBB0101011A1',
    'issuer' => ['rfc' => 'AAA010101AAA', 'legal_name' => 'Emisor iKontrol'],
    'receiver' => ['rfc' => 'BBB0101011A1', 'legal_name' => 'Cliente Sintetico'],
];
$seed = static function () use ($db, $uuid, $snapshot): object {
    foreach (['fiscal_document_relations', 'fiscal_document_issuers', 'fiscal_document_receivers', 'fiscal_credit_notes', 'fiscal_documents', 'clients'] as $table) $db->table($table)->emptyTable();
    $db->table('clients')->insert(['id' => 30, 'owner_id' => 7]);
    $db->table('fiscal_documents')->insert(['id' => 9, 'invoice_id' => null, 'deleted' => 0, 'document_type' => 'expense', 'environment' => 'development', 'issuer_profile_id' => 4, 'receiver_profile_id' => 8]);
    $db->table('fiscal_credit_notes')->insert(['id' => 2, 'fiscal_document_id' => 9, 'source_kind' => 'external', 'deleted' => 0, 'source_environment' => 'development', 'source_external_uuid' => $uuid, 'source_snapshot_json' => json_encode($snapshot), 'issuer_profile_id' => 4, 'receiver_profile_id' => 8, 'source_invoice_id' => null, 'source_fiscal_document_id' => null, 'client_id' => 30, 'created_by' => 5]);
    $db->table('fiscal_document_issuers')->insert(['fiscal_document_id' => 9, 'rfc' => 'AAA010101AAA', 'legal_name' => 'Emisor iKontrol']);
    $db->table('fiscal_document_receivers')->insert(['fiscal_document_id' => 9, 'rfc' => 'BBB0101011A1', 'legal_name' => 'Cliente Sintetico']);
    $db->table('fiscal_document_relations')->insert(['id' => 1, 'source_document_id' => 9, 'related_document_id' => null, 'relation_type' => '01', 'related_uuid' => $uuid]);
    return (object) ['id' => 9, 'invoice_id' => null, 'deleted' => 0, 'document_type' => 'expense', 'environment' => 'development', 'issuer_profile_id' => 4, 'receiver_profile_id' => 8];
};
$run = static function (object $document, bool $admin, array $permissions, array $extra = []) use ($controller, $method, $db): bool {
    $controller->login_user = (object) array_merge(['is_admin' => $admin, 'permissions' => $permissions, 'user_type' => 'staff', 'id' => 7, 'client_id' => 30, 'client_permissions' => 'invoice'], $extra);
    $persisted = $db->table('fiscal_documents')->where('id', (int) $document->id)->get(1)->getRow();
    if ($persisted) $document = $persisted;
    return (bool) $method->invoke($controller, $document, $db);
};

try {
    $doc = $seed();
    $check($run($doc, true, []), 'Administrator can access an exactly linked, consistent external credit note.');
    $check($run($doc, false, ['fiscal_invoices_view' => true, 'invoice' => 'all']), 'Non-admin with fiscal module scope and invoice-all role can access the linked note.');
    $check(!$run($doc, false, []), 'Missing fiscal module permission denies the external note.');
    $check(!$run($doc, false, ['fiscal.drafts.view' => true, 'invoice' => 'all']), 'Draft-only permission does not grant access to a stamped credit note.');
    $check(!$run($doc, false, ['fiscal_invoices_view' => true]), 'Explicit fiscal module permission without a recognized invoice scope fails closed.');
    $check($run($doc, false, ['fiscal_invoices_view' => true, 'invoice' => 'manage_own_client_invoices']), 'Own-client invoice role grants access when the linked client owner matches.');
    $check(!$run($doc, false, ['fiscal_invoices_view' => true, 'invoice' => 'manage_own_client_invoices'], ['id' => 8]), 'Own-client invoice role denies a different client owner.');
    $check(!$run($doc, false, ['fiscal_invoices_view' => true, 'invoice' => 'manage_own_client_invoices'], ['id' => 0]), 'Own-client role denies an invalid user ID.');
    $check($run($doc, false, ['fiscal_invoices_view' => true, 'invoice' => 'manage_only_own_created_invoices'], ['id' => 5]), 'Own-created invoice role grants access to the note creator.');
    $check(!$run($doc, false, ['fiscal_invoices_view' => true, 'invoice' => 'manage_only_own_created_invoices'], ['id' => 6]), 'Own-created invoice role denies another user.');
    $check(!$run($doc, false, ['fiscal_invoices_view' => true, 'invoice' => 'manage_only_own_created_invoices'], ['id' => 0]), 'Own-created role denies an invalid user ID.');
    $check($run($doc, false, ['fiscal_invoices_view' => true, 'invoice' => 'read_only']), 'Read-only invoice role follows existing invoice access semantics.');
    $pipes = [];
    $process = proc_open([PHP_BINARY, __FILE__, '--deny-action'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not start isolated action-permission check.');
    $childOutput = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $childExit = proc_close($process);
    $check($childExit === 0 && str_contains($childOutput, 'BEFORE_GUARD') && !str_contains($childOutput, 'AFTER_GUARD'), 'Missing operation permission is denied by the existing endpoint guard.');

    $wrong = clone $doc; $wrong->id = 10;
    $check(!$run($wrong, true, []), 'A document ID without an exact external-note link is denied even to an administrator.');
    $db->table('fiscal_credit_notes')->where('id', 2)->update(['deleted' => 1]);
    $check(!$run($doc, true, []), 'Deleted external credit note is denied.');

    $seed(); $db->table('fiscal_documents')->where('id', 9)->update(['environment' => 'production']);
    $check(!$run($doc, true, []), 'Document and source environments must match.');
    $seed(); $db->table('fiscal_documents')->where('id', 9)->update(['issuer_profile_id' => 5]);
    $check(!$run($doc, true, []), 'Issuer profile mismatch is denied.');
    $seed(); $db->table('fiscal_documents')->where('id', 9)->update(['receiver_profile_id' => 7]);
    $check(!$run($doc, true, []), 'Receiver profile mismatch is denied.');
    $seed(); $db->table('fiscal_documents')->where('id', 9)->update(['document_type' => 'income']);
    $check(!$run($doc, true, []), 'A document that is not CFDI E/expense is denied.');
    $seed(); $db->table('fiscal_document_issuers')->where('fiscal_document_id', 9)->update(['rfc' => 'CCC010101CCC']);
    $check(!$run($doc, true, []), 'Stored issuer identity must match the frozen fiscal snapshot.');
    $seed(); $db->table('fiscal_document_receivers')->where('fiscal_document_id', 9)->update(['legal_name' => 'Otro cliente']);
    $check(!$run($doc, true, []), 'Stored receiver identity must match the frozen fiscal snapshot.');
    $seed(); $db->table('fiscal_document_relations')->where('id', 1)->update(['related_uuid' => 'FFFFFFFF-1234-4123-8123-123456789ABC']);
    $check(!$run($doc, true, []), 'External UUID relation must match exactly.');
    $seed(); $db->table('fiscal_document_relations')->insert(['id' => 2, 'source_document_id' => 9, 'related_document_id' => null, 'relation_type' => '01', 'related_uuid' => 'FFFFFFFF-1234-4123-8123-123456789ABC']);
    $check(!$run($doc, true, []), 'Any additional type-01 relation makes the source relationship ambiguous.');
    $seed(); $db->table('fiscal_credit_notes')->where('id', 2)->update(['source_external_uuid' => 'FFFFFFFF-1234-4123-8123-123456789ABC']);
    $check(!$run($doc, true, []), 'External UUID must be a valid UUID matching the frozen snapshot and relation.');
    $seed(); $db->table('fiscal_credit_notes')->insert(['id' => 3, 'fiscal_document_id' => 9, 'source_kind' => 'external', 'deleted' => 0, 'source_environment' => 'development', 'source_external_uuid' => $uuid, 'source_snapshot_json' => json_encode($snapshot), 'issuer_profile_id' => 4, 'receiver_profile_id' => 8, 'source_invoice_id' => null, 'source_fiscal_document_id' => null, 'client_id' => 30, 'created_by' => 5]);
    $check(!$run($doc, true, []), 'Ambiguous multiple credit-note links are denied.');

    $seed();
    $db->table('fiscal_credit_notes')->where('id', 2)->update(['source_invoice_id' => 100]);
    $check(!$run($doc, true, []), 'External note with internal invoice source fields is denied.');
    $seed();
    $db->table('fiscal_credit_notes')->where('id', 2)->update(['source_fiscal_document_id' => 100]);
    $check(!$run($doc, true, []), 'External note with internal fiscal source fields is denied.');
    $seed();
    $db->table('fiscal_credit_notes')->where('id', 2)->update(['source_kind' => 'internal']);
    $db->table('fiscal_documents')->where('id', 9)->update(['invoice_id' => 100]);
    $check($run($doc, true, []), 'Existing internal credit-note invoice access remains unchanged.');
    $seed();
    $clientController = $run($doc, false, ['fiscal_invoices_view' => true, 'invoice' => 'all'], ['user_type' => 'client', 'client_id' => 30, 'client_permissions' => 'invoices']);
    $check(!$clientController, 'Non-staff client contact is denied even when client and fiscal permissions match.');
    $check(!$run($doc, true, [], ['user_type' => 'client', 'client_id' => 30]), 'Non-staff administrator identity is denied before the staff administrator bypass.');

    $seed();
    $internal = (object) ['id' => 20, 'invoice_id' => null, 'deleted' => 0, 'document_type' => 'payment', 'environment' => 'development', 'issuer_profile_id' => 4, 'receiver_profile_id' => 8];
    $db->table('fiscal_documents')->insert((array) $internal);
    $db->table('payment_complements')->insert(['id' => 3, 'fiscal_document_id' => 20, 'deleted' => 0]);
    $check($run($internal, false, ['fiscal.drafts.view' => true]), 'Existing payment-complement module access is preserved.');
} catch (Throwable $e) {
    $check(false, 'Unexpected fixture error: ' . get_class($e) . ' ' . $e->getMessage());
}

echo "PASS=$pass FAIL=$fail" . PHP_EOL;
exit($fail === 0 ? 0 : 1);
