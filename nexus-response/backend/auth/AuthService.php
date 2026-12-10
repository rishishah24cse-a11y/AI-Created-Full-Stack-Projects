<?php
declare(strict_types=1);

require_once __DIR__ . '/../database/Database.php';
require_once __DIR__ . '/../middleware/Security.php';
require_once __DIR__ . '/../services/AuditService.php';

final class AuthService
{
    public static function login(string $username, string $password): array
    {
        $pdo = Database::getConnection();
        $uname = trim($username);
        if ($uname === '' || $password === '') {
            return ['ok' => false, 'error' => 'Username and password are required.', 'status' => 400];
        }

        $stmt = $pdo->prepare(
            'SELECT id, username, email, password_hash, full_name, department_id, is_active, failed_login_attempts, locked_until
             FROM users WHERE username = :u OR email = :e LIMIT 1'
        );
        $stmt->execute([':u' => $uname, ':e' => $uname]);
        $user = $stmt->fetch();

        if (!$user) {
            AuditService::log(null, $uname, 'auth.login_failed', 'auth', 'user', null, 'SECURITY', ['reason' => 'unknown_user'], 'denied');
            return ['ok' => false, 'error' => 'Invalid credentials.', 'status' => 401];
        }

        if ((int)$user['is_active'] !== 1) {
            AuditService::log((int)$user['id'], $user['username'], 'auth.login_blocked', 'auth', 'user', (string)$user['id'], 'SECURITY', ['reason' => 'inactive_account'], 'denied');
            return ['ok' => false, 'error' => 'Account is disabled. Contact Super Administrator.', 'status' => 403];
        }

        if ($user['locked_until'] !== null) {
            $lockedUntil = new DateTimeImmutable($user['locked_until'], new DateTimeZone('UTC'));
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            if ($lockedUntil > $now) {
                AuditService::log((int)$user['id'], $user['username'], 'auth.login_locked', 'auth', 'user', (string)$user['id'], 'SECURITY', ['locked_until' => $user['locked_until']], 'denied');
                return ['ok' => false, 'error' => 'Account temporarily locked due to repeated failed attempts.', 'status' => 429];
            }
        }

        if (!password_verify($password, $user['password_hash'])) {
            $attempts = (int)$user['failed_login_attempts'] + 1;
            $lockUntil = $attempts >= 5
                ? (new DateTimeImmutable('+15 minutes', new DateTimeZone('UTC')))->format('Y-m-d H:i:s')
                : null;
            $upd = $pdo->prepare('UPDATE users SET failed_login_attempts = :a, locked_until = :l WHERE id = :id');
            $upd->execute([':a' => $attempts, ':l' => $lockUntil, ':id' => $user['id']]);
            AuditService::log((int)$user['id'], $user['username'], 'auth.login_failed', 'auth', 'user', (string)$user['id'], 'SECURITY', ['attempts' => $attempts], 'denied');
            return ['ok' => false, 'error' => 'Invalid credentials.', 'status' => 401];
        }

        // Successful login: reset lockouts, issue cryptographically random session + CSRF token
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $csrfToken = bin2hex(random_bytes(32));
        $expiresAt = (new DateTimeImmutable('+' . NEXUS_SESSION_TTL_SECONDS . ' seconds', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        Database::transaction(function (PDO $tx) use ($user, $tokenHash, $csrfToken, $expiresAt): void {
            $tx->prepare('UPDATE users SET failed_login_attempts = 0, locked_until = NULL, last_login_at = UTC_TIMESTAMP() WHERE id = :id')
               ->execute([':id' => $user['id']]);

            // Prune expired sessions for this user
            $tx->prepare('DELETE FROM user_sessions WHERE user_id = :id AND expires_at < UTC_TIMESTAMP()')
               ->execute([':id' => $user['id']]);

            $tx->prepare(
                'INSERT INTO user_sessions (user_id, session_token_hash, csrf_token, ip_address, user_agent, expires_at)
                 VALUES (:uid, :hash, :csrf, :ip, :ua, :exp)'
            )->execute([
                ':uid' => $user['id'],
                ':hash' => $tokenHash,
                ':csrf' => $csrfToken,
                ':ip' => $_SERVER['REMOTE_ADDR'] ?? 'cli',
                ':ua' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'cli'), 0, 255),
                ':exp' => $expiresAt,
            ]);
        });

        if (!headers_sent() && PHP_SAPI !== 'cli') {
            setcookie(NEXUS_COOKIE_NAME, $rawToken, [
                'expires' => time() + NEXUS_SESSION_TTL_SECONDS,
                'path' => '/',
                'secure' => NEXUS_COOKIE_SECURE,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }

        $profile = self::loadUserContext((int)$user['id']);
        $profile['csrf_token'] = $csrfToken;
        $profile['session_token'] = $rawToken;

        AuditService::log((int)$user['id'], $user['username'], 'auth.login_success', 'auth', 'user', (string)$user['id'], 'SECURITY', ['roles' => $profile['roles']], 'success');

        return ['ok' => true, 'user' => $profile];
    }

    public static function logout(?string $rawToken = null): void
    {
        $token = $rawToken ?? self::extractSessionToken();
        if ($token !== null && $token !== '') {
            $pdo = Database::getConnection();
            $hash = hash('sha256', $token);
            $stmt = $pdo->prepare('SELECT user_id FROM user_sessions WHERE session_token_hash = :h LIMIT 1');
            $stmt->execute([':h' => $hash]);
            $row = $stmt->fetch();
            $pdo->prepare('DELETE FROM user_sessions WHERE session_token_hash = :h')->execute([':h' => $hash]);
            if ($row) {
                AuditService::log((int)$row['user_id'], null, 'auth.logout', 'auth', 'session', null, 'SECURITY', [], 'success');
            }
        }
        if (!headers_sent() && PHP_SAPI !== 'cli') {
            setcookie(NEXUS_COOKIE_NAME, '', [
                'expires' => time() - 3600,
                'path' => '/',
                'secure' => NEXUS_COOKIE_SECURE,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    public static function extractSessionToken(): ?string
    {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $authHeader, $m)) {
            return $m[1];
        }
        if (!empty($_COOKIE[NEXUS_COOKIE_NAME]) && is_string($_COOKIE[NEXUS_COOKIE_NAME])) {
            return $_COOKIE[NEXUS_COOKIE_NAME];
        }
        if (!empty($_GET['token']) && is_string($_GET['token']) && preg_match('/^[a-f0-9]{64}$/i', $_GET['token'])) {
            return $_GET['token'];
        }
        return null;
    }

    public static function currentUser(): ?array
    {
        $rawToken = self::extractSessionToken();
        if ($rawToken === null || $rawToken === '') {
            return null;
        }
        $pdo = Database::getConnection();
        $hash = hash('sha256', $rawToken);
        $stmt = $pdo->prepare(
            'SELECT s.user_id, s.csrf_token, s.expires_at, u.is_active
             FROM user_sessions s
             JOIN users u ON u.id = s.user_id
             WHERE s.session_token_hash = :h AND s.expires_at > UTC_TIMESTAMP()
             LIMIT 1'
        );
        $stmt->execute([':h' => $hash]);
        $row = $stmt->fetch();
        if (!$row || (int)$row['is_active'] !== 1) {
            return null;
        }

        $ctx = self::loadUserContext((int)$row['user_id']);
        if (!$ctx) {
            return null;
        }
        $ctx['csrf_token'] = $row['csrf_token'];
        $ctx['session_expires_at'] = $row['expires_at'];
        return $ctx;
    }

    public static function loadUserContext(int $userId): ?array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT u.id, u.username, u.email, u.full_name, u.department_id, u.phone, u.badge_number, u.last_login_at,
                    d.code AS department_code, d.name AS department_name
             FROM users u
             LEFT JOIN emergency_departments d ON d.id = u.department_id
             WHERE u.id = :id AND u.is_active = 1
             LIMIT 1'
        );
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetch();
        if (!$user) {
            return null;
        }

        $rStmt = $pdo->prepare(
            'SELECT r.id, r.code, r.name, r.hierarchy_level
             FROM user_roles ur
             JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id = :id
             ORDER BY r.hierarchy_level ASC'
        );
        $rStmt->execute([':id' => $userId]);
        $roles = $rStmt->fetchAll();

        $pStmt = $pdo->prepare(
            'SELECT DISTINCT p.code
             FROM user_roles ur
             JOIN role_permissions rp ON rp.role_id = ur.role_id
             JOIN permissions p ON p.id = rp.permission_id
             WHERE ur.user_id = :id'
        );
        $pStmt->execute([':id' => $userId]);
        $perms = array_column($pStmt->fetchAll(), 'code');

        return [
            'id' => (int)$user['id'],
            'username' => $user['username'],
            'email' => $user['email'],
            'full_name' => $user['full_name'],
            'department_id' => $user['department_id'] !== null ? (int)$user['department_id'] : null,
            'department_code' => $user['department_code'],
            'department_name' => $user['department_name'],
            'phone' => $user['phone'],
            'badge_number' => $user['badge_number'],
            'last_login_at' => $user['last_login_at'],
            'roles' => array_column($roles, 'code'),
            'role_names' => array_column($roles, 'name'),
            'permissions' => $perms,
        ];
    }

    public static function hasPermission(array $user, string $permission): bool
    {
        if (in_array('super_admin', $user['roles'] ?? [], true)) {
            return true;
        }
        return in_array($permission, $user['permissions'] ?? [], true);
    }

    public static function requireAuth(bool $verifyCsrf = true): array
    {
        $user = self::currentUser();
        if ($user === null) {
            Security::jsonError('Authentication required.', 401, 'UNAUTHENTICATED');
        }
        if ($verifyCsrf) {
            Security::verifyCsrf($user);
        }
        return $user;
    }

    public static function requirePermission(array $user, string $permission): void
    {
        if (!self::hasPermission($user, $permission)) {
            AuditService::log(
                $user['id'],
                $user['username'],
                'auth.permission_denied',
                'auth',
                'permission',
                $permission,
                'SECURITY',
                ['required_permission' => $permission, 'uri' => $_SERVER['REQUEST_URI'] ?? ''],
                'denied'
            );
            Security::jsonError("Access denied. Missing required permission: {$permission}", 403, 'FORBIDDEN');
        }
    }
}
