<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/AuthService.php';
require_once __DIR__ . '/../middleware/Security.php';
require_once __DIR__ . '/../commands/CommandEngine.php';
require_once __DIR__ . '/../commands/CommandRegistry.php';

$method = Security::requireMethod(['GET', 'POST']);
$user = AuthService::requireAuth($method === 'POST');
AuthService::requirePermission($user, 'commands.execute');

$action = $_GET['action'] ?? ($method === 'GET' ? 'registry' : 'execute');

try {
    if ($method === 'GET' && $action === 'registry') {
        $items = array_values(CommandRegistry::all());
        foreach ($items as &$item) {
            $item['permitted'] = AuthService::hasPermission($user, $item['permission']);
        }
        Security::jsonResponse(['ok' => true, 'commands' => $items]);
    }

    if ($method === 'GET' && $action === 'logs') {
        $pdo = Database::getConnection();
        $canAll = AuthService::hasPermission($user, 'audit.read');
        if ($canAll) {
            $rows = $pdo->query(
                'SELECT cl.*, u.username, u.full_name
                 FROM command_logs cl
                 LEFT JOIN users u ON u.id = cl.user_id
                 ORDER BY cl.created_at DESC LIMIT 100'
            )->fetchAll();
        } else {
            $stmt = $pdo->prepare(
                'SELECT cl.*, u.username, u.full_name
                 FROM command_logs cl
                 LEFT JOIN users u ON u.id = cl.user_id
                 WHERE cl.user_id = :uid
                 ORDER BY cl.created_at DESC LIMIT 50'
            );
            $stmt->execute([':uid' => $user['id']]);
            $rows = $stmt->fetchAll();
        }
        Security::jsonResponse(['ok' => true, 'logs' => $rows]);
    }

    if ($method === 'POST' && $action === 'execute') {
        Security::checkRateLimit('command_exec_' . $user['id'], 60, 60);
        $body = Security::readJsonBody();
        $rawText = (string)($body['raw_text'] ?? '');
        $channel = (string)($body['source_channel'] ?? 'text');
        $context = is_array($body['context'] ?? null) ? $body['context'] : [];
        $conf = isset($body['speech_confidence']) && is_numeric($body['speech_confidence'])
            ? (float)$body['speech_confidence']
            : null;

        $result = CommandEngine::process($user, $rawText, $channel, $context, $conf);
        $httpCode = ($result['status'] ?? '') === 'denied' ? 403 : 200;
        Security::jsonResponse($result, $httpCode);
    }

    if ($method === 'POST' && $action === 'confirm') {
        $body = Security::readJsonBody();
        $token = (string)($body['confirmation_token'] ?? '');
        $approve = (bool)($body['approve'] ?? false);
        if ($token === '') {
            Security::jsonError('confirmation_token is required.', 400, 'VALIDATION_ERROR');
        }
        $result = CommandEngine::confirmAndExecute($user, $token, $approve);
        $httpCode = ($result['ok'] ?? false) ? 200 : 400;
        Security::jsonResponse($result, $httpCode);
    }

    Security::jsonError('Unsupported command action.', 400, 'BAD_ACTION');
} catch (Throwable $e) {
    Security::jsonError('Command engine error: ' . $e->getMessage(), 500, 'SERVER_ERROR');
}
