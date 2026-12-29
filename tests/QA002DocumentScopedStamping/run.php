<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$guard = file_get_contents($root . '/app/Services/Fiscal/FiscalPreviewModeGuard.php');
$stamping = file_get_contents($root . '/app/Services/Fiscal/Pac/FiscalStampingService.php');
$draftPreflight = file_get_contents($root . '/app/Services/Fiscal/FiscalDraftStampingPreflightService.php');
$review = file_get_contents($root . '/app/Views/fiscal/drafts/review.php');

$checks = [
    'La guarda de timbrado no consulta readiness global' => !str_contains($guard, 'FiscalUnifiedOnboardingService'),
    'El timbrado de borrador conserva el preflight específico de venta' => str_contains($stamping, 'requireReadyForSaleFlow'),
    'El preflight de borrador valida snapshots, asignaciones y políticas fiscales específicas' => str_contains($draftPreflight, 'getCompleteFiscalSnapshot') && str_contains($draftPreflight, 'CfdiPaymentRuleService') && str_contains($draftPreflight, 'FiscalIssueDatePolicy'),
    'La confirmación muestra valores fiscales sincronizados con el formulario' => str_contains($review, 'fiscal-confirmation-method-form') && str_contains($review, 'fiscal-confirmation-use') && str_contains($review, 'fiscalCurrentSummary'),
];

$failed = 0;
foreach ($checks as $label => $passed) {
    echo ($passed ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
    $failed += $passed ? 0 : 1;
}
echo 'passed=' . (count($checks) - $failed) . ', failed=' . $failed . PHP_EOL;
exit($failed ? 1 : 0);
