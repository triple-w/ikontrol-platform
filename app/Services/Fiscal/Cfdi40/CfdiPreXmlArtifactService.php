<?php
declare(strict_types=1);

namespace App\Services\Fiscal\Cfdi40;

use RuntimeException;
use Throwable;

final class CfdiPreXmlArtifactService
{
    private $db;
    private string $dir;

    public function __construct($db = null, ?string $dir = null)
    {
        $this->db = $db ?: db_connect();
        $this->dir = $dir ?: WRITEPATH . 'fiscal/prexml';
    }

    public function generate(int $documentId, int $userId, bool $authorized): array
    {
        if (!$authorized) throw new RuntimeException('No tiene permiso para generar Pre-XML.');
        $model = (new CfdiDraftMapper($this->db))->map($documentId);
        $xml = (new CfdiXmlBuilder())->build($model);
        $semantic = (new CfdiSemanticValidator())->validate($model);
        if (!$semantic['is_valid']) {
            $artifact = $this->storeDiagnosticXml($documentId, $userId, $xml, $semantic);
            $failure = new CfdiSemanticValidationException($semantic);
            $this->recordSemanticFailure($documentId, $userId, $failure->diagnostic() + ['pre_xml_artifact_id' => (int) $artifact->id]);
            throw $failure;
        }

        $hash = hash('sha256', $xml);
        $lock = 'prexml_' . $documentId . '_' . substr($hash, 0, 32);
        if ((int) ($this->db->query('SELECT GET_LOCK(?, 10) acquired', [$lock])->getRow()->acquired ?? 0) !== 1) {
            throw new RuntimeException('La preparación XML ya está en curso. Inténtelo nuevamente.');
        }
        try {
            $identity = ['fiscal_document_id' => $documentId, 'artifact_type' => 'pre_xml', 'builder_version' => CfdiXmlBuilder::VERSION, 'sha256' => $hash];
            $existing = $this->db->table('fiscal_document_artifacts')->where($identity)->get(1)->getRow();
            // A builder release may change its technical version without changing
            // the serialized CFDI. Reuse byte-identical historical artifacts so
            // pending documents do not acquire duplicate rows for the same XML.
            if (!$existing) {
                $existing = $this->db->table('fiscal_document_artifacts')
                    ->where(['fiscal_document_id' => $documentId, 'artifact_type' => 'pre_xml', 'sha256' => $hash])
                    ->orderBy('id', 'DESC')->get(1)->getRow();
            }
            $xsd = (new CfdiXsdValidator())->validate($xml);
            $validation = ['semantic' => $semantic, 'xsd' => $xsd,
                'full_cfdi_validation' => ['is_valid' => false, 'reason' => 'Pendiente de certificado y sello.']];
            $fileWasValid = $existing ? $this->artifactFileIsValid($existing, $xml) : false;
            if ($existing && $fileWasValid) {
                if ($xsd['status'] === 'invalid') {
                    $this->refreshValidation($existing, $validation, $xsd, false, $documentId, $userId);
                    log_message('error', 'CFDI Pre-XML content failed XSD validation {diagnostic}', ['diagnostic' => json_encode([
                        'stage' => 'pre_xml_local_xsd', 'document_id' => $documentId, 'artifact_id' => (int) $existing->id,
                        'schema_used' => $xsd['schema_used'] ?? null, 'schema_sha256' => $xsd['schema_sha256'] ?? null,
                        'errors' => $xsd['errors'] ?? [],
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                    throw new RuntimeException('El Pre-XML contiene errores de estructura CFDI.');
                }
                $canActivate = $xsd['status'] !== 'invalid';
                $this->refreshValidation($existing, $validation, $xsd, $canActivate, $documentId, $userId);
                return ['artifact' => $this->artifact((int) $existing->id), 'xml' => $xml, 'semantic' => $semantic,
                    'xsd' => $xsd, 'action' => $existing->validation_status === 'invalid' ? 'revalidated' : 'existing'];
            }

            $relative = $existing && preg_match('#^fiscal/prexml/[a-f0-9]{48}\.xml$#', (string) $existing->storage_path)
                ? (string) $existing->storage_path : 'fiscal/prexml/' . bin2hex(random_bytes(24)) . '.xml';
            $this->writeAtomically($relative, $xml);

            $this->db->transBegin();
            try {
                $now = get_current_utc_time();
                if ($xsd['status'] !== 'invalid') {
                    $this->db->table('fiscal_document_artifacts')->where(['fiscal_document_id' => $documentId, 'artifact_type' => 'pre_xml'])
                        ->where('id !=', (int) ($existing->id ?? 0))->where('superseded_at', null)->update(['superseded_at' => $now]);
                }
                $data = ['storage_path' => $relative, 'byte_size' => strlen($xml), 'schema_version' => CfdiXmlBuilder::SCHEMA_VERSION,
                    'schema_sha256' => $xsd['schema_sha256'], 'validation_status' => $xsd['status'],
                    'validation_payload' => json_encode($validation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'superseded_at' => $xsd['status'] === 'invalid' ? ($existing->superseded_at ?? $now) : null];
                if ($existing) {
                    $this->db->table('fiscal_document_artifacts')->where('id', (int) $existing->id)->update($data);
                    $id = (int) $existing->id;
                    $action = $fileWasValid ? 'reactivated' : 'repaired';
                } else {
                    $data += $identity + ['schema_version' => CfdiXmlBuilder::SCHEMA_VERSION, 'created_by' => $userId, 'created_at' => $now];
                    $this->db->table('fiscal_document_artifacts')->insert($data);
                    $id = (int) $this->db->insertID();
                    $action = 'created';
                }
                $this->audit($documentId, $userId, 'pre_xml_' . $action, $hash, CfdiXmlBuilder::VERSION, $xsd['status'], $id);
                if (!$this->db->transStatus()) throw new RuntimeException('No fue posible registrar el Pre-XML.');
                $this->db->transCommit();
                if ($xsd['status'] === 'invalid') {
                    $this->logXsdContentFailure($documentId, $id, $xsd);
                    throw new RuntimeException('El Pre-XML contiene errores de estructura CFDI.');
                }
                return ['artifact' => $this->artifact($id), 'xml' => $xml, 'semantic' => $semantic, 'xsd' => $xsd, 'action' => $action];
            } catch (Throwable $e) {
                $this->db->transRollback();
                throw $e;
            }
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    public function read(int $artifactId, bool $authorized): array
    {
        if (!$authorized) throw new RuntimeException('No tiene permiso para ver Pre-XML.');
        $artifact = $this->db->table('fiscal_document_artifacts')->where(['id' => $artifactId, 'artifact_type' => 'pre_xml', 'superseded_at' => null])->get(1)->getRow();
        if (!$artifact) throw new RuntimeException('El Pre-XML vigente no existe.');
        $path = $this->safePath((string) $artifact->storage_path);
        $xml = file_get_contents($path);
        if ($xml === false || !hash_equals((string) $artifact->sha256, hash('sha256', $xml))) throw new RuntimeException('El artefacto no supera la verificación de integridad.');
        return ['artifact' => $artifact, 'xml' => $xml, 'validation' => json_decode((string) $artifact->validation_payload, true)];
    }

    /** Persist a pre-XML under the same private-path and atomic-write rules used by invoice preparation. */
    public function writePrepared(string $relative, string $xml, string $expectedSha256): void
    {
        if (!hash_equals($expectedSha256, hash('sha256', $xml))) {
            throw new RuntimeException('El Pre-XML no coincide con su hash congelado.');
        }
        if (!preg_match('#^fiscal/prexml/([a-f0-9]{48}\.xml)$#', $relative, $match)) {
            throw new RuntimeException('Ruta de Pre-XML inválida.');
        }
        $this->ensurePrivateDir();
        $target = $this->dir . DIRECTORY_SEPARATOR . $match[1];
        $targetExisted = is_file($target);
        if ($targetExisted) {
            $existing = file_get_contents($target);
            if ($existing !== false && hash_equals($expectedSha256, hash('sha256', $existing)) && hash_equals($xml, $existing)) return;
            throw new RuntimeException('El Pre-XML existente no coincide y no se sobrescribirá.');
        }
        $temporary = $target . '.tmp.' . bin2hex(random_bytes(6));
        try {
            $written = @file_put_contents($temporary, $xml, LOCK_EX);
            if ($written !== strlen($xml) || !hash_equals($expectedSha256, @hash_file('sha256', $temporary) ?: '') || !@rename($temporary, $target)) {
                throw new RuntimeException('No fue posible almacenar y verificar el Pre-XML de forma atómica.');
            }
            $bytes = @file_get_contents($target);
            if ($bytes === false || strlen($bytes) !== strlen($xml) || !hash_equals($expectedSha256, hash('sha256', $bytes))) {
                throw new RuntimeException('El Pre-XML guardado no supera la verificación de integridad.');
            }
        } catch (Throwable $e) {
            if (is_file($temporary)) @unlink($temporary);
            if (!$targetExisted && is_file($target)) @unlink($target);
            throw $e;
        }
    }

    public function preparedFileMatches(string $relative, string $expectedSha256): bool
    {
        try {
            $bytes = file_get_contents($this->safePath($relative));
            return $bytes !== false && hash_equals($expectedSha256, hash('sha256', $bytes));
        } catch (Throwable) {
            return false;
        }
    }

    public function preparedFileIsMissing(string $relative): bool
    {
        if (!preg_match('#^fiscal/prexml/([a-f0-9]{48}\.xml)$#', $relative, $match)) return false;
        $path = $this->dir . DIRECTORY_SEPARATOR . $match[1];
        return !file_exists($path) && !is_link($path);
    }

    private function artifact(int $id): object { return $this->db->table('fiscal_document_artifacts')->where('id', $id)->get(1)->getRow(); }
    private function artifactFileIsValid(object $artifact, string $xml): bool
    {
        try { $path = $this->safePath((string) $artifact->storage_path); $bytes = file_get_contents($path); return $bytes !== false && hash_equals((string) $artifact->sha256, hash('sha256', $bytes)) && hash_equals($xml, $bytes); }
        catch (Throwable) { return false; }
    }
    private function refreshValidation(object $artifact, array $validation, array $xsd, bool $mayReactivate, int $documentId, int $userId): void
    {
        $this->db->transBegin();
        try {
            $now = get_current_utc_time();
            if ($mayReactivate) {
                $this->db->table('fiscal_document_artifacts')->where(['fiscal_document_id' => $documentId, 'artifact_type' => 'pre_xml'])
                    ->where('id !=', (int) $artifact->id)->where('superseded_at', null)->update(['superseded_at' => $now]);
            }
            $this->db->table('fiscal_document_artifacts')->where('id', (int) $artifact->id)->update([
                'validation_status' => $xsd['status'], 'schema_sha256' => $xsd['schema_sha256'],
                'validation_payload' => json_encode($validation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'superseded_at' => $mayReactivate ? null : $artifact->superseded_at,
            ]);
            $this->audit($documentId, $userId, 'pre_xml_revalidated', (string) $artifact->sha256, CfdiXmlBuilder::VERSION, $xsd['status'], (int) $artifact->id);
            if (!$this->db->transStatus()) throw new RuntimeException('No fue posible registrar la revalidación del Pre-XML.');
            $this->db->transCommit();
        } catch (Throwable $e) { $this->db->transRollback(); throw $e; }
    }
    private function logXsdContentFailure(int $documentId, int $artifactId, array $xsd): void
    {
        log_message('error', 'CFDI Pre-XML content failed XSD validation {diagnostic}', ['diagnostic' => json_encode([
            'stage' => 'pre_xml_local_xsd', 'document_id' => $documentId, 'artifact_id' => $artifactId,
            'schema_used' => $xsd['schema_used'] ?? null, 'schema_sha256' => $xsd['schema_sha256'] ?? null,
            'errors' => $xsd['errors'] ?? [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }
    private function writeAtomically(string $relative, string $xml): void
    {
        $name = basename($relative); $this->ensurePrivateDir();
        $target = $this->dir . DIRECTORY_SEPARATOR . $name; $tmp = $target . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, $xml, LOCK_EX) === false || !rename($tmp, $target)) { @unlink($tmp); throw new RuntimeException('No fue posible almacenar el Pre-XML de forma atómica.'); }
    }
    private function ensurePrivateDir(): void { if (!is_dir($this->dir) && !@mkdir($this->dir, 0770, true) && !is_dir($this->dir)) throw new RuntimeException('No fue posible crear el almacenamiento privado.'); }
    private function safePath(string $relative): string
    {
        if (!preg_match('#^fiscal/prexml/([a-f0-9]{48}\.xml)$#', $relative, $match)) throw new RuntimeException('Ruta de artefacto inválida.');
        $base = realpath($this->dir); $path = realpath($this->dir . DIRECTORY_SEPARATOR . $match[1]);
        if (!$base || !$path || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)) throw new RuntimeException('Acceso de almacenamiento denegado.');
        return $path;
    }
    private function storeDiagnosticXml(int $documentId, int $userId, string $xml, array $semantic): object
    {
        $hash = hash('sha256', $xml);
        $lock = 'prexml_' . $documentId . '_' . substr($hash, 0, 32);
        if ((int) ($this->db->query('SELECT GET_LOCK(?, 10) acquired', [$lock])->getRow()->acquired ?? 0) !== 1) {
            throw new RuntimeException('La preparación XML ya está en curso. Inténtelo nuevamente.');
        }
        $relative = null;
        try {
            $identity = ['fiscal_document_id' => $documentId, 'artifact_type' => 'pre_xml', 'builder_version' => CfdiXmlBuilder::VERSION, 'sha256' => $hash];
            $existing = $this->db->table('fiscal_document_artifacts')->where($identity)->get(1)->getRow();
            if (!$existing) {
                $existing = $this->db->table('fiscal_document_artifacts')
                    ->where(['fiscal_document_id' => $documentId, 'artifact_type' => 'pre_xml', 'sha256' => $hash])
                    ->orderBy('id', 'DESC')->get(1)->getRow();
            }
            if ($existing) return $existing;
            $relative = 'fiscal/prexml/' . bin2hex(random_bytes(24)) . '.xml';
            $this->writeAtomically($relative, $xml);
            $data = $identity + ['storage_path' => $relative, 'byte_size' => strlen($xml), 'schema_version' => CfdiXmlBuilder::SCHEMA_VERSION,
                'schema_sha256' => null, 'validation_status' => 'semantic_error', 'validation_payload' => json_encode(['semantic' => $semantic, 'diagnostic_only' => true], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_by' => $userId, 'created_at' => get_current_utc_time()];
            $this->db->transBegin();
            try {
                $this->db->table('fiscal_document_artifacts')->insert($data);
                $data['id'] = (int) $this->db->insertID();
                $this->audit($documentId, $userId, 'pre_xml_diagnostic_stored', $hash, CfdiXmlBuilder::VERSION, 'semantic_error', (int) $data['id']);
                if (!$this->db->transStatus()) throw new RuntimeException('No fue posible registrar el Pre-XML diagnóstico.');
                $this->db->transCommit();
                return (object) $data;
            } catch (Throwable $e) {
                $this->db->transRollback();
                throw $e;
            }
        } catch (Throwable $e) {
            if ($relative !== null) {
                try { @unlink($this->safePath($relative)); } catch (Throwable) {}
            }
            throw $e;
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }
    private function recordSemanticFailure(int $documentId, int $userId, array $diagnostic): void
    {
        try {
            $doc = $this->db->table('fiscal_documents')->select('invoice_id,source_draft_id')->where('id', $documentId)->get(1)->getRow();
            $draftId = (int) ($doc->source_draft_id ?? 0);
            $saleIds = array_map('intval', array_column($this->db->table('fiscal_document_sales')->select('sale_id')->where('fiscal_document_id', $documentId)->get()->getResultArray(), 'sale_id'));
            if (!$saleIds && $draftId) $saleIds = array_map('intval', array_column($this->db->table('fiscal_draft_sales')->select('sale_id')->where('fiscal_draft_id', $draftId)->get()->getResultArray(), 'sale_id'));
            if (!$saleIds && !empty($doc->invoice_id)) $saleIds = [(int) $doc->invoice_id];
            $detail = ['draft_id' => $draftId ?: null, 'fiscal_document_id' => $documentId, 'sale_id' => $saleIds[0] ?? null, 'sale_ids' => $saleIds] + $diagnostic;
            log_message('error', 'CFDI_SEMANTIC_VALIDATION_FAILURE {detail}', ['detail' => json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            $this->audit($documentId, $userId, 'pre_xml_error', $detail['sha256'] ?? null, CfdiXmlBuilder::VERSION, 'semantic_error', null);
        } catch (Throwable $e) { log_message('error', 'CFDI semantic validation diagnostic persistence failed for document {document}: {type}', ['document' => $documentId, 'type' => get_class($e)]); }
    }
    private function audit(int $documentId, int $userId, string $action, ?string $hash, string $version, string $status, ?int $artifactId): void
    {
        $doc = $this->db->table('fiscal_documents')->where('id', $documentId)->get(1)->getRow();
        $this->db->table('fiscal_document_audit')->insert(['fiscal_document_id' => $documentId, 'invoice_id' => $doc->invoice_id ?? null, 'user_id' => $userId, 'action' => $action,
            'reason' => json_encode(['artifact_id' => $artifactId, 'sha256' => $hash, 'builder_version' => $version, 'status' => $status], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'new_hash' => $hash, 'created_at' => get_current_utc_time()]);
    }
}
