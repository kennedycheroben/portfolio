<?php
declare(strict_types=1);

/** Temporary diagnostics for the two DevPilot admin pages; remove after triage. */
function devpilot_diagnostic_start(string $endpoint): void
{
    if (isset($GLOBALS['devpilot_diagnostic_context'])) {
        return;
    }

    $requestId = bin2hex(random_bytes(8));
    $GLOBALS['devpilot_diagnostic_context'] = ['endpoint' => $endpoint, 'request_id' => $requestId];
    if (!headers_sent()) {
        header('X-DevPilot-Diagnostic-ID: ' . $requestId);
    }
    ini_set('display_errors', '0');

    $previousErrorHandler = set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($endpoint, $requestId, &$previousErrorHandler): bool {
        if (error_reporting() & $severity) {
            devpilot_diagnostic_write($endpoint, $requestId, 'php_error', [
                'severity' => $severity,
                'message' => $message,
                'file' => $file,
                'line' => $line,
            ]);
        }
        if (is_callable($previousErrorHandler)) {
            return (bool) $previousErrorHandler($severity, $message, $file, $line);
        }
        return false;
    });

    $previousExceptionHandler = set_exception_handler(static function (\Throwable $exception) use ($endpoint, $requestId, &$previousExceptionHandler): void {
        devpilot_diagnostic_log_exception($endpoint, $requestId, 'uncaught_exception', $exception);
        if (is_callable($previousExceptionHandler)) {
            $previousExceptionHandler($exception);
            return;
        }
        http_response_code(500);
        if (!headers_sent()) {
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo 'This service is temporarily unavailable.';
    });

    register_shutdown_function(static function () use ($endpoint, $requestId): void {
        $error = error_get_last();
        if (is_array($error) && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
            devpilot_diagnostic_write($endpoint, $requestId, 'fatal_error', [
                'severity' => $error['type'],
                'message' => $error['message'],
                'file' => $error['file'],
                'line' => $error['line'],
            ]);
        }
    });

    devpilot_diagnostic_write($endpoint, $requestId, 'request_started', []);
}

function devpilot_diagnostic_event(string $event, array $details = []): void
{
    $context = $GLOBALS['devpilot_diagnostic_context'] ?? null;
    if (is_array($context)) {
        devpilot_diagnostic_write($context['endpoint'], $context['request_id'], $event, $details);
    }
}

function devpilot_diagnostic_log_exception(string $endpoint, string $requestId, string $event, \Throwable $exception): void
{
    devpilot_diagnostic_write($endpoint, $requestId, $event, [
        'exception' => get_class($exception),
        'code' => (string) $exception->getCode(),
        'message' => $exception->getMessage(),
        'file' => $exception->getFile(),
        'line' => $exception->getLine(),
    ]);
}

function devpilot_diagnostic_write(string $endpoint, string $requestId, string $event, array $details): void
{
    try {
        $line = json_encode([
            'time' => date(DATE_ATOM),
            'request_id' => $requestId,
            'endpoint' => basename($endpoint),
            'event' => $event,
            'details' => devpilot_diagnostic_redact($details),
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($line)) {
            return;
        }

        // Store outside the public portfolio root. Fall back to the configured PHP error log.
        $privateLog = dirname(__DIR__, 3) . '/devpilot-diagnostics.log';
        $written = @file_put_contents($privateLog, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
        if ($written !== false) {
            @chmod($privateLog, 0600);
            return;
        }
        error_log('[DevPilot diagnostic] ' . $line);
    } catch (\Throwable) {
        // Diagnostics must never interrupt the request.
    }
}

function devpilot_diagnostic_redact(array $details): array
{
    foreach ($details as $key => $value) {
        if (preg_match('/(?i)password|passwd|pwd|cookie|csrf|token|secret|key|credential|authorization|payload|body/', (string) $key)) {
            $details[$key] = '[redacted]';
            continue;
        }
        if (is_array($value)) {
            $details[$key] = devpilot_diagnostic_redact($value);
            continue;
        }
        if (!is_string($value)) {
            continue;
        }
        $value = preg_replace('/(?i)\b(password|passwd|pwd|token|secret|api[_-]?key|master[_-]?key|dek)\s*[:=]\s*[^\s,;]+/', '$1=[redacted]', $value) ?? '[redacted]';
        $value = preg_replace('/(?i)(mysql|pgsql|sqlite):[^\s]+/', '[database DSN redacted]', $value) ?? '[redacted]';
        $value = preg_replace("/(?i)Access denied for user '([^']*)'@'([^']*)'/", 'Access denied for database user [redacted]', $value) ?? '[redacted]';
        $details[$key] = $value;
    }
    return $details;
}

/**
 * Load DevPilot without requiring Composer's vendor directory on shared hosting.
 * Call only after the portfolio authentication bootstrap and requireAdmin().
 */
function devpilot_register_autoloader(): void
{
    $autoload = dirname(__DIR__, 2) . '/DevPilot/autoload.php';
    if (!is_file($autoload) || !is_readable($autoload)) {
        throw new \RuntimeException('DevPilot autoloader unavailable');
    }
    require_once $autoload;
}

function devpilot_initialize_runtime(?string $root = null): ?string
{
    $root ??= dirname(__DIR__, 2) . '/DevPilot';
    foreach (['src/Config.php', 'src/Registry.php', 'api/DeviceAuth.php', 'api/OperationQueue.php'] as $requiredFile) {
        if (!is_file($root . '/' . $requiredFile) || !is_readable($root . '/' . $requiredFile)) {
            devpilot_diagnostic_event('runtime_dependency_missing', ['file' => $requiredFile]);
            return 'required_files_missing';
        }
    }

    try {
        devpilot_register_autoloader();
        if (!extension_loaded('pdo')) {
            devpilot_diagnostic_event('runtime_dependency_missing', ['extension' => 'pdo']);
            return 'pdo_extension_missing';
        }
        \DevPilot\Config::ensureDirectories();
        new \DevPilot\Registry(\DevPilot\Config::getRegistryPath());
        new \DevPilot\Api\OperationQueue();
        return null;
    } catch (\Throwable $error) {
        error_log('DevPilot initialization failed: ' . get_class($error));
        $context = $GLOBALS['devpilot_diagnostic_context'] ?? null;
        if (is_array($context)) {
            devpilot_diagnostic_log_exception($context['endpoint'], $context['request_id'], 'runtime_initialization_failed', $error);
        }
        return 'runtime_storage_unavailable';
    }
}

function devpilot_unavailable(bool $json = false): never
{
    devpilot_diagnostic_event('unavailable_response', ['status' => 503]);
    http_response_code(503);
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['error' => 'DevPilot is temporarily unavailable. Contact the site administrator.']);
        exit;
    }

    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>DevPilot unavailable</title>'
        . '<main><h1>DevPilot is temporarily unavailable</h1><p>Contact the site administrator.</p></main></html>';
    exit;
}
