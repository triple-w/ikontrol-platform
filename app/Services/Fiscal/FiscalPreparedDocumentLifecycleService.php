<?php
declare(strict_types=1);

namespace App\Services\Fiscal;

use App\Services\Fiscal\Stamps\FiscalStampAccountService;
use RuntimeException;
use Throwable;

final class FiscalPreparedDocumentLifecycleService
{
    private const UNCERTAIN = ['pending','sending','unknown','timeout_unknown','transport_unknown','duplicate_reported','response_invalid','stamp_data_invalid','reconciliation_required','success_local_reconciliation_pending'];

    public function __construct(private mixed $db=null,private ?FiscalDraftSnapshotHashService $hasher=null)
    {
        $this->db??=db_connect();
        $this->hasher??=new FiscalDraftSnapshotHashService();
    }

    public function assertDraftEditable(int $draftId):void
    {
        $draft=$this->db->table('fiscal_drafts')->select('fiscal_document_id')->where('id',$draftId)->get(1)->getRow();
        $documentId=$this->principalDocumentId($draftId);
        if(!$documentId)return;
        $document=$this->db->table('fiscal_documents')->select('id,status')->where('id',$documentId)->get(1)->getRow();
        if($document&&$this->isProtected($documentId,(string)$document->status))throw new RuntimeException('La preparacion fiscal esta protegida por un timbre o un resultado PAC pendiente de conciliacion.');
    }

    public function invalidateIfSnapshotChanged(int $draftId,int $userId):array
    {
        $draft=$this->db->table('fiscal_drafts')->select('fiscal_document_id')->where('id',$draftId)->get(1)->getRow();
        $principal=$this->principalDocumentId($draftId);
        $documentId=$principal?: (int)($draft->fiscal_document_id??0);
        if(!$documentId)return['prepared'=>false,'action'=>'none'];
        $document=$this->db->table('fiscal_documents')->select('id,status,source_snapshot_hash,global_periodicity,global_months,global_year')->where(['id'=>$documentId,'deleted'=>0])->get(1)->getRow();
        if(!$document){$this->detachDraft($draftId,$documentId,$userId);return['prepared'=>false,'action'=>'missing_document_detached'];}
        $snapshot=(new FiscalDraftSnapshotService($this->db))->getCompleteFiscalSnapshot($draftId);
        $currentHash=$this->hasher->hash($snapshot);
        $oldHash=(string)$document->source_snapshot_hash;
        $hasStamp=(bool)$this->db->table('fiscal_document_stamps')->where('fiscal_document_id',$documentId)->countAllResults();
        $attempts=$this->attemptEvidence($documentId);
        $decision=self::decision($oldHash,$currentHash,$hasStamp,$attempts,(string)$document->status);
        if($decision==='protected')throw new RuntimeException('El documento fiscal tiene un timbre o un resultado PAC pendiente de conciliacion.');
        $hashMatches=!self::isHistoricalOrRejected($attempts,(string)$document->status)
            &&($decision==='reuse'||$this->hasher->matchesStored($oldHash,$snapshot));
        $globalInformationMatches=self::globalInformationMatches($document,$snapshot['draft']);
        if($hashMatches&&$globalInformationMatches)return['prepared'=>true,'action'=>$decision==='reuse'?'reused':'reused_legacy_snapshot_hash','document_id'=>$documentId,'snapshot_hash'=>$currentHash];
        if(($decision==='refresh'||($hashMatches&&!$globalInformationMatches))&&$this->canRefreshPreparedDocument($documentId,(string)$document->status)){
            (new FiscalDocumentFromDraftSnapshotService($this->db))->refreshPreparedDocument($draftId,$documentId,$snapshot,$userId);
            return['prepared'=>true,'action'=>'refreshed_same_document','document_id'=>$documentId,'snapshot_hash'=>$currentHash];
        }
        $this->db->transStart();
        $this->db->table('fiscal_documents')->where('id',$documentId)->update($this->historicalUpdate(get_current_utc_time(),(string)$document->status));
        $this->detachDraft($draftId,$documentId,$userId);
        $this->db->table('fiscal_draft_audit')->insert(['fiscal_draft_id'=>$draftId,'sale_id'=>null,'user_id'=>$userId,'event'=>'draft_prepared_document_invalidated','summary_json'=>json_encode(['draft_id'=>$draftId,'old_document_id'=>$documentId,'reason'=>'snapshot_changed','old_source_snapshot_hash'=>$oldHash?:null,'current_snapshot_hash'=>$currentHash],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'created_at'=>get_current_utc_time()]);
        $this->db->transComplete();
        return['prepared'=>false,'action'=>'invalidated','document_id'=>$documentId,'snapshot_hash'=>$currentHash];
    }

    public static function globalInformationMatches(array|object $document,array|object $draft):bool
    {
        $document=(array)$document;$draft=(array)$draft;
        foreach(['global_periodicity','global_months','global_year']as$field){
            $current=trim((string)($document[$field]??''));$expected=trim((string)($draft[$field]??''));
            if($current!==$expected)return false;
        }
        return true;
    }

    /** Invalidates the prepared document only after durable proof of no-send. */
    public function invalidateConfirmedNotSent(int $attemptId,int $userId):array
    {
        $lock='fiscal_retry_invalidate_'.$attemptId;
        if((int)($this->db->query('SELECT GET_LOCK(?,0) acquired',[$lock])->getRow('acquired')??0)!==1)throw new RuntimeException('Ya existe una invalidacion o retry en curso para este intento.');
        try{
            $this->db->transBegin();
            $table=$this->db->protectIdentifiers($this->db->prefixTable('fiscal_stamp_attempts'));
            $attempt=$this->db->query("SELECT * FROM {$table} WHERE id=? FOR UPDATE",[$attemptId])->getRow();
            if(!$attempt||!self::safeToInvalidateAttempt($attempt))throw new RuntimeException('El intento no tiene evidencia suficiente de transport_not_sent.');
            $documentId=(int)$attempt->fiscal_document_id;
            $document=$this->db->table('fiscal_documents')->select('status,source_draft_id')->where(['id'=>$documentId,'deleted'=>0])->get(1)->getRow();
            if(!$document||$this->isProtected($documentId,(string)$document->status))throw new RuntimeException('El documento tiene evidencia fiscal protegida.');
            if((int)$document->source_draft_id>0)$this->principalDocumentId((int)$document->source_draft_id);
            if($this->db->table('fiscal_document_stamps')->where('fiscal_document_id',$documentId)->countAllResults())throw new RuntimeException('El documento ya tiene timbre.');
            if($this->db->table('fiscal_document_artifacts')->where(['fiscal_document_id'=>$documentId,'artifact_type'=>'stamped_xml'])->countAllResults())throw new RuntimeException('El documento ya tiene XML timbrado.');
            $draft=$this->db->table('fiscal_drafts')->select('id')->where('fiscal_document_id',$documentId)->get(1)->getRow();
            $now=get_current_utc_time();
            $this->db->table('fiscal_stamp_attempts')->where('id',$attemptId)->update(['status'=>'transport_not_sent_invalidated','retryable'=>0,'reconciled_at'=>$now,'reconciled_by'=>$userId,'reconciliation_source'=>'confirmed_transport_not_sent','updated_at'=>$now]);
            $this->db->table('fiscal_documents')->where('id',$documentId)->update($this->historicalUpdate($now));
            if($draft)$this->detachDraft((int)$draft->id,$documentId,$userId);
            if(!$this->db->transStatus())throw new RuntimeException('No fue posible invalidar el documento preparado.');
            $this->db->transCommit();
            (new FiscalStampAccountService($this->db))->releaseReservation($attemptId,'Confirmed transport_not_sent; prepared document invalidated.',$userId);
            return['attempt_id'=>$attemptId,'document_id'=>$documentId,'action'=>'invalidated_for_safe_retry'];
        }catch(Throwable $e){$this->db->transRollback();throw$e;}finally{$this->db->query('SELECT RELEASE_LOCK(?)',[$lock]);}
    }

    public static function safeToInvalidateAttempt(array|object $attempt):bool
    {
        $v=static fn(string$key,mixed$default=null):mixed=>is_array($attempt)?($attempt[$key]??$default):($attempt->{$key}??$default);
        return(string)$v('status')==='transport_not_sent'&&(int)$v('request_sent',-1)===0&&(int)$v('requires_reconciliation',0)===0&&trim((string)$v('uuid',''))===''&&trim((string)$v('contingency_path',''))===''&&trim((string)$v('response_hash',''))===''&&trim((string)$v('response_body_sha256',''))===''&&trim((string)$v('provider_code',''))==='';
    }

    public static function decision(string$oldHash,string$currentHash,bool$hasStamp,array$attempts,string$documentStatus='locked'):string
    {
        if($hasStamp||$documentStatus==='stamped')return'protected';
        foreach($attempts as$attempt){$v=static fn(string$key,mixed$default=null):mixed=>is_array($attempt)?($attempt[$key]??$default):($attempt->{$key}??$default);if(trim((string)$v('uuid',''))!==''||(int)$v('requires_reconciliation',0)===1||in_array((string)$v('status',''),self::UNCERTAIN,true))return'protected';}
        if(self::isHistoricalOrRejected($attempts,$documentStatus))return'invalidate';
        if($oldHash!==''&&hash_equals($oldHash,$currentHash))return'reuse';
        if(in_array($documentStatus,['locked','ready_to_stamp','stamping_error'],true))return'refresh';
        return'invalidate';
    }

    public static function isHistoricalOrRejected(array $attempts,string $status):bool
    {
        if(in_array($status,['superseded','rejected','cancelled'],true))return true;
        foreach($attempts as $attempt){
            $state=is_array($attempt)?($attempt['status']??''):($attempt->status??'');
            if(in_array((string)$state,['rejected','provider_rejected'],true))return true;
        }
        return false;
    }

    /** Read-only resolution. Never silently select conflicting documents. */
    public function principalDocumentId(int $draftId):int
    {
        $draft=$this->db->table('fiscal_drafts')->select('fiscal_document_id')->where('id',$draftId)->get(1)->getRow();
        $linked=(int)($draft->fiscal_document_id??0);
        $hasActive=$this->db->fieldExists('active_source_draft_id','fiscal_documents');
        $columns='id,status,source_draft_id'.($hasActive?',active_source_draft_id':'');
        $rows=$this->db->table('fiscal_documents')->select($columns)->where('deleted',0)
            ->groupStart()->where('source_draft_id',$draftId)
            ->orWhere('id',$linked);
        if($hasActive)$rows->orWhere('active_source_draft_id',$draftId);
        $documents=$rows->groupEnd()->get()->getResult();
        $operational=[];$marked=[];$seen=[];
        foreach($documents as $document){
            $id=(int)$document->id;$seen[]=$id;
            if((int)$document->source_draft_id!==$draftId)throw new RuntimeException('FISCAL_DRAFT_DOCUMENT_CONFLICT: origen del documento inconsistente.');
            $attempts=$this->attemptEvidence($id);
            $stamp=(bool)$this->db->table('fiscal_document_stamps')->where('fiscal_document_id',$id)->countAllResults();
            $decision=self::decision('same','same',$stamp,$attempts,(string)$document->status);
            if(in_array($decision,['protected','reuse'],true))$operational[]=$id;
            if($hasActive&&$document->active_source_draft_id!==null){
                if((int)$document->active_source_draft_id!==$draftId)throw new RuntimeException('FISCAL_DRAFT_DOCUMENT_CONFLICT: marcador de borrador inconsistente.');
                $marked[]=$id;
            }
        }
        if(($linked&&!in_array($linked,$seen,true))||count($operational)>1||count($marked)>1)
            throw new RuntimeException('FISCAL_DRAFT_DOCUMENT_CONFLICT: documentos principales incompatibles.');
        $principal=$operational[0]??0;
        if($principal&&($linked!==$principal||($hasActive&&($marked[0]??0)!==$principal)))
            throw new RuntimeException('FISCAL_DRAFT_DOCUMENT_CONFLICT: enlace y documento principal no coinciden.');
        if(!$principal&&$marked&&$marked[0]!==$linked)
            throw new RuntimeException('FISCAL_DRAFT_DOCUMENT_CONFLICT: marcador historico sin enlace.');
        return $principal;
    }

    private function historicalUpdate(string $now,string $status='superseded'):array
    {
        $data=['status'=>in_array($status,['superseded','rejected','cancelled'],true)?$status:'superseded','stamp_updated_at'=>$now];
        if($this->db->fieldExists('active_source_draft_id','fiscal_documents'))$data['active_source_draft_id']=null;
        return $data;
    }

    public function isProtected(int$documentId,string$status):bool
    {
        $stamp=(bool)$this->db->table('fiscal_document_stamps')->where('fiscal_document_id',$documentId)->countAllResults();
        return self::decision('different','current',$stamp,$this->attemptEvidence($documentId),$status)==='protected';
    }
    private function canRefreshPreparedDocument(int$documentId,string$status):bool
    {
        if(!in_array($status,['locked','ready_to_stamp','stamping_error'],true))return false;
        if(self::isHistoricalOrRejected($this->attemptEvidence($documentId),$status))return false;
        if($this->db->table('fiscal_document_stamps')->where('fiscal_document_id',$documentId)->countAllResults())return false;
        foreach($this->attemptEvidence($documentId) as$attempt){
            if(trim((string)($attempt['uuid']??''))!==''||(int)($attempt['requires_reconciliation']??0)===1)return false;
            if(in_array((string)($attempt['status']??''),self::UNCERTAIN,true))return false;
        }
        return true;
    }
    private function attemptEvidence(int$documentId):array{return$this->db->table('fiscal_stamp_attempts')->select('status,requires_reconciliation,uuid,request_sent,contingency_path,response_hash,response_body_sha256,provider_code')->where('fiscal_document_id',$documentId)->get()->getResultArray();}
    private function detachDraft(int$draftId,int$documentId,int$userId):void{$this->db->table('fiscal_drafts')->where(['id'=>$draftId,'fiscal_document_id'=>$documentId])->update(['fiscal_document_id'=>null,'updated_by'=>$userId,'updated_at'=>get_current_utc_time()]);}
}
