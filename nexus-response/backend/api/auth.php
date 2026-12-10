<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/AuthService.php';
require_once __DIR__ . '/../middleware/Security.php';
require_once __DIR__ . '/../database/bootstrap_admin.php';

$method = Security::requireMethod(['GET', 'POST']);
$action = $_GET['action'] ?? ($method === 'GET' ? 'me' : 'login');

try {
    if ($action === 'me' && $method === 'GET') {
        $user = AuthService::currentUser();
        if (!$user) {
            Security::jsonResponse(['ok' => false, 'authenticated' => false], 200);
        }
        Security::jsonResponse(['ok' => true, 'authenticated' => true, 'user' => $user]);
    }

    if ($action === 'login' && $method === 'POST') {
        Security::checkRateLimit('login', 15, 60);
        $body = Security::readJsonBody();
        $username = (string)($body['username'] ?? '');
        $password = (string)($body['password'] ?? '');
        $res = AuthService::login($username, $password);
        if (!$res['ok']) {
            Security::jsonError($res['error'], $res['status'] ?? 401, 'AUTH_FAILED');
        }
        Security::jsonResponse(['ok' => true, 'user' => $res['user']]);
    }

    if ($action === 'logout' && $method === 'POST') {
        $user = AuthService::currentUser();
        if ($user) {
            Security::verifyCsrf($user);
        }
        AuthService::logout();
        Security::jsonResponse(['ok' => true, 'message' => 'Logged out successfully.']);
    }

    if ($action === 'setup_status' && $method === 'GET') {
        $pdo = Database::getConnection();
        $userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        Security::jsonResponse(['ok' => true, 'initialized' => $userCount > 0, 'user_count' => $userCount]);
    }

    if ($action === 'bootstrap' && $method === 'POST') {
        Security::checkRateLimit('bootstrap', 5, 300);
        $body = Security::readJsonBody();
        $u = Security::cleanString($body['username'] ?? 'cmd_admin', 64);
        $p = (string)($body['password'] ?? '');
        $e = Security::cleanString($body['email'] ?? 'command.admin@nexusresponse.local', 150);
        if (strlen($p) < 10) {
            Security::jsonError('Initial Super Administrator password must be at least 10 characters.', 400, 'WEAK_PASSWORD');
        }
        $pdo = Database::getConnection();
        if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
            Security::jsonError('Platform already initialized.', 409, 'ALREADY_INITIALIZED');
        }
        $res = nexus_bootstrap_database($u, $p, $e);
        Security::jsonResponse(['ok' => true, 'result' => $res], 201);
    }

    Security::jsonError('Unsupported auth action.', 400, 'BAD_ACTION');
} catch (Throwable $e) {
    Security::jsonError('Authentication service error: ' . $e->getMessage(), 500, 'SERVER_ERROR');
}
