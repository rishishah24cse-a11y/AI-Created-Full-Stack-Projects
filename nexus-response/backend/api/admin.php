<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/AuthService.php';
require_once __DIR__ . '/../middleware/Security.php';
require_once __DIR__ . '/../services/AuditService.php';

$method = Security::requireMethod(['GET', 'POST']);
$user = AuthService::requireAuth($method === 'POST');
$section = $_GET['section'] ?? '';

try {
    $pdo = Database::getConnection();

    if ($method === 'GET') {
        if ($section === 'notifications') {
            $rows = $pdo->query(
                'SELECT n.*, i.incident_number, u.full_name AS created_by_name
                 FROM notifications n
                 LEFT JOIN incidents i ON i.id = n.incident_id
                 LEFT JOIN users u ON u.id = n.created_by_user_id
                 ORDER BY n.created_at DESC LIMIT 60'
            )->fetchAll();
            Security::jsonResponse(['ok' => true, 'notifications' => $rows]);
        }

        if ($section === 'audit_logs') {
            AuthService::requirePermission($user, 'audit.read');
            $rows = $pdo->query('SELECT * FROM audit_logs ORDER BY created_at DESC, id DESC LIMIT 150')->fetchAll();
            Security::jsonResponse(['ok' => true, 'audit_logs' => $rows]);
        }

        if ($section === 'users') {
            AuthService::requirePermission($user, 'users.manage');
            $users = $pdo->query(
                'SELECT u.id, u.username, u.email, u.full_name, u.phone, u.badge_number, u.is_active, u.last_login_at, u.created_at,
                        d.name AS department_name,
                        GROUP_CONCAT(r.name ORDER BY r.hierarchy_level SEPARATOR ", ") AS role_names,
                        GROUP_CONCAT(r.code ORDER BY r.hierarchy_level SEPARATOR ",") AS role_codes
                 FROM users u
                 LEFT JOIN emergency_departments d ON d.id = u.department_id
                 LEFT JOIN user_roles ur ON ur.user_id = u.id
                 LEFT JOIN roles r ON r.id = ur.role_id
                 GROUP BY u.id
                 ORDER BY u.id ASC'
            )->fetchAll();
            $roles = $pdo->query('SELECT * FROM roles ORDER BY hierarchy_level ASC')->fetchAll();
            $depts = $pdo->query('SELECT * FROM emergency_departments ORDER BY id ASC')->fetchAll();
            Security::jsonResponse(['ok' => true, 'users' => $users, 'roles' => $roles, 'departments' => $depts]);
        }

        if ($section === 'settings') {
            AuthService::requirePermission($user, 'settings.manage');
            $rows = $pdo->query('SELECT setting_key, setting_value, value_type, is_sensitive, description, updated_at FROM system_settings ORDER BY setting_key ASC')->fetchAll();
            foreach ($rows as &$r) {
                if ((int)$r['is_sensitive'] === 1 && $r['setting_value'] !== null && $r['setting_value'] !== '') {
                    $r['has_value'] = true;
                    $r['setting_value'] = '********';
                } else {
                    $r['has_value'] = !empty($r['setting_value']);
                }
            }
            Security::jsonResponse(['ok' => true, 'settings' => $rows]);
        }

        if ($section === 'export_backup') {
            AuthService::requirePermission($user, 'settings.manage');
            $tables = ['incident_categories', 'emergency_departments', 'incidents', 'incident_updates', 'response_teams', 'hospitals', 'ambulances', 'fire_stations', 'shelters', 'shelter_capacity', 'resources', 'disaster_events', 'weather_alerts', 'data_sources', 'audit_logs'];
            $snapshot = ['exported_at_utc' => gmdate('Y-m-d H:i:s'), 'exported_by' => $user['username'], 'tables' => []];
            foreach ($tables as $t) {
                $snapshot['tables'][$t] = $pdo->query("SELECT * FROM `{$t}`")->fetchAll();
            }
            AuditService::log($user['id'], $user['username'], 'system.backup_exported', 'settings', 'database', 'nexus_response', 'HIGH_IMPACT', ['table_count' => count($tables)], 'success');
            Security::jsonResponse(['ok' => true, 'backup' => $snapshot]);
        }

        Security::jsonError('Unknown admin GET section.', 400, 'BAD_SECTION');
    }

    // POST actions
    $body = Security::readJsonBody();

    if ($section === 'ack_notification') {
        $nid = (int)($body['notification_id'] ?? 0);
        if ($nid > 0) {
            $pdo->prepare('UPDATE notifications SET is_read = 1, acknowledged_at = UTC_TIMESTAMP() WHERE id = :id')->execute([':id' => $nid]);
        } else {
            $pdo->exec('UPDATE notifications SET is_read = 1, acknowledged_at = UTC_TIMESTAMP() WHERE is_read = 0');
        }
        Security::jsonResponse(['ok' => true]);
    }

    if ($section === 'create_user') {
        AuthService::requirePermission($user, 'users.manage');
        $uname = Security::cleanString($body['username'] ?? '', 64);
        $email = Security::cleanString($body['email'] ?? '', 150);
        $fullName = Security::cleanString($body['full_name'] ?? '', 150);
        $pass = (string)($body['password'] ?? '');
        $roleCode = (string)($body['role_code'] ?? 'read_only_observer');
        if ($uname === '' || $email === '' || $fullName === '' || strlen($pass) < 8) {
            Security::jsonError('username, email, full_name, and password (>= 8 chars) are required.', 400, 'VALIDATION_ERROR');
        }
        $roleId = $pdo->prepare('SELECT id FROM roles WHERE code = :c LIMIT 1');
        $roleId->execute([':c' => $roleCode]);
        $rid = $roleId->fetchColumn();
        if (!$rid) {
            Security::jsonError('Invalid role_code.', 400, 'INVALID_ROLE');
        }

        $hash = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]);
        Database::transaction(function (PDO $tx) use ($uname, $email, $hash, $fullName, $body, $rid, $user): void {
            $tx->prepare(
                'INSERT INTO users (username, email, password_hash, full_name, department_id, phone, badge_number, is_active)
                 VALUES (:u, :e, :h, :fn, :dept, :ph, :badge, 1)'
            )->execute([
                ':u' => $uname,
                ':e' => $email,
                ':h' => $hash,
                ':fn' => $fullName,
                ':dept' => !empty($body['department_id']) ? (int)$body['department_id'] : null,
                ':ph' => Security::cleanString($body['phone'] ?? '', 40),
                ':badge' => Security::cleanString($body['badge_number'] ?? '', 64),
            ]);
            $newUid = (int)$tx->lastInsertId();
            $tx->prepare('INSERT INTO user_roles (user_id, role_id, assigned_by) VALUES (:u, :r, :ab)')
               ->execute([':u' => $newUid, ':r' => $rid, ':ab' => $user['id']]);
        });
        AuditService::log($user['id'], $user['username'], 'user.created', 'users', 'user', $uname, 'HIGH_IMPACT', ['role' => $roleCode], 'success');
        Security::jsonResponse(['ok' => true], 201);
    }

    if ($section === 'toggle_user') {
        AuthService::requirePermission($user, 'users.manage');
        $targetUid = (int)($body['user_id'] ?? 0);
        if ($targetUid === (int)$user['id']) {
            Security::jsonError('Cannot deactivate your own active session account.', 400, 'SELF_DISABLE_BLOCKED');
        }
        $active = !empty($body['is_active']) ? 1 : 0;
        $pdo->prepare('UPDATE users SET is_active = :a WHERE id = :id')->execute([':a' => $active, ':id' => $targetUid]);
        AuditService::log($user['id'], $user['username'], 'user.status_changed', 'users', 'user', (string)$targetUid, 'HIGH_IMPACT', ['is_active' => $active], 'success');
        Security::jsonResponse(['ok' => true]);
    }

    if ($section === 'update_setting') {
        AuthService::requirePermission($user, 'settings.manage');
        $key = Security::cleanString($body['setting_key'] ?? '', 100);
        $val = (string)($body['setting_value'] ?? '');
        if ($key === '') {
            Security::jsonError('setting_key is required.', 400, 'VALIDATION_ERROR');
        }
        $stmt = $pdo->prepare('SELECT is_sensitive FROM system_settings WHERE setting_key = :k LIMIT 1');
        $stmt->execute([':k' => $key]);
        $row = $stmt->fetch();
        if (!$row) {
            Security::jsonError('Setting key not found.', 404, 'NOT_FOUND');
        }
        if ((int)$row['is_sensitive'] === 1 && $val === '********') {
            Security::jsonResponse(['ok' => true, 'unchanged' => true]);
        }
        $pdo->prepare('UPDATE system_settings SET setting_value = :v, updated_by_user_id = :uid WHERE setting_key = :k')
            ->execute([':v' => $val, ':uid' => $user['id'], ':k' => $key]);

        AuditService::log($user['id'], $user['username'], 'settings.updated', 'settings', 'system_setting', $key, 'HIGH_IMPACT', [
            'setting_key' => $key,
            'masked' => (int)$row['is_sensitive'] === 1,
        ], 'success');
        Security::jsonResponse(['ok' => true]);
    }

    Security::jsonError('Unknown admin POST section.', 400, 'BAD_SECTION');
} catch (Throwable $e) {
    Security::jsonError('Admin API error: ' . $e->getMessage(), 500, 'SERVER_ERROR');
}
