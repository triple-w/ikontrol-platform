<?php
declare(strict_types=1);

namespace App\Services;

use App\Services\Fiscal\FiscalDecimal;
use RuntimeException;

/** Resolves immutable source taxes and the portion still applicable to a REP. */
final class FiscalDocumentHistoricalTaxResolver
{
    public function __construct(private mixed $db = null)
    {
        $this->db ??= db_connect();
    }

    public function resolve(int $documentId): array
    {
        $doc = $this->db->table('fiscal_documents')->where(['id' => $documentId, 'deleted' => 0])->get(1)->getRow();
        if (!$doc) throw new RuntimeException('CFDI histórico no encontrado.');
        $items = $this->db->table('fiscal_document_items')->select('id,tax_object_code')->where('fiscal_document_id', $documentId)->orderBy('line_number')->get()->getResult();
        if (!$items) throw new RuntimeException('El CFDI no conserva conceptos fiscales históricos.');
        $object = '01';
        foreach ($items as $item) if ((string) $item->tax_object_code !== '01') { $object = '02'; break; }
        $rows = $this->db->table('fiscal_document_item_taxes t')->select('t.tax_code,t.tax_type,t.factor_type,t.rate_or_quota,t.taxable_base,t.amount')
            ->join('fiscal_document_items i', 'i.id=t.fiscal_document_item_id')->where('i.fiscal_document_id', $documentId)->orderBy('t.sort_order')->get()->getResultArray();
        $groups = [];
        foreach ($rows as $row) {
            $tax = $this->normalizeTax($row);
            $key = $this->key($tax);
            if (!isset($groups[$key])) $groups[$key] = $tax;
            else {
                $groups[$key]['base'] = FiscalDecimal::add($groups[$key]['base'], $tax['base']);
                $groups[$key]['amount'] = FiscalDecimal::add($groups[$key]['amount'], $tax['amount']);
            }
        }
        if ($object === '02' && !$groups) throw new RuntimeException('No fue posible determinar los impuestos históricos del CFDI.');
        return ['document_id' => $documentId, 'total' => $this->decimal($doc->total), 'currency' => (string) ($doc->currency_code ?? 'MXN'), 'tax_object_code' => $object, 'taxes' => array_values($groups)];
    }

    /** Kept for external documents and compatibility; internal REP uses remainingTaxes(). */
    public function prorate(array $historical, string $paid, string $previous): array
    {
        return $this->prorateTaxes($historical['taxes'], $paid, $previous);
    }

    /** Subtract already stamped REP taxes and stamped, active credit note taxes by SAT tax group. */
    public function remainingForDocument(array $historical, int $documentId): array
    {
        $applied = [];
        $rows = $this->db->table('payment_complement_documents d')
            ->select('d.payment_complement_payment_id,p.payment_complement_id,c.status complement_status,fd.status fiscal_status,fd.cancelled_at')
            ->join('payment_complement_payments p', 'p.id=d.payment_complement_payment_id')
            ->join('payment_complements c', 'c.id=p.payment_complement_id')
            ->join('fiscal_documents fd', 'fd.id=c.fiscal_document_id', 'left')
            ->where(['d.fiscal_document_id' => $documentId, 'd.deleted' => 0, 'p.deleted' => 0, 'c.deleted' => 0, 'c.status' => 'stamped'])
            ->where('fd.status !=', 'cancelled')->where('fd.cancelled_at', null)->get()->getResult();
        foreach ($rows as $row) {
            $snapshot = $this->db->table('payment_complement_fiscal_snapshots')->where('payment_complement_id', (int) $row->payment_complement_id)->orderBy('version', 'DESC')->get(1)->getRow();
            $payload = $snapshot ? json_decode((string) $snapshot->payload_json, true) : null;
            if (!is_array($payload)) throw new RuntimeException('No se puede reconciliar impuestos: un REP anterior no conserva snapshot fiscal.');
            foreach ($payload['payments'] ?? [] as $payment) foreach ($payment['DoctoRelacionado'] ?? [] as $related) {
                if (strtoupper((string) ($related['IdDocumento'] ?? '')) !== strtoupper((string) ($this->sourceUuid($documentId)))) continue;
                foreach (['TrasladosDR' => 'transfer', 'RetencionesDR' => 'withholding'] as $bucket => $type) foreach ($related['ImpuestosDR'][$bucket] ?? [] as $tax) {
                    $applied[] = ['tax_code' => (string) $tax['ImpuestoDR'], 'tax_type' => $type, 'factor_type' => (string) $tax['TipoFactorDR'], 'rate_or_quota' => isset($tax['TasaOCuotaDR']) ? $this->decimal($tax['TasaOCuotaDR']) : null, 'base' => $this->decimal($tax['BaseDR']), 'amount' => $this->decimal($tax['ImporteDR'] ?? '0'), 'exempt' => (string) $tax['TipoFactorDR'] === 'Exento'];
                }
            }
        }

        $credits = $this->db->table('fiscal_credit_notes n')->select('t.tax_code,t.tax_type,t.factor_type,t.rate_or_quota,t.taxable_base,t.amount')
            ->join('fiscal_documents e', 'e.id=n.fiscal_document_id')->join('fiscal_document_items i', 'i.fiscal_document_id=e.id')
            ->join('fiscal_document_item_taxes t', 't.fiscal_document_item_id=i.id')
            ->where(['n.source_fiscal_document_id' => $documentId, 'n.deleted' => 0, 'n.status' => 'stamped'])->where('e.status !=', 'cancelled')->where('e.cancelled_at', null)->get()->getResultArray();
        foreach ($credits as $credit) $applied[] = $this->normalizeTax($credit);
        return $this->subtractTaxes($historical['taxes'], $applied);
    }

    /** @param list<array<string,mixed>> $original @param list<array<string,mixed>> $applied */
    public function subtractTaxes(array $original, array $applied): array
    {
        $remaining = [];
        foreach ($original as $tax) $remaining[$this->key($tax)] = $tax;
        foreach ($applied as $tax) {
            $key = $this->key($tax);
            if (!isset($remaining[$key])) throw new RuntimeException('Los impuestos aplicados no corresponden a los grupos fiscales del CFDI relacionado.');
            foreach (['base', 'amount'] as $field) {
                $value = FiscalDecimal::subtract((string) $remaining[$key][$field], (string) $tax[$field]);
                if (FiscalDecimal::micros($value) < 0) throw new RuntimeException('Los impuestos REP y notas de crédito exceden el saldo fiscal del CFDI relacionado.');
                $remaining[$key][$field] = $value;
            }
        }
        return array_values(array_filter($remaining, static fn(array $tax): bool => FiscalDecimal::micros((string) $tax['base']) > 0 || FiscalDecimal::micros((string) $tax['amount']) > 0));
    }

    public function prorateTaxes(array $taxes, string $paid, string $previous): array
    {
        if (FiscalDecimal::micros($previous) <= 0 || FiscalDecimal::micros($paid) <= 0 || FiscalDecimal::micros($paid) > FiscalDecimal::micros($previous)) throw new RuntimeException('El importe pagado no es válido para prorratear impuestos.');
        $out = [];
        foreach ($taxes as $tax) {
            $tax['base'] = FiscalDecimal::prorate((string) $tax['base'], $paid, $previous);
            $tax['amount'] = !empty($tax['exempt']) ? '0.000000' : FiscalDecimal::prorate((string) $tax['amount'], $paid, $previous);
            $out[] = $tax;
        }
        return $out;
    }

    private function sourceUuid(int $documentId): string
    {
        $row = $this->db->table('fiscal_document_stamps')->select('uuid')->where('fiscal_document_id', $documentId)->get(1)->getRow();
        return (string) ($row->uuid ?? '');
    }

    private function normalizeTax(array $row): array
    {
        return ['tax_code' => (string) $row['tax_code'], 'tax_type' => in_array($row['tax_type'], ['withheld', 'withholding'], true) ? 'withholding' : 'transfer', 'factor_type' => (string) $row['factor_type'], 'rate_or_quota' => $row['rate_or_quota'] === null ? null : $this->decimal($row['rate_or_quota']), 'base' => $this->decimal($row['taxable_base'] ?? $row['base'] ?? '0'), 'amount' => $this->decimal($row['amount'] ?? '0'), 'exempt' => (string) $row['factor_type'] === 'Exento'];
    }

    private function key(array $tax): string { return implode('|', [$tax['tax_code'], $tax['tax_type'], $tax['factor_type'], (string) ($tax['rate_or_quota'] ?? '')]); }
    private function decimal(mixed $value): string { return FiscalDecimal::format(FiscalDecimal::micros((string) $value)); }
}
