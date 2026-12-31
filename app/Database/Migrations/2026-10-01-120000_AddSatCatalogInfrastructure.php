<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Services\Fiscal\SatCatalogInfrastructureService;
use CodeIgniter\Database\Migration;

/** New-install migration; the directed upgrade reuses the service implementation. */
final class AddSatCatalogInfrastructure extends Migration
{
    public function up(): void
    {
        (new SatCatalogInfrastructureService($this->db))->apply();
    }

    public function down(): void
    {
        // Catalog metadata and normalized values protect installed history.
    }
}
