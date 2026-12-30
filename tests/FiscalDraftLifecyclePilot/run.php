<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';
helper('date_time');

use App\Services\Fiscal\FiscalPreparedDocumentLifecycleService as Lifecycle;
use App\Services\Fiscal\FiscalDraftDocumentSchemaInspector as Schema;
use App\Services\Fiscal\FiscalDraftSnapshotService as Snapshot;
use App\Services\Fiscal\FiscalDraftSnapshotHashService as Hash;
use App\Services\Fiscal\FiscalSaleAllocationService as Allocations;
use Config\Database;

$pass=0;$fail=0;
$check=static function(bool $ok,string $label)use(&$pass,&$fail):void{
    echo ($ok?'[PASS] ':'[FAIL] ').$label.PHP_EOL;
    $ok?$pass++:$fail++;
};
$blocked=static function(callable $fn,string $code):bool{
    try{$fn();return false;}catch(Throwable $e){return str_contains($e->getMessage(),$code);}
};
function fixture(string $mode):object {
    $db=Database::connect(['DSN'=>'','hostname'=>'','username'=>'','password'=>'','database'=>':memory:','DBDriver'=>'SQLite3','DBPrefix'=>'qa_','pConnect'=>false,'DBDebug'=>true],false);
    $db->initialize();
    if($db->DBDriver!=='SQLite3'||$db->getDatabase()!==':memory:')throw new RuntimeException('Unsafe target');
    $active=$mode!=='legacy'?',active_source_draft_id INTEGER'.($mode==='not_nullable'?' NOT NULL':''):'';
    $db->query('CREATE TABLE qa_fiscal_documents (id INTEGER PRIMARY KEY,source_draft_id INTEGER,status TEXT,deleted INTEGER,source_snapshot_hash TEXT,global_periodicity TEXT,global_months TEXT,global_year TEXT,stamp_updated_at TEXT'.$active.')');
    if($mode==='legacy')$db->query('CREATE UNIQUE INDEX uq_fiscal_document_source_draft ON qa_fiscal_documents(source_draft_id)');
    else{
        $db->query('CREATE INDEX idx_fiscal_document_source_draft ON qa_fiscal_documents(source_draft_id)');
        if(in_array($mode,['modern','not_nullable'],true))$db->query('CREATE UNIQUE INDEX uq_fiscal_document_active_source_draft ON qa_fiscal_documents(active_source_draft_id)');
    }
    foreach([
        'fiscal_drafts'=>'id INTEGER PRIMARY KEY,fiscal_document_id INTEGER,updated_by INTEGER,updated_at TEXT,status TEXT,snapshot_version INTEGER,requires_snapshot_refresh INTEGER,fiscal_payload TEXT',
        'fiscal_document_stamps'=>'fiscal_document_id INTEGER,uuid TEXT',
        'fiscal_stamp_attempts'=>'id INTEGER PRIMARY KEY,fiscal_document_id INTEGER,status TEXT,requires_reconciliation INTEGER,uuid TEXT,responded_at TEXT,request_sent INTEGER,contingency_path TEXT,response_hash TEXT,response_body_sha256 TEXT,provider_code TEXT',
        'fiscal_document_sales'=>'fiscal_document_id INTEGER,sale_id INTEGER',
        'fiscal_draft_sales'=>'id INTEGER PRIMARY KEY,fiscal_draft_id INTEGER,sale_id INTEGER,allocation_status TEXT,allocated_total TEXT',
        'fiscal_draft_items'=>'id INTEGER PRIMARY KEY,fiscal_draft_id INTEGER,fiscal_snapshot TEXT,quantity TEXT,subtotal TEXT,discount TEXT,sale_id INTEGER',
        'fiscal_draft_item_taxes'=>'id INTEGER PRIMARY KEY,fiscal_draft_item_id INTEGER,calculation_order INTEGER',
        'fiscal_draft_audit'=>'fiscal_draft_id INTEGER,sale_id INTEGER,user_id INTEGER,event TEXT,summary_json TEXT,created_at TEXT',
    ] as $name=>$ddl)$db->query("CREATE TABLE qa_{$name} ({$ddl})");
    $db->table('fiscal_drafts')->insert(['id'=>1,'fiscal_document_id'=>10,'status'=>'ready','snapshot_version'=>2,'requires_snapshot_refresh'=>0,'fiscal_payload'=>json_encode(['issuer_snapshot'=>['id'=>1],'receiver_snapshot'=>['id'=>2],'series_snapshot'=>['current_folio'=>5]])]);
    $db->table('fiscal_draft_items')->insert(['id'=>1,'fiscal_draft_id'=>1,'sale_id'=>7,'fiscal_snapshot'=>json_encode(['snapshot_version'=>2,'object_tax'=>'01','transferred_total'=>'0','withheld_total'=>'0']),'quantity'=>'1','subtotal'=>'100','discount'=>'0']);
    $db->table('fiscal_draft_sales')->insert(['id'=>1,'fiscal_draft_id'=>1,'sale_id'=>7,'allocation_status'=>'reserved','allocated_total'=>'100']);
    return $db;
}
function doc(object $db,int $id,int $draft,string $status,?int $marker,?string $hash=null):void {
    $data=['id'=>$id,'source_draft_id'=>$draft,'status'=>$status,'deleted'=>0,'source_snapshot_hash'=>$hash??'same'];
    if($db->fieldExists('active_source_draft_id','fiscal_documents'))$data['active_source_draft_id']=$marker;
    $db->table('fiscal_documents')->insert($data);
}
function attempt(object $db,int $id,int $doc,string $status,int $rec=0,?string $uuid=null):void {
    $db->table('fiscal_stamp_attempts')->insert(['id'=>$id,'fiscal_document_id'=>$doc,'status'=>$status,'requires_reconciliation'=>$rec,'uuid'=>$uuid]);
}

foreach(['superseded','rejected','cancelled'] as $status)
    $check(Lifecycle::decision('same','same',false,[],$status)==='invalidate',"historical {$status} never reused");
$check(Lifecycle::decision('a','a',false,[['status'=>'rejected']])==='invalidate','definitive rejection defeats equal hash');
$check(Lifecycle::decision('a','a',false,[['status'=>'rejected'],['status'=>'unknown','requires_reconciliation'=>1]])==='protected','later uncertain result beats rejection');
$check(Lifecycle::decision('a','a',false,[['status'=>'rejected'],['status'=>'success','uuid'=>'synthetic-uuid']])==='protected','UUID beats rejection');
$check(Lifecycle::decision('a','a',true,[['status'=>'rejected']])==='protected','persisted stamp beats rejection');
$check(Lifecycle::decision('a','a',false,[])==='reuse'&&Lifecycle::decision('a','b',false,[])==='refresh','valid snapshot reuse and refresh preserved');
foreach(['legacy','modern'] as $mode){
    $db=fixture($mode);$schema=new Schema($db);$life=new Lifecycle($db);
    $check($schema->mode()===$mode,"read-only schema recognizes {$mode}");
    $snapshot=(new Snapshot($db))->getCompleteFiscalSnapshot(1);$hasher=new Hash();
    $legacyHash=$hasher->legacyHash($snapshot);
    $check($legacyHash!==$hasher->hash($snapshot)&&$hasher->matchesStored($legacyHash,$snapshot),"{$mode} genuine legacy hash fixture");
    doc($db,10,1,'locked',1,$legacyHash);
    $check($life->principalDocumentId(1)===10,"{$mode} correct principal");
    $r=$life->invalidateIfSnapshotChanged(1,1);
    $check($r['action']==='reused_legacy_snapshot_hash',"{$mode} valid legacy hash remains reusable");
    attempt($db,1,10,'provider_rejected');
    $check($life->principalDocumentId(1)===0,"{$mode} definitive rejection not principal");
    $r=$life->invalidateIfSnapshotChanged(1,1);
    $historical=$db->table('fiscal_documents')->where('id',10)->get(1)->getRow();
    $draft=$db->table('fiscal_drafts')->where('id',1)->get(1)->getRow();
    $check($r['action']==='invalidated'&&$historical->status==='superseded'&&(int)$historical->source_draft_id===1&&$draft->fiscal_document_id===null,"{$mode} real invalidation preserves historical row and detaches");
    if($mode==='modern'){
        $check($historical->active_source_draft_id===null,'modern invalidation releases only active marker');
        $schema->assertCanCreate(1,$mode);
        $db->transBegin();
        doc($db,11,1,'locked',1);
        $db->table('fiscal_drafts')->where('id',1)->update(['fiscal_document_id'=>11]);
        $check($life->principalDocumentId(1)===11,'modern replacement resolves new marker and historical row');
        $db->transRollback();
        $check($db->table('fiscal_documents')->countAllResults()===1&&$life->principalDocumentId(1)===0,'transaction rolls back replacement without altering history');
    }else{
        $check($blocked(fn()=>$schema->assertCanCreate(1,$mode),'FISCAL_DRAFT_SCHEMA_INCOMPATIBLE'),'legacy cannot silently overwrite preserved historical row');
    }
}
$db=fixture('modern');$life=new Lifecycle($db);$alloc=new Allocations($db);
doc($db,10,1,'locked',1);attempt($db,1,10,'rejected');attempt($db,2,10,'unknown',1);
$check($life->principalDocumentId(1)===10,'protected principal after earlier rejection');
$check($blocked(fn()=>$life->assertDraftEditable(1),'protegida'),'editing protected principal blocked');
$check($blocked(fn()=>$life->invalidateIfSnapshotChanged(1,1),'pendiente de conciliacion'),'invalidation of protected principal blocked');
$check($alloc->hasBlockingOperation(7),'actual indirect sale guard without document allocation');
$check(!$alloc->hasBlockingOperation(8),'unrelated sale remains unaffected');
$db->table('fiscal_document_sales')->insert(['fiscal_document_id'=>10,'sale_id'=>8]);
$check($alloc->hasBlockingOperation(8),'actual direct sale guard with document allocation');
$db->table('fiscal_stamp_attempts')->where('id',2)->update(['requires_reconciliation'=>0]);
$check($alloc->hasBlockingOperation(8),'direct uncertain status blocks even without reconciliation flag');
$check($db->table('fiscal_documents')->where('id',10)->get(1)->getRow()->status==='locked','protected row preserved');
doc($db,11,1,'locked',null);
$check($blocked(fn()=>$life->principalDocumentId(1),'FISCAL_DRAFT_DOCUMENT_CONFLICT'),'multiple operational documents rejected even if one has marker');
$check($db->table('fiscal_documents')->countAllResults()===2,'conflict resolution is read-only');
$db=fixture('modern');$life=new Lifecycle($db);doc($db,10,1,'locked',null);
$check($blocked(fn()=>$life->principalDocumentId(1),'FISCAL_DRAFT_DOCUMENT_CONFLICT'),'missing active marker rejected');
$db=fixture('modern');$life=new Lifecycle($db);doc($db,10,2,'locked',2);
$check($blocked(fn()=>$life->principalDocumentId(1),'FISCAL_DRAFT_DOCUMENT_CONFLICT'),'linked document from wrong draft rejected');
$db=fixture('modern');doc($db,10,1,'locked',1);
$check($blocked(fn()=>doc($db,11,1,'locked',1),'UNIQUE constraint failed'),'database enforces unique active marker');
$db=fixture('partial');$check($blocked(fn()=>(new Schema($db))->mode(),'FISCAL_DRAFT_SCHEMA_INCOMPATIBLE'),'partial modern schema blocks');
$db=fixture('not_nullable');$check($blocked(fn()=>(new Schema($db))->mode(),'FISCAL_DRAFT_SCHEMA_INCOMPATIBLE'),'non-nullable marker cannot preserve historical rows');
echo "TOTAL PASS={$pass} FAIL={$fail}".PHP_EOL;exit($fail?1:0);
