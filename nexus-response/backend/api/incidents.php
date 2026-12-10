<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/AuthService.php';
require_once __DIR__ . '/../middleware/Security.php';
require_once __DIR__ . '/../services/IncidentService.php';

$method = Security::requireMethod(['GET', 'POST']);
$user = AuthService::requireAuth($method === 'POST');
$action = $_GET['action'] ?? ($method === 'GET' ? 'list' : 'create');

try {
    if ($method === 'GET') {
        if ($action === 'meta') {
            $pdo = Database::getConnection();
            $cats = $pdo->query('SELECT * FROM incident_categories ORDER BY domain_code ASC, id ASC')->fetchAll();
            $depts = $pdo->query('SELECT * FROM emergency_departments WHERE is_active = 1 ORDER BY id ASC')->fetchAll();
            Security::jsonResponse(['ok' => true, 'categories' => $cats, 'departments' => $depts]);
        }

        AuthService::requirePermission($user, 'incidents.read');

        if ($action === 'detail' && !empty($_GET['id'])) {
            $inc = IncidentService::getIncidentDetails($user, $_GET['id']);
            if (!$inc) {
                Security::jsonError('Incident not found.', 404, 'NOT_FOUND');
            }
            Security::jsonResponse(['ok' => true, 'incident' => $inc]);
        }

        $filters = [
            'active_only' => !empty($_GET['active_only']),
            'status' => $_GET['status'] ?? null,
            'priority' => $_GET['priority'] ?? null,
            'domain_code' => $_GET['domain_code'] ?? null,
            'category_code' => $_GET['category_code'] ?? null,
            'city' => $_GET['city'] ?? null,
            'since_minutes' => $_GET['since_minutes'] ?? null,
            'lat' => $_GET['lat'] ?? null,
            'lon' => $_GET['lon'] ?? null,
            'radius_km' => $_GET['radius_km'] ?? null,
            'search' => $_GET['search'] ?? null,
            'limit' => $_GET['limit'] ?? 100,
        ];
        $rows = IncidentService::listIncidents($user, $filters);
        Security::jsonResponse(['ok' => true, 'incidents' => $rows]);
    }

    // POST mutations
    if ($action === 'upload_evidence') {
        AuthService::requirePermission($user, 'incidents.update');
        $incId = $_POST['incident_id'] ?? '';
        $inc = IncidentService::resolveIncidentRow($incId);
        if (!$inc) {
            Security::jsonError('Incident not found.', 404, 'NOT_FOUND');
        }
        if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            Security::jsonError('Valid file upload is required.', 400, 'UPLOAD_ERROR');
        }
        $file = $_FILES['file'];
        if ($file['size'] > 10 * 1024 * 1024) {
            Security::jsonError('File exceeds 10 MB limit.', 400, 'FILE_TOO_LARGE');
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']) ?: 'application/octet-stream';
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf', 'text/plain'];
        if (!in_array($mime, $allowedMimes, true)) {
            Security::jsonError('Unsupported file MIME type.', 400, 'INVALID_MIME');
        }
        if (!is_dir(NEXUS_UPLOAD_DIR)) {
            mkdir(NEXUS_UPLOAD_DIR, 0750, true);
        }
        $safeExt = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
            default => 'txt',
        };
        $storedName = bin2hex(random_bytes(16)) . '.' . $safeExt;
        $dest = NEXUS_UPLOAD_DIR . DIRECTORY_SEPARATOR . $storedName;
        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            Security::jsonError('Failed to store evidence file.', 500, 'STORAGE_ERROR');
        }
        $sha = hash_file('sha256', $dest);
        $pdo = Database::getConnection();
        $pdo->prepare(
            'INSERT INTO incident_evidence (incident_id, uploaded_by_user_id, file_name, stored_path, mime_type, file_size_bytes, sha256_hash, caption)
             VALUES (:iid, :uid, :fn, :sp, :mt, :sz, :sha, :cap)'
        )->execute([
            ':iid' => $inc['id'],
            ':uid' => $user['id'],
            ':fn' => Security::cleanString($file['name'], 255),
            ':sp' => $storedName,
            ':mt' => $mime,
            ':sz' => (int)$file['size'],
            ':sha' => $sha,
            ':cap' => Security::cleanString($_POST['caption'] ?? '', 255),
        ]);
        AuditService::log($user['id'], $user['username'], 'incident.evidence_uploaded', 'incidents', 'incident', (string)$inc['id'], 'LOW_WRITE', ['file' => $storedName, 'sha256' => $sha], 'success');
        Security::jsonResponse(['ok' => true, 'incident' => IncidentService::getIncidentDetails($user, $inc['id'])], 201);
    }

    $body = Security::readJsonBody();

    if ($action === 'create') {
        AuthService::requirePermission($user, 'incidents.create');
        $inc = IncidentService::createIncident($user, $body);
        Security::jsonResponse(['ok' => true, 'incident' => $inc], 201);
    }

    if ($action === 'verify') {
        AuthService::requirePermission($user, 'incidents.verify');
        $inc = IncidentService::verifyIncident(
            $user,
            $body['incident_id'] ?? '',
            (string)($body['decision'] ?? 'verified'),
            Security::cleanString($body['note'] ?? '', 1000)
        );
        Security::jsonResponse(['ok' => true, 'incident' => $inc]);
    }

    if ($action === 'status') {
        AuthService::requirePermission($user, 'incidents.update');
        $inc = IncidentService::updateStatus(
            $user,
            $body['incident_id'] ?? '',
            (string)($body['status'] ?? ''),
            Security::cleanString($body['note'] ?? '', 1000),
            Security::cleanString($body['resolution_summary'] ?? '', 2000)
        );
        Security::jsonResponse(['ok' => true, 'incident' => $inc]);
    }

    if ($action === 'priority') {
        AuthService::requirePermission($user, 'incidents.update');
        $inc = IncidentService::updatePriority(
            $user,
            $body['incident_id'] ?? '',
            (string)($body['priority'] ?? ''),
            Security::cleanString($body['note'] ?? '', 1000)
        );
        Security::jsonResponse(['ok' => true, 'incident' => $inc]);
    }

    if ($action === 'note') {
        AuthService::requirePermission($user, 'incidents.update');
        $inc = IncidentService::addNote($user, $body['incident_id'] ?? '', (string)($body['note'] ?? ''));
        Security::jsonResponse(['ok' => true, 'incident' => $inc]);
    }

    Security::jsonError('Unsupported incident action.', 400, 'BAD_ACTION');
} catch (InvalidArgumentException $e) {
    Security::jsonError($e->getMessage(), 400, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    $msg = $e->getMessage();
    $code = match ($msg) {
        'INCIDENT_NOT_FOUND' => 404,
        'FORBIDDEN_RESTRICTED_INCIDENT', 'FORBIDDEN_CLOSE_CRITICAL' => 403,
        default => 400,
    };
    Security::jsonError($msg, $code, $msg);
} catch (Throwable $e) {
    Security::jsonError('Incident API error: ' . $e->getMessage(), 500, 'SERVER_ERROR');
}
