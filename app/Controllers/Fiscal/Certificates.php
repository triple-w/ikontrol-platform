<?php
declare(strict_types=1);

namespace App\Controllers\Fiscal;

use App\Controllers\Security_Controller;
use App\Models\Fiscal\Fiscal_issuer_certificates_model;
use App\Services\Fiscal\CsdCertificateService;
use App\Services\Fiscal\FiscalCsdReadinessService;
use App\Services\Fiscal\Signing\CsdCertificateSecretService;
use App\Services\Fiscal\Signing\CsdOperationalStatusService;
use App\Domain\Fiscal\Signing\CsdSecretException;

final class Certificates extends Security_Controller
{
    private Fiscal_issuer_certificates_model $certificates;

    public function __construct()
    {
        parent::__construct();
        $this->certificates = new Fiscal_issuer_certificates_model();
    }

    public function index($issuerId = 0)
    {
        $this->guard(false);
        $issuer = $this->issuer((int) $issuerId);
        return $this->template->rander('fiscal/certificates/index', [
            'issuer' => $issuer,
            'can_manage' => $this->allowed(true),
        ]);
    }

    public function list_data($issuerId = 0): void
    {
        $this->guard(false);
        $issuer = $this->issuer((int) $issuerId);
        $rows = [];
        $statusService = new CsdOperationalStatusService();
        foreach ($this->certificates->forIssuer((int) $issuerId)->getResult() as $certificate) {
            $actions = '';
            $operational = FiscalCsdReadinessService::matchesIssuer($issuer, $certificate)
                ? $statusService->forCertificate($certificate)
                : ['ready'=>false, 'code'=>'issuer_mismatch', 'label'=>app_lang('csd_wrong_issuer')];
            if ($this->allowed(true) && !in_array($certificate->status, ['inactive', 'revoked_internal'], true)) {
                if (in_array($operational['code'], ['private_files_unavailable', 'certificate_expired'], true)) {
                    $actions = modal_anchor(get_uri('fiscal/certificates/form'), '<i data-feather="upload" class="icon-16"></i>', [
                        'title' => $operational['code'] === 'private_files_unavailable' ? app_lang('reload_csd') : app_lang('upload_csd'),
                        'data-post-issuer_profile_id' => $issuerId,
                    ]);
                } else {
                    $actions = modal_anchor(
                        get_uri('fiscal/certificates/secret/form'),
                        '<i data-feather="key" class="icon-16"></i>',
                        [
                            'title' => $operational['ready']
                                ? app_lang('update_csd_password')
                                : app_lang('configure_csd_password'),
                            'data-post-certificate_id' => $certificate->id,
                        ]
                    );
                }
                if ($operational['ready'] && !$certificate->is_default && $certificate->status === 'valid') {
                    $actions .= js_anchor(app_lang('csd_make_default'), [
                        'data-action-url'=>get_uri('fiscal/certificates/prefer'),
                        'data-post-id'=>$certificate->id, 'data-post-issuer_id'=>$issuerId,
                        'data-act'=>'ajax-request', 'data-reload-on-success'=>'1',
                    ]);
                }
                $actions .= js_anchor('<i data-feather="x" class="icon-16"></i>', [
                    'title' => app_lang('deactivate'), 'class' => 'delete',
                    'data-action-url' => get_uri('fiscal/certificates/deactivate'),
                    'data-post-id' => $certificate->id, 'data-act' => 'ajax-request',
                    'data-reload-on-success' => '1',
                ]);
            }
            $rows[] = [
                htmlspecialchars($certificate->certificate_number),
                htmlspecialchars($certificate->certificate_rfc),
                format_to_datetime($certificate->valid_from),
                format_to_datetime($certificate->valid_to),
                app_lang('csd_status_' . $certificate->status),
                app_lang($operational['ready'] ? 'csd_operational_ready' : 'csd_operational_blocked'),
                htmlspecialchars($operational['label']),
                $certificate->is_default ? app_lang('yes') : app_lang('no'),
                $actions,
            ];
        }
        echo json_encode(['data' => $rows]);
    }

    public function form()
    {
        $this->guard(true);
        $issuer = $this->issuer((int) $this->request->getPost('issuer_profile_id'));
        return $this->template->view('fiscal/certificates/modal_form', ['issuer' => $issuer]);
    }

    public function upload(): void
    {
        $this->guard(true);
        $issuerId = (int) $this->request->getPost('issuer_profile_id');
        $this->issuer($issuerId);
        $certificate = $this->request->getFile('certificate_file');
        $key = $this->request->getFile('private_key_file');
        if (!$certificate || !$key || !$certificate->isValid() || !$key->isValid()) {
            echo json_encode(['success' => false, 'message' => app_lang('csd_files_required')]);
            return;
        }
        try {
            $certificateBytes = file_get_contents($certificate->getTempName());
            $keyBytes = file_get_contents($key->getTempName());
            if ($certificateBytes === false || $keyBytes === false) {
                throw new \RuntimeException('No fue posible leer los archivos cargados.');
            }
            $result = (new CsdCertificateService())->import(
                $issuerId, $certificateBytes, $certificate->getClientName(),
                $keyBytes, $key->getClientName(),
                (string) $this->request->getPost('private_key_password'),
                (bool) $this->request->getPost('is_default'),
                (int) $this->login_user->id, true
            );
            $this->refreshIncompleteIssuer($issuerId);
            echo json_encode([
                'success' => true,
                'message' => app_lang(($result['action'] ?? 'created') === 'reconfigured' ? 'csd_reconfigured' : 'csd_uploaded') . ' ' . app_lang('csd_local_validity_notice'),
                'data' => ['id' => $result['certificate']->id, 'status' => $result['status']],
            ]);
        } catch (\Throwable $e) {
            log_message('warning', 'CSD upload rejected for issuer {issuer}: {type}', [
                'issuer' => $issuerId, 'type' => get_class($e),
            ]);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        } finally {
            unset($certificateBytes, $keyBytes);
        }
    }

    public function secret_form()
    {
        $this->guard(true);
        $certificate = $this->certificates->get_one((int) $this->request->getPost('certificate_id'));
        if (!$certificate->id) {
            app_redirect('not_found');
        }
        $this->issuer((int) $certificate->issuer_profile_id);
        $status = (new CsdOperationalStatusService())->forCertificate($certificate);
        return $this->template->view('fiscal/certificates/secret_form', [
            'certificate' => $certificate,
            'csd_status' => $status,
        ]);
    }

    public function configure_secret(): void
    {
        $this->guard(true);
        $certificateId = (int) $this->request->getPost('certificate_id');
        $certificate = $this->certificates->get_one($certificateId);
        if (!$certificate->id) {
            $this->secretResponse([
                'success' => false,
                'code' => 'CSD_CERTIFICATE_NOT_READY',
                'message' => app_lang('csd_certificate_not_ready'),
            ]);
            return;
        }
        $this->issuer((int) $certificate->issuer_profile_id);
        try {
            (new CsdCertificateSecretService())->configure(
                $certificateId,
                (string) $this->request->getPost('private_key_password'),
                (int) $this->login_user->id,
                true
            );
            $this->refreshIncompleteIssuer((int) $certificate->issuer_profile_id);
            $this->secretResponse([
                'success' => true,
                'message' => app_lang('csd_password_configured'),
                'data' => ['certificate_id' => $certificateId, 'status' => 'ready'],
            ]);
        } catch (CsdSecretException $e) {
            log_message('warning', 'CSD secret configuration failed for certificate {id}: {code}', [
                'id' => $certificateId,
                'code' => $e->errorCode,
            ]);
            $this->secretResponse([
                'success' => false,
                'stage' => 'csd',
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'CSD secret configuration failed for certificate {id}: {type}', [
                'id' => $certificateId,
                'type' => get_class($e),
            ]);
            $this->secretResponse([
                'success' => false,
                'stage' => 'csd',
                'code' => 'CSD_SECRET_CONFIGURATION_FAILED',
                'message' => app_lang('csd_password_configuration_failed'),
            ]);
        } finally {
            unset($certificateId);
        }
    }

    /**
     * Return the current CSRF token so an AJAX modal can safely perform another
     * deliberate submission without retaining the CSD password.
     */
    private function secretResponse(array $payload): void
    {
        $payload['csrf'] = [
            'name' => csrf_token(),
            'hash' => csrf_hash(),
        ];

        echo json_encode($payload);
    }

    // Re-evaluate an already submitted issuer after its missing CSD is configured.
    private function refreshIncompleteIssuer(int $issuerId): void
    {
        try {
            $db = db_connect();
            $scope = ['id'=>$issuerId, 'profile_type'=>'issuer', 'status'=>'incomplete'];
            $issuer = $db->table('fiscal_profiles')->where($scope)->get(1)->getRow();
            if (!$issuer) return;
            $readiness = (new \App\Services\Fiscal\IssuerFiscalReadinessService($db))
                ->evaluate($issuerId, (int) $issuer->company_id);
            if ($readiness['is_ready']) {
                $db->table('fiscal_profiles')->where($scope)->update([
                    'status'=>'ready', 'updated_at'=>get_current_utc_time(),
                ]);
            }
        } catch (\Throwable) {
            // The upload has already committed. Never prompt a duplicate upload.
            log_message('warning', 'Issuer readiness refresh failed for {id}', ['id'=>$issuerId]);
        }
    }

    public function prefer(): void
    {
        $this->guard(true);
        $issuerId = (int) $this->request->getPost('issuer_id');
        $id = (int) $this->request->getPost('id');
        $issuer = $this->issuer($issuerId);
        $db = db_connect();
        $ok = false;
        if ($db->transBegin()) {
            try {
                $scope = ['issuer_profile_id'=>$issuerId, 'deleted'=>0];
                $table = 'fiscal_issuer_certificates';
                if (!$db->table($table)->where($scope)->update(['is_default'=>0])) {
                    throw new \RuntimeException();
                }
                $record = $this->certificates->active($id);
                if (!$record || !FiscalCsdReadinessService::matchesIssuer($issuer, $record)
                    || !(new CsdOperationalStatusService())->forCertificate($record)['ready']
                    || !$db->table($table)->where($scope + ['id'=>$id, 'status'=>'valid'])
                        ->update(['is_default'=>1, 'updated_at'=>get_current_utc_time()])
                    || $db->affectedRows() !== 1 || !$db->transStatus() || !$db->transCommit()) {
                    throw new \RuntimeException();
                }
                $ok = true;
            } catch (\Throwable) {
                $db->transRollback();
            }
        }
        echo json_encode(['success'=>$ok, 'message'=>app_lang($ok ? 'record_saved' : 'error_occurred')]);
    }

    public function deactivate(): void
    {
        $this->guard(true);
        $id = (int) $this->request->getPost('id');
        $record = $this->certificates->get_one($id);
        $ok = false;
        if ($record->id) {
            $ok = (bool) $this->certificates->ci_save([
                'status' => 'inactive', 'is_default' => 0, 'updated_at' => get_current_utc_time(),
            ], $id);
        }
        echo json_encode(['success' => $ok, 'message' => $ok ? app_lang('record_saved') : app_lang('error_occurred')]);
    }

    private function issuer(int $id): object
    {
        $issuer = db_connect()->table('fiscal_profiles')->where([
            'id' => $id, 'profile_type' => 'issuer',
        ])->get(1)->getRow();
        if (!$issuer) {
            app_redirect('not_found');
        }
        return $issuer;
    }

    private function allowed(bool $manage): bool
    {
        if ($this->login_user->is_admin) {
            return true;
        }
        $permissions = $this->login_user->permissions;
        if (!is_array($permissions)) {
            $permissions = @unserialize((string) $permissions) ?: [];
        }
        return (bool) get_array_value($permissions, $manage ? 'fiscal_certificates_manage' : 'fiscal_certificates_view');
    }

    private function guard(bool $manage): void
    {
        if (!$this->allowed($manage)) {
            app_redirect('forbidden');
        }
    }
}
