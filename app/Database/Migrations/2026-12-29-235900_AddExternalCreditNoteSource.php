<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Services\Upgrade\ExternalCreditNoteSourceSchemaUpgrade;
use CodeIgniter\Database\Migration;

/** New-install migration; existing instances use the same directed upgrade service. */
final class AddExternalCreditNoteSource extends Migration
{
    public function up(): void
    {
        (new ExternalCreditNoteSourceSchemaUpgrade($this->db))->apply();
    }

    public function down(): void
    {
        // Fiscal source snapshots and relationships are retained as evidence.
    }
}
