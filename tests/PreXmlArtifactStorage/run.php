<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Services\Fiscal\Cfdi40\CfdiPreXmlArtifactService;

$db = Config\Database::connect([
    'DSN' => '', 'hostname' => '127.0.0.1', 'username' => '', 'password' => '',
    'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => 'qa_prexml_',
    'pConnect' => false, 'DBDebug' => true, 'charset' => 'utf8', 'cacheOn' => false, 'port' => 0,
], false);
$root = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'ikontrol-prexml-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700, true)) { fwrite(STDERR, "Could not create isolated temporary test directory.\n"); exit(2); }
$pass = 0;
$fail = 0;
$check = static function (bool $condition, string $label) use (&$pass, &$fail): void {
    echo ($condition ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
    $condition ? $pass++ : $fail++;
};
$relative = 'fiscal/prexml/' . bin2hex(random_bytes(24)) . '.xml';
$xml = "<?xml version=\"1.0\"?><fixture>pre-xml</fixture>\n";
$hash = hash('sha256', $xml);
$service = new CfdiPreXmlArtifactService($db, $root);

try {
    $service->writePrepared($relative, $xml, $hash);
    $file = $root . DIRECTORY_SEPARATOR . basename($relative);
    $bytes = file_get_contents($file);
    $check($bytes === $xml && hash_equals($hash, hash('sha256', (string) $bytes)), 'Atomic write persists exact XML bytes and SHA-256.');
    $check($service->preparedFileMatches($relative, $hash), 'Stored prepared XML passes its persisted hash check.');

    unlink($file);
    $check($service->preparedFileIsMissing($relative) && !$service->preparedFileMatches($relative, $hash), 'Missing prepared file is distinguished from a valid file.');

    file_put_contents($file, '<tampered/>');
    $check(!$service->preparedFileMatches($relative, $hash) && !$service->preparedFileIsMissing($relative), 'Tampered existing file is rejected and is not classified as recoverable missing data.');

    $mismatch = false;
    try { $service->writePrepared($relative, '<different/>', $hash); } catch (Throwable) { $mismatch = true; }
    $check($mismatch && file_get_contents($file) === '<tampered/>', 'Frozen hash mismatch does not overwrite an existing artifact.');
    $overwrite = false;
    try { $service->writePrepared($relative, $xml, $hash); } catch (Throwable) { $overwrite = true; }
    $check($overwrite && file_get_contents($file) === '<tampered/>', 'Tampered artifact is not overwritten even when replacement bytes match the frozen hash.');

    $badPath = false;
    try { $service->writePrepared('../outside.xml', $xml, $hash); } catch (Throwable) { $badPath = true; }
    $check($badPath, 'Path traversal is rejected before writing.');

    $blockedRoot = $root . DIRECTORY_SEPARATOR . 'not-a-directory';
    file_put_contents($blockedRoot, 'guard');
    $blocked = false;
    try { (new CfdiPreXmlArtifactService($db, $blockedRoot))->writePrepared('fiscal/prexml/' . bin2hex(random_bytes(24)) . '.xml', $xml, $hash); }
    catch (Throwable) { $blocked = true; }
    $check($blocked, 'Storage failure is surfaced before an artifact row can be recorded.');
} catch (Throwable $e) {
    $check(false, 'Unexpected runner error: ' . get_class($e) . ' ' . $e->getMessage());
} finally {
    foreach (glob($root . DIRECTORY_SEPARATOR . '*') ?: [] as $entry) {
        if (is_file($entry)) unlink($entry);
        elseif (is_dir($entry)) { foreach (glob($entry . DIRECTORY_SEPARATOR . '*') ?: [] as $child) if (is_file($child)) unlink($child); rmdir($entry); }
    }
    rmdir($root);
}

echo "PASS=$pass FAIL=$fail" . PHP_EOL;
exit($fail === 0 ? 0 : 1);
