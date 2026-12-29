<?php

declare(strict_types=1);

namespace App\Services\Fiscal;

use RuntimeException;

final class FiscalPreviewModeGuard
{
    public function __construct(private mixed $db = null)
    {
    }

    public function isPreview(): bool
    {
        // Runtime policy is explicit. A database name must never silently override
        // the active integration environment (this database is now canonical dev).
        return (bool) config('Fiscal')->previewMode;
    }

    public function assertStampingAllowed(): void
    {
        $fiscal = config('Fiscal');
        if ($this->isPreview() || ! $fiscal->stampingEnabled) {
            throw new RuntimeException('AMBIENTE DE VISTA PREVIA — TIMBRADO FISCAL DESHABILITADO');
        }

        // Global onboarding is an informational checklist. The selected fiscal
        // document has already passed its own issuer, CSD, receiver, series,
        // concept, tax and document-type preflight before reaching the PAC.
    }

    public function assertCancellationAllowed(): void
    {
        $fiscal = config('Fiscal');
        if ($this->isPreview() || ! $fiscal->stampingEnabled) {
            throw new RuntimeException('AMBIENTE DE VISTA PREVIA — CANCELACIÓN FISCAL DESHABILITADA');
        }

        // Cancellation uses the immutable evidence of one stamped document.
        // Issuance onboarding for other clients, products or mappings is not
        // an authorization requirement for cancelling that document.
    }
}
