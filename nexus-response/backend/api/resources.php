<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/AuthService.php';
require_once __DIR__ . '/../middleware/Security.php';
require_once __DIR__ . '/../services/ResourceService.php';
require_once __DIR__ . '/../services/AuditService.php';

$method = Security::requireMethod(['GET', 'POST']);
$user = AuthService::requireAuth($method === 'POST');
$action = $_GET['action'] ?? 'overview';

try {
    $pdo = Database::getConnection();

    if ($method === 'GET') {
        if ($action === 'overview' || $action === 'teams') {
            AuthService::requirePermission($user, 'incidents.read');
            $teams = ResourceService::listResponseTeams($_GET['status'] ?? null, $_GET['team_type'] ?? null);
            if ($action === 'teams') {
                Security::jsonResponse(['ok' => true, 'teams' => $teams]);
            }
        }
        if ($action === 'ambulances') {
            AuthService::requirePermission($user, 'medical.read');
            Security::jsonResponse(['ok' => true, 'ambulances' => ResourceService::listAmbulances($_GET['status'] ?? null)]);
        }
        if ($action === 'hospitals') {
            AuthService::requirePermission($user, 'medical.read');
            Security::jsonResponse(['ok' => true, 'hospitals' => ResourceService::listHospitals(!empty($_GET['available_only']), $_GET['city'] ?? null)]);
        }
        if ($action === 'fire_stations') {
            AuthService::requirePermission($user, 'fire.read');
            $rows = $pdo->query('SELECT * FROM fire_stations ORDER BY name ASC')->fetchAll();
            Security::jsonResponse(['ok' => true, 'fire_stations' => $rows]);
        }
        if ($action === 'police_units') {
            AuthService::requirePermission($user, 'public_safety.read');
            $rows = $pdo->query('SELECT * FROM police_units ORDER BY station_name ASC')->fetchAll();
            Security::jsonResponse(['ok' => true, 'police_units' => $rows]);
        }
        if ($action === 'shelters') {
            AuthService::requirePermission($user, 'shelters.read');
            Security::jsonResponse(['ok' => true, 'shelters' => ResourceService::listShelters($_GET['city'] ?? null, !empty($_GET['open_only']))]);
        }
        if ($action === 'inventory') {
            AuthService::requirePermission($user, 'resources.read');
            $rows = $pdo->query(
                'SELECT r.*, d.name AS department_name FROM resources r LEFT JOIN emergency_departments d ON d.id = r.department_id ORDER BY r.category ASC, r.name ASC'
            )->fetchAll();
            Security::jsonResponse(['ok' => true, 'resources' => $rows, 'shortages' => ResourceService::listResourceShortages()]);
        }
        if ($action === 'overview') {
            Security::jsonResponse([
                'ok' => true,
                'teams' => ResourceService::listResponseTeams(),
                'ambulances' => AuthService::hasPermission($user, 'medical.read') ? ResourceService::listAmbulances() : [],
                'hospitals' => AuthService::hasPermission($user, 'medical.read') ? ResourceService::listHospitals() : [],
                'shelters' => AuthService::hasPermission($user, 'shelters.read') ? ResourceService::listShelters() : [],
                'resources' => AuthService::hasPermission($user, 'resources.read') ? $pdo->query('SELECT r.*, d.name AS department_name FROM resources r LEFT JOIN emergency_departments d ON d.id = r.department_id ORDER BY r.name ASC')->fetchAll() : [],
                'shortages' => AuthService::hasPermission($user, 'resources.read') ? ResourceService::listResourceShortages() : [],
            ]);
        }
        Security::jsonError('Unsupported GET resource action.', 400, 'BAD_ACTION');
    }

    // POST actions
    $body = Security::readJsonBody();

    if ($action === 'register_team') {
        AuthService::requirePermission($user, 'resources.manage');
        $code = strtoupper(Security::cleanString($body['team_code'] ?? '', 40));
        $name = Security::cleanString($body['name'] ?? '', 150);
        $deptId = (int)($body['department_id'] ?? 1);
        $type = (string)($body['team_type'] ?? 'fire_rescue');
        if ($code === '' || $name === '') {
            Security::jsonError('team_code and name are required.', 400, 'VALIDATION_ERROR');
        }
        $pdo->prepare(
            'INSERT INTO response_teams (team_code, name, department_id, team_type, status, base_location, current_latitude, current_longitude, location_source, location_timestamp, contact_channel)
             VALUES (:c, :n, :d, :t, "Available", :bl, :lat, :lon, :lsrc, :lts, :ch)'
        )->execute([
            ':c' => $code,
            ':n' => $name,
            ':d' => $deptId,
            ':t' => $type,
            ':bl' => Security::cleanString($body['base_location'] ?? '', 255),
            ':lat' => Security::validateLatitude($body['latitude'] ?? null),
            ':lon' => Security::validateLongitude($body['longitude'] ?? null),
            ':lsrc' => !empty($body['latitude']) ? 'operator_verified_base' : null,
            ':lts' => !empty($body['latitude']) ? gmdate('Y-m-d H:i:s') : null,
            ':ch' => Security::cleanString($body['contact_channel'] ?? '', 100),
        ]);
        AuditService::log($user['id'], $user['username'], 'resource.team_registered', 'resources', 'response_team', $code, 'LOW_WRITE', $body, 'success');
        AuditService::emitRealtimeEvent('resource.updated', 'resources', ['type' => 'response_team', 'code' => $code]);
        Security::jsonResponse(['ok' => true, 'teams' => ResourceService::listResponseTeams()], 201);
    }

    if ($action === 'register_hospital') {
        AuthService::requirePermission($user, 'medical.manage');
        $code = strtoupper(Security::cleanString($body['facility_code'] ?? '', 48));
        $name = Security::cleanString($body['name'] ?? '', 200);
        if ($code === '' || $name === '') {
            Security::jsonError('facility_code and name are required.', 400, 'VALIDATION_ERROR');
        }
        $totalBeds = isset($body['total_beds']) && $body['total_beds'] !== '' ? (int)$body['total_beds'] : null;
        $availBeds = isset($body['available_beds']) && $body['available_beds'] !== '' ? (int)$body['available_beds'] : null;
        $icuBeds = isset($body['icu_beds_available']) && $body['icu_beds_available'] !== '' ? (int)$body['icu_beds_available'] : null;

        $pdo->prepare(
            'INSERT INTO hospitals (facility_code, name, address, city, state, latitude, longitude, phone, emergency_department_open, total_beds, available_beds, icu_beds_available, trauma_level, capacity_verified, verification_source, source_updated_at, updated_by_user_id)
             VALUES (:c, :n, :addr, :city, :st, :lat, :lon, :ph, :ed, :tb, :ab, :ib, :tl, :cv, :vs, UTC_TIMESTAMP(), :uid)
             ON DUPLICATE KEY UPDATE name = VALUES(name), available_beds = VALUES(available_beds), icu_beds_available = VALUES(icu_beds_available), emergency_department_open = VALUES(emergency_department_open), capacity_verified = VALUES(capacity_verified), source_updated_at = UTC_TIMESTAMP(), updated_by_user_id = VALUES(updated_by_user_id)'
        )->execute([
            ':c' => $code,
            ':n' => $name,
            ':addr' => Security::cleanString($body['address'] ?? '', 255),
            ':city' => Security::cleanString($body['city'] ?? '', 120),
            ':st' => Security::cleanString($body['state'] ?? '', 120),
            ':lat' => Security::validateLatitude($body['latitude'] ?? null),
            ':lon' => Security::validateLongitude($body['longitude'] ?? null),
            ':ph' => Security::cleanString($body['phone'] ?? '', 40),
            ':ed' => isset($body['emergency_department_open']) ? ((int)$body['emergency_department_open'] ? 1 : 0) : 1,
            ':tb' => $totalBeds,
            ':ab' => $availBeds,
            ':ib' => $icuBeds,
            ':tl' => Security::cleanString($body['trauma_level'] ?? '', 32),
            ':cv' => ($availBeds !== null) ? 1 : 0,
            ':vs' => Security::cleanString($body['verification_source'] ?? 'operator_verified', 120),
            ':uid' => $user['id'],
        ]);
        AuditService::log($user['id'], $user['username'], 'medical.hospital_saved', 'medical', 'hospital', $code, 'LOW_WRITE', $body, 'success');
        AuditService::emitRealtimeEvent('medical.updated', 'medical', ['type' => 'hospital', 'code' => $code]);
        Security::jsonResponse(['ok' => true, 'hospitals' => ResourceService::listHospitals()], 201);
    }

    if ($action === 'register_ambulance') {
        AuthService::requirePermission($user, 'medical.manage');
        $code = strtoupper(Security::cleanString($body['unit_code'] ?? '', 48));
        if ($code === '') {
            Security::jsonError('unit_code is required.', 400, 'VALIDATION_ERROR');
        }
        $lat = Security::validateLatitude($body['latitude'] ?? null);
        $lon = Security::validateLongitude($body['longitude'] ?? null);
        $pdo->prepare(
            'INSERT INTO ambulances (unit_code, registration_number, hospital_id, vehicle_type, status, current_latitude, current_longitude, location_source, location_timestamp, crew_count)
             VALUES (:c, :reg, :hid, :vt, "Available", :lat, :lon, :lsrc, :lts, :crew)'
        )->execute([
            ':c' => $code,
            ':reg' => Security::cleanString($body['registration_number'] ?? '', 48),
            ':hid' => !empty($body['hospital_id']) ? (int)$body['hospital_id'] : null,
            ':vt' => (string)($body['vehicle_type'] ?? 'ALS'),
            ':lat' => $lat,
            ':lon' => $lon,
            ':lsrc' => ($lat !== null && $lon !== null) ? Security::cleanString($body['location_source'] ?? 'verified_station_coord', 100) : null,
            ':lts' => ($lat !== null && $lon !== null) ? gmdate('Y-m-d H:i:s') : null,
            ':crew' => !empty($body['crew_count']) ? (int)$body['crew_count'] : null,
        ]);
        AuditService::log($user['id'], $user['username'], 'medical.ambulance_registered', 'medical', 'ambulance', $code, 'LOW_WRITE', $body, 'success');
        AuditService::emitRealtimeEvent('medical.updated', 'medical', ['type' => 'ambulance', 'code' => $code]);
        Security::jsonResponse(['ok' => true, 'ambulances' => ResourceService::listAmbulances()], 201);
    }

    if ($action === 'register_fire_station') {
        AuthService::requirePermission($user, 'fire.manage');
        $code = strtoupper(Security::cleanString($body['station_code'] ?? '', 48));
        $name = Security::cleanString($body['name'] ?? '', 200);
        if ($code === '' || $name === '') {
            Security::jsonError('station_code and name are required.', 400, 'VALIDATION_ERROR');
        }
        $pdo->prepare(
            'INSERT INTO fire_stations (station_code, name, address, city, state, latitude, longitude, phone, apparatus_count, personnel_count, source, source_updated_at)
             VALUES (:c, :n, :addr, :city, :st, :lat, :lon, :ph, :ac, :pc, "operator_verified", UTC_TIMESTAMP())'
        )->execute([
            ':c' => $code,
            ':n' => $name,
            ':addr' => Security::cleanString($body['address'] ?? '', 255),
            ':city' => Security::cleanString($body['city'] ?? '', 120),
            ':st' => Security::cleanString($body['state'] ?? '', 120),
            ':lat' => Security::validateLatitude($body['latitude'] ?? null),
            ':lon' => Security::validateLongitude($body['longitude'] ?? null),
            ':ph' => Security::cleanString($body['phone'] ?? '', 40),
            ':ac' => isset($body['apparatus_count']) && $body['apparatus_count'] !== '' ? (int)$body['apparatus_count'] : null,
            ':pc' => isset($body['personnel_count']) && $body['personnel_count'] !== '' ? (int)$body['personnel_count'] : null,
        ]);
        AuditService::log($user['id'], $user['username'], 'fire.station_registered', 'fire_rescue', 'fire_station', $code, 'LOW_WRITE', $body, 'success');
        Security::jsonResponse(['ok' => true, 'fire_stations' => $pdo->query('SELECT * FROM fire_stations ORDER BY name ASC')->fetchAll()], 201);
    }

    if ($action === 'register_police_unit') {
        AuthService::requirePermission($user, 'public_safety.manage');
        $code = strtoupper(Security::cleanString($body['unit_code'] ?? '', 48));
        $name = Security::cleanString($body['station_name'] ?? '', 200);
        if ($code === '' || $name === '') {
            Security::jsonError('unit_code and station_name are required.', 400, 'VALIDATION_ERROR');
        }
        $pdo->prepare(
            'INSERT INTO police_units (unit_code, station_name, jurisdiction, address, city, state, latitude, longitude, contact_phone, unit_type, status, is_restricted, source)
             VALUES (:c, :n, :jur, :addr, :city, :st, :lat, :lon, :ph, :ut, "Available", 1, "operator_verified")'
        )->execute([
            ':c' => $code,
            ':n' => $name,
            ':jur' => Security::cleanString($body['jurisdiction'] ?? '', 150),
            ':addr' => Security::cleanString($body['address'] ?? '', 255),
            ':city' => Security::cleanString($body['city'] ?? '', 120),
            ':st' => Security::cleanString($body['state'] ?? '', 120),
            ':lat' => Security::validateLatitude($body['latitude'] ?? null),
            ':lon' => Security::validateLongitude($body['longitude'] ?? null),
            ':ph' => Security::cleanString($body['contact_phone'] ?? '', 40),
            ':ut' => Security::cleanString($body['unit_type'] ?? 'Station', 80),
        ]);
        AuditService::log($user['id'], $user['username'], 'public_safety.unit_registered', 'public_safety', 'police_unit', $code, 'LOW_WRITE', $body, 'success');
        Security::jsonResponse(['ok' => true, 'police_units' => $pdo->query('SELECT * FROM police_units ORDER BY station_name ASC')->fetchAll()], 201);
    }

    if ($action === 'register_shelter') {
        AuthService::requirePermission($user, 'shelters.manage');
        $code = strtoupper(Security::cleanString($body['shelter_code'] ?? '', 48));
        $name = Security::cleanString($body['name'] ?? '', 200);
        $totalCap = (int)($body['total_capacity'] ?? 0);
        $occ = (int)($body['current_occupancy'] ?? 0);
        if ($code === '' || $name === '' || $totalCap <= 0) {
            Security::jsonError('shelter_code, name, and positive total_capacity are required.', 400, 'VALIDATION_ERROR');
        }
        $avail = max(0, $totalCap - $occ);

        Database::transaction(function (PDO $tx) use ($body, $code, $name, $totalCap, $occ, $avail, $user): void {
            $tx->prepare(
                'INSERT INTO shelters (shelter_code, name, facility_type, address, city, state, latitude, longitude, wheelchair_accessible, medical_support, food_water_available, status, contact_person, contact_phone, source, last_verified_at)
                 VALUES (:c, :n, :ft, :addr, :city, :st, :lat, :lon, :wa, :ms, :fw, :stat, :cp, :cph, "operator_verified", UTC_TIMESTAMP())'
            )->execute([
                ':c' => $code,
                ':n' => $name,
                ':ft' => (string)($body['facility_type'] ?? 'Emergency Shelter'),
                ':addr' => Security::cleanString($body['address'] ?? '', 255),
                ':city' => Security::cleanString($body['city'] ?? '', 120),
                ':st' => Security::cleanString($body['state'] ?? '', 120),
                ':lat' => Security::validateLatitude($body['latitude'] ?? null),
                ':lon' => Security::validateLongitude($body['longitude'] ?? null),
                ':wa' => !empty($body['wheelchair_accessible']) ? 1 : 0,
                ':ms' => !empty($body['medical_support']) ? 1 : 0,
                ':fw' => !empty($body['food_water_available']) ? 1 : 0,
                ':stat' => (string)($body['status'] ?? ($avail > 0 ? 'Open' : 'Full')),
                ':cp' => Security::cleanString($body['contact_person'] ?? '', 150),
                ':cph' => Security::cleanString($body['contact_phone'] ?? '', 40),
            ]);
            $sid = (int)$tx->lastInsertId();
            $tx->prepare(
                'INSERT INTO shelter_capacity (shelter_id, total_capacity, current_occupancy, available_capacity, recorded_by_user_id, source)
                 VALUES (:sid, :tc, :co, :ac, :uid, "operator_verified")'
            )->execute([
                ':sid' => $sid,
                ':tc' => $totalCap,
                ':co' => $occ,
                ':ac' => $avail,
                ':uid' => $user['id'],
            ]);
        });
        AuditService::log($user['id'], $user['username'], 'shelter.registered', 'evacuation', 'shelter', $code, 'LOW_WRITE', $body, 'success');
        AuditService::emitRealtimeEvent('shelter.updated', 'evacuation', ['code' => $code]);
        Security::jsonResponse(['ok' => true, 'shelters' => ResourceService::listShelters()], 201);
    }

    if ($action === 'register_resource') {
        AuthService::requirePermission($user, 'resources.manage');
        $code = strtoupper(Security::cleanString($body['resource_code'] ?? '', 48));
        $name = Security::cleanString($body['name'] ?? '', 150);
        if ($code === '' || $name === '') {
            Security::jsonError('resource_code and name are required.', 400, 'VALIDATION_ERROR');
        }
        $qtyTotal = max(0, (int)($body['quantity_total'] ?? 0));
        $qtyAvail = max(0, (int)($body['quantity_available'] ?? $qtyTotal));
        $minThresh = max(0, (int)($body['minimum_threshold'] ?? 0));
        $pdo->prepare(
            'INSERT INTO resources (resource_code, name, category, department_id, unit_of_measure, quantity_total, quantity_available, minimum_threshold, status, storage_location, latitude, longitude, source, last_verified_at)
             VALUES (:c, :n, :cat, :did, :uom, :qt, :qa, :mt, :st, :loc, :lat, :lon, "operator_verified", UTC_TIMESTAMP())'
        )->execute([
            ':c' => $code,
            ':n' => $name,
            ':cat' => (string)($body['category'] ?? 'other'),
            ':did' => !empty($body['department_id']) ? (int)$body['department_id'] : null,
            ':uom' => Security::cleanString($body['unit_of_measure'] ?? 'units', 40),
            ':qt' => $qtyTotal,
            ':qa' => $qtyAvail,
            ':mt' => $minThresh,
            ':st' => $qtyAvail > 0 ? 'Available' : 'Unavailable',
            ':loc' => Security::cleanString($body['storage_location'] ?? '', 200),
            ':lat' => Security::validateLatitude($body['latitude'] ?? null),
            ':lon' => Security::validateLongitude($body['longitude'] ?? null),
        ]);
        AuditService::log($user['id'], $user['username'], 'resource.registered', 'resources', 'resource', $code, 'LOW_WRITE', $body, 'success');
        Security::jsonResponse(['ok' => true], 201);
    }

    if ($action === 'dispatch_team') {
        AuthService::requirePermission($user, 'dispatch.execute');
        $res = ResourceService::dispatchTeamToIncident($user, (int)($body['incident_id'] ?? 0), (int)($body['team_id'] ?? 0), Security::cleanString($body['notes'] ?? '', 500));
        Security::jsonResponse(['ok' => true, 'result' => $res]);
    }

    if ($action === 'dispatch_ambulance') {
        AuthService::requirePermission($user, 'dispatch.execute');
        $res = ResourceService::dispatchAmbulanceToIncident($user, (int)($body['incident_id'] ?? 0), (int)($body['ambulance_id'] ?? 0), Security::cleanString($body['notes'] ?? '', 500));
        Security::jsonResponse(['ok' => true, 'result' => $res]);
    }

    Security::jsonError('Unsupported POST resource action.', 400, 'BAD_ACTION');
} catch (Throwable $e) {
    Security::jsonError('Resource API error: ' . $e->getMessage(), 400, 'RESOURCE_ERROR');
}
