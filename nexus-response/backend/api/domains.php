<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/AuthService.php';
require_once __DIR__ . '/../middleware/Security.php';
require_once __DIR__ . '/../services/AuditService.php';

$method = Security::requireMethod(['GET', 'POST']);
$user = AuthService::requireAuth($method === 'POST');
$domain = $_GET['domain'] ?? '';

try {
    $pdo = Database::getConnection();

    if ($method === 'GET') {
        switch ($domain) {
            case 'alerts':
                AuthService::requirePermission($user, 'incidents.read');
                $weather = $pdo->query('SELECT * FROM weather_alerts ORDER BY fetched_at DESC, effective_at DESC LIMIT 60')->fetchAll();
                $broadcasts = $pdo->query('SELECT n.*, u.full_name AS issuer_name FROM notifications n LEFT JOIN users u ON u.id = n.created_by_user_id WHERE n.channel = "alert_broadcast" ORDER BY n.created_at DESC LIMIT 40')->fetchAll();
                Security::jsonResponse(['ok' => true, 'weather_alerts' => $weather, 'official_broadcasts' => $broadcasts]);

            case 'disasters':
                AuthService::requirePermission($user, 'incidents.read');
                $events = $pdo->query('SELECT * FROM disaster_events ORDER BY occurred_at DESC LIMIT 100')->fetchAll();
                $env = $pdo->query('SELECT * FROM environmental_readings ORDER BY measured_at DESC LIMIT 40')->fetchAll();
                Security::jsonResponse(['ok' => true, 'disaster_events' => $events, 'environmental_readings' => $env]);

            case 'transportation':
                AuthService::requirePermission($user, 'incidents.read');
                $rows = $pdo->query('SELECT * FROM transportation_disruptions ORDER BY reported_at DESC LIMIT 100')->fetchAll();
                Security::jsonResponse(['ok' => true, 'disruptions' => $rows]);

            case 'infrastructure':
                AuthService::requirePermission($user, 'incidents.read');
                $rows = $pdo->query('SELECT * FROM infrastructure_incidents ORDER BY reported_at DESC LIMIT 100')->fetchAll();
                Security::jsonResponse(['ok' => true, 'outages' => $rows]);

            case 'cyber':
                AuthService::requirePermission($user, 'cyber.read');
                $rows = $pdo->query('SELECT ci.*, u.full_name AS lead_analyst_name FROM cyber_incidents ci LEFT JOIN users u ON u.id = ci.lead_analyst_user_id ORDER BY ci.detected_at DESC LIMIT 100')->fetchAll();
                Security::jsonResponse(['ok' => true, 'cyber_incidents' => $rows]);

            case 'volunteers':
                AuthService::requirePermission($user, 'incidents.read');
                $vols = $pdo->query('SELECT * FROM volunteer_profiles ORDER BY registered_at DESC LIMIT 100')->fetchAll();
                $relief = $pdo->query('SELECT rd.*, s.name AS shelter_name FROM relief_distributions rd LEFT JOIN shelters s ON s.id = rd.shelter_id ORDER BY rd.distributed_at DESC LIMIT 100')->fetchAll();
                Security::jsonResponse(['ok' => true, 'volunteers' => $vols, 'relief_distributions' => $relief]);

            case 'missing_persons':
                AuthService::requirePermission($user, 'missing_persons.read');
                $canRestricted = AuthService::hasPermission($user, 'incidents.read_restricted');
                $rows = $pdo->query('SELECT * FROM missing_person_cases ORDER BY created_at DESC LIMIT 100')->fetchAll();
                if (!$canRestricted) {
                    foreach ($rows as &$r) {
                        if ((int)$r['is_restricted'] === 1) {
                            $r['reporter_contact'] = '[RESTRICTED - AUTHORIZED LIAISON ONLY]';
                        }
                    }
                }
                Security::jsonResponse(['ok' => true, 'cases' => $rows]);

            default:
                Security::jsonError('Unknown domain parameter.', 400, 'BAD_DOMAIN');
        }
    }

    // POST domain records
    $body = Security::readJsonBody();

    switch ($domain) {
        case 'alerts_broadcast':
            AuthService::requirePermission($user, 'alerts.broadcast');
            $title = Security::cleanString($body['title'] ?? '', 200);
            $msg = Security::cleanString($body['message'] ?? '', 2000);
            $sev = in_array($body['severity'] ?? '', ['info', 'warning', 'critical'], true) ? $body['severity'] : 'critical';
            if ($title === '' || $msg === '') {
                Security::jsonError('title and message are required.', 400, 'VALIDATION_ERROR');
            }
            $pdo->prepare(
                'INSERT INTO notifications (incident_id, severity, channel, title, message, created_by_user_id)
                 VALUES (:iid, :sev, "alert_broadcast", :title, :msg, :uid)'
            )->execute([
                ':iid' => !empty($body['incident_id']) ? (int)$body['incident_id'] : null,
                ':sev' => $sev,
                ':title' => $title,
                ':msg' => $msg,
                ':uid' => $user['id'],
            ]);
            AuditService::log($user['id'], $user['username'], 'alert.broadcast', 'alerts', 'notification', null, 'HIGH_IMPACT', ['title' => $title, 'severity' => $sev], 'success');
            AuditService::emitRealtimeEvent('alert.broadcast', 'alerts', ['title' => $title, 'severity' => $sev]);
            Security::jsonResponse(['ok' => true], 201);

        case 'transportation':
            AuthService::requirePermission($user, 'transport.manage');
            $road = Security::cleanString($body['road_or_route_name'] ?? '', 200);
            if ($road === '') {
                Security::jsonError('road_or_route_name is required.', 400, 'VALIDATION_ERROR');
            }
            $pdo->prepare(
                'INSERT INTO transportation_disruptions (incident_id, disruption_type, road_or_route_name, direction, city, latitude, longitude, severity, status, detour_notes, source, reported_by_user_id)
                 VALUES (:iid, :dt, :road, :dir, :city, :lat, :lon, :sev, "Active", :det, "human_operator", :uid)'
            )->execute([
                ':iid' => !empty($body['incident_id']) ? (int)$body['incident_id'] : null,
                ':dt' => (string)($body['disruption_type'] ?? 'Road Closure'),
                ':road' => $road,
                ':dir' => Security::cleanString($body['direction'] ?? '', 80),
                ':city' => Security::cleanString($body['city'] ?? '', 120),
                ':lat' => Security::validateLatitude($body['latitude'] ?? null),
                ':lon' => Security::validateLongitude($body['longitude'] ?? null),
                ':sev' => (string)($body['severity'] ?? 'High'),
                ':det' => Security::cleanString($body['detour_notes'] ?? '', 1000),
                ':uid' => $user['id'],
            ]);
            AuditService::log($user['id'], $user['username'], 'transport.disruption_created', 'transportation', 'transportation_disruption', null, 'LOW_WRITE', $body, 'success');
            AuditService::emitRealtimeEvent('transportation.updated', 'transportation', ['road' => $road]);
            Security::jsonResponse(['ok' => true], 201);

        case 'infrastructure':
            AuthService::requirePermission($user, 'infrastructure.manage');
            $area = Security::cleanString($body['affected_area'] ?? '', 200);
            if ($area === '') {
                Security::jsonError('affected_area is required.', 400, 'VALIDATION_ERROR');
            }
            $pdo->prepare(
                'INSERT INTO infrastructure_incidents (incident_id, utility_type, provider_name, affected_area, estimated_affected_customers, severity, status, latitude, longitude, restoration_eta, reported_by_user_id)
                 VALUES (:iid, :ut, :prov, :area, :cust, :sev, "Reported", :lat, :lon, :eta, :uid)'
            )->execute([
                ':iid' => !empty($body['incident_id']) ? (int)$body['incident_id'] : null,
                ':ut' => (string)($body['utility_type'] ?? 'Electricity'),
                ':prov' => Security::cleanString($body['provider_name'] ?? '', 150),
                ':area' => $area,
                ':cust' => !empty($body['estimated_affected_customers']) ? (int)$body['estimated_affected_customers'] : null,
                ':sev' => (string)($body['severity'] ?? 'High'),
                ':lat' => Security::validateLatitude($body['latitude'] ?? null),
                ':lon' => Security::validateLongitude($body['longitude'] ?? null),
                ':eta' => !empty($body['restoration_eta']) ? str_replace('T', ' ', substr((string)$body['restoration_eta'], 0, 19)) : null,
                ':uid' => $user['id'],
            ]);
            AuditService::log($user['id'], $user['username'], 'infrastructure.outage_created', 'infrastructure', 'infrastructure_incident', null, 'LOW_WRITE', $body, 'success');
            AuditService::emitRealtimeEvent('infrastructure.updated', 'infrastructure', ['area' => $area]);
            Security::jsonResponse(['ok' => true], 201);

        case 'cyber':
            AuthService::requirePermission($user, 'cyber.manage');
            $title = Security::cleanString($body['title'] ?? '', 200);
            $target = Security::cleanString($body['target_system'] ?? '', 200);
            if ($title === '' || $target === '') {
                Security::jsonError('title and target_system are required.', 400, 'VALIDATION_ERROR');
            }
            $code = 'CYB-' . gmdate('Ymd') . '-' . random_int(100, 999);
            $pdo->prepare(
                'INSERT INTO cyber_incidents (incident_id, case_code, title, category, target_system, severity, containment_status, affected_services, lead_analyst_user_id, recovery_notes, is_restricted)
                 VALUES (:iid, :cc, :title, :cat, :ts, :sev, "Detected", :aff, :uid, :notes, 1)'
            )->execute([
                ':iid' => !empty($body['incident_id']) ? (int)$body['incident_id'] : null,
                ':cc' => $code,
                ':title' => $title,
                ':cat' => (string)($body['category'] ?? 'Critical System Outage'),
                ':ts' => $target,
                ':sev' => (string)($body['severity'] ?? 'High'),
                ':aff' => Security::cleanString($body['affected_services'] ?? '', 1000),
                ':uid' => $user['id'],
                ':notes' => Security::cleanString($body['recovery_notes'] ?? '', 2000),
            ]);
            AuditService::log($user['id'], $user['username'], 'cyber.incident_created', 'cyber_crisis', 'cyber_incident', $code, 'HIGH_IMPACT', ['title' => $title, 'target' => $target], 'success');
            Security::jsonResponse(['ok' => true, 'case_code' => $code], 201);

        case 'volunteers':
            AuthService::requirePermission($user, 'volunteers.manage');
            $name = Security::cleanString($body['full_name'] ?? '', 150);
            $phone = Security::cleanString($body['phone'] ?? '', 40);
            $skills = Security::cleanString($body['skills'] ?? '', 255);
            if ($name === '' || $phone === '' || $skills === '') {
                Security::jsonError('full_name, phone, and skills are required.', 400, 'VALIDATION_ERROR');
            }
            $pdo->prepare(
                'INSERT INTO volunteer_profiles (full_name, phone, email, city, skills, certifications, availability_status, verification_status, verified_by_user_id)
                 VALUES (:fn, :ph, :em, :city, :sk, :cert, "Available", "Verified", :uid)'
            )->execute([
                ':fn' => $name,
                ':ph' => $phone,
                ':em' => Security::cleanString($body['email'] ?? '', 150),
                ':city' => Security::cleanString($body['city'] ?? '', 120),
                ':sk' => $skills,
                ':cert' => Security::cleanString($body['certifications'] ?? '', 255),
                ':uid' => $user['id'],
            ]);
            AuditService::log($user['id'], $user['username'], 'volunteers.registered', 'volunteers', 'volunteer', $name, 'LOW_WRITE', $body, 'success');
            Security::jsonResponse(['ok' => true], 201);

        case 'relief_distribution':
            AuthService::requirePermission($user, 'volunteers.manage');
            $desc = Security::cleanString($body['item_description'] ?? '', 255);
            $qty = (float)($body['quantity'] ?? 0);
            $unit = Security::cleanString($body['unit'] ?? 'units', 40);
            if ($desc === '' || $qty <= 0) {
                Security::jsonError('item_description and positive quantity are required.', 400, 'VALIDATION_ERROR');
            }
            $pdo->prepare(
                'INSERT INTO relief_distributions (incident_id, shelter_id, distribution_type, item_description, quantity, unit, recipient_count, distributed_by_user_id, notes)
                 VALUES (:iid, :sid, :dt, :desc, :qty, :unit, :rec, :uid, :notes)'
            )->execute([
                ':iid' => !empty($body['incident_id']) ? (int)$body['incident_id'] : null,
                ':sid' => !empty($body['shelter_id']) ? (int)$body['shelter_id'] : null,
                ':dt' => (string)($body['distribution_type'] ?? 'Food'),
                ':desc' => $desc,
                ':qty' => $qty,
                ':unit' => $unit,
                ':rec' => !empty($body['recipient_count']) ? (int)$body['recipient_count'] : null,
                ':uid' => $user['id'],
                ':notes' => Security::cleanString($body['notes'] ?? '', 1000),
            ]);
            AuditService::log($user['id'], $user['username'], 'relief.distribution_logged', 'volunteers', 'relief_distribution', null, 'LOW_WRITE', $body, 'success');
            Security::jsonResponse(['ok' => true], 201);

        case 'missing_persons':
            AuthService::requirePermission($user, 'missing_persons.manage');
            $pname = Security::cleanString($body['person_name'] ?? '', 150);
            $pdesc = Security::cleanString($body['physical_description'] ?? '', 2000);
            $rname = Security::cleanString($body['reporter_name'] ?? '', 150);
            $rcont = Security::cleanString($body['reporter_contact'] ?? '', 150);
            if ($pname === '' || $pdesc === '' || $rname === '' || $rcont === '') {
                Security::jsonError('person_name, physical_description, reporter_name, and reporter_contact are required.', 400, 'VALIDATION_ERROR');
            }
            $caseNum = 'MP-' . gmdate('Ymd') . '-' . random_int(100, 999);
            $pdo->prepare(
                'INSERT INTO missing_person_cases (case_number, incident_id, case_type, person_name, age, gender, physical_description, last_seen_location, last_seen_latitude, last_seen_longitude, last_seen_at, reporter_name, reporter_contact, verification_status, reported_by_user_id, is_restricted)
                 VALUES (:cn, :iid, :ct, :pn, :age, :gen, :pd, :loc, :lat, :lon, :lsa, :rn, :rc, "Pending Verification", :uid, 1)'
            )->execute([
                ':cn' => $caseNum,
                ':iid' => !empty($body['incident_id']) ? (int)$body['incident_id'] : null,
                ':ct' => (string)($body['case_type'] ?? 'Missing'),
                ':pn' => $pname,
                ':age' => !empty($body['age']) ? (int)$body['age'] : null,
                ':gen' => Security::cleanString($body['gender'] ?? '', 32),
                ':pd' => $pdesc,
                ':loc' => Security::cleanString($body['last_seen_location'] ?? '', 255),
                ':lat' => Security::validateLatitude($body['last_seen_latitude'] ?? null),
                ':lon' => Security::validateLongitude($body['last_seen_longitude'] ?? null),
                ':lsa' => !empty($body['last_seen_at']) ? str_replace('T', ' ', substr((string)$body['last_seen_at'], 0, 19)) : null,
                ':rn' => $rname,
                ':rc' => $rcont,
                ':uid' => $user['id'],
            ]);
            AuditService::log($user['id'], $user['username'], 'missing_person.created', 'missing_persons', 'missing_person_case', $caseNum, 'LOW_WRITE', ['case_type' => $body['case_type'] ?? 'Missing'], 'success');
            Security::jsonResponse(['ok' => true, 'case_number' => $caseNum], 201);

        default:
            Security::jsonError('Unknown POST domain.', 400, 'BAD_DOMAIN');
    }
} catch (Throwable $e) {
    Security::jsonError('Domain API error: ' . $e->getMessage(), 500, 'SERVER_ERROR');
}
