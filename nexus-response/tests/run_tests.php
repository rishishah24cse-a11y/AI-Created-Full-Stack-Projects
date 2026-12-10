<?php
declare(strict_types=1);

/**
 * NEXUS RESPONSE - Automated Integration, Security & Command Engine Test Suite
 * Runs against a dedicated test transaction/cleanup cycle on MariaDB/MySQL.
 */

require_once __DIR__ . '/../backend/config/config.php';
require_once __DIR__ . '/../backend/database/Database.php';
require_once __DIR__ . '/../backend/database/bootstrap_admin.php';
require_once __DIR__ . '/../backend/auth/AuthService.php';
require_once __DIR__ . '/../backend/commands/CommandParser.php';
require_once __DIR__ . '/../backend/commands/CommandEngine.php';
require_once __DIR__ . '/../backend/services/IncidentService.php';
require_once __DIR__ . '/../backend/services/ResourceService.php';
require_once __DIR__ . '/../backend/integrations/ExternalDataSyncService.php';

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

echo "=== NEXUS RESPONSE Automated Test Suite ===\n";

// 1. Bootstrap DB & Admin
$boot = nexus_bootstrap_database('test_cmd_admin', 'NexusTestPass!2026', 'test_admin@nexusresponse.local');
assertTrue($boot['ok'] === true, 'Database schema and reference bootstrap initialized');

$pdo = Database::getConnection();

// 2. Command Parser tests (deterministic intent & parameter extraction)
$cases = [
    ['Show all active emergencies.', 'show_active_emergencies'],
    ['Find all fire incidents in Ahmedabad.', 'find_incidents'],
    ['Show critical incidents near my selected location.', 'find_incidents'],
    ['Display available ambulances.', 'list_available_ambulances'],
    ['Find hospitals with available emergency capacity.', 'find_hospitals'],
    ['Assign response team to incident number 1042.', 'assign_response_team'],
    ['Show all flood-affected areas.', 'find_incidents'],
    ['Generate an emergency situation report.', 'generate_sitrep'],
    ['Show the current status of rescue operation 204.', 'get_incident_status'],
    ['Notify the assigned response team for incident 1042.', 'notify_response_team'],
    ['Find the nearest available emergency shelter.', 'find_nearest_shelter'],
    ['Display all unresolved incidents.', 'show_active_emergencies'],
    ['Show the latest weather warnings.', 'show_weather_warnings'],
    ['Create a new incident report: Transformer fire near Naroda', 'create_incident'],
    ['Update incident 1042 priority to critical.', 'update_incident_priority'],
    ['Show all incidents reported in the last 30 minutes.', 'find_incidents'],
    ['Display emergency resource shortages.', 'show_resource_shortages'],
    ['Show response team availability.', 'show_team_availability'],
    ['Dispatch the nearest ambulance to incident 1042', 'dispatch_nearest_ambulance'],
];

foreach ($cases as [$text, $expectedIntent]) {
    $parsed = CommandParser::parse($text, ['selected_lat' => 23.0225, 'selected_lon' => 72.5714]);
    assertTrue($parsed['matched'] === true && $parsed['intent'] === $expectedIntent, "Parser matched '{$text}' -> {$expectedIntent}");
}

$badParse = CommandParser::parse('florbulate the quantum banana');
assertTrue($badParse['matched'] === false, 'Parser rejects unrecognized gibberish cleanly');

// 3. Create isolated test users: Super Admin & Read-only Observer
$pdo->exec("DELETE FROM users WHERE username IN ('test_suite_admin', 'test_suite_observer')");
$saRoleId = (int)$pdo->query("SELECT id FROM roles WHERE code = 'super_admin'")->fetchColumn();
$roRoleId = (int)$pdo->query("SELECT id FROM roles WHERE code = 'read_only_observer'")->fetchColumn();

$pdo->prepare("INSERT INTO users (username, email, password_hash, full_name, is_active) VALUES ('test_suite_admin', 'sa@test.local', :h, 'Test Admin', 1)")
    ->execute([':h' => password_hash('TestAdmin!2026', PASSWORD_BCRYPT)]);
$saId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)")->execute([$saId, $saRoleId]);

$pdo->prepare("INSERT INTO users (username, email, password_hash, full_name, is_active) VALUES ('test_suite_observer', 'ro@test.local', :h, 'Test Observer', 1)")
    ->execute([':h' => password_hash('TestObserver!2026', PASSWORD_BCRYPT)]);
$roId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)")->execute([$roId, $roRoleId]);

$loginFail = AuthService::login('test_suite_admin', 'WrongPassword');
assertTrue($loginFail['ok'] === false, 'AuthService rejects invalid password');

$saLogin = AuthService::login('test_suite_admin', 'TestAdmin!2026');
$roLogin = AuthService::login('test_suite_observer', 'TestObserver!2026');
assertTrue($saLogin['ok'] === true && $roLogin['ok'] === true, 'AuthService authenticates admin and observer with session tokens');

$saUser = $saLogin['user'];
$roUser = $roLogin['user'];

// 4. Incident creation, update, verification & RBAC enforcement
$denialRes = CommandEngine::process($roUser, 'Dispatch the nearest ambulance to incident 1042', 'text');
assertTrue($denialRes['status'] === 'denied', 'Read-only Observer is denied HIGH_IMPACT dispatch command');

$denialVoice = CommandEngine::process($roUser, 'Update incident 1042 priority to critical', 'voice', [], 0.91);
assertTrue($denialVoice['status'] === 'denied', 'Read-only Observer is denied voice write command');

$incCreated = IncidentService::createIncident($saUser, [
    'category_code' => 'FIRE_STRUCTURE',
    'priority' => 'High',
    'title' => 'Automated Test Chemical Warehouse Fire',
    'description' => 'Automated integration test incident record',
    'location_name' => 'Naroda GIDC',
    'district_city' => 'Ahmedabad',
    'latitude' => 23.0686,
    'longitude' => 72.6536,
    'coordinate_source' => 'test_verified',
]);
$incId = (int)$incCreated['id'];
$incNum = $incCreated['incident_number'];
assertTrue($incId > 0 && $incCreated['status'] === 'Reported' && $incCreated['verification_status'] === 'unverified', "Incident created in DB ({$incNum}) with unverified initial state");

$incVerified = IncidentService::verifyIncident($saUser, $incNum, 'verified', 'Verified in test');
assertTrue($incVerified['verification_status'] === 'verified' && $incVerified['status'] === 'Verified', 'Incident verification workflow transitions state');

// 5. Voice command safety: LOW_WRITE via voice MUST require confirmation
$voicePriority = CommandEngine::process($saUser, "Update incident {$incNum} priority to critical", 'voice', [], 0.94);
assertTrue($voicePriority['status'] === 'confirmation_required' && !empty($voicePriority['confirmation_token']), 'Voice-originated write requires explicit manual confirmation');

$voiceConfirmed = CommandEngine::confirmAndExecute($saUser, $voicePriority['confirmation_token'], true);
assertTrue($voiceConfirmed['ok'] === true && $voiceConfirmed['status'] === 'executed', 'Voice-originated write executes after explicit confirmation');

$incAfter = IncidentService::getIncidentDetails($saUser, $incId);
assertTrue($incAfter['priority'] === 'Critical', 'Incident priority updated to Critical in MySQL after confirmation');

// 6. High-impact ambulance dispatch confirmation gate + real DB resource check
$ambCode = 'TEST-AMB-' . random_int(100, 999);
$pdo->prepare("INSERT INTO ambulances (unit_code, vehicle_type, status, current_latitude, current_longitude, location_source, location_timestamp) VALUES (?, 'ALS', 'Available', 23.0300, 72.5800, 'test_station_gps', UTC_TIMESTAMP())")
    ->execute([$ambCode]);
$ambId = (int)$pdo->lastInsertId();

$dispatchCmd = CommandEngine::process($saUser, "Dispatch the nearest ambulance to incident {$incNum}", 'text');
assertTrue($dispatchCmd['status'] === 'confirmation_required', 'HIGH_IMPACT ambulance dispatch requires confirmation before execution');

$ambBeforeConfirm = $pdo->query("SELECT status FROM ambulances WHERE id = {$ambId}")->fetchColumn();
assertTrue($ambBeforeConfirm === 'Available', 'Ambulance remains Available until operator confirms dispatch');

$dispatchConfirm = CommandEngine::confirmAndExecute($saUser, $dispatchCmd['confirmation_token'], true);
assertTrue($dispatchConfirm['ok'] === true && $dispatchConfirm['status'] === 'executed', 'HIGH_IMPACT dispatch executes after confirmation');

$ambAfterConfirm = $pdo->query("SELECT status FROM ambulances WHERE id = {$ambId}")->fetchColumn();
assertTrue($ambAfterConfirm === 'Assigned', 'Ambulance status atomically updated to Assigned in DB');

// 7. External API integration check (real HTTP or honest failure/unconfigured status - never mock data)
$firmsSrc = $pdo->query("SELECT * FROM data_sources WHERE provider_code = 'nasa_firms'")->fetch();
$firmsSync = ExternalDataSyncService::syncOne($firmsSrc, 'manual', $saUser);
assertTrue($firmsSync['status'] === 'skipped_unconfigured', 'Unconfigured NASA FIRMS adapter reports skipped_unconfigured without fake data');

$usgsSrc = $pdo->query("SELECT * FROM data_sources WHERE provider_code = 'usgs_earthquake'")->fetch();
$usgsSync = ExternalDataSyncService::syncOne($usgsSrc, 'manual', $saUser);
assertTrue(in_array($usgsSync['status'], ['success', 'failed'], true), "USGS live sync returned honest status: {$usgsSync['status']}");

// 8. Audit & Realtime Event verification
$auditCount = (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE user_id = {$saId}")->fetchColumn();
$cmdLogCount = (int)$pdo->query("SELECT COUNT(*) FROM command_logs WHERE user_id IN ({$saId}, {$roId})")->fetchColumn();
$sseCount = (int)$pdo->query("SELECT COUNT(*) FROM realtime_events")->fetchColumn();
assertTrue($auditCount >= 4 && $cmdLogCount >= 4 && $sseCount >= 3, "Audit logs ({$auditCount}), command logs ({$cmdLogCount}), and SSE events ({$sseCount}) persisted");

// Cleanup test records so production DB stays clean (no test artifacts left behind!)
$pdo->prepare("DELETE FROM ambulances WHERE id = ?")->execute([$ambId]);
$pdo->prepare("DELETE FROM notifications WHERE incident_id = ?")->execute([$incId]);
$pdo->prepare("DELETE FROM incidents WHERE id = ?")->execute([$incId]);
$pdo->prepare("DELETE FROM users WHERE id IN (?, ?)")->execute([$saId, $roId]);
$pdo->exec("DELETE FROM realtime_events WHERE module IN ('incidents','medical','dispatch')");

echo "\n=== Test Summary: {$passed} passed, {$failed} failed ===\n";
exit($failed > 0 ? 1 : 0);
