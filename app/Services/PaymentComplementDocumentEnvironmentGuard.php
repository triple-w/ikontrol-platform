<?php
declare(strict_types=1);

namespace App\Services;

use App\Services\Fiscal\FiscalRuntimeContext;
use RuntimeException;

final class PaymentComplementDocumentEnvironmentGuard
{
    public function __construct(private mixed $db) {}

    public function assertPending(int $id, ?array $frozen = null): void
    {
        $header=$this->db->table('payment_complements')->where(['id'=>$id,'deleted'=>0])->get(1)->getRow();
        if(!$header)throw new RuntimeException('El complemento no existe.');
        if($header->status==='stamped')return;
        $runtime=FiscalRuntimeContext::fiscalEnvironment(config('Fiscal'));
        if(!in_array($runtime,['development','production'],true))throw new RuntimeException('El ambiente fiscal del complemento no es válido.');
        $persisted=[];
        $payments=$this->db->table('payment_complement_payments')->where(['payment_complement_id'=>$id,'deleted'=>0])->get()->getResult();
        foreach($payments as $payment){
            $paymentId=(int)$payment->id;
            foreach($this->db->table('payment_complement_documents d')->where(['payment_complement_payment_id'=>$paymentId,'deleted'=>0])->get()->getResult() as $link){
                $doc=$this->db->table('fiscal_documents')->where('id',(int)$link->fiscal_document_id)->get(1)->getRow();
                if(!$doc)throw new RuntimeException('El complemento contiene un documento fiscal interno inexistente.');
                if(!in_array((string)$doc->environment,['development','production'],true)||(string)$doc->environment!==$runtime)throw new RuntimeException('El complemento contiene un documento fiscal interno de otro ambiente o sin clasificar.');
                $stamp=$this->db->table('fiscal_document_stamps')->where('fiscal_document_id',(int)$doc->id)->get(1)->getRow();
                if(!$stamp||trim((string)$stamp->uuid)==='')throw new RuntimeException('El documento fiscal interno relacionado no tiene UUID verificable.');
                $key=$paymentId.'|internal|'.(int)$link->id.'|'.(int)$doc->id.'|'.strtoupper(trim((string)$stamp->uuid));
                if(isset($persisted[$key]))throw new RuntimeException('El complemento contiene vínculos internos duplicados.');
                $persisted[$key]=true;
            }
            if($this->db->tableExists('payment_complement_external_documents'))foreach($this->db->table('payment_complement_external_documents')->where(['payment_complement_id'=>$id,'payment_complement_payment_id'=>$paymentId,'deleted'=>0])->get()->getResult() as $external){
                if(trim((string)$external->uuid)==='')throw new RuntimeException('El documento externo no tiene UUID verificable.');
                $key=$paymentId.'|external|'.(int)$external->id.'|0|'.strtoupper(trim((string)$external->uuid));
                if(isset($persisted[$key]))throw new RuntimeException('El complemento contiene vínculos externos duplicados.');
                $persisted[$key]=true;
            }
        }
        if($frozen===null)return;
        $snapshot=[];
        foreach(($frozen['payments']??[]) as $payment){
            $paymentId=(int)($payment['id']??0);
            if(!$paymentId)throw new RuntimeException('El snapshot no identifica el pago relacionado.');
            foreach(($payment['DoctoRelacionado']??[]) as $document){
                $source=(string)($document['source_type']??'');$sourceId=(int)($document['source_id']??0);$documentId=(int)($document['fiscal_document_id']??0);$uuid=strtoupper(trim((string)($document['IdDocumento']??'')));
                if(!in_array($source,['internal','external'],true)||!$sourceId||$uuid==='')throw new RuntimeException('El snapshot contiene un documento sin procedencia verificable.');
                if($source==='internal'){
                    if(!$documentId)throw new RuntimeException('El snapshot clasifica inválidamente un documento interno.');
                    $stamp=$this->db->table('fiscal_document_stamps')->where('fiscal_document_id',$documentId)->get(1)->getRow();
                    if(!$stamp||strtoupper(trim((string)$stamp->uuid))!==$uuid)throw new RuntimeException('El UUID interno del snapshot no coincide con el documento fiscal.');
                    $doc=$this->db->table('fiscal_documents')->where('id',$documentId)->get(1)->getRow();
                    if(!$doc||!in_array((string)$doc->environment,['development','production'],true)||(string)$doc->environment!==$runtime)throw new RuntimeException('El snapshot contiene un documento interno de otro ambiente o sin clasificar.');
                    $key=$paymentId.'|internal|'.$sourceId.'|'.$documentId.'|'.$uuid;
                }else{
                    if($documentId!==0)throw new RuntimeException('El snapshot intenta reclasificar como externo un documento fiscal interno.');
                    $key=$paymentId.'|external|'.$sourceId.'|0|'.$uuid;
                }
                if(isset($snapshot[$key]))throw new RuntimeException('El snapshot contiene documentos duplicados.');
                $snapshot[$key]=true;
            }
        }
        if(count($snapshot)!==count($persisted)||array_diff_key($snapshot,$persisted)||array_diff_key($persisted,$snapshot))throw new RuntimeException('El snapshot no coincide exactamente con los documentos persistidos por pago.');
    }
}
