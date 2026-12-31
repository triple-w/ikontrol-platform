<?php
declare(strict_types=1);

namespace App\Controllers\Fiscal;

use App\Controllers\Security_Controller;
use App\Services\Fiscal\FiscalArtifactStorageService;
use App\Services\Fiscal\FiscalRuntimeDiagnosticService;
use App\Services\Fiscal\Pac\FiscalDocumentStatusPresenter;
use App\Services\Fiscal\Pac\FiscalPacAdapterFactory;
use App\Services\Fiscal\Pac\FiscalStampingService;
use App\Services\Fiscal\Pac\FiscalStampReconciliationService;
use App\Services\Fiscal\Pac\PacPdfArtifactService;
use App\Services\Fiscal\Pdf\FiscalPacPdfGenerationService;
use CodeIgniter\Exceptions\PageNotFoundException;
use Throwable;

final class Stamping extends Security_Controller
{
    public function pacStatus()
    {
        $this->guard('fiscal_pac_status_view');
        $fiscal = config('Fiscal');
        $provider = config('TimbradorXpress');
        $runtime = (new FiscalRuntimeDiagnosticService())->inspect($fiscal, $provider);
        $available = $runtime['pac_operational'];
        $error = $runtime['blocking_reasons'][0] ?? null;

        return $this->template->view('fiscal/pac/status', [
            'provider' => $fiscal->pacAdapter === 'fake' ? 'PAC falso' : 'TimbradorXpress',
            'environment' => $runtime['fiscal_environment'],
            'configured' => $available,
            'production_enabled' => false,
            'pdf_template' => $provider->pdfTemplate,
            'configuration_error' => $error,
        ]);
    }

    public function stamp(): void
    {
        $id = (int) $this->request->getPost('fiscal_document_id');
        $this->guardDocument($id, 'fiscal_stamp_sandbox');
        try {
            $result = (new FiscalStampingService())->stamp($id, (int) $this->login_user->id, true);
            echo json_encode([
                'success' => $result->success,
                'stage' => $result->stage,
                'status' => $result->status,
                'code' => $result->providerCode,
                'message' => $result->providerMessage
                    ?? ($result->success ? app_lang('cfdi_stamped_successfully') : 'Revise el resultado del intento.'),
                'retryable' => $result->retryable,
                'requires_reconciliation' => $result->requiresReconciliation,
                'action' => $result->recommendedAction,
                'data' => $result->toArray(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $e) {
            log_message('error', 'Stamp request failed for document {document}: {type}', [
                'document' => $id,
                'type' => get_class($e),
            ]);
            echo json_encode([
                'success' => false,
                'stage' => 'stamping',
                'status' => 'configuration_or_validation_error',
                'code' => 'FISCAL_STAMP_BLOCKED',
                'message' => 'No fue posible iniciar el timbrado. Revise la configuración y el documento.',
                'retryable' => false,
                'requires_reconciliation' => false,
                'action' => 'Revisar detalle fiscal',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }

    public function result($documentId = 0)
    {
        $id = (int) $documentId;
        $this->guardDocument($id, 'fiscal_stamp_status');
        $projection = (new FiscalDocumentStatusPresenter())->forDocument($id);

        return $this->template->view('fiscal/pac/result', [
            'status_view' => $projection,
            'document' => $projection->document,
            'stamp' => $projection->stamp,
            'attempt' => $projection->attempt,
            'pdf' => $projection->pdf,
        ]);
    }

    public function verifySigned(): void
    {
        $id = (int) $this->request->getPost('fiscal_document_id');
        $this->guardDocument($id, 'fiscal_xml_sign');
        try {
            $result = (new FiscalStampingService())->verifySignedDocument($id);
            echo json_encode([
                'success' => $result->valid,
                'message' => $result->valid
                    ? app_lang('signed_xml_verification_valid')
                    : app_lang('signed_xml_verification_failed'),
                'data' => $result->toArray(),
            ]);
        } catch (Throwable $e) {
            log_message('warning', 'Independent signed XML verification failed for document {document}: {type}', [
                'document' => $id,
                'type' => get_class($e),
            ]);
            echo json_encode([
                'success' => false,
                'message' => app_lang('signed_xml_verification_failed'),
                'data' => ['errors' => ['No fue posible completar la verificación independiente.']],
            ]);
        }
    }

    public function viewXml($documentId = 0)
    {
        $this->guardDocumentAny((int) $documentId, ['fiscal_stamped_xml_view','fiscal_invoices_download_xml']);
        return $this->artifactResponse((int) $documentId, 'stamped_xml', false);
    }

    public function downloadXml($documentId = 0)
    {
        $this->guardDocumentAny((int) $documentId, ['fiscal_xml_download','fiscal_stamped_xml_download','fiscal_invoices_download_xml']);
        return $this->artifactResponse((int) $documentId, 'stamped_xml', true);
    }

    public function viewPdf($documentId = 0)
    {
        $this->guardDocumentAny((int) $documentId, ['fiscal_pdf_view','fiscal_invoices_download_pdf']);
        return $this->pdfResponse((int) $documentId, false);
    }

    public function downloadPdf($documentId = 0)
    {
        $this->guardDocumentAny((int) $documentId, ['fiscal_pdf_download','fiscal_invoices_download_pdf']);
        return $this->pdfResponse((int) $documentId, true);
    }

    public function generatePdf($documentId = 0):void
    {
        $id=(int)$documentId;
        $this->guardDocumentAny($id, ['fiscal_pdf_generate']);
        if ((bool) $this->request->getPost('regenerate')) {
            $this->guard('fiscal.advanced.regenerate_pdf');
        }
        if(!db_connect()->table('fiscal_documents')->where(['id'=>$id,'deleted'=>0])->countAllResults())throw PageNotFoundException::forPageNotFound();
        try{$regenerate=(bool)$this->request->getPost('regenerate');$result=(new FiscalPacPdfGenerationService())->generate($id,(int)$this->login_user->id,null,$regenerate);$response=$result->toArray()+['message'=>$result->success?'PDF generado correctamente.':$this->pdfResultMessage($result->providerCode,$result->providerMessage,$result->status),'preview_url'=>$result->pdfAvailable?get_uri('fiscal/documents/'.$id.'/pdf/preview'):null,'download_url'=>$result->pdfAvailable?get_uri('fiscal/documents/'.$id.'/pdf/download'):null,'csrf'=>['name'=>csrf_token(),'hash'=>csrf_hash()]];echo json_encode($response,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
        catch(Throwable$e){log_message('warning','Fiscal PDF generation blocked for document {document}: {type}',['document'=>$id,'type'=>get_class($e)]);echo json_encode(['success'=>false,'status'=>'blocked','message'=>$this->pdfExceptionMessage($e),'csrf'=>['name'=>csrf_token(),'hash'=>csrf_hash()]],JSON_UNESCAPED_UNICODE);}
    }

    public function regeneratePdf($documentId = 0): \CodeIgniter\HTTP\ResponseInterface
    {
        $id = (int) $documentId;
        $this->guardDocumentAny($id, ['fiscal_pdf_generate']);
        $this->guard('fiscal.advanced.regenerate_pdf');
        try {
            $result = (new FiscalPacPdfGenerationService())->generate($id, (int) $this->login_user->id, null, true);
            $payload = $result->toArray() + [
                'message' => $result->success ? 'PDF regenerado correctamente.' : $this->pdfResultMessage($result->providerCode, $result->providerMessage, $result->status),
                'preview_url' => $result->pdfAvailable ? get_uri('fiscal/documents/'.$id.'/pdf/preview') : null,
                'download_url' => $result->pdfAvailable ? get_uri('fiscal/documents/'.$id.'/pdf/download') : null,
                'csrf' => ['name'=>csrf_token(),'hash'=>csrf_hash()],
            ];
            return $this->response->setStatusCode($result->success ? 200 : 422)->setContentType('application/json')->setJSON($payload);
        } catch (Throwable $error) {
            log_message('warning', 'Fiscal PDF regeneration blocked for document {document}: {type}', ['document'=>$id,'type'=>get_class($error)]);
            $payload = [
                'success'=>false,'status'=>'blocked','message'=>$this->pdfExceptionMessage($error),
                'configure_url'=>in_array($error->getMessage(), ['FISCAL_PDF_TEMPLATE_INVALID','FISCAL_PDF_TEMPLATE_MISSING'], true) ? get_uri('fiscal/pdf-templates') : null,
                'csrf'=>['name'=>csrf_token(),'hash'=>csrf_hash()],
            ];
            return $this->response->setStatusCode(422)->setContentType('application/json')->setJSON($payload);
        }
    }
    private function pdfExceptionMessage(Throwable $e):string
    {
        $message=$e->getMessage();
        if(str_starts_with($message,'FISCAL_PDF_XML_INVALID:'))return 'No se puede generar el PDF porque el XML timbrado está incompleto o dañado. Detalle: '.trim(substr($message,strlen('FISCAL_PDF_XML_INVALID:')));
        if(in_array($message,['FISCAL_PDF_EXTERNAL_DISABLED','FISCAL_PDF_DISABLED'],true)&&$this->isLocalLabRequest()){
            $labMessage=$this->localLabPdfConfigurationMessage();if($labMessage!==null)return$labMessage;
        }
        return match($message){
            'FISCAL_PDF_STAMPED_XML_MISSING','FISCAL_PDF_STAMP_REQUIRED'=>'No existe XML timbrado para regenerar el PDF.',
            'FISCAL_PDF_UUID_MISSING'=>'UUID no encontrado en el XML.',
            'FISCAL_PDF_TEMPLATE_INVALID','FISCAL_PDF_TEMPLATE_MISSING'=>'No existe una plantilla PDF configurada para este tipo de documento. Configure una plantilla antes de regenerar el PDF.',
            'FISCAL_PDF_DISABLED','FISCAL_PDF_EXTERNAL_DISABLED','FISCAL_PDF_PRODUCTION_BLOCKED'=>'Servicio PDF deshabilitado.',
            'FISCAL_PDF_CREDENTIALS_MISSING'=>'Credenciales PDF no configuradas.',
            'FISCAL_PDF_WSDL_IS_REST_ENDPOINT'=>'La URL configurada es el endpoint REST de timbrado, no un WSDL SOAP de PDF. No se envio una solicitud de generacion.',
            'FISCAL_PDF_WSDL_INVALID'=>'La direccion configurada no identifica un WSDL SOAP. No se envio una solicitud de generacion.',
            'FISCAL_PDF_OPERATION_MISSING'=>'El WSDL no publica generarPDF. No se envio una solicitud de generacion; solicite al proveedor el WSDL DEV de WSTools33.',
            'FISCAL_PDF_INSECURE_ENDPOINT','FISCAL_PDF_HOST_NOT_ALLOWED'=>'No fue posible conectar con el proveedor.',
            default=>'No fue posible generar el PDF.',
        };
    }

    private function pdfResultMessage(?string $code,?string $providerMessage,string $status):string
    {
        if ($code === 'HTTP' && strcasecmp(trim((string)$providerMessage), 'Forbidden') === 0) {
            return 'WSTools33 rechazó el acceso al PDF. Verifica los permisos del servicio. El XML y el UUID se conservan.';
        }
        $safeMessage=$this->sanitizePdfProviderMessage((string)$providerMessage);
        if($status==='transport_not_sent'){
            if(stripos($safeMessage,'SOAP-ERROR: Parsing WSDL')!==false)return 'No se envio una solicitud PDF: PHP no pudo cargar el WSDL configurado. Verifique que sea el WSDL SOAP DEV de WSTools33 y no la URL REST de timbrado.';
            return 'No se envio una solicitud de generacion PDF. '.($safeMessage?:'Revise la configuracion o conectividad del servicio PDF.');
        }
        if($status==='unknown')return 'No se pudo confirmar el resultado de generarPDF. '.$safeMessage;
        if($code==='210'&&$safeMessage!==''&&stripos($safeMessage,'sin PDF')!==false)return 'WSTools33 devolvio codigo 210 sin contenido PDF. '.$safeMessage;
        if($code==='210')return 'WSTools33 indico exito, pero el contenido PDF no paso la validacion. '.$safeMessage;
        if($code!==null)return 'WSTools33 respondio con codigo '.$code.($safeMessage!==''?': '.$safeMessage:'.');
        if($safeMessage!=='')return 'No se recibio un codigo PDF valido: '.$safeMessage;
        $suffix=$code?' Código PAC: '.$code.'.':'';
        if($status==='unknown')return 'No fue posible conectar con el proveedor.'.$suffix;
        if($code==='210'&&$providerMessage&&str_contains($providerMessage,'no devolvió'))return 'El proveedor respondió sin PDF.'.$suffix;
        if($code==='210')return 'El PDF recibido no es válido.'.$suffix;
        if(!$code)return 'El proveedor respondió sin PDF.';
        return 'El proveedor rechazó la generación.'.$suffix;
    }

    private function sanitizePdfProviderMessage(string$message):string
    {
        $message=strip_tags($message);
        $message=(string)preg_replace('/-----BEGIN [^-]+-----.*?-----END [^-]+-----/s','[material protegido]',$message);
        $message=(string)preg_replace('/\\b(api[-_ ]?key|password|passwd|secret|authorization)\\b\\s*[:=]\\s*[^\\s,;]+/i','$1=[redactado]',$message);
        $message=trim((string)preg_replace('/[\\x00-\\x1F\\x7F]+/u',' ',$message));
        return mb_substr($message,0,500);
    }

    private function localLabPdfConfigurationMessage():?string
    {
        $path=ROOTPATH.'writable/fiscal-lab/timbradorxpress-dev.json';
        $settings=is_file($path)&&!is_link($path)?json_decode((string)file_get_contents($path),true):[];
        if(!is_array($settings))return'La configuracion privada PDF DEV no se pudo leer.';
        $wsdl=trim((string)($settings['pdf_wsdl']??''));$parts=parse_url($wsdl);
        if(is_array($parts)&&str_starts_with(strtolower(rtrim((string)($parts['path']??''),'/')),'/api/rest/servicio'))return'La URL guardada es el endpoint REST de timbrado, no el WSDL SOAP de generacion PDF. No se envio una solicitud PDF.';
        if($wsdl==='')return'Falta configurar el WSDL SOAP de desarrollo para WSTools33. No se envio una solicitud PDF.';
        if(trim((string)($settings['pdf_username']??''))===''||(string)($settings['pdf_password']??'')==='')return'Faltan las credenciales independientes del servicio PDF DEV. No se envio una solicitud PDF.';
        return'El servicio PDF DEV esta deshabilitado porque el endpoint o las credenciales no superaron la validacion.';
    }

    private function isLocalLabRequest():bool
    {
        return filter_var(env('IKONTROL_FISCAL_LAB_INSTANCE',false),FILTER_VALIDATE_BOOL)
            && in_array((string)($_SERVER['REMOTE_ADDR']??''),['127.0.0.1','::1'],true);
    }

    public function satStatus(): void
    {
        $id = (int) $this->request->getPost('fiscal_document_id');
        $this->guardDocument($id, 'fiscal_stamp_status');
        try {
            $key=(string)$this->request->getPost('query_key');
            $service=new \App\Services\Fiscal\SatStatus\FiscalSatStatusService(null,null,null,null,
                static fn(int$documentId,int$userId,string$idempotencyKey):array=>(new \App\Services\Fiscal\Cancellation\FiscalCancellationService())->queryStatus($documentId,$userId,true,$idempotencyKey));
            echo json_encode($service->query($id,(int)$this->login_user->id,true,$key),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        } catch (Throwable $e) {
            log_message('warning', 'SAT status query blocked for document {document}: {type}', [
                'document' => $id,
                'type' => get_class($e),
            ]);
            echo json_encode([
                'success' => false,
                'stage' => 'status_query',
                'status' => 'blocked',
                'code' => 'FISCAL_STATUS_QUERY_BLOCKED',
                'message' => 'La consulta externa no está disponible con la configuración actual.',
                'retryable' => false,
                'requires_reconciliation' => false,
            ]);
        }
    }

    public function reconcile(): void
    {
        $attemptId = (int) $this->request->getPost('attempt_id');
        $attempt = db_connect()->table('fiscal_stamp_attempts')
            ->select('fiscal_document_id')->where('id', $attemptId)->get(1)->getRow();
        if (!$attempt) throw PageNotFoundException::forPageNotFound();
        $this->guardDocument((int) $attempt->fiscal_document_id, 'fiscal_stamp_reconcile');
        try {
            $result = (new FiscalStampReconciliationService())->reconcile(
                $attemptId,
                (int) $this->login_user->id,
                true
            );
            echo json_encode([
                'success' => true,
                'data' => [
                    'attempt_id' => $result['attempt_id'],
                    'outcome' => $result['outcome'],
                    'automatic_resend' => false,
                ],
                'message' => app_lang('reconciliation'),
            ]);
        } catch (Throwable $e) {
            log_message('error', 'Local fiscal reconciliation failed: {type}', ['type' => get_class($e)]);
            echo json_encode([
                'success' => false,
                'stage' => 'reconciliation',
                'status' => 'error',
                'code' => 'FISCAL_RECONCILIATION_FAILED',
                'message' => 'No fue posible completar la conciliación local.',
                'retryable' => false,
                'requires_reconciliation' => true,
            ]);
        }
    }

    private function artifactResponse(int $id, string $type, bool $download)
    {
        $db = db_connect();
        $artifact = $db->table('fiscal_document_artifacts')->where([
            'fiscal_document_id' => $id,
            'artifact_type' => $type,
            'superseded_at' => null,
        ])->get(1)->getRow();
        if (!$artifact) throw PageNotFoundException::forPageNotFound();
        $contents = (new FiscalArtifactStorageService())->read($artifact);
        $stamp = $db->table('fiscal_document_stamps')->where('fiscal_document_id', $id)->get(1)->getRow();
        if (!$stamp) throw PageNotFoundException::forPageNotFound();
        $this->audit($id, ($download ? 'downloaded_' : 'viewed_') . $type, (string) $stamp->uuid);

        return $this->response
            ->setHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->setHeader('Content-Disposition', ($download ? 'attachment' : 'inline') . '; filename="CFDI-' . $stamp->uuid . '.xml"')
            ->setHeader('Cache-Control', 'private, no-store, max-age=0')
            ->setBody($contents);
    }

    private function pdfResponse(int $id, bool $download)
    {
        $db = db_connect();
        $document = $db->table('fiscal_documents')->where(['id' => $id, 'deleted' => 0])->get(1)->getRow();
        $stamp = $db->table('fiscal_document_stamps')->where('fiscal_document_id', $id)->get(1)->getRow();
        if (!$document || !$stamp || !$db->tableExists('fiscal_document_binary_artifacts')) throw PageNotFoundException::forPageNotFound();
        $pdf = (new PacPdfArtifactService($db))->read($id);
        $safeUuid = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $stamp->uuid);
        $name = strtolower((string) $document->document_type) === 'payment'
            ? 'ComplementoPago_' . $safeUuid . '.pdf'
            : 'CFDI-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $document->series) . '-' . (int) $document->folio . '.pdf';
        $this->audit($id, $download ? 'downloaded_pac_pdf' : 'viewed_pac_pdf', (string) $stamp->uuid);
        return $this->response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', ($download ? 'attachment' : 'inline') . '; filename="' . $name . '"')
            ->setHeader('Content-Length', (string) strlen($pdf['bytes']))
            ->setHeader('Cache-Control', 'private, no-store, max-age=0')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setBody($pdf['bytes']);
    }
    private function audit(int $id, string $action, string $uuid): void
    {
        $db = db_connect();
        $document = $db->table('fiscal_documents')->where('id', $id)->get(1)->getRow();
        $db->table('fiscal_document_audit')->insert([
            'fiscal_document_id' => $id,
            'invoice_id' => $document->invoice_id,
            'user_id' => $this->login_user->id,
            'action' => $action,
            'reason' => json_encode(['uuid' => $uuid]),
            'created_at' => get_current_utc_time(),
        ]);
    }

    private function guard(string $permission): void
    {
        if ($this->login_user->is_admin) return;
        $permissions = is_array($this->login_user->permissions)
            ? $this->login_user->permissions
            : (@unserialize((string) $this->login_user->permissions) ?: []);
        if (!get_array_value($permissions, $permission)) app_redirect('forbidden');
    }

    private function guardDocument(int $id, string $permission): void
    {
        $this->guard($permission);
        $document = db_connect()->table('fiscal_documents')
            ->where(['id' => $id, 'deleted' => 0])->get(1)->getRow();
        if (!$document) throw PageNotFoundException::forPageNotFound();
        if (!$this->canAccessFiscalDocument($document)) app_redirect('forbidden');
    }

    private function guardDocumentAny(int $id, array $permissions): void
    {
        if (!$this->login_user->is_admin) {
            $all = is_array($this->login_user->permissions)
                ? $this->login_user->permissions
                : (@unserialize((string) $this->login_user->permissions) ?: []);
            $granted = false;
            foreach ($permissions as $permission) {
                if (get_array_value($all, $permission)) {$granted = true;break;}
            }
            if (!$granted) app_redirect('forbidden');
        }
        $document = db_connect()->table('fiscal_documents')->where(['id'=>$id,'deleted'=>0])->get(1)->getRow();
        if (!$document) throw PageNotFoundException::forPageNotFound();
        if (!$this->canAccessFiscalDocument($document)) app_redirect('forbidden');
    }

    private function canAccessFiscalDocument(object $document, $db = null): bool
    {
        $db ??= db_connect();
        $externalAccess = $this->externalCreditNoteAccess($document, $db);
        if ($externalAccess !== null) return $externalAccess;

        if ((int) ($document->invoice_id ?? 0) > 0) {
            return $this->can_view_invoices((int) $document->invoice_id);
        }

        if ($db->tableExists('payment_complements') && $db->table('payment_complements')
            ->where(['fiscal_document_id' => (int) $document->id, 'deleted' => 0])->countAllResults() > 0) {
            return $this->hasAnyPermission(['fiscal.drafts.view', 'fiscal_invoices_view']);
        }

        return false;
    }

    /** Return null when this is not an externally sourced credit note. */
    private function externalCreditNoteAccess(object $document, $db): ?bool
    {
        if (!$db->tableExists('fiscal_credit_notes')
            || !$db->fieldExists('source_kind', 'fiscal_credit_notes')
            || !$db->fieldExists('source_external_uuid', 'fiscal_credit_notes')
            || !$db->fieldExists('source_environment', 'fiscal_credit_notes')) return null;

        $linked = $db->table('fiscal_credit_notes')->where('fiscal_document_id', (int) $document->id)->get()->getResult();
        $external = array_values(array_filter($linked, static fn($note): bool => (string) ($note->source_kind ?? '') === 'external'));
        if ($external === []) return null;
        if (count($linked) !== 1 || count($external) !== 1) return false;

        $note = $external[0];
        if ((int) ($note->deleted ?? 1) !== 0 || (int) ($document->deleted ?? 1) !== 0
            || (int) ($document->invoice_id ?? 0) !== 0
            || (int) ($note->source_invoice_id ?? 0) !== 0 || (int) ($note->source_fiscal_document_id ?? 0) !== 0
            || strtolower((string) ($document->document_type ?? '')) !== 'expense') return false;

        $environment = strtolower(trim((string) ($note->source_environment ?? '')));
        if (!in_array($environment, ['development', 'production'], true)
            || strtolower(trim((string) ($document->environment ?? ''))) !== $environment) return false;

        $issuerId = (int) ($note->issuer_profile_id ?? 0);
        $receiverId = (int) ($note->receiver_profile_id ?? 0);
        if ($issuerId < 1 || $receiverId < 1
            || (int) ($document->issuer_profile_id ?? 0) !== $issuerId
            || (int) ($document->receiver_profile_id ?? 0) !== $receiverId) return false;

        $uuid = strtoupper(trim((string) ($note->source_external_uuid ?? '')));
        $snapshot = json_decode((string) ($note->source_snapshot_json ?? ''), true);
        if (!is_array($snapshot) || !preg_match('/\A[0-9A-F]{8}-[0-9A-F]{4}-[1-8][0-9A-F]{3}-[89AB][0-9A-F]{3}-[0-9A-F]{12}\z/', $uuid)
            || strtoupper(trim((string) ($snapshot['uuid'] ?? ''))) !== $uuid
            || strtolower(trim((string) ($snapshot['environment'] ?? ''))) !== $environment) return false;

        $issuer = $db->table('fiscal_document_issuers')->where('fiscal_document_id', (int) $document->id)->get(1)->getRow();
        $receiver = $db->table('fiscal_document_receivers')->where('fiscal_document_id', (int) $document->id)->get(1)->getRow();
        if (!$issuer || !$receiver || !$this->sameFiscalIdentity($issuer, (array) ($snapshot['issuer'] ?? []))
            || !$this->sameFiscalIdentity($receiver, (array) ($snapshot['receiver'] ?? []))) return false;
        if (strtoupper(trim((string) ($snapshot['source_issuer_rfc'] ?? ''))) !== strtoupper(trim((string) ($snapshot['issuer']['rfc'] ?? '')))
            || strtoupper(trim((string) ($snapshot['receiver_rfc'] ?? ''))) !== strtoupper(trim((string) ($snapshot['receiver']['rfc'] ?? '')))) return false;

        if (!$db->tableExists('fiscal_document_relations')) return false;
        $relations = $db->table('fiscal_document_relations')->where([
            'source_document_id' => (int) $document->id,
            'relation_type' => '01',
        ])->get()->getResult();
        if (count($relations) !== 1 || strtoupper(trim((string) ($relations[0]->related_uuid ?? ''))) !== $uuid
            || !empty($relations[0]->related_document_id)) return false;

        return $this->canAccessExternalCreditNoteScope($note, $db);
    }

    private function canAccessExternalCreditNoteScope(object $note, $db): bool
    {
        if (($this->login_user->user_type ?? '') !== 'staff') return false;
        if ($this->login_user->is_admin) return true;
        $permissions = is_array($this->login_user->permissions)
            ? $this->login_user->permissions
            : (@unserialize((string) $this->login_user->permissions) ?: []);
        if (!get_array_value($permissions, 'fiscal_invoices_view')) return false;

        $invoicePermission = (string) get_array_value($permissions, 'invoice');
        if (in_array($invoicePermission, ['all', 'read_only'], true)) return true;
        $userId = (int) ($this->login_user->id ?? 0);
        $clientId = (int) ($note->client_id ?? 0);
        if ($userId < 1 || $clientId < 1) return false;
        if (in_array($invoicePermission, ['manage_own_client_invoices', 'manage_own_client_invoices_except_delete', 'view_own_client_invoices'], true)) {
            if (!$db->tableExists('clients') || !$db->fieldExists('owner_id', 'clients')) return false;
            $client = $db->table('clients')->select('owner_id')->where('id', $clientId)->get(1)->getRow();
            return $client !== null && (int) $client->owner_id === $userId;
        }
        if (in_array($invoicePermission, ['manage_only_own_created_invoices', 'manage_only_own_created_invoices_except_delete'], true)) {
            return (int) ($note->created_by ?? 0) === $userId;
        }

        // A fiscal module grant without a recognized invoice scope fails closed, matching can_view_invoices().
        return false;
    }

    private function sameFiscalIdentity(object $stored, array $expected): bool
    {
        $storedRfc = strtoupper(trim((string) ($stored->rfc ?? '')));
        $expectedRfc = strtoupper(trim((string) ($expected['rfc'] ?? '')));
        $storedName = preg_replace('/\s+/u', ' ', trim((string) ($stored->legal_name ?? '')));
        $expectedName = preg_replace('/\s+/u', ' ', trim((string) ($expected['legal_name'] ?? '')));
        return $storedRfc !== '' && $storedRfc === $expectedRfc
            && $storedName !== '' && $storedName === $expectedName;
    }

    private function hasAnyPermission(array $permissions): bool
    {
        if ($this->login_user->is_admin) return true;
        $all = is_array($this->login_user->permissions)
            ? $this->login_user->permissions
            : (@unserialize((string) $this->login_user->permissions) ?: []);
        foreach ($permissions as $permission) {
            if (get_array_value($all, $permission)) return true;
        }
        return false;
    }
}
