<?php
declare(strict_types=1);

require_once __DIR__ . '/../database/Database.php';
require_once __DIR__ . '/AuditService.php';

final class ResourceService
{
    public static function listAmbulances(?string $status = null): array
    {
        $pdo = Database::getConnection();
        $where = '1=1';
        $params = [];
        if ($status !== null && $status !== '') {
            $where = 'a.status = :st';
            $params[':st'] = $status;
        }
        $stmt = $pdo->prepare(
            "SELECT a.*, h.name AS hospital_name, h.city AS hospital_city, t.team_code, t.name AS team_name
             FROM ambulances a
             LEFT JOIN hospitals h ON h.id = a.hospital_id
             LEFT JOIN response_teams t ON t.id = a.team_id
             WHERE {$where}
             ORDER BY FIELD(a.status, 'Available','Assigned','Deployed','Unavailable','Under Maintenance'), a.unit_code ASC"
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function findNearestAvailableAmbulance(float $lat, float $lon): ?array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT a.*, h.name AS hospital_name,
                    (6371 * ACOS(LEAST(1, GREATEST(-1, COS(RADIANS(:lat1)) * COS(RADIANS(a.current_latitude)) * COS(RADIANS(a.current_longitude) - RADIANS(:lon1)) + SIN(RADIANS(:lat2)) * SIN(RADIANS(a.current_latitude)))))) AS distance_km
             FROM ambulances a
             LEFT JOIN hospitals h ON h.id = a.hospital_id
             WHERE a.status = "Available" AND a.current_latitude IS NOT NULL AND a.current_longitude IS NOT NULL
             ORDER BY distance_km ASC
             LIMIT 1'
        );
        $stmt->execute([':lat1' => $lat, ':lon1' => $lon, ':lat2' => $lat]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function listHospitals(bool $availableCapacityOnly = false, ?string $city = null): array
    {
        $pdo = Database::getConnection();
        $where = ['1=1'];
        $params = [];
        if ($availableCapacityOnly) {
            $where[] = 'h.emergency_department_open = 1 AND (h.available_beds > 0 OR h.icu_beds_available > 0)';
        }
        if ($city !== null && $city !== '') {
            $where[] = 'h.city LIKE :city';
            $params[':city'] = '%' . $city . '%';
        }
        $stmt = $pdo->prepare(
            'SELECT h.* FROM hospitals h WHERE ' . implode(' AND ', $where) . ' ORDER BY h.available_beds DESC, h.name ASC'
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function listShelters(?string $city = null, bool $openWithCapacityOnly = false): array
    {
        $pdo = Database::getConnection();
        $where = ['1=1'];
        $params = [];
        if ($city !== null && $city !== '') {
            $where[] = 's.city LIKE :city';
            $params[':city'] = '%' . $city . '%';
        }
        if ($openWithCapacityOnly) {
            $where[] = 's.status = "Open" AND COALESCE(sc.available_capacity, 0) > 0';
        }
        $stmt = $pdo->prepare(
            'SELECT s.*, sc.total_capacity, sc.current_occupancy, sc.available_capacity, sc.recorded_at AS capacity_recorded_at
             FROM shelters s
             LEFT JOIN shelter_capacity sc ON sc.id = (
                 SELECT sc2.id FROM shelter_capacity sc2 WHERE sc2.shelter_id = s.id ORDER BY sc2.recorded_at DESC, sc2.id DESC LIMIT 1
             )
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY s.status ASC, s.name ASC'
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function findNearestAvailableShelter(?float $lat = null, ?float $lon = null, ?string $city = null): ?array
    {
        $pdo = Database::getConnection();
        $params = [];
        $where = ['s.status = "Open"', 'COALESCE(sc.available_capacity, 0) > 0'];
        if ($city !== null && $city !== '') {
            $where[] = 's.city LIKE :city';
            $params[':city'] = '%' . $city . '%';
        }

        if ($lat !== null && $lon !== null) {
            $where[] = 's.latitude IS NOT NULL AND s.longitude IS NOT NULL';
            $dist = '(6371 * ACOS(LEAST(1, GREATEST(-1, COS(RADIANS(:lat1)) * COS(RADIANS(s.latitude)) * COS(RADIANS(s.longitude) - RADIANS(:lon1)) + SIN(RADIANS(:lat2)) * SIN(RADIANS(s.latitude)))))) AS distance_km';
            $params[':lat1'] = $lat;
            $params[':lon1'] = $lon;
            $params[':lat2'] = $lat;
            $order = 'distance_km ASC';
        } else {
            $dist = 'NULL AS distance_km';
            $order = 'sc.available_capacity DESC';
        }

        $stmt = $pdo->prepare(
            "SELECT s.*, sc.total_capacity, sc.current_occupancy, sc.available_capacity, sc.recorded_at AS capacity_recorded_at, {$dist}
             FROM shelters s
             JOIN shelter_capacity sc ON sc.id = (
                 SELECT sc2.id FROM shelter_capacity sc2 WHERE sc2.shelter_id = s.id ORDER BY sc2.recorded_at DESC, sc2.id DESC LIMIT 1
             )
             WHERE " . implode(' AND ', $where) . "
             ORDER BY {$order}
             LIMIT 1"
        );
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function listResponseTeams(?string $status = null, ?string $teamType = null): array
    {
        $pdo = Database::getConnection();
        $where = ['t.is_active = 1'];
        $params = [];
        if ($status !== null && $status !== '') {
            $where[] = 't.status = :st';
            $params[':st'] = $status;
        }
        if ($teamType !== null && $teamType !== '') {
            $where[] = 't.team_type = :tt';
            $params[':tt'] = $teamType;
        }
        $stmt = $pdo->prepare(
            'SELECT t.*, d.code AS department_code, d.name AS department_name,
                    i.incident_number AS assigned_incident_number, i.title AS assigned_incident_title,
                    (SELECT COUNT(*) FROM team_members tm WHERE tm.team_id = t.id) AS member_count
             FROM response_teams t
             JOIN emergency_departments d ON d.id = t.department_id
             LEFT JOIN incidents i ON i.id = t.assigned_incident_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY FIELD(t.status, "Available","Assigned","Deployed","Unavailable","Under Maintenance"), t.team_code ASC'
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function listResourceShortages(): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->query(
            'SELECT r.*, d.name AS department_name
             FROM resources r
             LEFT JOIN emergency_departments d ON d.id = r.department_id
             WHERE r.quantity_available <= r.minimum_threshold OR r.status = "Unavailable"
             ORDER BY (r.minimum_threshold - r.quantity_available) DESC, r.name ASC'
        );
        return $stmt->fetchAll();
    }

    public static function dispatchTeamToIncident(array $user, int $incidentId, int $teamId, string $notes = ''): array
    {
        $result = Database::transaction(function (PDO $tx) use ($user, $incidentId, $teamId, $notes): array {
            $iStmt = $tx->prepare('SELECT * FROM incidents WHERE id = :id FOR UPDATE');
            $iStmt->execute([':id' => $incidentId]);
            $inc = $iStmt->fetch();
            if (!$inc) {
                throw new RuntimeException('INCIDENT_NOT_FOUND');
            }

            $tStmt = $tx->prepare('SELECT * FROM response_teams WHERE id = :id AND is_active = 1 FOR UPDATE');
            $tStmt->execute([':id' => $teamId]);
            $team = $tStmt->fetch();
            if (!$team) {
                throw new RuntimeException('TEAM_NOT_FOUND');
            }
            if ($team['status'] !== 'Available') {
                throw new RuntimeException('TEAM_NOT_AVAILABLE');
            }

            $tx->prepare('UPDATE response_teams SET status = "Assigned", assigned_incident_id = :iid WHERE id = :tid')
               ->execute([':iid' => $incidentId, ':tid' => $teamId]);

            if (in_array($inc['status'], ['Reported', 'Pending Verification', 'Verified'], true)) {
                $tx->prepare('UPDATE incidents SET status = "Assigned", assigned_department_id = COALESCE(assigned_department_id, :did) WHERE id = :iid')
                   ->execute([':did' => $team['department_id'], ':iid' => $incidentId]);
            }

            $noteMsg = $notes !== '' ? $notes : "Response team {$team['team_code']} ({$team['name']}) assigned to incident {$inc['incident_number']}.";
            $tx->prepare(
                'INSERT INTO incident_updates (incident_id, user_id, update_type, previous_value, new_value, note)
                 VALUES (:iid, :uid, "assignment", :prev, :next, :note)'
            )->execute([
                ':iid' => $incidentId,
                ':uid' => $user['id'],
                ':prev' => $inc['status'],
                ':next' => 'Assigned',
                ':note' => $noteMsg,
            ]);

            $tx->prepare(
                'INSERT INTO notifications (incident_id, severity, channel, title, message, created_by_user_id)
                 VALUES (:iid, "warning", "team_dispatch", :title, :msg, :uid)'
            )->execute([
                ':iid' => $incidentId,
                ':title' => "Dispatch Assignment: {$team['team_code']} -> {$inc['incident_number']}",
                ':msg' => $noteMsg,
                ':uid' => $user['id'],
            ]);

            return ['incident' => $inc, 'team' => $team];
        });

        AuditService::log($user['id'], $user['username'], 'dispatch.team_assigned', 'dispatch', 'response_team', (string)$teamId, 'HIGH_IMPACT', [
            'incident_id' => $incidentId,
            'incident_number' => $result['incident']['incident_number'],
            'team_code' => $result['team']['team_code'],
        ], 'success');

        AuditService::emitRealtimeEvent('dispatch.team_assigned', 'dispatch', [
            'incident_id' => $incidentId,
            'incident_number' => $result['incident']['incident_number'],
            'team_id' => $teamId,
            'team_code' => $result['team']['team_code'],
        ]);

        return $result;
    }

    public static function dispatchAmbulanceToIncident(array $user, int $incidentId, int $ambulanceId, string $notes = ''): array
    {
        $result = Database::transaction(function (PDO $tx) use ($user, $incidentId, $ambulanceId, $notes): array {
            $iStmt = $tx->prepare('SELECT * FROM incidents WHERE id = :id FOR UPDATE');
            $iStmt->execute([':id' => $incidentId]);
            $inc = $iStmt->fetch();
            if (!$inc) {
                throw new RuntimeException('INCIDENT_NOT_FOUND');
            }

            $aStmt = $tx->prepare('SELECT * FROM ambulances WHERE id = :id FOR UPDATE');
            $aStmt->execute([':id' => $ambulanceId]);
            $amb = $aStmt->fetch();
            if (!$amb) {
                throw new RuntimeException('AMBULANCE_NOT_FOUND');
            }
            if ($amb['status'] !== 'Available') {
                throw new RuntimeException('AMBULANCE_NOT_AVAILABLE');
            }

            $tx->prepare('UPDATE ambulances SET status = "Assigned", assigned_incident_id = :iid WHERE id = :aid')
               ->execute([':iid' => $incidentId, ':aid' => $ambulanceId]);

            if (in_array($inc['status'], ['Reported', 'Pending Verification', 'Verified'], true)) {
                $tx->prepare('UPDATE incidents SET status = "Assigned" WHERE id = :iid')
                   ->execute([':iid' => $incidentId]);
            }

            $noteMsg = $notes !== '' ? $notes : "Ambulance {$amb['unit_code']} ({$amb['vehicle_type']}) dispatched to incident {$inc['incident_number']}.";
            $tx->prepare(
                'INSERT INTO incident_updates (incident_id, user_id, update_type, previous_value, new_value, note)
                 VALUES (:iid, :uid, "assignment", :prev, :next, :note)'
            )->execute([
                ':iid' => $incidentId,
                ':uid' => $user['id'],
                ':prev' => $inc['status'],
                ':next' => 'Assigned',
                ':note' => $noteMsg,
            ]);

            $tx->prepare(
                'INSERT INTO notifications (incident_id, severity, channel, title, message, created_by_user_id)
                 VALUES (:iid, "critical", "team_dispatch", :title, :msg, :uid)'
            )->execute([
                ':iid' => $incidentId,
                ':title' => "Ambulance Dispatched: {$amb['unit_code']} -> {$inc['incident_number']}",
                ':msg' => $noteMsg,
                ':uid' => $user['id'],
            ]);

            return ['incident' => $inc, 'ambulance' => $amb];
        });

        AuditService::log($user['id'], $user['username'], 'dispatch.ambulance_dispatched', 'medical', 'ambulance', (string)$ambulanceId, 'HIGH_IMPACT', [
            'incident_id' => $incidentId,
            'incident_number' => $result['incident']['incident_number'],
            'unit_code' => $result['ambulance']['unit_code'],
        ], 'success');

        AuditService::emitRealtimeEvent('dispatch.ambulance_dispatched', 'medical', [
            'incident_id' => $incidentId,
            'incident_number' => $result['incident']['incident_number'],
            'ambulance_id' => $ambulanceId,
            'unit_code' => $result['ambulance']['unit_code'],
        ]);

        return $result;
    }

    public static function notifyAssignedTeams(array $user, int $incidentId, string $message, string $severity = 'warning'): array
    {
        $pdo = Database::getConnection();
        $iStmt = $pdo->prepare('SELECT * FROM incidents WHERE id = :id LIMIT 1');
        $iStmt->execute([':id' => $incidentId]);
        $inc = $iStmt->fetch();
        if (!$inc) {
            throw new RuntimeException('INCIDENT_NOT_FOUND');
        }

        $tStmt = $pdo->prepare('SELECT id, team_code, name FROM response_teams WHERE assigned_incident_id = :iid');
        $tStmt->execute([':iid' => $incidentId]);
        $teams = $tStmt->fetchAll();

        $aStmt = $pdo->prepare('SELECT id, unit_code FROM ambulances WHERE assigned_incident_id = :iid');
        $aStmt->execute([':iid' => $incidentId]);
        $ambs = $aStmt->fetchAll();

        if (count($teams) === 0 && count($ambs) === 0) {
            throw new RuntimeException('NO_ASSIGNED_UNITS_TO_NOTIFY');
        }

        $teamNames = array_merge(
            array_map(fn($t) => $t['team_code'], $teams),
            array_map(fn($a) => $a['unit_code'], $ambs)
        );
        $targetsText = implode(', ', $teamNames);
        $fullMessage = "[Targets: {$targetsText}] " . $message;

        $pdo->prepare(
            'INSERT INTO notifications (incident_id, severity, channel, title, message, created_by_user_id)
             VALUES (:iid, :sev, "team_dispatch", :title, :msg, :uid)'
        )->execute([
            ':iid' => $incidentId,
            ':sev' => in_array($severity, ['info', 'warning', 'critical'], true) ? $severity : 'warning',
            ':title' => "Command Notification for {$inc['incident_number']}",
            ':msg' => $fullMessage,
            ':uid' => $user['id'],
        ]);

        $pdo->prepare(
            'INSERT INTO incident_updates (incident_id, user_id, update_type, note)
             VALUES (:iid, :uid, "field_note", :note)'
        )->execute([
            ':iid' => $incidentId,
            ':uid' => $user['id'],
            ':note' => "Notification sent to {$targetsText}: {$message}",
        ]);

        AuditService::log($user['id'], $user['username'], 'dispatch.team_notified', 'notifications', 'incident', (string)$incidentId, 'HIGH_IMPACT', [
            'targets' => $teamNames,
            'message' => $message,
        ], 'success');

        AuditService::emitRealtimeEvent('notification.created', 'notifications', [
            'incident_id' => $incidentId,
            'incident_number' => $inc['incident_number'],
            'targets' => $teamNames,
        ]);

        return ['incident' => $inc, 'notified_units' => $teamNames];
    }
}
