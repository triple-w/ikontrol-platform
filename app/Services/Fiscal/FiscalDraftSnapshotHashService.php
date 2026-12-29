<?php
declare(strict_types=1);

namespace App\Services\Fiscal;

final class FiscalDraftSnapshotHashService
{
    private const OMIT = [
        'id'=>true, 'fiscal_document_id'=>true, 'fiscal_draft_id'=>true,
        'fiscal_draft_item_id'=>true, 'fiscal_payload'=>true, 'fiscal_snapshot'=>true,
        'source_snapshot_hash'=>true, 'status'=>true, 'allocation_status'=>true,
        'requires_snapshot_refresh'=>true, 'validation'=>true,
        // The series snapshot is a full row. Reserving a folio advances this
        // pointer, which must not change the fiscal identity being stamped.
        'current_folio'=>true,
        'created_by'=>true, 'updated_by'=>true,
    ];

    public function hash(array $snapshot): string
    {
        $canonical = $this->canonicalize($snapshot, false);
        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** Matches snapshots written by the previous algorithm without changing their persisted hash. */
    public function matchesStored(string $storedHash, array $snapshot): bool
    {
        if ($storedHash === '') return false;
        $current = $this->hash($snapshot);
        if (hash_equals($storedHash, $current)) return true;
        $legacy = $this->legacyHash($snapshot);
        return hash_equals($storedHash, $legacy);
    }

    public function legacyHash(array $snapshot): string
    {
        return hash('sha256', json_encode($this->canonicalize($snapshot, true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function canonicalize(array $value, bool $legacy = false): array
    {
        $result = [];
        foreach ($value as $key => $entry) {
            if (is_string($key) && ($this->omit($key, $legacy))) continue;
            if (is_array($entry)) $result[$key] = $this->canonicalize($entry, $legacy);
            elseif (!$legacy && is_string($key) && in_array($key, ['tax_residency_country', 'fiscal_residence_country_code'], true) && is_string($entry) && trim($entry) !== '') {
                try { $result[$key] = (new FiscalCountryCodeResolver())->normalize($entry); }
                catch (\RuntimeException) { $result[$key] = $entry; }
            } else $result[$key] = $entry;
        }
        if (!array_is_list($result)) ksort($result, SORT_STRING);
        return $result;
    }

    private function omit(string $key, bool $legacy): bool
    {
        return (isset(self::OMIT[$key]) && !($legacy && $key === 'current_folio')) || str_ends_with($key, '_at') || str_ends_with($key, '_by');
    }
}
