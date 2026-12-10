<?php
declare(strict_types=1);

// NEXUS RESPONSE - Core Configuration
// Loads optional .env overrides without exposing secrets in client code.

$envFile = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.env';
if (is_file($envFile) && is_readable($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines !== false) {
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $eqPos = strpos($trimmed, '=');
            if ($eqPos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $eqPos));
            $val = trim(substr($trimmed, $eqPos + 1));
            $val = trim($val, "\"'");
            if ($key !== '' && getenv($key) === false) {
                putenv("{$key}={$val}");
                $_ENV[$key] = $val;
            }
        }
    }
}

function nexus_env(string $key, string $default = ''): string
{
    $val = getenv($key);
    return ($val !== false && $val !== '') ? (string)$val : $default;
}

define('NEXUS_APP_NAME', 'NEXUS RESPONSE');
define('NEXUS_ROOT_DIR', dirname(__DIR__, 2));
define('NEXUS_UPLOAD_DIR', NEXUS_ROOT_DIR . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'evidence');
define('NEXUS_BACKUP_DIR', NEXUS_ROOT_DIR . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'backups');

define('NEXUS_DB_HOST', nexus_env('NEXUS_DB_HOST', '127.0.0.1'));
define('NEXUS_DB_PORT', (int)nexus_env('NEXUS_DB_PORT', '3306'));
define('NEXUS_DB_NAME', nexus_env('NEXUS_DB_NAME', 'nexus_response'));
define('NEXUS_DB_USER', nexus_env('NEXUS_DB_USER', 'root'));
define('NEXUS_DB_PASS', nexus_env('NEXUS_DB_PASS', ''));

define('NEXUS_SESSION_TTL_SECONDS', (int)nexus_env('NEXUS_SESSION_TTL_SECONDS', '28800')); // 8 hours
define('NEXUS_COOKIE_NAME', 'nexus_session');
define('NEXUS_COOKIE_SECURE', nexus_env('NEXUS_COOKIE_SECURE', '0') === '1');
define('NEXUS_APP_ENV', nexus_env('NEXUS_APP_ENV', 'production'));
define('NEXUS_HTTP_TIMEOUT', (int)nexus_env('NEXUS_HTTP_TIMEOUT', '12'));
