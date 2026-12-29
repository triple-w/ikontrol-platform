<?php
declare(strict_types=1);

namespace App\Services\Fiscal\Cfdi40;

use DOMDocument;
use RuntimeException;

final class CfdiXsdValidator
{
    private string $root;

    public function __construct(?string $root = null) { $this->root = $root ?: ROOTPATH . 'resources/fiscal/sat/cfdi40'; }

    public function schemaHash(): string
    {
        $path = $this->path('cfdv40.xsd');
        return hash_file('sha256', $path) ?: '';
    }

    public function validate(string $xml): array
    {
        $isPayments = str_contains($xml, 'http://www.sat.gob.mx/Pagos20');
        $schema = $this->root . DIRECTORY_SEPARATOR . 'cfdv40.xsd';
        $catalog = $this->root . DIRECTORY_SEPARATOR . 'catCFDI.xsd';
        $types = $this->root . DIRECTORY_SEPARATOR . 'tdCFDI.xsd';
        $dependencies = [
            'cfdv40.xsd' => $schema, 'catCFDI.xsd' => $catalog, 'tdCFDI.xsd' => $types,
        ];
        $payments = ROOTPATH . 'resources/fiscal/sat/pagos20/Pagos20.xsd';
        $paymentCatalog = ROOTPATH . 'resources/fiscal/sat/pagos20/catPagos.xsd';
        $composite = ROOTPATH . 'resources/fiscal/sat/pagos20/cfdi40-pagos20.xsd';
        if ($isPayments) $dependencies += ['Pagos20.xsd' => $payments, 'catPagos.xsd' => $paymentCatalog, 'cfdi40-pagos20.xsd' => $composite];
        $missing = [];
        foreach ($dependencies as $name => $path) if (!is_file($path)) $missing[$name] = $path;
        if ($missing) return $this->unavailable($isPayments ? $composite : $schema, $missing);

        $validationSchema = $isPayments ? $composite : $schema;
        $map = [
            'http://www.sat.gob.mx/sitio_internet/cfd/4/cfdv40.xsd' => $schema,
            'http://www.sat.gob.mx/sitio_internet/cfd/catalogos/catCFDI.xsd' => $catalog,
            'http://www.sat.gob.mx/sitio_internet/cfd/tipoDatos/tdCFDI/tdCFDI.xsd' => $types,
        ];
        if ($isPayments) $map += [
            'http://www.sat.gob.mx/sitio_internet/cfd/Pagos/Pagos20.xsd' => $payments,
            'http://www.sat.gob.mx/sitio_internet/cfd/catalogos/Pagos/catPagos.xsd' => $paymentCatalog,
        ];
        $allowed = array_values($dependencies);
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $oldLoader = libxml_set_external_entity_loader(static function ($public, $system, $context) use ($map, $allowed) {
            if (isset($map[$system])) return fopen($map[$system], 'rb');
            $candidate = str_starts_with((string) $system, 'file://') ? urldecode(substr((string) $system, 7)) : (string) $system;
            foreach ($allowed as $path) if (str_replace('\\', '/', $candidate) === str_replace('\\', '/', $path)) return fopen($path, 'rb');
            return null;
        });
        try {
            $dom = new DOMDocument();
            $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
            $valid = $loaded && @$dom->schemaValidate($validationSchema);
            $errors = [];
            foreach (libxml_get_errors() as $error) $errors[] = [
                'level' => $error->level, 'code' => $error->code, 'line' => $error->line,
                'column' => $error->column, 'message' => trim($error->message),
            ];
            $signaturePending = !$valid && $errors !== [];
            foreach ($errors as $error) if (!preg_match('/(Sello|NoCertificado|Certificado).*required/i', $error['message'])) { $signaturePending = false; break; }
            return ['is_valid' => $valid, 'status' => $valid ? 'valid' : ($signaturePending ? 'schema_pending_signature' : 'invalid'),
                'errors' => $errors, 'schema_version' => 'CFDI 4.0', 'schema_used' => $validationSchema,
                'dependencies' => array_keys($dependencies), 'schema_sha256' => is_file($validationSchema) ? (hash_file('sha256', $validationSchema) ?: '') : ''];
        } finally {
            libxml_set_external_entity_loader(is_callable($oldLoader) ? $oldLoader : null);
            libxml_clear_errors(); libxml_use_internal_errors($previous);
        }
    }

    private function unavailable(string $schema, array $missing): array
    {
        return ['is_valid' => false, 'status' => 'schema_unavailable', 'errors' => array_map(static fn(string $name, string $path): array => [
            'level' => LIBXML_ERR_FATAL, 'code' => 0, 'line' => 0, 'column' => 0,
            'message' => 'Dependencia XSD local no disponible: ' . $name . ' (' . $path . ')',
        ], array_keys($missing), array_values($missing)), 'schema_version' => 'CFDI 4.0', 'schema_used' => $schema,
            'dependencies' => [], 'missing_dependencies' => array_keys($missing), 'schema_sha256' => ''];
    }

    private function path(string $file): string
    {
        if (!in_array($file, ['cfdv40.xsd', 'catCFDI.xsd', 'tdCFDI.xsd'], true)) throw new RuntimeException('Recurso XSD no permitido.');
        $path = $this->root . DIRECTORY_SEPARATOR . $file;
        if (!is_file($path)) throw new RuntimeException('El recurso XSD local no está disponible: ' . $path);
        return $path;
    }
}
