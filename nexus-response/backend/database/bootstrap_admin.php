<?php
declare(strict_types=1);

/**
 * NEXUS RESPONSE - Database & Super Administrator Bootstrap
 * Initializes schema, reference RBAC/provider tables, and creates the initial
 * Super Administrator ONLY if no users exist yet.
 * Never inserts fabricated emergencies, incidents, or mock statistics.
 */

require_once __DIR__ . '/../config/config.php';

function nexus_bootstrap_database(?string $adminUsername = null, ?string $adminPassword = null, ?string $adminEmail = null): array
{
    $rootDsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', NEXUS_DB_HOST, NEXUS_DB_PORT);
    $pdoRoot = new PDO($rootDsn, NEXUS_DB_USER, NEXUS_DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
    ]);

    $schemaSql = file_get_contents(NEXUS_ROOT_DIR . '/database/schema.sql');
    $seedSql = file_get_contents(NEXUS_ROOT_DIR . '/database/seed_bootstrap.sql');
    if ($schemaSql === false || $seedSql === false) {
        throw new RuntimeException('Unable to read database/schema.sql or database/seed_bootstrap.sql.');
    }

    $pdoRoot->exec($schemaSql);
    $pdoRoot->exec($seedSql);

    require_once __DIR__ . '/Database.php';
    Database::resetConnection();
    $pdo = Database::getConnection();

    $count = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $createdAdmin = false;
    $generatedPassword = null;

    if ($count === 0) {
        $uname = $adminUsername ?: (nexus_env('NEXUS_INIT_ADMIN_USER', 'cmd_admin'));
        $email = $adminEmail ?: (nexus_env('NEXUS_INIT_ADMIN_EMAIL', 'command.admin@nexusresponse.local'));
        $pass = $adminPassword ?: nexus_env('NEXUS_INIT_ADMIN_PASS', '');
        if ($pass === '') {
            $generatedPassword = bin2hex(random_bytes(8)) . '!Nx1';
            $pass = $generatedPassword;
        }

        $deptId = $pdo->query("SELECT id FROM emergency_departments WHERE code = 'CMD-HQ' LIMIT 1")->fetchColumn();
        $roleId = $pdo->query("SELECT id FROM roles WHERE code = 'super_admin' LIMIT 1")->fetchColumn();

        $hash = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]);
        $stmt = $pdo->prepare(
            'INSERT INTO users (username, email, password_hash, full_name, department_id, badge_number, is_active)
             VALUES (:u, :e, :h, :fn, :dept, :badge, 1)'
        );
        $stmt->execute([
            ':u' => $uname,
            ':e' => $email,
            ':h' => $hash,
            ':fn' => 'Central Command Super Administrator',
            ':dept' => $deptId ?: null,
            ':badge' => 'CMD-001',
        ]);
        $uid = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (:u, :r)')
            ->execute([':u' => $uid, ':r' => $roleId]);
        $createdAdmin = true;
    }

    return [
        'ok' => true,
        'created_admin' => $createdAdmin,
        'admin_username' => $createdAdmin ? ($adminUsername ?: nexus_env('NEXUS_INIT_ADMIN_USER', 'cmd_admin')) : null,
        'generated_password' => $generatedPassword,
    ];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $u = $argv[1] ?? null;
    $p = $argv[2] ?? null;
    $e = $argv[3] ?? null;
    $res = nexus_bootstrap_database($u, $p, $e);
    echo json_encode($res, JSON_PRETTY_PRINT) . PHP_EOL;
}
