<?php
declare(strict_types=1);
namespace App\Services\Fiscal;

use App\Services\Fiscal\Stamps\FiscalStampBalanceService;
use App\Services\Fiscal\Cfdi40\CfdiSemanticValidationException;
use App\Services\Sales\SaleLifecycleService;
use RuntimeException;
use Throwable;

/** Orchestrates the normal one-click invoice flow without exposing draft/PAC internals. */
final class FiscalInvoiceFlowService
{
    private array $failureContext = [];
    public function __construct(private mixed $db=null,private ?FiscalDraftWorkflowService $workflow=null,private ?FiscalDraftStampingPreflightService $preflight=null,private ?FiscalDraftStampingService $stamping=null,private ?FiscalStampBalanceService $wallet=null,private ?FiscalSaleAttemptResolver $attempts=null)
    {$this->db??=db_connect();$this->workflow??=new FiscalDraftWorkflowService($this->db);$this->preflight??=new FiscalDraftStampingPreflightService($this->db);$this->stamping??=new FiscalDraftStampingService($this->db);$this->wallet??=new FiscalStampBalanceService($this->db);$this->attempts??=new FiscalSaleAttemptResolver($this->db);}

    public function inspect(int $draftId,bool$allowOpenSale=false):array
    {
        try{$snapshot=(new FiscalDraftSnapshotService($this->db))->getCompleteFiscalSnapshot($draftId);}catch(Throwable){return$this->blocked('La información fiscal debe actualizarse antes de facturar.');}
        $draft=$snapshot['draft'];$concepts=array_map(static fn(array$item):array=>['quantity'=>$item['quantity'],'total'=>$item['total'],'snapshot'=>$item['snapshot']],$snapshot['items']);
        $validation=(new FiscalDraftValidationService($this->db))->validate($draft,$snapshot['allocations'],$concepts,true);$errors=$validation['errors'];
        foreach($snapshot['allocations']as$allocation){$sale=$this->db->table('invoices')->select('commercial_status,status,deleted')->where('id',(int)$allocation['sale_id'])->get(1)->getRow();$allowedStatus=$allowOpenSale?['draft','open','closed']:['closed'];if(!$sale||(int)$sale->deleted===1||!in_array((string)$sale->commercial_status,$allowedStatus,true)||$sale->status==='cancelled'){$errors[]=['field'=>'sale','section'=>'sales','code'=>'SALE_NOT_CLOSED','message'=>'La venta debe estar disponible para facturación.'];break;}}
        try{$documentId=(new FiscalPreparedDocumentLifecycleService($this->db))->principalDocumentId($draftId);}catch(Throwable $e){$message=$e->getMessage();return array_replace($this->blockers([str_starts_with($message,'FISCAL_DRAFT_DOCUMENT_CONFLICT')?$message:'No fue posible verificar el documento fiscal principal.']),['retry_allowed'=>false]);}if($documentId&&$this->hasActiveAttempt($documentId))return$this->unknown($draftId,$documentId,'Estamos verificando el resultado de la factura. No vuelva a facturar este documento.');
        if($documentId&&$this->hasRejectedAttempt($documentId))$errors[]=['field'=>'document','section'=>'document','code'=>'PREPARED_DOCUMENT_REBUILD_REQUIRED','message'=>'La preparacion fiscal rechazada debe regenerarse antes de volver a intentar.'];
        $environment=FiscalRuntimeContext::fiscalEnvironment(config('Fiscal'));$issuerId=(int)($draft['issuer_id']??0);$balance=$issuerId?$this->wallet->forIssuer($issuerId,$environment):['available'=>0,'reserved'=>0,'usable'=>0];if((int)$balance['usable']<1)$errors[]=['field'=>'wallet','section'=>'issuer','code'=>'STAMP_BALANCE_EMPTY','message'=>'No hay timbres disponibles para generar esta factura.'];
        return['ready'=>!$errors,'status'=>$errors?'review_needed':'ready','blockers'=>array_map([$this,'actionable'],$errors),'summary'=>$this->summary($snapshot,$balance),'draft_id'=>$draftId,'document_id'=>$documentId?:null];
    }

    public function execute(int $draftId, int $userId, bool $authorized): array
    {
        // Draft issuance follows the same open-sale transition as the sale UI:
        // validate/reserve first and close commercially only after confirmed stamp.
        return $this->executeInternal($draftId, $userId, $authorized, true);
    }

    private function executeInternal(int $draftId, int $userId, bool $authorized, bool $saleFlow): array
    {
        if(!$authorized)return$this->blocked('No tiene permiso para generar facturas.')+['success'=>false];$lock='fiscal_invoice_flow_'.$draftId;$acquired=(int)($this->db->query('SELECT GET_LOCK(?, 0) acquired',[$lock])->getRow()->acquired??0);if($acquired!==1)return['success'=>false,'status'=>'processing','retry_allowed'=>false,'message'=>'La factura ya está siendo procesada.'];
        $documentId=null;
        try{(new FiscalPreparedDocumentLifecycleService($this->db))->invalidateIfSnapshotChanged($draftId,$userId);$inspection=$this->inspect($draftId,$saleFlow);if(!$inspection['ready']){if(empty($inspection['message'])){$first=$inspection['blockers'][0]['message']??null;$inspection['message']=is_string($first)&&trim($first)!==''?$first:'Corrija los datos fiscales indicados antes de continuar.';}return$inspection+['success'=>false,'keep_modal_open'=>true];}$draft=$this->db->table('fiscal_drafts')->where('id',$draftId)->get(1)->getRow();if(!$draft)throw new RuntimeException('La revisión fiscal no existe.');if($draft->status!=='ready')$this->workflow->markReady($draftId,$userId);$prepared=(new FiscalPreparedDocumentLifecycleService($this->db))->principalDocumentId($draftId)>0;$preflight=$saleFlow?$this->preflight->inspectForSaleFlow($draftId,$prepared):$this->preflight->inspect($draftId,$prepared);if(!$preflight['allowed'])return$this->blockers($preflight['errors']);
            $result=$saleFlow?$this->stamping->stampSaleFlow($draftId,$userId,true):$this->stamping->stamp($draftId,$userId,true);$stamp=$result['result'];$documentId=(int)$result['document_id'];if(!empty($stamp['requiresReconciliation']))return$this->unknown($draftId,$documentId,'Estamos verificando el resultado de la factura. No vuelva a facturar este documento.')+['success'=>false,'attempt_id'=>$stamp['attemptId']??null,'http_status'=>$stamp['httpStatus']??null,'provider_code'=>$stamp['providerCode']??null];
            if(empty($stamp['xmlAvailable'])||empty($stamp['uuid'])){$providerMessage=$this->sanitizeProviderMessage((string)($stamp['providerMessage']??''));$providerCode=$this->sanitize((string)($stamp['providerCode']??''));$rejected=($stamp['status']??'')==='rejected';return$this->withXmlInspection(['success'=>false,'status'=>'correctable_error','category'=>$rejected?'provider_rejected':'validation','keep_modal_open'=>true,'retry_allowed'=>$rejected,'message'=>$rejected?'No fue posible timbrar la factura.':($providerMessage?:'No fue posible generar la factura.'),'provider_code'=>$providerCode,'provider_message'=>$providerMessage,'blockers'=>$rejected?array_values(array_filter([['message'=>$providerCode!==''?'Código: '.$providerCode:'','action'=>'Corregir revisión'],['message'=>$providerMessage!==''?'Mensaje: '.$providerMessage:'','action'=>'Corregir revisión']],fn($b)=>$b['message']!=='')):[],'actions'=>[['type'=>'review','label'=>'Revisar datos fiscales']],'technical_reference'=>['document_id'=>$documentId,'attempt_id'=>$stamp['attemptId']??null],'document_id'=>$documentId,'attempt_id'=>$stamp['attemptId']??null],$draftId,$documentId);}
            $persisted=$this->db->table('fiscal_document_stamps')->where('fiscal_document_id',$documentId)->get(1)->getRow();$pdfAvailable=(int)($persisted->pac_pdf_artifact_id??0)>0&&($persisted->pdf_status??'')==='valid';$finalStatus=(string)($stamp['status']??($pdfAvailable?'stamped':'stamped_pdf_pending'));$finalMessage=(string)($stamp['providerMessage']??($pdfAvailable?'Factura timbrada correctamente.':'Factura timbrada correctamente. El PDF esta pendiente de generacion.'));return['success'=>true,'status'=>$finalStatus,'message'=>$finalMessage,'document_id'=>$documentId,'attempt_id'=>$stamp['attemptId']??null,'uuid'=>$stamp['uuid'],'xml_available'=>true,'pdf_available'=>$pdfAvailable,'pdf_status'=>$persisted->pdf_status??'pending','http_status'=>$stamp['httpStatus']??null,'provider_code'=>$stamp['providerCode']??null,'provider_message'=>$this->sanitize((string)($stamp['providerMessage']??'')),'redirect_url'=>get_uri('fiscal/invoices/'.$documentId),'keep_modal_open'=>false];
        }catch(Throwable$e){if($documentId&&($confirmed=$this->db->table('fiscal_document_stamps')->where('fiscal_document_id',$documentId)->get(1)->getRow())&&trim((string)$confirmed->uuid)!==''){log_message('error','CFDI_POST_STAMP_FLOW_FAILURE for document {document}: {type}',['document'=>$documentId,'type'=>get_class($e)]);return$this->withXmlInspection(['success'=>true,'status'=>'stamped_local_reconciliation_pending','message'=>'Factura timbrada correctamente. Falta completar una actualizacion administrativa local.','document_id'=>$documentId,'attempt_id'=>(int)($confirmed->stamp_attempt_id??0),'uuid'=>(string)$confirmed->uuid,'xml_available'=>true,'pdf_available'=>(string)($confirmed->pdf_status??'')==='valid','keep_modal_open'=>false],$draftId,$documentId);}log_message('error','UX2 invoice flow failed for draft {draft}: {type}',['draft'=>$draftId,'type'=>get_class($e)]);$inspection=$this->inspect($draftId);if(($inspection['status']??'')==='verification_pending')return$inspection+['success'=>false];return$this->withXmlInspection($this->blocked($this->safeError($e,'invoice_flow.execute',$draftId))+['success'=>false,'keep_modal_open'=>true],$draftId);}finally{$this->db->query('SELECT RELEASE_LOCK(?)',[$lock]);}
    }

    public function executeSale(int$saleId,array$input,int$userId,bool$authorized):array
    {
        if(!$authorized)return$this->blocked('No tiene permiso para generar facturas.')+['success'=>false,'category'=>'validation'];$lock='fiscal_invoice_sale_'.$saleId;$acquired=(int)($this->db->query('SELECT GET_LOCK(?, 0) acquired',[$lock])->getRow()->acquired??0);if($acquired!==1)return['success'=>false,'category'=>'validation','status'=>'processing','retry_allowed'=>false,'message'=>'La venta ya está siendo procesada.'];
        $result=[];$draftId=null;
        try{$sale=$this->db->table('invoices')->where(['id'=>$saleId,'deleted'=>0])->get(1)->getRow();if(!$sale)return$this->blocked('La venta no existe.')+['success'=>false,'category'=>'validation'];(new CommercialSaleTotalConsistencyService($this->db))->synchronizeIfCanonical($saleId);$attempt=$this->attempts->find($saleId);$draftId=$attempt?(int)$attempt->id:null;
            if($attempt&&($documentId=(new FiscalPreparedDocumentLifecycleService($this->db))->principalDocumentId((int)$attempt->id))){$stamp=$this->db->table('fiscal_document_stamps')->where('fiscal_document_id',$documentId)->get(1)->getRow();if($stamp&&trim((string)$stamp->uuid)!=='')return$this->existingStamped($saleId,(int)$attempt->id,$documentId,$stamp,$userId);if($this->hasActiveAttempt($documentId))return$this->unknown((int)$attempt->id,$documentId,'Estamos verificando el resultado de la factura. No vuelva a facturar este documento.')+['success'=>false,'sale_id'=>$saleId];}
            $input['sale_ids']=[$saleId];$input['ux_mode']='normal';$input['save_as_draft']=0;
            if($draftId){$saved=$this->workflow->save($input,$userId,$draftId);$draftId=(int)$saved['id'];$inspection=$this->inspect($draftId,true);if(!$inspection['ready']){if(empty($inspection['message'])){$first=$inspection['blockers'][0]['message']??null;$inspection['message']=is_string($first)&&trim($first)!==''?$first:'Corrija los datos fiscales indicados antes de continuar.';}return$inspection+['success'=>false,'category'=>'validation','keep_modal_open'=>true];}}
            else{$data=$this->workflow->formData(null,[$saleId]);$preparation=(new FiscalReviewPreparation($this->db))->prepare($data,$input);if(!$preparation['validation']['valid'])return['success'=>false,'category'=>'validation','status'=>'review_needed','retry_allowed'=>true,'keep_modal_open'=>true,'message'=>'No es posible facturar todavía.','blockers'=>array_map([$this,'actionable'],$preparation['validation']['errors'])];$saved=$this->workflow->save($input,$userId);$draftId=(int)$saved['id'];}
            $result=$this->executeInternal($draftId,$userId,true,true);
            $saleClosed=false;
            if(!empty($result['success'])&&!empty($result['uuid'])){
                $transition=(new SaleLifecycleService($this->db))->finalizeFiscalIssuance($saleId,$userId);
                $saleClosed=(bool)$transition['closed'];$result['payment_status']=$transition['payment_status'];$result['balance']=$transition['balance'];
            }
            return$result+['sale_id'=>$saleId,'sale_closed'=>$saleClosed];
        }catch(Throwable$e){if(!empty($result['uuid'])){log_message('error','CFDI_POST_STAMP_SALE_CLOSE_FAILURE for sale {sale}: {type}',['sale'=>$saleId,'type'=>get_class($e)]);return$result+['success'=>true,'status'=>'stamped_local_reconciliation_pending','message'=>'Factura timbrada correctamente. Falta completar una actualizacion administrativa local.','sale_id'=>$saleId,'sale_closed'=>false];}return$this->blocked($this->safeError($e,'invoice_flow.execute_sale',$draftId,$saleId))+['success'=>false,'category'=>'validation','keep_modal_open'=>true];}finally{$this->db->query('SELECT RELEASE_LOCK(?)',[$lock]);}
    }

    private function withXmlInspection(array $result, int $draftId, ?int $documentId = null): array
    {
        if (!$documentId) {
            $draft = $this->db->table('fiscal_drafts')->select('fiscal_document_id')->where('id', $draftId)->get(1)->getRow();
            $documentId = (int) ($draft->fiscal_document_id ?? 0);
        }
        if (($result['category'] ?? '') === 'provider_rejected') {
            $result['origin'] = 'pac'; $result['stage'] = 'pac_response'; $result['code'] = $result['provider_code'] ?? null;
            $result['message'] = 'Factura rechazada por TimbradorXpress.'; $result['requires_reconciliation'] = false; $result['retry_allowed'] = true;
            $result['status'] = 'provider_rejected';
        }
        if (!$documentId) return $result;
        $doc = $this->db->table('fiscal_documents')->select('series,folio')->where('id', $documentId)->get(1)->getRow();
        if ($doc) $result['folio'] = trim((string) $doc->series . (string) $doc->folio);
        $result['document_id'] = $result['document_id'] ?? $documentId;
        if (($result['origin'] ?? '') === 'local' && str_contains((string) ($result['message'] ?? ''), 'No se pudo preparar el XML:')) { $result['stage'] = 'pre_xml_semantic_validation'; $result['code'] = 'CFDI_SEMANTIC_VALIDATION'; }

        $signature = $this->db->table('fiscal_document_signatures s')->select('s.signed_xml_artifact_id')
            ->join('fiscal_document_artifacts a', 'a.id=s.signed_xml_artifact_id')
            ->where(['s.fiscal_document_id'=>$documentId,'a.artifact_type'=>'signed_xml','a.superseded_at'=>null])
            ->orderBy('s.id', 'DESC')->get(1)->getRow();
        if (!empty($signature->signed_xml_artifact_id)) {
            $result['xml_inspection'] = ['label'=>'Ver XML enviado al PAC','url'=>url_to('fiscal_signed_xml_view', $documentId),'kind'=>'signed'];
            return $result;
        }
        $artifact = $this->db->table('fiscal_document_artifacts')->select('id,validation_status')
            ->where(['fiscal_document_id'=>$documentId,'artifact_type'=>'pre_xml','superseded_at'=>null])
            ->orderBy('id','DESC')->get(1)->getRow();
        if ($artifact) {
            $result['xml_inspection'] = ['label'=>($artifact->validation_status??'')==='semantic_error'?'Ver XML diagnóstico local':'Ver XML preliminar','url'=>get_uri('fiscal/invoices/prexml/view/'.$artifact->id),'kind'=>'pre_xml'];
        }
        return $result;
    }
    private function hasActiveAttempt(int$id):bool{return(bool)$this->db->table('fiscal_stamp_attempts')->where('fiscal_document_id',$id)->groupStart()->whereIn('status',['pending','sending','unknown','timeout_unknown','transport_unknown','reconciliation_required','duplicate_reported','response_invalid','stamp_data_invalid','success_local_reconciliation_pending'])->orWhere('requires_reconciliation',1)->groupEnd()->countAllResults();}
    private function hasRejectedAttempt(int $id): bool
    {
        $attempts = $this->db->table('fiscal_stamp_attempts')->select('signed_xml_artifact_id')
            ->where('fiscal_document_id', $id)->whereIn('status', ['rejected', 'provider_rejected'])
            ->get()->getResult();
        foreach ($attempts as $attempt) {
            $artifactId = (int) ($attempt->signed_xml_artifact_id ?? 0);
            if ($artifactId < 1) return true;
            $artifact = $this->db->table('fiscal_document_artifacts')->select('id, superseded_at')
                ->where(['id' => $artifactId, 'fiscal_document_id' => $id, 'artifact_type' => 'signed_xml'])
                ->get(1)->getRow();
            if (!$artifact || $artifact->superseded_at === null) return true;
        }
        return false;
    }
    private function summary(array$s,array$balance):array{$d=$s['draft'];return['issuer_id'=>(int)$d['issuer_id'],'receiver_name'=>(string)($s['receiver_snapshot']['legal_name']??''),'receiver_rfc'=>(string)($s['receiver_snapshot']['rfc']??''),'series'=>(string)($s['series_snapshot']['series']??$d['provisional_series']??''),'issue_date'=>(string)$d['issue_date'],'cfdi_use'=>(string)$d['cfdi_use_code'],'payment_method'=>(string)$d['payment_method_code'],'payment_form'=>(string)$d['payment_form_code'],'subtotal'=>(string)$s['totals']['subtotal'],'transferred'=>(string)$s['totals']['transferred'],'withheld'=>(string)$s['totals']['withheld'],'total'=>(string)$s['totals']['total'],'wallet_available'=>(int)$balance['available'],'wallet_reserved'=>(int)$balance['reserved']];}
    private function actionable(array$e):array{$section=(string)($e['section']??'document');return['code'=>(string)($e['code']??'VALIDATION_ERROR'),'message'=>(string)($e['message']??'Revisa la información fiscal.'),'action'=>match($section){'receiver'=>'Editar cliente','concepts'=>'Editar partida',default=>'Corregir revisión'}];}
    private function blockers(array $messages): array
    {
        $blockers = [];
        foreach ($messages as $item) {
            $text = is_array($item) ? (string) ($item['message'] ?? '') : (string) $item;
            $text = $this->sanitize($text);
            $code = is_array($item) ? (string) ($item['code'] ?? 'FISCAL_PRECHECK_FAILED') : 'FISCAL_PRECHECK_FAILED';
            if ($text !== '') $blockers[] = ['code'=>$code,'message' => $text, 'action' => 'Corregir revisión'];
        }
        $blockers = array_values(array_unique($blockers, SORT_REGULAR));
        return ['success' => false, 'ready' => false, 'category' => 'local_error', 'origin'=>'local','stage'=>'fiscal_preflight','code'=>$blockers[0]['code']??'FISCAL_PRECHECK_FAILED','status' => 'review_needed',
            'keep_modal_open' => true, 'retry_allowed' => true,
            'message' => $blockers[0]['message'] ?? 'Corrija los datos fiscales indicados antes de continuar.',
            'blockers' => $blockers];
    }
    private function blocked(string$message):array{$result=['success'=>false,'ready'=>false,'status'=>'local_error','category'=>'local_error','origin'=>'local','stage'=>'preparation','code'=>'LOCAL_PREPARATION_FAILED','document_id'=>null,'folio'=>null,'requires_reconciliation'=>false,'keep_modal_open'=>true,'blockers'=>[],'message'=>$message,'retry_allowed'=>true,'technical_reference'=>preg_match('/FI-[A-F0-9]{10}/',$message,$m)?['reference'=>$m[0]]:null];$result=array_merge($result,$this->failureContext);$this->failureContext=[];return$result;}
    private function unknown(int$draftId,int$documentId,string$message):array{$document=$this->db->table('fiscal_documents')->select('series,folio')->where('id',$documentId)->get(1)->getRow();return['success'=>false,'ready'=>false,'category'=>'transport_unknown','origin'=>'transport','stage'=>'pac_result_reconciliation','status'=>'verification_pending','code'=>'PAC_RESULT_UNKNOWN','draft_id'=>$draftId,'document_id'=>$documentId,'folio'=>$document?trim((string)$document->series.(string)$document->folio):null,'technical_reference'=>['document_id'=>$documentId],'message'=>$message,'actions'=>[['type'=>'status_query','label'=>'Consultar estado']],'retry_allowed'=>false,'requires_reconciliation'=>true,'keep_modal_open'=>true];}
    private function sanitize(string$message):string{return mb_substr(trim(preg_replace('/[\r\n\t]+/',' ',$message)),0,300);}
    private function sanitizeProviderMessage(string $message): string { return $this->safeDiagnosticText($message); }
    private function activeDraftForSale(int$saleId):?int{return$this->attempts->draftId($saleId);}
    private function existingStamped(int$saleId,int$draftId,int$documentId,object$stamp,int$userId):array{$transition=(new SaleLifecycleService($this->db))->finalizeFiscalIssuance($saleId,$userId);$pdf=(string)($stamp->pdf_status??'')==='valid'&&(int)($stamp->pac_pdf_artifact_id??0)>0;return['success'=>true,'ready'=>true,'status'=>$pdf?'stamped':'stamped_pdf_pending','message'=>$pdf?'La factura ya estaba timbrada.':'La factura ya estaba timbrada; el PDF sigue pendiente.','sale_id'=>$saleId,'sale_closed'=>(bool)$transition['closed'],'payment_status'=>$transition['payment_status'],'balance'=>$transition['balance'],'draft_id'=>$draftId,'document_id'=>$documentId,'attempt_id'=>(int)($stamp->stamp_attempt_id??0),'uuid'=>(string)$stamp->uuid,'xml_available'=>true,'pdf_available'=>$pdf,'retry_allowed'=>false,'keep_modal_open'=>false,'redirect_url'=>get_uri('fiscal/invoices/'.$documentId)];}
    private function safeError(Throwable $e, string $stage='unknown', ?int $draftId=null, ?int $saleId=null): string
    {
        $rawMessage = (string) $e->getMessage();
        $safeMessage = $this->safeDiagnosticText($rawMessage);
        if ($draftId && (!$saleId || $saleId < 1)) $saleId = (int) ($this->db->table('fiscal_draft_sales')->select('sale_id')->where('fiscal_draft_id', $draftId)->orderBy('id', 'ASC')->get(1)->getRow()->sale_id ?? 0) ?: null;
        $draft = $draftId ? $this->db->table('fiscal_drafts')->select('fiscal_document_id')->where('id', $draftId)->get(1)->getRow() : null;
        $documentId = (int) ($draft->fiscal_document_id ?? 0) ?: null;
        $document = $documentId ? $this->db->table('fiscal_documents')->select('status,series,folio')->where('id', $documentId)->get(1)->getRow() : null;
        $stageCode = $e instanceof \App\Services\Fiscal\Cfdi40\CfdiSemanticValidationException ? 'pre_xml_semantic_validation' : $this->failureStage($rawMessage, $stage);
        $code = 'LOCAL_PREPARATION_FAILED'; $userMessage = 'Ocurrió un error local durante la preparación fiscal.'; $semanticErrors = [];
        if ($e instanceof \App\Services\Fiscal\Cfdi40\CfdiSemanticValidationException) {
            $code = 'CFDI_SEMANTIC_VALIDATION'; $diagnostic = $e->diagnostic();
            $semanticErrors = array_values(array_filter(array_map(static fn(array $row): string => (string) ($row['message'] ?? ''), $diagnostic['semantic_errors'] ?? [])));
            $userMessage = $semanticErrors ? 'No se pudo preparar el XML: ' . implode(' ', array_map([$this, 'safeDiagnosticText'], $semanticErrors)) : 'El XML no superó la validación semántica local.';
        } elseif ($rawMessage === \App\Services\Fiscal\CommercialSaleTotalConsistencyService::MISMATCH) {
            $code = 'SALE_TOTAL_MISMATCH'; $userMessage = 'La venta tiene importes fiscales inconsistentes con sus partidas. Revise conceptos e impuestos.';
        } elseif (str_starts_with($rawMessage,'FISCAL_DRAFT_DOCUMENT_CONFLICT') || str_starts_with($rawMessage,'FISCAL_DRAFT_SCHEMA_INCOMPATIBLE')) {
            $code=explode(':',$rawMessage,2)[0]; $userMessage=$this->safeDiagnosticText($rawMessage);
        } elseif (str_contains($rawMessage, 'FISCAL_DRAFT_SNAPSHOT_INCOMPLETE')) {
            $code = 'FISCAL_SNAPSHOT_INCOMPLETE'; $stageCode = 'snapshot_recovery'; $userMessage = 'La revisión fiscal está incompleta. Actualice los datos y guarde nuevamente el borrador.';
        } elseif (str_contains(strtolower($rawMessage), 'csd') || str_contains(strtolower($rawMessage), 'certificado')) {
            $code = 'CSD_NOT_READY'; $stageCode = 'certificate'; $userMessage = 'No se encontró un certificado vigente correspondiente al RFC congelado del emisor.';
        } elseif (str_contains(strtolower($rawMessage), 'pem') || str_contains(strtolower($rawMessage), 'llave')) {
            $code = 'CSD_PRIVATE_KEY_UNAVAILABLE'; $stageCode = 'private_key'; $userMessage = 'No fue posible preparar la llave privada del CSD para el firmado.';
        } elseif (str_contains(strtolower($rawMessage), 'pre-xml') || str_contains(strtolower($rawMessage), 'xml')) {
            $code = 'CFDI_XML_PREPARATION_FAILED'; $stageCode = 'xml_preparation'; $userMessage = 'No se pudo generar o recuperar el XML fiscal. Corrija los datos indicados y vuelva a intentarlo.';
        } elseif (str_contains($rawMessage, 'No hay timbres disponibles') || str_contains($rawMessage, 'La fecha de expedición') || str_contains($rawMessage, 'El borrador ya está siendo procesado')) {
            $userMessage = $this->safeDiagnosticText($rawMessage);
        }
        $reference = 'FI-' . strtoupper(substr(hash('sha256', get_class($e) . '|' . $safeMessage . '|' . $e->getFile() . '|' . $e->getLine() . '|' . microtime(true)), 0, 10));
        $detail = ['reference'=>$reference,'error_code'=>$e->getCode(),'exception_class'=>get_class($e),'exception_message'=>$safeMessage,'file'=>basename($e->getFile()),'line'=>$e->getLine(),'service'=>self::class,'method'=>__FUNCTION__,'stage'=>$stageCode,'sale_id'=>$saleId,'draft_id'=>$draftId,'document_id'=>$documentId,'semantic_errors'=>$semanticErrors];
        log_message('error', 'Fiscal invoice preparation failure {detail}', ['detail'=>json_encode($detail, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
        if ($draftId) $this->db->table('fiscal_draft_audit')->insert(['fiscal_draft_id'=>$draftId,'sale_id'=>$saleId,'user_id'=>null,'event'=>'invoice_flow_technical_error','summary_json'=>json_encode($detail, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'created_at'=>get_current_utc_time()]);
        $attempts = $documentId ? $this->db->table('fiscal_stamp_attempts')->where('fiscal_document_id', $documentId)->get()->getResultArray() : []; $unknown = false;
        foreach ($attempts as $attempt) if ((int) ($attempt['requires_reconciliation'] ?? 0) === 1 || in_array((string) ($attempt['status'] ?? ''), ['pending','sending','unknown','timeout_unknown','transport_unknown','reconciliation_required','response_invalid','duplicate_reported'], true)) $unknown = true;
        $hasUuid = $documentId && $this->db->table('fiscal_document_stamps')->where('fiscal_document_id', $documentId)->where('uuid !=', '')->countAllResults() > 0;
        $this->failureContext = ['category'=>'local_error','origin'=>'local','stage'=>$stageCode,'code'=>$code,'document_id'=>$documentId,'folio'=>$document ? trim((string)$document->series . (string)$document->folio) : null,'requires_reconciliation'=>$unknown,'retry_allowed'=>!$unknown && !$hasUuid && !in_array($code,['FISCAL_DRAFT_DOCUMENT_CONFLICT','FISCAL_DRAFT_SCHEMA_INCOMPATIBLE'],true),'technical_reference'=>['reference'=>$reference]];
        if (config('Fiscal')->labMode && ENVIRONMENT === 'development') $this->failureContext['diagnostic'] = ['exception_class'=>get_class($e),'file'=>basename($e->getFile()),'line'=>$e->getLine(),'message'=>$safeMessage,'stage'=>$stageCode];
        return $userMessage . ' Referencia técnica: ' . $reference;
    }

    private function failureStage(string $message, string $fallback): string
    {
        $m = strtolower($message);
        return match (true) {
            str_contains($m, 'snapshot') => 'snapshot_recovery',
            str_contains($m, 'pre-xml'), str_contains($m, 'xml'), str_contains($m, 'semántica') => 'xml_preparation',
            str_contains($m, 'certificado') => 'certificate',
            str_contains($m, 'pem'), str_contains($m, 'llave') => 'private_key',
            str_contains($m, 'firma'), str_contains($m, 'sellado') => 'signing',
            str_contains($m, 'timbre') => 'commercial_stamp_reservation',
            str_contains($m, 'transport') => 'transport_preparation',
            default => $fallback,
        };
    }

    private function safeDiagnosticText(string $text): string
    {
        $text = strip_tags((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
        $text = preg_replace('/-----BEGIN [^-]+-----.*?-----END [^-]+-----/s', '[MATERIAL PRIVADO REDACTADO]', $text);
        $text = preg_replace('/\b(api(?:key)?|keypem|password|contraseña)\s*[:=]\s*\S+/iu', '$1=[PROTEGIDO]', $text);
        $text = preg_replace('/\b(SELECT|INSERT|UPDATE|DELETE)\b.*$/iu', '[detalle SQL protegido]', $text);
        return mb_substr(trim((string) $text), 0, 500);
    }
}
