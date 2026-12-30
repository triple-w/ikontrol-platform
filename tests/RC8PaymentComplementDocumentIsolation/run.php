<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Services\PaymentComplementDraftService;
use Config\Database;

$db = Database::connect([
    'DSN'=>'','hostname'=>'127.0.0.1','username'=>'','password'=>'','database'=>':memory:',
    'DBDriver'=>'SQLite3','DBPrefix'=>'qa_','pConnect'=>false,'DBDebug'=>true,
    'charset'=>'utf8','cacheOn'=>false,'port'=>0,
], false);
$tables = [
    'clients'=>'id INTEGER,company_name TEXT',
    'payment_methods'=>'id INTEGER,title TEXT',
    'financial_accounts'=>'id INTEGER,name TEXT',
    'invoice_payments'=>'id INTEGER,client_id INTEGER,payment_method_id INTEGER,destination_financial_account_id INTEGER,amount TEXT,status TEXT,deleted INTEGER,payment_date TEXT',
    'invoices'=>'id INTEGER,client_id INTEGER,deleted INTEGER,type TEXT,status TEXT,commercial_status TEXT,display_id TEXT,invoice_total TEXT',
    'fiscal_documents'=>'id INTEGER,invoice_id INTEGER,total TEXT,issue_date TEXT,currency_code TEXT,series TEXT,folio TEXT,deleted INTEGER,payment_method_code TEXT,status TEXT,document_type TEXT,cancelled_at TEXT,environment TEXT',
    'fiscal_document_sales'=>'fiscal_document_id INTEGER,sale_id INTEGER,allocation_status TEXT',
    'fiscal_document_stamps'=>'fiscal_document_id INTEGER,uuid TEXT',
    'payment_allocations'=>'id INTEGER,invoice_payment_id INTEGER,invoice_id INTEGER,status TEXT,deleted INTEGER,amount_applied TEXT',
    'payment_complement_documents'=>'id INTEGER,amount_paid TEXT,payment_complement_payment_id INTEGER,fiscal_document_id INTEGER,deleted INTEGER',
    'payment_complement_payments'=>'id INTEGER,payment_complement_id INTEGER,deleted INTEGER',
    'payment_complements'=>'id INTEGER,fiscal_document_id INTEGER,deleted INTEGER,status TEXT',
    'fiscal_credit_notes'=>'id INTEGER,total TEXT,fiscal_document_id INTEGER,source_fiscal_document_id INTEGER,deleted INTEGER,status TEXT',
];
foreach ($tables as $name=>$schema) $db->query("CREATE TABLE qa_{$name} ({$schema})");
$db->table('clients')->insert(['id'=>8,'company_name'=>'Synthetic']);
$db->table('payment_methods')->insert(['id'=>1,'title'=>'Synthetic']);
$db->table('financial_accounts')->insert(['id'=>1,'name'=>'Synthetic']);
$db->table('invoice_payments')->insert(['id'=>3,'client_id'=>8,'payment_method_id'=>1,'destination_financial_account_id'=>1,'amount'=>'200','status'=>'active','deleted'=>0,'payment_date'=>'2026-12-29']);
foreach ([[100,1,'development'],[101,2,'production']] as [$documentId,$saleId,$environment]) {
    $db->table('invoices')->insert(['id'=>$saleId,'client_id'=>8,'deleted'=>0,'type'=>'invoice','status'=>'not_paid','commercial_status'=>'closed','display_id'=>'QA-'.$saleId,'invoice_total'=>'100']);
    $db->table('fiscal_documents')->insert(['id'=>$documentId,'invoice_id'=>$saleId,'total'=>'100','issue_date'=>'2026-12-29','currency_code'=>'MXN','series'=>'TST','folio'=>(string)$documentId,'deleted'=>0,'payment_method_code'=>'PPD','status'=>'stamped','document_type'=>'income','cancelled_at'=>null,'environment'=>$environment]);
    $db->table('fiscal_document_stamps')->insert(['fiscal_document_id'=>$documentId,'uuid'=>str_pad((string)$documentId,8,'0',STR_PAD_LEFT).'-1111-4111-8111-111111111111']);
    $db->table('payment_allocations')->insert(['id'=>$saleId,'invoice_payment_id'=>3,'invoice_id'=>$saleId,'status'=>'active','deleted'=>0,'amount_applied'=>'100']);
}
$fiscal = config('Fiscal');
$originalEnvironment = $fiscal->environment;
$service = new PaymentComplementDraftService($db);
$checks=0;$fails=0;
$check=static function(bool $ok,string $label)use(&$checks,&$fails):void{$checks++;if(!$ok){$fails++;echo '[FAIL] '.$label.PHP_EOL;return;}echo '[PASS] '.$label.PHP_EOL;};
try {
    foreach (['development'=>[100],'production'=>[101]] as $environment=>$expected) {
        $fiscal->environment=$environment;
        $rows=$service->eligibleForPayment(3);
        $ids=array_map(static fn($row)=>(int)$row->fiscal_document_id,$rows);
        $check($ids===$expected,"{$environment}: eligibleForPayment returns only the matching environment document.");
    }
    $fiscal->environment='development';
    $dev=$service->eligibleForPayment(3);
    $check(array_map(static fn($row)=>(int)$row->fiscal_document_id,$dev)===[100],'DEV direct-ID guard: production document 101 is absent from eligible candidates.');
    $fiscal->environment='production';
    $prod=$service->eligibleForPayment(3);
    $check(array_map(static fn($row)=>(int)$row->fiscal_document_id,$prod)===[101],'PROD direct-ID guard: development document 100 is absent from eligible candidates.');
    $check((int)$db->table('invoice_payments')->countAllResults()===1 && (int)$db->table('payment_allocations')->countAllResults()===2,'Eligibility checks preserve the existing payment and both administrative allocations.');
    $check((int)$db->table('fiscal_documents')->where('id',100)->get()->getRow()->total===100 && (int)$db->table('fiscal_documents')->where('id',101)->get()->getRow()->total===100,'Historical document totals remain unchanged.');
    echo "TOTAL EXECUTED={$checks} PASS=".($checks-$fails)." FAIL={$fails}".PHP_EOL;
    $fiscal->environment=$originalEnvironment;
    // Continue with the isolated snapshot regression suite below.
} catch (Throwable $exception) {
    $fiscal->environment=$originalEnvironment;
    $fails++;
    echo '[FAIL] '.get_class($exception).': '.$exception->getMessage().PHP_EOL;
    echo "TOTAL EXECUTED=".($checks+1).' PASS='.($checks-$fails+1)." FAIL={$fails}".PHP_EOL;
    exit(1);
}

// Independent SQLite snapshot and preflight fixture.
$db=\Config\Database::connect(['DSN'=>'','hostname'=>'127.0.0.1','username'=>'','password'=>'','database'=>':memory:','DBDriver'=>'SQLite3','DBPrefix'=>'qa_','pConnect'=>false,'DBDebug'=>true,'charset'=>'utf8','cacheOn'=>false,'port'=>0],false);
foreach ([
'payment_complements'=>'id INTEGER,status TEXT,deleted INTEGER',
'payment_complement_payments'=>'id INTEGER,payment_complement_id INTEGER,deleted INTEGER',
'payment_complement_documents'=>'id INTEGER,fiscal_document_id INTEGER,payment_complement_payment_id INTEGER,deleted INTEGER',
'fiscal_documents'=>'id INTEGER,environment TEXT,receiver_profile_id INTEGER',
'fiscal_document_receivers'=>'fiscal_document_id INTEGER,rfc TEXT',
'fiscal_document_stamps'=>'fiscal_document_id INTEGER,uuid TEXT',
'payment_complement_external_documents'=>'id INTEGER,payment_complement_id INTEGER,payment_complement_payment_id INTEGER,uuid TEXT,deleted INTEGER,series TEXT,folio TEXT,currency_code TEXT,equivalence_dr TEXT,payment_method_code TEXT,tax_object_code TEXT,installment_number INTEGER,previous_balance TEXT,paid_amount TEXT,remaining_balance TEXT',
'payment_complement_fiscal_snapshots'=>'payment_complement_id INTEGER,version INTEGER,payload_json TEXT,xml_content TEXT,sha256 TEXT',
] as $name=>$schema) $db->query("CREATE TABLE qa_{$name} ({$schema})");
$f=config('Fiscal');$original=$f->environment;$f->environment='development';
$uuid='10000000-1111-4111-8111-111111111111';$external='20000000-1111-4111-8111-111111111111';
$db->table('payment_complements')->insert(['id'=>2,'status'=>'draft','deleted'=>0]);
foreach([10,11] as $id) $db->table('payment_complement_payments')->insert(['id'=>$id,'payment_complement_id'=>2,'deleted'=>0]);
$db->table('fiscal_documents')->insert(['id'=>100,'environment'=>'development','receiver_profile_id'=>8]);
$db->table('fiscal_document_stamps')->insert(['fiscal_document_id'=>100,'uuid'=>$uuid]);
$db->table('payment_complement_documents')->insert(['id'=>1,'fiscal_document_id'=>100,'payment_complement_payment_id'=>10,'deleted'=>0]);
$db->table('payment_complement_external_documents')->insert(['id'=>2,'payment_complement_id'=>2,'payment_complement_payment_id'=>10,'uuid'=>$external,'deleted'=>1,'series'=>'EXT','folio'=>'2','currency_code'=>'MXN','equivalence_dr'=>'1','payment_method_code'=>'PPD','tax_object_code'=>'01','installment_number'=>1,'previous_balance'=>'100.00','paid_amount'=>'100.00','remaining_balance'=>'0.00']);
$doc=['source_type'=>'internal','source_id'=>1,'fiscal_document_id'=>100,'IdDocumento'=>$uuid];
$ext=['source_type'=>'external','source_id'=>2,'fiscal_document_id'=>null,'IdDocumento'=>$external];
$s=new \App\Services\PaymentComplementFiscalSnapshotService($db);
$pre=new \App\FiscalServices\PaymentComplementPreflightService($db);
$guard=new \App\Services\PaymentComplementDocumentEnvironmentGuard($db);
$pass=0;$fail=0;
$write=function($docs,$paymentId)use($db){
 $payload=['complement_id'=>2,'payments'=>[['id'=>$paymentId,'DoctoRelacionado'=>$docs]],'xml'=>'<fixture/>'];
 $hash=$payload;unset($hash['xml']);$payload['sha256']=hash('sha256',json_encode($hash,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
 $db->table('payment_complement_fiscal_snapshots')->where('payment_complement_id',2)->delete();
 $db->table('payment_complement_fiscal_snapshots')->insert(['payment_complement_id'=>2,'version'=>1,'payload_json'=>json_encode($payload),'xml_content'=>$payload['xml'],'sha256'=>$payload['sha256']]);
};
$check=function($label,$method,$expectAccepted,$expectedError='')use(&$pass,&$fail){try{$method();$actual=true;$error='';}catch(\Throwable $e){$actual=false;$error=$e->getMessage();}$ok=$expectAccepted===$actual&&($expectedError===''||str_contains($error,$expectedError));if($ok)$pass++;else$fail++;echo ($ok?'PASS ':'FAIL ').$label.' actual='.($actual?'accepted':'blocked').' '.($error?:'').PHP_EOL;};
$test=function($label,$docs,$paymentId,$expected,$reason='')use($write,$s,$check){$write($docs,$paymentId);$check($label,fn()=>$s->compose(2),$expected,$reason);};
$test('DEV frozen internal compatible',[$doc],10,true);
$f->environment='production';$db->table('fiscal_documents')->where('id',100)->update(['environment'=>'production']);$test('PROD frozen internal compatible',[$doc],10,true);
$f->environment='development';$test('DEV frozen internal PROD',[$doc],10,false,'otro ambiente');
$check('preflight frozen incompatible',function()use($pre){$r=$pre->inspect(2);if(!$r['ready']&&$r['snapshot']===null&&str_contains(implode(' ',$r['blockers']),'otro ambiente'))return;throw new \RuntimeException('expected blocked');},true);
$check('unfrozen compose rejected before issuer lookup',fn()=>$s->compose(2,false),false,'otro ambiente');
$f->environment='production';$db->table('fiscal_documents')->where('id',100)->update(['environment'=>'development']);$test('PROD frozen internal DEV',[$doc],10,false,'otro ambiente');
$f->environment='development';
$test('wrong payment exact',[$doc],11,false,'no coincide exactamente');
$test('external absent',[$doc,$ext],10,false,'no coincide exactamente');
$test('duplicate document',[$doc,$doc],10,false,'duplicados');
$test('missing internal document in payload',[],10,false,'no coincide exactamente');
$db->table('payment_complement_external_documents')->where('id',2)->update(['deleted'=>0]);
$test('external persisted accepted with internal',[$doc,$ext],10,true);
$test('missing external in payload',[$doc],10,false,'no coincide exactamente');
$fake=$doc;$fake['source_type']='external';$test('false external with internal ID',[$fake,$ext],10,false,'reclasificar');
$fake['fiscal_document_id']=null;$test('false external stripped internal ID',[$fake,$ext],10,false,'no coincide exactamente');
$test('external wrong payment',[$doc,$ext],11,false,'no coincide exactamente');
$db->table('payment_complement_external_documents')->where('id',2)->update(['deleted'=>1]);
foreach ([null,'','legacy','sandbox','unknown'] as $env){$db->table('fiscal_documents')->where('id',100)->update(['environment'=>$env]);$test('invalid environment '.var_export($env,true),[$doc],10,false,'otro ambiente');}
$db->table('fiscal_documents')->where('id',100)->delete();$test('missing internal id',[$doc],10,false,'inexistente');
$db->table('fiscal_documents')->insert(['id'=>100,'environment'=>'development','receiver_profile_id'=>8]);
$write([$doc],10);
$check('preflight compatible reaches XSD rather than isolation',function()use($pre){$r=$pre->inspect(2);if(is_array($r['snapshot'])&&$r['snapshot']['complement_id']===2)return;throw new \RuntimeException('snapshot absent');},true);
$db->table('fiscal_documents')->where('id',100)->update(['environment'=>'production']);$db->table('payment_complements')->where('id',2)->update(['status'=>'stamped']);
$test('stamped historic preserved',[$doc],10,true);
$f->environment=$original; $totalExecuted=$checks+$pass+$fail; $totalFails=$fails+$fail; echo "TOTAL EXECUTED=$totalExecuted PASS=".($totalExecuted-$totalFails)." FAIL=$totalFails".PHP_EOL; exit($totalFails?1:0);
