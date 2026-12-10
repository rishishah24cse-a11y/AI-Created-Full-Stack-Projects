<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/AuthService.php';
require_once __DIR__ . '/../database/Database.php';

$user = AuthService::currentUser();
if (!$user) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
    exit;
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', '0');

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');

$pdo = Database::getConnection();
$lastId = isset($_GET['last_id']) && ctype_digit((string)$_GET['last_id'])
    ? (int)$_GET['last_id']
    : (int)($pdo->query('SELECT COALESCE(MAX(id), 0) FROM realtime_events')->fetchColumn() ?: 0);

echo "event: connected\n";
echo 'data: ' . json_encode(['last_id' => $lastId, 'server_time_utc' => gmdate('Y-m-d H:i:s')]) . "\n\n";
@ob_flush();
@flush();

$started = time();
$maxRunSeconds = 25; // Clean short-lived SSE cycle; EventSource auto-reconnects seamlessly

while ((time() - $started) < $maxRunSeconds) {
    if (connection_aborted()) {
        break;
    }

    $stmt = $pdo->prepare('SELECT id, event_type, module, payload_json, created_at FROM realtime_events WHERE id > :lid ORDER BY id ASC LIMIT 25');
    $stmt->execute([':lid' => $lastId]);
    $events = $stmt->fetchAll();

    if (count($events) > 0) {
        foreach ($events as $ev) {
            $lastId = (int)$ev['id'];
            $payload = [
                'id' => $lastId,
                'event_type' => $ev['event_type'],
                'module' => $ev['module'],
                'payload' => json_decode($ev['payload_json'], true),
                'created_at' => $ev['created_at'],
            ];
            echo "id: {$lastId}\n";
            echo "event: nexus_update\n";
            echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
        }
    } else {
        echo ": heartbeat " . gmdate('H:i:s') . "\n\n";
    }

    @ob_flush();
    @flush();
    sleep(2);
}
