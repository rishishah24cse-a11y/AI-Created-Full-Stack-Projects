<?php
declare(strict_types=1);

require_once __DIR__ . '/../database/Database.php';
require_once __DIR__ . '/../auth/AuthService.php';
require_once __DIR__ . '/../middleware/Security.php';
require_once __DIR__ . '/AuditService.php';

final class IncidentService
{
    public const VALID_STATUSES = [
        'Reported',
        'Pending Verification',
        'Verified',
        'Assigned',
        'Response In Progress',
        'Contained',
        'Resolved',
        'Closed',
    ];

    public const VALID_PRIORITIES = ['Critical', 'High', 'Medium', 'Low'];

    public static function listIncidents(array $user, array $filters = []): array
    {
        $pdo = Database::getConnection();
        $canSeeRestricted = AuthService::hasPermission($user, 'incidents.read_restricted');

        $where = ['1=1'];
        $params = [];

        if (!$canSeeRestricted) {
            $where[] = 'i.is_restricted = 0';
        }

        if (!empty($filters['active_only'])) {
            $where[] = "i.status NOT IN ('Resolved','Closed')";
        }

        if (!empty($filters['status']) && in_array($filters['status'], self::VALID_STATUSES, true)) {
            $where[] = 'i.status = :status';
            $params[':status'] = $filters['status'];
        }

        if (!empty($filters['priority']) && in_array($filters['priority'], self::VALID_PRIORITIES, true)) {
            $where[] = 'i.priority = :priority';
            $params[':priority'] = $filters['priority'];
        }

        if (!empty($filters['verification_status'])) {
            $where[] = 'i.verification_status = :vstatus';
            $params[':vstatus'] = (string)$filters['verification_status'];
        }

        if (!empty($filters['domain_code'])) {
            $where[] = 'c.domain_code = :dcode';
            $params[':dcode'] = strtoupper((string)$filters['domain_code']);
        }

        if (!empty($filters['category_code'])) {
            $where[] = 'c.code = :ccode';
            $params[':ccode'] = strtoupper((string)$filters['category_code']);
        }

        if (!empty($filters['city'])) {
            $where[] = '(i.district_city LIKE :city OR i.location_name LIKE :city2)';
            $cityLike = '%' . $filters['city'] . '%';
            $params[':city'] = $cityLike;
            $params[':city2'] = $cityLike;
        }

        if (!empty($filters['since_minutes']) && is_numeric($filters['since_minutes'])) {
            $mins = max(1, min(525600, (int)$filters['since_minutes']));
            $where[] = 'i.reported_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL :mins MINUTE)';
            $params[':mins'] = $mins;
        }

        if (!empty($filters['search'])) {
            $where[] = '(i.incident_number LIKE :q1 OR i.title LIKE :q2 OR i.description LIKE :q3 OR i.location_name LIKE :q4 OR i.district_city LIKE :q5)';
            $q = '%' . $filters['search'] . '%';
            $params[':q1'] = $q;
            $params[':q2'] = $q;
            $params[':q3'] = $q;
            $params[':q4'] = $q;
            $params[':q5'] = $q;
        }

        $distanceSelect = 'NULL AS distance_km';
        $having = '';
        $orderBy = 'FIELD(i.priority, "Critical", "High", "Medium", "Low"), i.reported_at DESC';

        if (isset($filters['lat'], $filters['lon']) && is_numeric($filters['lat']) && is_numeric($filters['lon'])) {
            $lat = (float)$filters['lat'];
            $lon = (float)$filters['lon'];
            $distanceSelect = '(6371 * ACOS(LEAST(1, GREATEST(-1, COS(RADIANS(:dlat1)) * COS(RADIANS(i.latitude)) * COS(RADIANS(i.longitude) - RADIANS(:dlon1)) + SIN(RADIANS(:dlat2)) * SIN(RADIANS(i.latitude)))))) AS distance_km';
            $params[':dlat1'] = $lat;
            $params[':dlon1'] = $lon;
            $params[':dlat2'] = $lat;
            $where[] = 'i.latitude IS NOT NULL AND i.longitude IS NOT NULL';
            if (!empty($filters['radius_km']) && is_numeric($filters['radius_km'])) {
                $having = 'HAVING distance_km <= :rad';
                $params[':rad'] = max(0.5, min(5000.0, (float)$filters['radius_km']));
            }
            $orderBy = 'distance_km ASC, i.reported_at DESC';
        }

        $limit = isset($filters['limit']) && is_numeric($filters['limit']) ? max(1, min(250, (int)$filters['limit'])) : 100;

        $sql = "SELECT i.*, c.code AS category_code, c.name AS category_name, c.domain_code, c.domain_name,
                       d.code AS department_code, d.name AS department_name,
                       u.full_name AS reporter_name,
                       {$distanceSelect}
                FROM incidents i
                JOIN incident_categories c ON c.id = i.category_id
                LEFT JOIN emergency_departments d ON d.id = i.assigned_department_id
                LEFT JOIN users u ON u.id = i.reported_by_user_id
                WHERE " . implode(' AND ', $where) . "
                {$having}
                ORDER BY {$orderBy}
                LIMIT {$limit}";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function resolveIncidentRow(string|int $idOrNumber): ?array
    {
        $pdo = Database::getConnection();
        $raw = trim((string)$idOrNumber);
        if ($raw === '') {
            return null;
        }
        $normalizedNumber = preg_match('/^\d+$/', $raw) ? 'INC-' . $raw : strtoupper($raw);

        $stmt = $pdo->prepare(
            'SELECT i.*, c.code AS category_code, c.name AS category_name, c.domain_code, c.domain_name,
                    d.code AS department_code, d.name AS department_name,
                    u.full_name AS reporter_name, uv.full_name AS verifier_name
             FROM incidents i
             JOIN incident_categories c ON c.id = i.category_id
             LEFT JOIN emergency_departments d ON d.id = i.assigned_department_id
             LEFT JOIN users u ON u.id = i.reported_by_user_id
             LEFT JOIN users uv ON uv.id = i.verified_by_user_id
             WHERE i.id = :id OR i.incident_number = :num1 OR i.incident_number = :num2
             LIMIT 1'
        );
        $stmt->execute([
            ':id' => ctype_digit($raw) ? (int)$raw : -1,
            ':num1' => strtoupper($raw),
            ':num2' => $normalizedNumber,
        ]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function getIncidentDetails(array $user, string|int $idOrNumber): ?array
    {
        $inc = self::resolveIncidentRow($idOrNumber);
        if (!$inc) {
            return null;
        }
        if ((int)$inc['is_restricted'] === 1 && !AuthService::hasPermission($user, 'incidents.read_restricted')) {
            throw new RuntimeException('FORBIDDEN_RESTRICTED_INCIDENT');
        }

        $pdo = Database::getConnection();
        $id = (int)$inc['id'];

        $updates = $pdo->prepare(
            'SELECT iu.*, u.username, u.full_name
             FROM incident_updates iu
             LEFT JOIN users u ON u.id = iu.user_id
             WHERE iu.incident_id = :id
             ORDER BY iu.created_at DESC'
        );
        $updates->execute([':id' => $id]);
        $inc['timeline'] = $updates->fetchAll();

        $teams = $pdo->prepare('SELECT id, team_code, name, team_type, status, contact_channel FROM response_teams WHERE assigned_incident_id = :id');
        $teams->execute([':id' => $id]);
        $inc['assigned_teams'] = $teams->fetchAll();

        $ambs = $pdo->prepare('SELECT id, unit_code, registration_number, vehicle_type, status FROM ambulances WHERE assigned_incident_id = :id');
        $ambs->execute([':id' => $id]);
        $inc['assigned_ambulances'] = $ambs->fetchAll();

        $ev = $pdo->prepare('SELECT id, file_name, mime_type, file_size_bytes, sha256_hash, caption, uploaded_at FROM incident_evidence WHERE incident_id = :id ORDER BY uploaded_at DESC');
        $ev->execute([':id' => $id]);
        $inc['evidence'] = $ev->fetchAll();

        return $inc;
    }

    public static function createIncident(array $user, array $data): array
    {
        $pdo = Database::getConnection();

        $title = Security::cleanString($data['title'] ?? '', 200);
        $description = Security::cleanString($data['description'] ?? '', 4000);
        if ($title === '' || $description === '') {
            throw new InvalidArgumentException('Incident title and description are required.');
        }

        $priority = $data['priority'] ?? 'Medium';
        if (!in_array($priority, self::VALID_PRIORITIES, true)) {
            throw new InvalidArgumentException('Invalid incident priority.');
        }

        $catCode = strtoupper(trim((string)($data['category_code'] ?? '')));
        $catId = !empty($data['category_id']) ? (int)$data['category_id'] : 0;

        if ($catId > 0) {
            $cStmt = $pdo->prepare('SELECT * FROM incident_categories WHERE id = :id LIMIT 1');
            $cStmt->execute([':id' => $catId]);
        } else {
            $cStmt = $pdo->prepare('SELECT * FROM incident_categories WHERE code = :code LIMIT 1');
            $cStmt->execute([':code' => $catCode !== '' ? $catCode : 'FIRE_STRUCTURE']);
        }
        $category = $cStmt->fetch();
        if (!$category) {
            throw new InvalidArgumentException('Invalid incident category.');
        }

        $lat = Security::validateLatitude($data['latitude'] ?? null);
        $lon = Security::validateLongitude($data['longitude'] ?? null);
        $locationName = Security::cleanString($data['location_name'] ?? '', 255);
        $city = Security::cleanString($data['district_city'] ?? '', 120);
        $state = Security::cleanString($data['state_region'] ?? '', 120);
        $country = Security::cleanString($data['country'] ?? 'India', 80) ?: 'India';
        $source = Security::cleanString($data['reporting_source'] ?? 'human_operator', 80) ?: 'human_operator';
        $coordSource = ($lat !== null && $lon !== null)
            ? (Security::cleanString($data['coordinate_source'] ?? 'operator_input', 100) ?: 'operator_input')
            : null;
        $isRestricted = !empty($data['is_restricted']) || (int)$category['restricted_to_authorized'] === 1 ? 1 : 0;

        $deptId = null;
        if (!empty($category['default_department_code'])) {
            $dStmt = $pdo->prepare('SELECT id FROM emergency_departments WHERE code = :c LIMIT 1');
            $dStmt->execute([':c' => $category['default_department_code']]);
            $deptId = $dStmt->fetchColumn() ?: null;
        }

        $created = Database::transaction(function (PDO $tx) use (
            $user, $category, $title, $description, $priority, $source, $deptId, $isRestricted,
            $locationName, $city, $state, $country, $lat, $lon, $coordSource
        ): array {
            $nextNum = (int)$tx->query('SELECT COALESCE(MAX(id), 1000) + 1 FROM incidents')->fetchColumn();
            if ($nextNum < 1001) {
                $nextNum = 1001;
            }
            $incNumber = 'INC-' . $nextNum;

            $ins = $tx->prepare(
                'INSERT INTO incidents (
                    incident_number, category_id, title, description, priority, status, verification_status,
                    reporting_source, reported_by_user_id, assigned_department_id, is_restricted,
                    location_name, district_city, state_region, country, latitude, longitude,
                    coordinate_source, coordinate_timestamp, reported_at
                ) VALUES (
                    :num, :cat, :title, :desc, :prio, "Reported", "unverified",
                    :src, :uid, :dept, :rest,
                    :loc, :city, :state, :country, :lat, :lon,
                    :csrc, :cts, UTC_TIMESTAMP()
                )'
            );
            $ins->execute([
                ':num' => $incNumber,
                ':cat' => $category['id'],
                ':title' => $title,
                ':desc' => $description,
                ':prio' => $priority,
                ':src' => $source,
                ':uid' => $user['id'],
                ':dept' => $deptId,
                ':rest' => $isRestricted,
                ':loc' => $locationName !== '' ? $locationName : null,
                ':city' => $city !== '' ? $city : null,
                ':state' => $state !== '' ? $state : null,
                ':country' => $country,
                ':lat' => $lat,
                ':lon' => $lon,
                ':csrc' => $coordSource,
                ':cts' => ($lat !== null && $lon !== null) ? gmdate('Y-m-d H:i:s') : null,
            ]);

            $id = (int)$tx->lastInsertId();
            $tx->prepare(
                'INSERT INTO incident_updates (incident_id, user_id, update_type, previous_value, new_value, note)
                 VALUES (:iid, :uid, "created", NULL, "Reported", :note)'
            )->execute([
                ':iid' => $id,
                ':uid' => $user['id'],
                ':note' => "Incident {$incNumber} reported via {$source}: {$title}",
            ]);

            return ['id' => $id, 'incident_number' => $incNumber];
        });

        AuditService::log($user['id'], $user['username'], 'incident.create', 'incidents', 'incident', (string)$created['id'], 'LOW_WRITE', [
            'incident_number' => $created['incident_number'],
            'priority' => $priority,
            'category' => $category['code'],
        ], 'success');

        AuditService::emitRealtimeEvent('incident.created', 'incidents', [
            'incident_id' => $created['id'],
            'incident_number' => $created['incident_number'],
            'title' => $title,
            'priority' => $priority,
            'city' => $city,
        ]);

        return self::getIncidentDetails($user, $created['id']);
    }

    public static function updatePriority(array $user, string|int $idOrNumber, string $priority, string $note = ''): array
    {
        if (!in_array($priority, self::VALID_PRIORITIES, true)) {
            throw new InvalidArgumentException('Invalid priority value.');
        }
        $inc = self::resolveIncidentRow($idOrNumber);
        if (!$inc) {
            throw new RuntimeException('INCIDENT_NOT_FOUND');
        }

        Database::transaction(function (PDO $tx) use ($inc, $priority, $note, $user): void {
            $tx->prepare('UPDATE incidents SET priority = :p WHERE id = :id')
               ->execute([':p' => $priority, ':id' => $inc['id']]);
            $tx->prepare(
                'INSERT INTO incident_updates (incident_id, user_id, update_type, previous_value, new_value, note)
                 VALUES (:iid, :uid, "priority_change", :prev, :next, :note)'
            )->execute([
                ':iid' => $inc['id'],
                ':uid' => $user['id'],
                ':prev' => $inc['priority'],
                ':next' => $priority,
                ':note' => $note !== '' ? $note : "Priority updated from {$inc['priority']} to {$priority}",
            ]);
        });

        AuditService::log($user['id'], $user['username'], 'incident.priority_update', 'incidents', 'incident', (string)$inc['id'], 'LOW_WRITE', [
            'incident_number' => $inc['incident_number'],
            'from' => $inc['priority'],
            'to' => $priority,
        ], 'success');

        AuditService::emitRealtimeEvent('incident.updated', 'incidents', [
            'incident_id' => (int)$inc['id'],
            'incident_number' => $inc['incident_number'],
            'priority' => $priority,
        ]);

        return self::getIncidentDetails($user, $inc['id']);
    }

    public static function updateStatus(array $user, string|int $idOrNumber, string $newStatus, string $note = '', string $resolutionSummary = ''): array
    {
        if (!in_array($newStatus, self::VALID_STATUSES, true)) {
            throw new InvalidArgumentException('Invalid incident status.');
        }
        $inc = self::resolveIncidentRow($idOrNumber);
        if (!$inc) {
            throw new RuntimeException('INCIDENT_NOT_FOUND');
        }

        if ($inc['priority'] === 'Critical' && $newStatus === 'Closed' && !AuthService::hasPermission($user, 'incidents.close_critical')) {
            throw new RuntimeException('FORBIDDEN_CLOSE_CRITICAL');
        }

        Database::transaction(function (PDO $tx) use ($inc, $newStatus, $note, $resolutionSummary, $user): void {
            $resolvedExpr = ($newStatus === 'Resolved' && $inc['resolved_at'] === null) ? 'UTC_TIMESTAMP()' : 'resolved_at';
            $closedExpr = ($newStatus === 'Closed' && $inc['closed_at'] === null) ? 'UTC_TIMESTAMP()' : 'closed_at';

            $sql = "UPDATE incidents SET status = :s, resolved_at = {$resolvedExpr}, closed_at = {$closedExpr}";
            $params = [':s' => $newStatus, ':id' => $inc['id']];
            if ($resolutionSummary !== '') {
                $sql .= ', resolution_summary = :rsum';
                $params[':rsum'] = $resolutionSummary;
            }
            $sql .= ' WHERE id = :id';
            $tx->prepare($sql)->execute($params);

            $tx->prepare(
                'INSERT INTO incident_updates (incident_id, user_id, update_type, previous_value, new_value, note)
                 VALUES (:iid, :uid, :utype, :prev, :next, :note)'
            )->execute([
                ':iid' => $inc['id'],
                ':uid' => $user['id'],
                ':utype' => ($newStatus === 'Resolved' || $newStatus === 'Closed') ? 'resolution' : 'status_change',
                ':prev' => $inc['status'],
                ':next' => $newStatus,
                ':note' => $note !== '' ? $note : "Status updated from {$inc['status']} to {$newStatus}",
            ]);
        });

        AuditService::log($user['id'], $user['username'], 'incident.status_update', 'incidents', 'incident', (string)$inc['id'], ($newStatus === 'Closed' && $inc['priority'] === 'Critical') ? 'HIGH_IMPACT' : 'LOW_WRITE', [
            'incident_number' => $inc['incident_number'],
            'from' => $inc['status'],
            'to' => $newStatus,
        ], 'success');

        AuditService::emitRealtimeEvent('incident.updated', 'incidents', [
            'incident_id' => (int)$inc['id'],
            'incident_number' => $inc['incident_number'],
            'status' => $newStatus,
        ]);

        return self::getIncidentDetails($user, $inc['id']);
    }

    public static function verifyIncident(array $user, string|int $idOrNumber, string $decision = 'verified', string $note = ''): array
    {
        if (!in_array($decision, ['verified', 'pending_verification', 'rejected'], true)) {
            throw new InvalidArgumentException('Invalid verification decision.');
        }
        $inc = self::resolveIncidentRow($idOrNumber);
        if (!$inc) {
            throw new RuntimeException('INCIDENT_NOT_FOUND');
        }

        Database::transaction(function (PDO $tx) use ($inc, $decision, $note, $user): void {
            $newStatus = $inc['status'];
            if ($decision === 'verified' && in_array($inc['status'], ['Reported', 'Pending Verification'], true)) {
                $newStatus = 'Verified';
            } elseif ($decision === 'pending_verification' && $inc['status'] === 'Reported') {
                $newStatus = 'Pending Verification';
            }

            $tx->prepare(
                'UPDATE incidents
                 SET verification_status = :vs, verified_by_user_id = :vuid, verified_at = UTC_TIMESTAMP(), status = :st
                 WHERE id = :id'
            )->execute([
                ':vs' => $decision,
                ':vuid' => $user['id'],
                ':st' => $newStatus,
                ':id' => $inc['id'],
            ]);

            $tx->prepare(
                'INSERT INTO incident_updates (incident_id, user_id, update_type, previous_value, new_value, note)
                 VALUES (:iid, :uid, "verification", :prev, :next, :note)'
            )->execute([
                ':iid' => $inc['id'],
                ':uid' => $user['id'],
                ':prev' => $inc['verification_status'],
                ':next' => $decision,
                ':note' => $note !== '' ? $note : "Verification status set to {$decision}",
            ]);
        });

        AuditService::log($user['id'], $user['username'], 'incident.verify', 'incidents', 'incident', (string)$inc['id'], 'LOW_WRITE', [
            'incident_number' => $inc['incident_number'],
            'decision' => $decision,
        ], 'success');

        AuditService::emitRealtimeEvent('incident.verified', 'incidents', [
            'incident_id' => (int)$inc['id'],
            'incident_number' => $inc['incident_number'],
            'verification_status' => $decision,
        ]);

        return self::getIncidentDetails($user, $inc['id']);
    }

    public static function addNote(array $user, string|int $idOrNumber, string $note): array
    {
        $cleanNote = Security::cleanString($note, 2000);
        if ($cleanNote === '') {
            throw new InvalidArgumentException('Note text cannot be empty.');
        }
        $inc = self::resolveIncidentRow($idOrNumber);
        if (!$inc) {
            throw new RuntimeException('INCIDENT_NOT_FOUND');
        }

        $pdo = Database::getConnection();
        $pdo->prepare(
            'INSERT INTO incident_updates (incident_id, user_id, update_type, note)
             VALUES (:iid, :uid, "field_note", :note)'
        )->execute([
            ':iid' => $inc['id'],
            ':uid' => $user['id'],
            ':note' => $cleanNote,
        ]);

        AuditService::log($user['id'], $user['username'], 'incident.note_added', 'incidents', 'incident', (string)$inc['id'], 'LOW_WRITE', [
            'incident_number' => $inc['incident_number'],
        ], 'success');

        AuditService::emitRealtimeEvent('incident.note', 'incidents', [
            'incident_id' => (int)$inc['id'],
            'incident_number' => $inc['incident_number'],
        ]);

        return self::getIncidentDetails($user, $inc['id']);
    }
}
