<?php
declare(strict_types=1);

namespace App\Services;

use App\Services\Fiscal\FiscalDecimal;
use App\Services\Fiscal\FiscalIssueDatePolicy;
use App\Services\Fiscal\FiscalPaymentMethodReadinessService;

final class PaymentComplementReadinessService
{
    public function __construct(private mixed $db)
    {
    }

    public function check(int $id): array
    {
        $checks=[];$blockers=[];$warnings=[];
        $add=static function(string$section,string$label,bool$ok,string$detail,string$resolution='',bool$warning=false)use(&$checks,&$blockers,&$warnings):void{$row=['section'=>$section,'label'=>$label,'severity'=>$ok?'correct':($warning?'warning':'error'),'detail'=>$detail,'resolution'=>$resolution];$checks[]=$row;if(!$ok){if($warning)$warnings[]=$detail;else$blockers[]=$detail;}};
        $complement=$this->db->table('payment_complements c')->select('c.*,cl.company_name,cl.vat_number')->join('clients cl','cl.id=c.client_id','left')->where(['c.id'=>$id,'c.deleted'=>0])->get(1)->getRow();
        $add('general','Cliente / receptor',(bool)($complement&&$complement->client_id&&!empty($complement->company_name)),$complement?'Cliente: '.($complement->company_name?:'#'.$complement->client_id):'Borrador inexistente.','Seleccione un cliente valido.');
        $environment=\App\Services\Fiscal\FiscalRuntimeContext::fiscalEnvironment(config('Fiscal'));
        $issuer=null;
        $issuerResolver=new \App\Services\Fiscal\FiscalIssuerResolver($this->db);
        if($complement){$issuer=(int)($complement->issuer_profile_id??0)>0?$issuerResolver->resolveById((int)$complement->issuer_profile_id,null,$environment):$issuerResolver->resolve(null,$environment);}
        $issuerCheck=$issuer?(new \App\Services\Fiscal\IssuerFiscalReadinessService($this->db))->evaluate((int)$issuer->id,isset($issuer->company_id)?(int)$issuer->company_id:null):['is_ready'=>false];
        $add('general','Emisor fiscal',!empty($issuerCheck['is_ready']),$issuer?((string)$issuer->legal_name.' · '.(string)$issuer->rfc):'No hay un emisor fiscal disponible.','Seleccione un emisor completo y activo.');
        $csd=$issuer?(new \App\Services\Fiscal\FiscalCsdReadinessService($this->db))->inspect($issuer):['ready'=>false,'label'=>'Falta seleccionar emisor.'];
        $add('general','CSD',!empty($csd['ready']),(string)($csd['label']??'CSD no disponible.'),'Configure un CSD vigente y predeterminado para el emisor.');
        $series=$issuer?$this->db->table('fiscal_series')->where(['issuer_profile_id'=>$issuer->id,'environment'=>$environment,'document_type'=>'pago','is_active'=>1,'deleted'=>0])->countAllResults():0;
        $add('general','Serie P',$series>0,$series?'Serie de Pago activa.':'El emisor no tiene una serie fiscal activa para CFDI tipo P.','Active una serie de tipo Pago para el emisor seleccionado.');

        $receiver=null;$receiverError='';
        try{if($complement)$receiver=(new PaymentComplementFiscalSnapshotService($this->db))->resolveReceiver((int)$complement->client_id,$id);}catch(\Throwable$e){$receiverError=$e->getMessage();}
        $receiverReady=false;
        if($receiver){$cp01=$this->db->table('sat_cfdi_uses')->where(['code'=>'CP01','is_active'=>1])->countAllResults()>0;$receiverReady=$cp01&&((new \App\Services\Fiscal\FiscalReadinessService())->evaluate($receiver,(object)['code'=>$receiver->tax_regime_code??'','is_active'=>(int)($receiver->tax_regime_active??0),'applies_to_individual'=>(int)($receiver->regime_individual??0),'applies_to_company'=>(int)($receiver->regime_company??0)],(object)['code'=>$receiver->cfdi_use_code??'','is_active'=>(int)($receiver->cfdi_use_active??0),'applies_to_individual'=>(int)($receiver->use_individual??0),'applies_to_company'=>(int)($receiver->use_company??0)])['is_ready']??false);}
        $add('general','Perfil fiscal receptor',$receiverReady,$receiver?'RFC: '.$receiver->rfc:($receiverError?:'El cliente no tiene un perfil fiscal receptor activo.'),'Complete el perfil fiscal compatible con los CFDI relacionados.');
        $validDate=false;$dateError='Fecha fiscal invalida.';if($complement)try{(new FiscalIssueDatePolicy())->validate((string)$complement->issue_date);$validDate=true;}catch(\Throwable$e){$dateError=$e->getMessage();}
        $add('general','Fecha del complemento',$validDate,$validDate?'Fecha fiscal dentro de la ventana permitida.':$dateError,'Ajuste la fecha del complemento.');

        $payments=$this->db->table('payment_complement_payments p')->select('p.*,ip.status source_status,ip.deleted source_deleted,ip.amount source_amount,ip.payment_method_id')
            ->join('invoice_payments ip','ip.id=p.source_invoice_payment_id','left')
            ->where(['p.payment_complement_id'=>$id,'p.deleted'=>0])->orderBy('p.id')->get()->getResult();
        $documents=[];$normalizer=new PaymentComplementRelatedDocumentNormalizer($this->db);
        if(!$payments){
            $add('general','Pago administrativo',false,'No existe pago origen.','Seleccione un pago administrativo activo.');
            $add('general','Mapping del pago',false,'No existe pago origen.','Configure una sola forma SAT activa para el método administrativo utilizado.');
            $add('general','FormaDePagoP',false,'FormaDePagoP inexistente o inactiva.','Seleccione una clave SAT activa.');
        }
        foreach($payments as$payment){
            $label=' del pago #'.(int)$payment->source_invoice_payment_id;
            $active=(bool)($payment->source_invoice_payment_id&&$payment->source_status==='active'&&!(int)$payment->source_deleted);
            $add('general','Pago administrativo'.$label,$active,$active?'Pago administrativo activo.':'El pago origen no existe o está inactivo.','Seleccione un pago administrativo activo.');
            $mapping=$payment->payment_method_id?(new FiscalPaymentMethodReadinessService($this->db))->forMethod((int)$payment->payment_method_id):null;
            $add('general','Mapping'.$label,(bool)($mapping&&$mapping['ready']),$mapping?(string)$mapping['message']:'No existe método administrativo para el pago.','Configure una sola forma SAT activa y compatible para el método utilizado.');
            if($mapping&&$mapping['ready']&&$payment->payment_form_code)$add('general','Consistencia FormaDePagoP'.$label,(string)$payment->payment_form_code===(string)$mapping['sat_payment_form_code'],'La forma guardada debe coincidir con el mapping del pago efectivo.','Seleccione la forma SAT correspondiente al método administrativo utilizado.');
            $form=$payment->payment_form_code?:($mapping['sat_payment_form_code']??null);
            $catalog=$form?$this->db->table('sat_payment_forms')->where(['code'=>$form,'is_active'=>1])->get(1)->getRow():null;
            $add('general','FormaDePagoP'.$label,(bool)$catalog&&$form!=='99',$catalog&&$form!=='99'?$form.' activo':'FormaDePagoP inexistente, inactiva o incompatible con un pago recibido.','Seleccione una clave SAT activa y válida para el pago recibido.');
            $amountOk=FiscalDecimal::micros((string)$payment->amount)>0&&FiscalDecimal::micros((string)$payment->amount)<=FiscalDecimal::micros((string)($payment->source_amount??'0'));
            $add('general','Monto del pago'.$label,$amountOk,'Monto fiscal '.$payment->amount,'Los documentos no pueden exceder el pago administrativo.');
            try{(new PaymentComplementDocumentEnvironmentGuard($this->db))->assertPending($id);}catch(\Throwable$e){$blockers[]=$e->getMessage();$checks[]=['section'=>'documents','label'=>'Ambiente documental'.$label,'severity'=>'error','detail'=>$e->getMessage(),'resolution'=>'Corrija los vínculos documentales del complemento antes de continuar.'];continue;}
            try{$documents=array_merge($documents,$normalizer->forPayment($id,(int)$payment->id));}catch(\Throwable$e){$blockers[]=$e->getMessage();$checks[]=['section'=>'documents','label'=>'Normalizacion'.$label,'severity'=>'error','detail'=>$e->getMessage(),'resolution'=>'Revise documentos e impuestos DR.'];}
        }
        $internal=count(array_filter($documents,static fn(array$d):bool=>$d['source_type']==='internal'));
        $external=count($documents)-$internal;
        $add('documents','Documentos relacionados',(bool)$documents,$documents?count($documents).' CFDI: '.$internal.' interno(s), '.$external.' externo(s).':'No hay facturas agregadas.','Agregue al menos un CFDI interno o externo.');
        foreach($documents as$document){$numbers=$document['NumParcialidad']>=1&&FiscalDecimal::micros($document['ImpSaldoAnt'])>=0&&FiscalDecimal::micros($document['ImpPagado'])>0&&FiscalDecimal::micros($document['ImpSaldoInsoluto'])>=0&&FiscalDecimal::subtract($document['ImpSaldoAnt'],$document['ImpPagado'])===FiscalDecimal::format(FiscalDecimal::micros($document['ImpSaldoInsoluto']));$add('documents',$document['source_type'].' '.$document['IdDocumento'],$numbers,$numbers?'Parcialidad y saldos consistentes.':'Parcialidad o saldos inconsistentes.','Corrija el documento antes del snapshot.');$taxCount=count($document['ImpuestosDR']['TrasladosDR'])+count($document['ImpuestosDR']['RetencionesDR']);$taxOk=$document['ObjetoImpDR']==='02'?$taxCount>0:$taxCount===0;$add('taxes','ObjetoImpDR '.$document['IdDocumento'],$taxOk,$taxOk?'Impuestos DR persistidos y coherentes.':'ObjetoImpDR e impuestos DR no coinciden.','Corrija impuestos DR sin inferirlos de totales.');}

        $status=$blockers===[]&&$documents?'complete_draft':(string)($complement->status??'draft');
        return['ready'=>$blockers===[],'status'=>$status,'checks'=>$checks,'blockers'=>array_values(array_unique($blockers)),'warnings'=>array_values(array_unique($warnings))];
    }
}
