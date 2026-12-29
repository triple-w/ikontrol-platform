<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

final class RC5DiagnosticProbe extends App\Controllers\Payment_complements
{
    public array $logged = [];
    public int $writeAttempts = 0;
    public bool $throwWrite = false;
    public bool $forceNull = false;
    public bool $throwSanitize = false;
    public bool $warnSanitize = false;

    protected function sanitizeContextFailureMessage(string $raw): ?string
    {
        if ($this->warnSanitize) trigger_error('SECRET_SANITIZER_WARNING', E_USER_WARNING);
        if ($this->throwSanitize) throw new RuntimeException('SECRET_SANITIZER_EXCEPTION');
        if ($this->forceNull) return null;
        return parent::sanitizeContextFailureMessage($raw);
    }

    protected function writeContextFailureLog(array $context): void
    {
        $this->writeAttempts++;
        if ($this->throwWrite) throw new RuntimeException('SECRET_LOG_WRITE_FAILURE');
        $this->logged[] = $context;
    }
}

$executed = 0;
$passed = 0;
$failed = 0;
$check = static function (bool $condition, string $label) use (&$executed, &$passed, &$failed): void {
    $executed++;
    if ($condition) {
        $passed++;
        echo '[PASS] ' . $label . PHP_EOL;
        return;
    }
    $failed++;
    echo '[FAIL] ' . $label . PHP_EOL;
};

$probe = null;
try {
    $reflection = new ReflectionClass(RC5DiagnosticProbe::class);
    $probe = $reflection->newInstanceWithoutConstructor();
    $log = new ReflectionMethod(App\Controllers\Payment_complements::class, 'logContextLoadFailure');
    $log->setAccessible(true);
    $invoke = static function (string $message) use ($probe, $log): void {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $log->invoke($probe, 'edit', 2, new RuntimeException($message));
        } finally {
            restore_error_handler();
        }
    };

    $invoke('Context unavailable');
    $check(count($probe->logged) === 1 && $probe->logged[0]['complement_id'] === 2
        && $probe->logged[0]['message'] === 'Context unavailable', 'Ordinary message is logged with safe diagnostic context.');

    $invoke('Windows file at C:\\Work\\Customer\\context.log');
    $windowsMessage = (string) end($probe->logged)['message'];
    $invoke('Linux file at /var/tmp/app/context.log');
    $linuxMessage = (string) end($probe->logged)['message'];
    $check(str_contains($windowsMessage, '[ruta]') && !str_contains($windowsMessage, 'C:\\Work')
        && str_contains($linuxMessage, '[ruta]') && !str_contains($linuxMessage, '/var/tmp'), 'Windows and Linux paths are redacted without triggering sensitive-word suppression.');

    $invoke('AAA010101AAA');
    $rfcMessage = (string) end($probe->logged)['message'];
    $invoke('123e4567-e89b-12d3-a456-426614174000');
    $uuidMessage = (string) end($probe->logged)['message'];
    $invoke('qa.user@example.test');
    $emailMessage = (string) end($probe->logged)['message'];
    $check($rfcMessage === '[RFC]' && $uuidMessage === '[UUID]' && $emailMessage === '[correo]', 'Synthetic RFC, UUID, and email are independently redacted.');

    foreach ([
        'token=synthetic-token-42',
        'api_key=synthetic-key-42',
        'password=synthetic-password-42',
        'certificate synthetic-certificate-42',
        'private key synthetic-private-key-42',
        '-----BEGIN PRIVATE KEY-----synthetic-pem-----END PRIVATE KEY-----',
    ] as $message) {
        $invoke($message);
        $logged = json_encode(end($probe->logged), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $check(is_string($logged) && !str_contains($logged, 'synthetic-'), 'Credential and certificate content is omitted from the log.');
    }

    foreach ([
        '<cfdi:Comprobante>synthetic-xml-body</cfdi:Comprobante>',
        'SELECT * FROM synthetic_clients WHERE id=1',
    ] as $message) {
        $invoke($message);
        $logged = json_encode(end($probe->logged), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $check(is_string($logged) && !str_contains($logged, 'synthetic-'), 'XML and SQL exception details are suppressed.');
    }

    $invoke("Unicode ñá 漢字\nforged log entry\rsecond line");
    $unicodeMessage = (string) end($probe->logged)['message'];
    $check(str_contains($unicodeMessage, 'ñá 漢字') && !str_contains($unicodeMessage, "\n") && !str_contains($unicodeMessage, "\r"), 'Unicode is preserved and line breaks cannot inject log entries.');

    $probe->forceNull = true;
    $invoke('message returned as null');
    $nullFallback = (string) end($probe->logged)['message'];
    $probe->forceNull = false;
    $probe->throwSanitize = true;
    $invoke('message returned by throwing sanitizer');
    $throwFallback = (string) end($probe->logged)['message'];
    $probe->throwSanitize = false;
    $probe->warnSanitize = true;
    $invoke('message returned by warning sanitizer');
    $warningFallback = (string) end($probe->logged)['message'];
    $probe->warnSanitize = false;
    $fallback = 'Error interno al recuperar el contexto fiscal.';
    $check($nullFallback === $fallback && $throwFallback === $fallback && $warningFallback === $fallback, 'Null, exception, and warning from sanitizer use the fixed fallback message.');

    $probe->throwWrite = true;
    $attemptsBefore = $probe->writeAttempts;
    $loggedBefore = count($probe->logged);
    $invoke('original failure remains controlled');
    $probe->throwWrite = false;
    $check($probe->writeAttempts === $attemptsBefore + 1 && count($probe->logged) === $loggedBefore, 'Log-write failure is swallowed once without recursive logging.');

    $source = file_get_contents(ROOTPATH . 'app/Controllers/Payment_complements.php');
    $check(is_string($source) && str_contains($source, 'function logContextLoadFailure')
        && str_contains($source, 'function sanitizeContextFailureMessage')
        && str_contains($source, 'function writeContextFailureLog')
        && str_contains($source, 'throw PageNotFoundException::forPageNotFound()')
        && str_contains($source, 'setStatusCode(403)'), 'Controller diagnostics and existing controlled authorization responses remain present.');

    if (in_array('--force-fail', $argv, true)) $check(false, 'Explicit forced failure verifies nonzero runner exit.');
} catch (Throwable $exception) {
    $executed++;
    $failed++;
    echo '[FAIL] Runner caught ' . get_class($exception) . ': ' . $exception->getMessage() . PHP_EOL;
}

echo "TOTAL EXECUTED={$executed} PASS={$passed} FAIL={$failed}" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
