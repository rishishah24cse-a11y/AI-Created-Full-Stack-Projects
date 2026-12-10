<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/AuthService.php';
require_once __DIR__ . '/../middleware/Security.php';

Security::requireMethod('GET');
$user = AuthService::requireAuth(false);
AuthService::requirePermission($user, 'analytics.read');

try {
    $pdo = Database::getConnection();
    $days = isset($_GET['days']) && is_numeric($_GET['days']) ? max(1, min(365, (int)$_GET['days'])) : 30;
    $canRestricted = AuthService::hasPermission($user, 'incidents.read_restricted');
    $restrictedFilter = $canRestricted ? '' : ' AND i.is_restricted = 0';

    $kpis = [
        'active_incidents' => (int)$pdo->query("SELECT COUNT(*) FROM incidents i WHERE i.status NOT IN ('Resolved','Closed'){$restrictedFilter}")->fetchColumn(),
        'critical_incidents' => (int)$pdo->query("SELECT COUNT(*) FROM incidents i WHERE i.priority = 'Critical' AND i.status NOT IN ('Resolved','Closed'){$restrictedFilter}")->fetchColumn(),
        'verified_incidents' => (int)$pdo->query("SELECT COUNT(*) FROM incidents i WHERE i.verification_status = 'verified'{$restrictedFilter}")->fetchColumn(),
        'unverified_incidents' => (int)$pdo->query("SELECT COUNT(*) FROM incidents i WHERE i.verification_status IN ('unverified','pending_verification'){$restrictedFilter}")->fetchColumn(),
        'total_incidents_period' => (int)$pdo->query("SELECT COUNT(*) FROM incidents i WHERE i.reported_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$days} DAY){$restrictedFilter}")->fetchColumn(),
        'available_teams' => (int)$pdo->query("SELECT COUNT(*) FROM response_teams WHERE status = 'Available' AND is_active = 1")->fetchColumn(),
        'total_teams' => (int)$pdo->query("SELECT COUNT(*) FROM response_teams WHERE is_active = 1")->fetchColumn(),
        'available_ambulances' => (int)$pdo->query("SELECT COUNT(*) FROM ambulances WHERE status = 'Available'")->fetchColumn(),
        'total_ambulances' => (int)$pdo->query("SELECT COUNT(*) FROM ambulances")->fetchColumn(),
        'open_shelters' => (int)$pdo->query("SELECT COUNT(*) FROM shelters WHERE status = 'Open'")->fetchColumn(),
        'active_weather_alerts' => (int)$pdo->query("SELECT COUNT(*) FROM weather_alerts WHERE is_active = 1")->fetchColumn(),
        'active_disaster_events' => (int)$pdo->query("SELECT COUNT(*) FROM disaster_events WHERE status = 'Active'")->fetchColumn(),
        'connected_sources' => (int)$pdo->query("SELECT COUNT(*) FROM data_sources WHERE connection_status = 'connected'")->fetchColumn(),
        'total_sources' => (int)$pdo->query("SELECT COUNT(*) FROM data_sources")->fetchColumn(),
        'unread_notifications' => (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE is_read = 0")->fetchColumn(),
    ];

    $byCategory = $pdo->query(
        "SELECT c.name AS label, c.domain_name, COUNT(i.id) AS count
         FROM incidents i
         JOIN incident_categories c ON c.id = i.category_id
         WHERE i.reported_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$days} DAY){$restrictedFilter}
         GROUP BY c.id, c.name, c.domain_name
         ORDER BY count DESC LIMIT 12"
    )->fetchAll();

    $byRegion = $pdo->query(
        "SELECT COALESCE(NULLIF(i.district_city, ''), 'Unspecified Region') AS label, COUNT(*) AS count
         FROM incidents i
         WHERE i.reported_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$days} DAY){$restrictedFilter}
         GROUP BY label ORDER BY count DESC LIMIT 12"
    )->fetchAll();

    $byPriority = $pdo->query(
        "SELECT i.priority AS label, COUNT(*) AS count
         FROM incidents i
         WHERE i.reported_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$days} DAY){$restrictedFilter}
         GROUP BY i.priority"
    )->fetchAll();

    $trendDaily = $pdo->query(
        "SELECT DATE(i.reported_at) AS day, COUNT(*) AS count
         FROM incidents i
         WHERE i.reported_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$days} DAY){$restrictedFilter}
         GROUP BY DATE(i.reported_at)
         ORDER BY day ASC"
    )->fetchAll();

    $avgResolutionMinutes = $pdo->query(
        "SELECT ROUND(AVG(TIMESTAMPDIFF(MINUTE, i.reported_at, i.resolved_at)), 1)
         FROM incidents i
         WHERE i.resolved_at IS NOT NULL AND i.reported_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$days} DAY){$restrictedFilter}"
    )->fetchColumn();

    $teamWorkload = $pdo->query(
        'SELECT d.name AS department,
                COUNT(t.id) AS total_teams,
                SUM(CASE WHEN t.status = "Available" THEN 1 ELSE 0 END) AS available_teams,
                SUM(CASE WHEN t.status IN ("Assigned","Deployed") THEN 1 ELSE 0 END) AS busy_teams
         FROM emergency_departments d
         LEFT JOIN response_teams t ON t.department_id = d.id AND t.is_active = 1
         GROUP BY d.id, d.name
         ORDER BY total_teams DESC'
    )->fetchAll();

    $sourceReliability = $pdo->query(
        'SELECT ds.provider_code, ds.provider_name, ds.connection_status, ds.freshness_status,
                ds.last_successful_sync_at, ds.latest_record_timestamp, ds.consecutive_failures,
                COUNT(dsl.id) AS total_syncs,
                SUM(CASE WHEN dsl.status = "success" THEN 1 ELSE 0 END) AS successful_syncs
         FROM data_sources ds
         LEFT JOIN data_sync_logs dsl ON dsl.data_source_id = ds.id
         GROUP BY ds.id
         ORDER BY ds.id ASC'
    )->fetchAll();

    Security::jsonResponse([
        'ok' => true,
        'reporting_period_days' => $days,
        'generated_at_utc' => gmdate('Y-m-d H:i:s'),
        'data_coverage_note' => $canRestricted ? 'Full authorized dataset' : 'Restricted law-enforcement/cyber records excluded per RBAC',
        'kpis' => $kpis,
        'avg_resolution_minutes' => $avgResolutionMinutes !== null ? (float)$avgResolutionMinutes : null,
        'by_category' => $byCategory,
        'by_region' => $byRegion,
        'by_priority' => $byPriority,
        'trend_daily' => $trendDaily,
        'team_workload' => $teamWorkload,
        'source_reliability' => $sourceReliability,
    ]);
} catch (Throwable $e) {
    Security::jsonError('Analytics error: ' . $e->getMessage(), 500, 'SERVER_ERROR');
}
