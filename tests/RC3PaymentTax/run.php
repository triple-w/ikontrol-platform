<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/Services/Fiscal/FiscalDecimal.php';
require dirname(__DIR__, 2) . '/app/Services/PaymentComplementCfdiMaterializer.php';
require dirname(__DIR__, 2) . '/app/Services/FiscalDocumentHistoricalTaxResolver.php';

use App\Services\FiscalDocumentHistoricalTaxResolver;
use App\Services\PaymentComplementCfdiMaterializer;

$resolver = new FiscalDocumentHistoricalTaxResolver(new stdClass());
$passes = 0;
$assert = static function (bool $condition, string $message) use (&$passes): void {
    if (!$condition) throw new RuntimeException('[FAIL] ' . $message);
    $passes++;
    echo '[PASS] ' . $message . PHP_EOL;
};
$group = static fn(string $base, string $amount, string $rate = '0.160000'): array => [
    'tax_code' => '002', 'tax_type' => 'transfer', 'factor_type' => 'Tasa', 'rate_or_quota' => $rate,
    'base' => $base, 'amount' => $amount, 'exempt' => false,
];
$source = [$group('1000.000000', '160.000000')];

$single = $resolver->prorateTaxes($source, '1160.000000', '1160.000000');
$assert($single[0]['base'] === '1000.000000' && $single[0]['amount'] === '160.000000', 'Caso A: un pago de 1160 utiliza base 1000 e IVA 160.');

$first = $resolver->prorateTaxes($source, '580.000000', '1160.000000');
$remaining = $resolver->subtractTaxes($source, $first);
$second = $resolver->prorateTaxes($remaining, '580.000000', '580.000000');
$assert($first[0]['base'] === '500.000000' && $first[0]['amount'] === '80.000000' && $second[0]['base'] === '500.000000' && $second[0]['amount'] === '80.000000', 'Caso B: dos pagos de 580 distribuyen base 500 e IVA 80 por parcialidad.');

$credit = [$group('100.000000', '16.000000')];
$remainingAfterCredit = $resolver->subtractTaxes($resolver->subtractTaxes($source, $first), $credit);
$secondAfterCredit = $resolver->prorateTaxes($remainingAfterCredit, '464.000000', '464.000000');
$assert($first[0]['base'] === '500.000000' && $first[0]['amount'] === '80.000000' && $secondAfterCredit[0]['base'] === '400.000000' && $secondAfterCredit[0]['amount'] === '64.000000', 'Caso C: REP1 y nota autorizada se restan antes de REP2.');

$multiSource = [$group('333.333333', '53.333333'), $group('666.666667', '53.333333', '0.080000')];
$multiFirst = $resolver->prorateTaxes($multiSource, '500.000000', '1160.000000');
$multiRemain = $resolver->subtractTaxes($multiSource, $multiFirst);
$multiLast = $resolver->prorateTaxes($multiRemain, '660.000000', '660.000000');
$baseTotal = array_sum(array_map(static fn(array $tax): int => App\Services\Fiscal\FiscalDecimal::micros($tax['base']), $multiFirst)) + array_sum(array_map(static fn(array $tax): int => App\Services\Fiscal\FiscalDecimal::micros($tax['base']), $multiLast));
$assert($baseTotal === 1000000000 && count($multiLast) === 2 && $multiLast[0]['base'] === '189.655172', 'Caso D: dos tasas y bases fraccionarias conservan el total fiscal sin excederlo.');

$xml = (new PaymentComplementCfdiMaterializer())->materialize([
    'issue_date' => '2026-12-29T12:00:00',
    'issuer' => ['rfc'=>'AAA010101AAA','legal_name'=>'EMISOR','tax_regime_code'=>'601','expedition_postal_code'=>'06000'],
    'receiver' => ['rfc'=>'BBB010101BBB','legal_name'=>'RECEPTOR','tax_regime_code'=>'601','fiscal_postal_code'=>'06000','cfdi_use_code'=>'CP01'],
    'payments' => [[
        'FechaPago' => '2026-12-29T12:00:00', 'FormaDePagoP' => '03', 'MonedaP' => 'MXN', 'Monto' => '464.000000',
        'DoctoRelacionado' => [[
            'IdDocumento' => '12345678-1234-4234-8234-123456789012', 'MonedaDR' => 'MXN', 'EquivalenciaDR' => '1.0000000000',
            'MetodoDePagoDR' => 'PPD', 'ObjetoImpDR' => '02', 'NumParcialidad' => 2, 'ImpSaldoAnt' => '464.000000',
            'ImpPagado' => '464.000000', 'ImpSaldoInsoluto' => '0.000000',
            'ImpuestosDR' => ['TrasladosDR' => [[
                'BaseDR' => $secondAfterCredit[0]['base'], 'ImpuestoDR' => '002', 'TipoFactorDR' => 'Tasa',
                'TasaOCuotaDR' => '0.160000', 'ImporteDR' => $secondAfterCredit[0]['amount'],
            ]], 'RetencionesDR' => []],
        ]],
    ]],
    'totals' => ['MontoTotalPagos'=>'464.000000','TrasladosP'=>['iva16'=>['BaseP'=>'400.000000','ImporteP'=>'64.000000','ImpuestoP'=>'002','TipoFactorP'=>'Tasa','TasaOCuotaP'=>'0.160000']],'RetencionesP'=>[]],
    'sat_totals' => ['MontoTotalPagos'=>'464.00','TotalTrasladosBaseIVA16'=>'400.00','TotalTrasladosImpuestoIVA16'=>'64.00'],
]);
$assert(str_contains($xml, 'BaseDR="400.00"') && str_contains($xml, 'ImporteDR="64.00"') && str_contains($xml, 'BaseP="400.00"'), 'El XML materializado usa la misma base e impuesto reconciliados para DR y P.');

echo "TOTAL PASS={$passes} FAIL=0" . PHP_EOL;
