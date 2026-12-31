<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Services\Upgrade\FiscalStampTransportEvidenceSchemaUpgrade;
use CodeIgniter\Database\Migration;

/** New-install migration; existing instances use the same directed schema service. */
final class AddCanonicalFiscalStampTransportEvidence extends Migration
{
    public function up(): void
    {
        (new FiscalStampTransportEvidenceSchemaUpgrade($this->db))->apply();
    }

    public function down(): void
    {
        // Transport evidence is retained for auditability.
    }
}
