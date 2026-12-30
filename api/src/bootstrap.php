<?php

declare(strict_types=1);

/**
 * The standardized JSON error contract is only honoured while response headers are still
 * sendable. On a host with display_errors enabled, any engine warning emitted earlier in the
 * request flushes output first, which turns every later header() call into a no-op and returns
 * text/html to the client — while leaking server paths. Engine errors are therefore logged,
 * never displayed. CLI keeps its normal behaviour so the repository's own php tests still
 * report diagnostics to the terminal.
 */
if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

/**
 * Exact decimal arithmetic is a startup requirement. Financial values must
 * never fall back to binary floating point when ext-bcmath is unavailable or
 * incomplete on a host.
 */
$tiraltaRequiredBcmathFunctions = ['bcadd', 'bcsub', 'bcmul', 'bcdiv', 'bccomp'];
$tiraltaMissingBcmathFunctions = array_values(array_filter(
    $tiraltaRequiredBcmathFunctions,
    static fn (string $function): bool => !function_exists($function),
));
if (!extension_loaded('bcmath') || $tiraltaMissingBcmathFunctions !== []) {
    $tiraltaStartupError = 'TIRALTA startup refused: ext-bcmath with bcadd, bcsub, bcmul, bcdiv, and bccomp is required for exact decimal arithmetic.';
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $tiraltaStartupError . PHP_EOL);
        exit(1);
    }

    error_log($tiraltaStartupError);
    http_response_code(503);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode([
        'status' => 'error',
        'data' => null,
        'error' => ['code' => 'SERVICE_UNAVAILABLE', 'message' => 'Service unavailable.'],
        'timestamp' => gmdate('c'),
    ], JSON_UNESCAPED_SLASHES);
    exit(1);
}
unset($tiraltaRequiredBcmathFunctions, $tiraltaMissingBcmathFunctions);

/**
 * PSR-4 style autoloader for the Tiralta\ namespace.
 * Dependency-free — no Composer required (works on any cPanel host).
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Tiralta\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($file)) {
        require $file;
    }
});

// Global exception handler → standardized JSON error contract.
set_exception_handler(static function (\Throwable $e): void {
    $isApi = $e instanceof \Tiralta\Core\Exceptions\ApiException;

    // Phase D — best-effort structured ERROR log (never a secret; fail-open).
    try {
        $req = \Tiralta\Core\Request::fromGlobals();
        $ctx = $req->contextId();
        \Tiralta\Core\SystemLogRepository::recordIfAvailable(
            'ERROR',
            'api',
            'Unhandled exception: ' . $e->getMessage(),
            $ctx,
            $ctx,
            null,
            $isApi ? $e->errorCode() : 'INTERNAL_ERROR',
            ['status' => $isApi ? $e->httpStatus() : 500],
        );
    } catch (\Throwable $ignored) {
        // Logging must never break error handling.
    }

    $status = $isApi ? $e->httpStatus() : 500;
    $message = $isApi ? $e->getMessage() : 'Internal server error.';
    $code = $isApi ? $e->errorCode() : 'INTERNAL_ERROR';
    $details = $isApi ? $e->details() : null;

    if (!$isApi && \Tiralta\Core\Config::get('app_debug', false)) {
        $message = $e->getMessage();
        $details = [
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ];
    }

    $messageKey = $isApi ? $e->messageKey() : 'errors.http.500';
    $params = $isApi ? $e->params() : [];
    \Tiralta\Core\Response::error($message, $status, $code, $details, $messageKey, $params);
});
