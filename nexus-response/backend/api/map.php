<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/AuthService.php';
require_once __DIR__ . '/../middleware/Security.php';
require_once __DIR__ . '/../services/IncidentService.php';
require_once __DIR__ . '/../services/ResourceService.php';

Security::requireMethod('GET');
$user = AuthService::requireAuth(false);
AuthService::requirePermission($user, 'incidents.read');

try {
    $pdo = Database::getConnection();

    $incidents = array_values(array_filter(
        IncidentService::listIncidents($user, ['limit' => 200]),
        fn($i) => $i['latitude'] !== null && $i['longitude'] !== null
    ));

    $disasters = $pdo->query(
        'SELECT id, external_id, provider_code, event_type, title, magnitude_or_scale, severity, status, location_name, latitude, longitude, occurred_at, source_url, fetched_at
         FROM disaster_events
         WHERE latitude IS NOT NULL AND longitude IS NOT NULL
         ORDER BY occurred_at DESC LIMIT 120'
    )->fetchAll();

    $weather = $pdo->query(
        'SELECT id, provider_code, alert_type, severity, headline, description, region_name, latitude, longitude, effective_at, fetched_at, source_url
         FROM weather_alerts
         WHERE is_active = 1 AND latitude IS NOT NULL AND longitude IS NOT NULL
         ORDER BY effective_at DESC LIMIT 60'
    )->fetchAll();

    $hospitals = AuthService::hasPermission($user, 'medical.read')
        ? array_values(array_filter(ResourceService::listHospitals(), fn($h) => $h['latitude'] !== null && $h['longitude'] !== null))
        : [];

    $ambulances = AuthService::hasPermission($user, 'medical.read')
        ? array_values(array_filter(ResourceService::listAmbulances(), fn($a) => $a['current_latitude'] !== null && $a['current_longitude'] !== null))
        : [];

    $fireStations = AuthService::hasPermission($user, 'fire.read')
        ? $pdo->query('SELECT * FROM fire_stations WHERE latitude IS NOT NULL AND longitude IS NOT NULL')->fetchAll()
        : [];

    $shelters = AuthService::hasPermission($user, 'shelters.read')
        ? array_values(array_filter(ResourceService::listShelters(), fn($s) => $s['latitude'] !== null && $s['longitude'] !== null))
        : [];

    $teams = array_values(array_filter(
        ResourceService::listResponseTeams(),
        fn($t) => $t['current_latitude'] !== null && $t['current_longitude'] !== null
    ));

    $roadClosures = $pdo->query(
        'SELECT * FROM transportation_disruptions WHERE status = "Active" AND latitude IS NOT NULL AND longitude IS NOT NULL'
    )->fetchAll();

    $policeUnits = AuthService::hasPermission($user, 'public_safety.read')
        ? $pdo->query('SELECT * FROM police_units WHERE latitude IS NOT NULL AND longitude IS NOT NULL')->fetchAll()
        : [];

    Security::jsonResponse([
        'ok' => true,
        'generated_at_utc' => gmdate('Y-m-d H:i:s'),
        'layers' => [
            'incidents' => $incidents,
            'disasters' => $disasters,
            'weather' => $weather,
            'hospitals' => $hospitals,
            'ambulances' => $ambulances,
            'fire_stations' => $fireStations,
            'shelters' => $shelters,
            'teams' => $teams,
            'road_closures' => $roadClosures,
            'police_units' => $policeUnits,
        ],
    ]);
} catch (Throwable $e) {
    Security::jsonError('Map API error: ' . $e->getMessage(), 500, 'SERVER_ERROR');
}
