<?php
declare(strict_types=1);

require_once __DIR__ . '/../database/Database.php';

final class Security
{
    public static function sendSecurityHeaders(): void
    {
        if (headers_sent()) {
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }

    public static function jsonResponse(array $data, int $statusCode = 200): never
    {
        self::sendSecurityHeaders();
        if (!headers_sent()) {
            http_response_code($statusCode);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function jsonError(string $message, int $statusCode = 400, string $code = 'ERROR', array $extra = []): never
    {
        self::jsonResponse(array_merge([
            'ok' => false,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $extra), $statusCode);
    }

    public static function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            self::jsonError('Invalid JSON request payload.', 400, 'INVALID_JSON');
        }
        return $decoded;
    }

    public static function requireMethod(string|array $methods): string
    {
        $allowed = is_array($methods) ? array_map('strtoupper', $methods) : [strtoupper($methods)];
        $current = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (!in_array($current, $allowed, true)) {
            self::jsonError('Method not allowed.', 405, 'METHOD_NOT_ALLOWED');
        }
        return $current;
    }

    public static function checkRateLimit(string $bucketKey, int $maxHits = 60, int $windowSeconds = 60): void
    {
        $pdo = Database::getConnection();
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
        $key = substr($bucketKey . ':' . $ip, 0, 128);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $stmt = $pdo->prepare('SELECT hits, window_start FROM rate_limits WHERE rate_key = :k');
        $stmt->execute([':k' => $key]);
        $row = $stmt->fetch();

        if (!$row) {
            $ins = $pdo->prepare('INSERT INTO rate_limits (rate_key, hits, window_start) VALUES (:k, 1, :ws) ON DUPLICATE KEY UPDATE hits = 1, window_start = :ws2');
            $ws = $now->format('Y-m-d H:i:s');
            $ins->execute([':k' => $key, ':ws' => $ws, ':ws2' => $ws]);
            return;
        }

        $windowStart = new DateTimeImmutable($row['window_start'], new DateTimeZone('UTC'));
        $elapsed = $now->getTimestamp() - $windowStart->getTimestamp();

        if ($elapsed >= $windowSeconds) {
            $upd = $pdo->prepare('UPDATE rate_limits SET hits = 1, window_start = :ws WHERE rate_key = :k');
            $upd->execute([':ws' => $now->format('Y-m-d H:i:s'), ':k' => $key]);
            return;
        }

        if ((int)$row['hits'] >= $maxHits) {
            self::jsonError('Rate limit exceeded. Retry shortly.', 429, 'RATE_LIMITED', [
                'retry_after_seconds' => max(1, $windowSeconds - $elapsed),
            ]);
        }

        $inc = $pdo->prepare('UPDATE rate_limits SET hits = hits + 1 WHERE rate_key = :k');
        $inc->execute([':k' => $key]);
    }

    public static function verifyCsrf(array $sessionUser): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if ($provided === '' && isset($_POST['_csrf'])) {
            $provided = (string)$_POST['_csrf'];
        }
        $expected = $sessionUser['csrf_token'] ?? '';
        if ($expected === '' || !hash_equals($expected, (string)$provided)) {
            self::jsonError('CSRF validation failed.', 403, 'CSRF_INVALID');
        }
    }

    public static function cleanString(?string $value, int $maxLength = 500): string
    {
        $v = trim((string)($value ?? ''));
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
        if (mb_strlen($v, 'UTF-8') > $maxLength) {
            $v = mb_substr($v, 0, $maxLength, 'UTF-8');
        }
        return $v;
    }

    public static function validateLatitude(mixed $lat): ?float
    {
        if ($lat === null || $lat === '') {
            return null;
        }
        if (!is_numeric($lat)) {
            return null;
        }
        $f = (float)$lat;
        return ($f >= -90.0 && $f <= 90.0) ? round($f, 7) : null;
    }

    public static function validateLongitude(mixed $lon): ?float
    {
        if ($lon === null || $lon === '') {
            return null;
        }
        if (!is_numeric($lon)) {
            return null;
        }
        $f = (float)$lon;
        return ($f >= -180.0 && $f <= 180.0) ? round($f, 7) : null;
    }
}
