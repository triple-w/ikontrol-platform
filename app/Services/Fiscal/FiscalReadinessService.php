<?php
declare(strict_types=1);
namespace App\Services\Fiscal;

use App\Services\Fiscal\Cfdi40\CfdiXmlTextValidator;

/** Current-data receiver readiness shared by profile screens and invoice review. */
final class FiscalReadinessService
{
    public function evaluate(?object $profile, ?object $regime = null, ?object $cfdiUse = null): array
    {
        $result = ['is_ready'=>false,'errors'=>[],'warnings'=>[],'missing_fields'=>[],'issues'=>[],'profile_id'=>$profile->id??null];
        if (!$profile) {
            $this->add($result,'profile','RECEIVER_PROFILE_MISSING','error','Sin perfil fiscal del receptor.','Crear el perfil fiscal.');
            return $result;
        }

        $required = ['rfc'=>'RFC','legal_name'=>'razón social','tax_regime_id'=>'régimen fiscal','fiscal_postal_code'=>'código postal fiscal','default_cfdi_use_id'=>'Uso CFDI'];
        foreach ($required as $field=>$label) {
            $value = $profile->$field??null;
            if ($value===null || trim((string)$value)==='' || (str_ends_with($field,'_id') && (int)$value<1)) {
                $result['missing_fields'][] = $field;
                $this->add($result,$field,'RECEIVER_FIELD_REQUIRED','error',"Falta {$label} del receptor.","Completar {$label} en el perfil fiscal.");
            }
        }

        $rfc = strtoupper(trim((string)($profile->rfc??'')));
        $isGeneric = in_array($rfc,['XAXX010101000','XEXX010101000'],true);
        $personType = $isGeneric ? null : (strlen($rfc)===12 ? 'company' : (strlen($rfc)===13 ? 'individual' : null));
        if ($rfc!=='' && !preg_match('/^(?:[A-ZÑ&]{3}[0-9]{6}[A-Z0-9]{3}|[A-ZÑ&]{4}[0-9]{6}[A-Z0-9]{3})$/D',$rfc)) {
            $this->add($result,'rfc','RFC_FORMAT_INVALID','error','El RFC no tiene el formato fiscal esperado.','Verificar el RFC contra la constancia de situación fiscal.');
        } elseif ($rfc!=='') {
            $this->add($result,'rfc','RFC_EXTERNAL_VERIFICATION_PENDING','warning','El formato del RFC es correcto, pero su existencia y correspondencia con el nombre no se han verificado ante el SAT.','Confirmar RFC y nombre con la constancia fiscal.');
        }

        $name = trim((string)($profile->legal_name??''));
        if ($name!=='') {
            $text = (new CfdiXmlTextValidator())->inspect('Nombre',$name);
            if (!$text['valid']) $this->add($result,'legal_name',(string)$text['code'],'error',(string)$text['message'],'Corregir la razón social sin alterar su identidad fiscal.');
        }

        $postal = trim((string)($profile->fiscal_postal_code??''));
        if ($postal!=='' && !preg_match('/^[0-9]{5}$/D',$postal)) $this->add($result,'fiscal_postal_code','RECEIVER_POSTAL_CODE_INVALID','error','El código postal fiscal debe contener cinco dígitos.','Capturar el código postal de la constancia fiscal.');

        if (($profile->tax_regime_id??null) && (!$regime || !(int)($regime->is_active??0))) {
            $this->add($result,'tax_regime_id','RECEIVER_TAX_REGIME_INACTIVE','error','El régimen fiscal seleccionado no existe o está inactivo.','Seleccionar un régimen vigente del catálogo SAT.');
        } elseif ($regime && $personType!==null) {
            $applicable = $personType==='individual' ? (int)($regime->applies_to_individual??0) : (int)($regime->applies_to_company??0);
            if (!$applicable) $this->add($result,'tax_regime_id','RECEIVER_TAX_REGIME_PERSON_MISMATCH','error','El régimen fiscal seleccionado no corresponde al tipo de persona indicado por el RFC.','Verificar el tipo de persona y régimen en la constancia fiscal.');
        }

        if (($profile->default_cfdi_use_id??null) && (!$cfdiUse || !(int)($cfdiUse->is_active??0))) {
            $this->add($result,'default_cfdi_use_id','CFDI_USE_INACTIVE','error','La clave de Uso CFDI seleccionada no existe o está inactiva.','Seleccionar una clave vigente del catálogo SAT.');
        } elseif ($cfdiUse && $personType!==null) {
            $applicable = $personType==='individual' ? (int)($cfdiUse->applies_to_individual??0) : (int)($cfdiUse->applies_to_company??0);
            if (!$applicable) $this->add($result,'default_cfdi_use_id','CFDI_USE_PERSON_MISMATCH','error','La clave de Uso CFDI seleccionada no es compatible con el tipo de persona del receptor.','Seleccionar un uso permitido para el tipo de persona conforme al catálogo SAT.');
        }

        if (($profile->status??'')==='inactive') $this->add($result,'status','RECEIVER_PROFILE_INACTIVE','error','El perfil fiscal del receptor está inactivo.','Activar el perfil fiscal antes de facturar.');

        try {
            (new FiscalCountryCodeResolver())->receiverAttributes($rfc,(string)($profile->tax_residency_country??''),(string)($profile->foreign_tax_registration??''));
        } catch (\RuntimeException $e) {
            $this->add($result,'tax_residency_country','RECEIVER_FISCAL_RESIDENCY_INVALID','error',$e->getMessage(),'Corregir residencia fiscal e identidad tributaria con los documentos del receptor.');
        }
        if ($rfc==='XEXX010101000' && $regime && strtoupper((string)($regime->code??''))!=='616') $this->add($result,'tax_regime_id','GENERIC_FOREIGN_REGIME_REQUIRED','error','El RFC genérico extranjero requiere el régimen fiscal 616.','Seleccionar régimen 616 si corresponde al receptor.');
        if ($rfc==='XEXX010101000' && $cfdiUse && strtoupper((string)($cfdiUse->code??''))!=='S01') $this->add($result,'default_cfdi_use_id','GENERIC_FOREIGN_USE_REQUIRED','error','El RFC genérico extranjero requiere Uso CFDI S01.','Seleccionar S01 para este receptor genérico extranjero.');

        $addressMissing=[];
        foreach(['fiscal_street'=>'calle','fiscal_neighborhood'=>'colonia','fiscal_municipality'=>'municipio o alcaldía','fiscal_state'=>'estado','fiscal_country_code'=>'país'] as $field=>$label) if(trim((string)($profile->$field??''))==='') $addressMissing[]=$label;
        if($addressMissing) $this->add($result,'fiscal_address','FISCAL_ADDRESS_COMPLEMENTARY','warning','Dirección fiscal complementaria incompleta. Falta: '.implode(', ',$addressMissing).'.','Completarla si se requiere en los procesos comerciales o documentos aplicables.');

        $result['is_ready'] = !array_filter($result['issues'],static fn(array $issue):bool=>$issue['severity']==='error');
        $result['errors'] = array_values(array_unique(array_column(array_filter($result['issues'],static fn(array $issue):bool=>$issue['severity']==='error'),'message')));
        $result['warnings'] = array_values(array_unique(array_column(array_filter($result['issues'],static fn(array $issue):bool=>$issue['severity']==='warning'),'message')));
        return $result;
    }

    private function add(array &$result,string $field,string $code,string $severity,string $message,string $action):void
    {
        $result['issues'][]=['field'=>$field,'code'=>$code,'severity'=>$severity,'message'=>$message,'action'=>$action,'source'=>$code==='RFC_EXTERNAL_VERIFICATION_PENDING'?'external_check':'local_rule'];
    }
}
