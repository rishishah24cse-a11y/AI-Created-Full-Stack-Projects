<?php
declare(strict_types=1);

require_once __DIR__ . '/../database/Database.php';
require_once __DIR__ . '/../auth/AuthService.php';
require_once __DIR__ . '/../middleware/Security.php';
require_once __DIR__ . '/../services/AuditService.php';
require_once __DIR__ . '/../services/IncidentService.php';
require_once __DIR__ . '/../services/ResourceService.php';
require_once __DIR__ . '/../integrations/ExternalDataSyncService.php';
require_once __DIR__ . '/CommandRegistry.php';
require_once __DIR__ . '/CommandParser.php';

final class CommandEngine
{
    /**
     * Unified entry point for BOTH text and voice commands.
     */
    public static function process(
        array $user,
        string $rawText,
        string $sourceChannel = 'text',
        array $context = [],
        ?float $speechConfidence = null
    ): array {
        $startedAt = microtime(true);
        $channel = $sourceChannel === 'voice' ? 'voice' : 'text';
        $cleanText = Security::cleanString($rawText, 1000);

        $parsed = CommandParser::parse($cleanText, $context);
        if (!$parsed['matched']) {
            $elapsed = (int)round((microtime(true) - $startedAt) * 1000);
            self::logCommand($user['id'], $channel, $cleanText, $speechConfidence, null, [], null, false, null, 'unrecognized', null, $parsed['reason'], $elapsed);
            return [
                'ok' => false,
                'status' => 'unrecognized',
                'channel' => $channel,
                'recognized_text' => $cleanText,
                'message' => $parsed['reason'],
                'spoken_summary' => 'Command not recognized. Please state a valid emergency command or say help.',
            ];
        }

        $intent = $parsed['intent'];
        $params = $parsed['params'];
        $spec = CommandRegistry::get($intent);
        if (!$spec) {
            return ['ok' => false, 'status' => 'failed', 'message' => 'Command not registered.'];
        }

        // Dynamic risk elevation: closing a critical incident is HIGH_IMPACT
        $riskLevel = $spec['risk_level'];
        if ($intent === 'update_incident_status' && ($params['status'] ?? '') === 'Closed' && !empty($params['incident_ref'])) {
            $incRow = IncidentService::resolveIncidentRow($params['incident_ref']);
            if ($incRow && $incRow['priority'] === 'Critical') {
                $riskLevel = CommandRegistry::RISK_HIGH_IMPACT;
            }
        }

        // Permission check
        $requiredPerm = $spec['permission'];
        if (!AuthService::hasPermission($user, $requiredPerm)) {
            $elapsed = (int)round((microtime(true) - $startedAt) * 1000);
            self::logCommand($user['id'], $channel, $cleanText, $speechConfidence, $intent, $params, $riskLevel, false, null, 'denied', null, "Missing permission: {$requiredPerm}", $elapsed);
            AuditService::log($user['id'], $user['username'], 'command.denied', 'commands', 'intent', $intent, 'SECURITY', [
                'channel' => $channel,
                'raw_text' => $cleanText,
                'missing_permission' => $requiredPerm,
            ], 'denied');
            return [
                'ok' => false,
                'status' => 'denied',
                'channel' => $channel,
                'intent' => $intent,
                'risk_level' => $riskLevel,
                'message' => "Permission denied. Required permission: {$requiredPerm}.",
                'spoken_summary' => 'Authorization denied for this command.',
            ];
        }

        // Prepare / validate real targets before confirmation or execution
        try {
            $prepared = self::prepareIntent($user, $intent, $params, $context);
        } catch (Throwable $e) {
            $elapsed = (int)round((microtime(true) - $startedAt) * 1000);
            self::logCommand($user['id'], $channel, $cleanText, $speechConfidence, $intent, $params, $riskLevel, true, null, 'validation_error', null, $e->getMessage(), $elapsed);
            return [
                'ok' => false,
                'status' => 'validation_error',
                'channel' => $channel,
                'intent' => $intent,
                'risk_level' => $riskLevel,
                'message' => $e->getMessage(),
                'spoken_summary' => $e->getMessage(),
            ];
        }

        // Special interactive UI case: incomplete create_incident command opens guided modal with parsed fields
        if ($intent === 'create_incident' && empty($prepared['params']['title'])) {
            $elapsed = (int)round((microtime(true) - $startedAt) * 1000);
            self::logCommand($user['id'], $channel, $cleanText, $speechConfidence, $intent, $prepared['params'], $riskLevel, true, null, 'validation_error', 'Opened structured incident intake form.', null, $elapsed);
            return [
                'ok' => true,
                'status' => 'interactive_form_required',
                'channel' => $channel,
                'intent' => $intent,
                'risk_level' => $riskLevel,
                'prefill' => $prepared['params'],
                'message' => 'Please complete the incident title, description, and verified location in the Incident Report modal.',
                'spoken_summary' => 'Opening incident report form. Please provide incident details.',
            ];
        }

        // Confirmation Gate:
        // - ALL HIGH_IMPACT operations require explicit manual confirmation.
        // - Voice-originated LOW_WRITE operations also require manual confirmation so misheard speech never mutates DB.
        $requiresConfirmation = ($riskLevel === CommandRegistry::RISK_HIGH_IMPACT)
            || ($channel === 'voice' && $riskLevel === CommandRegistry::RISK_LOW_WRITE);

        if ($requiresConfirmation) {
            $conf = self::createConfirmationRecord(
                $user['id'],
                $intent,
                $riskLevel,
                $cleanText,
                $channel,
                $prepared['params'],
                $prepared['preview_summary'],
                $prepared['target_table'] ?? null,
                $prepared['target_id'] ?? null
            );
            $elapsed = (int)round((microtime(true) - $startedAt) * 1000);
            self::logCommand($user['id'], $channel, $cleanText, $speechConfidence, $intent, $prepared['params'], $riskLevel, true, (int)$conf['id'], 'confirmation_required', $prepared['preview_summary'], null, $elapsed);

            return [
                'ok' => true,
                'status' => 'confirmation_required',
                'channel' => $channel,
                'intent' => $intent,
                'risk_level' => $riskLevel,
                'confirmation_token' => $conf['confirmation_token'],
                'expires_at' => $conf['expires_at'],
                'preview_summary' => $prepared['preview_summary'],
                'proposed_operation' => $prepared['params'],
                'message' => 'Confirmation required before executing sensitive operation.',
                'spoken_summary' => 'Confirmation required. ' . $prepared['preview_summary'] . ' Please confirm on screen.',
            ];
        }

        // Execute READ or text-based LOW_WRITE directly
        $execResult = self::executePrepared($user, $intent, $prepared['params']);
        $elapsed = (int)round((microtime(true) - $startedAt) * 1000);
        self::logCommand($user['id'], $channel, $cleanText, $speechConfidence, $intent, $prepared['params'], $riskLevel, true, null, 'success', $execResult['summary'], null, $elapsed);

        return array_merge([
            'ok' => true,
            'status' => 'executed',
            'channel' => $channel,
            'intent' => $intent,
            'risk_level' => $riskLevel,
            'execution_time_ms' => $elapsed,
        ], $execResult);
    }

    public static function confirmAndExecute(array $user, string $confirmationToken, bool $approve): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT * FROM command_confirmations WHERE confirmation_token = :tok AND user_id = :uid LIMIT 1'
        );
        $stmt->execute([':tok' => $confirmationToken, ':uid' => $user['id']]);
        $conf = $stmt->fetch();

        if (!$conf) {
            return ['ok' => false, 'status' => 'not_found', 'message' => 'Confirmation request not found.'];
        }
        if ($conf['status'] !== 'pending') {
            return ['ok' => false, 'status' => 'invalid_state', 'message' => "Confirmation already {$conf['status']}."];
        }
        $exp = new DateTimeImmutable($conf['expires_at'], new DateTimeZone('UTC'));
        if ($exp < new DateTimeImmutable('now', new DateTimeZone('UTC'))) {
            $pdo->prepare('UPDATE command_confirmations SET status = "expired" WHERE id = :id')->execute([':id' => $conf['id']]);
            return ['ok' => false, 'status' => 'expired', 'message' => 'Confirmation window expired. Issue the command again.'];
        }

        if (!$approve) {
            $pdo->prepare('UPDATE command_confirmations SET status = "cancelled", confirmed_at = UTC_TIMESTAMP() WHERE id = :id')
                ->execute([':id' => $conf['id']]);
            AuditService::log($user['id'], $user['username'], 'command.cancelled', 'commands', 'command_confirmation', (string)$conf['id'], $conf['risk_level'], [
                'intent' => $conf['intent'],
            ], 'success');
            return [
                'ok' => true,
                'status' => 'cancelled',
                'intent' => $conf['intent'],
                'message' => 'Operation cancelled by operator.',
                'spoken_summary' => 'Operation cancelled.',
            ];
        }

        $spec = CommandRegistry::get($conf['intent']);
        if (!$spec || !AuthService::hasPermission($user, $spec['permission'])) {
            return ['ok' => false, 'status' => 'denied', 'message' => 'Permission check failed at confirmation time.'];
        }

        $params = json_decode($conf['resolved_params_json'], true) ?: [];
        try {
            $execResult = self::executePrepared($user, $conf['intent'], $params);
            $pdo->prepare('UPDATE command_confirmations SET status = "executed", confirmed_at = UTC_TIMESTAMP() WHERE id = :id')
                ->execute([':id' => $conf['id']]);

            AuditService::log($user['id'], $user['username'], 'command.confirmed_executed', 'commands', 'command_confirmation', (string)$conf['id'], $conf['risk_level'], [
                'intent' => $conf['intent'],
                'summary' => $execResult['summary'],
            ], 'success');

            return array_merge([
                'ok' => true,
                'status' => 'executed',
                'intent' => $conf['intent'],
                'risk_level' => $conf['risk_level'],
            ], $execResult);
        } catch (Throwable $e) {
            AuditService::log($user['id'], $user['username'], 'command.confirmation_failed', 'commands', 'command_confirmation', (string)$conf['id'], $conf['risk_level'], [
                'intent' => $conf['intent'],
                'error' => $e->getMessage(),
            ], 'failure');
            return [
                'ok' => false,
                'status' => 'failed',
                'message' => 'Execution failed: ' . $e->getMessage(),
                'spoken_summary' => 'Execution failed: ' . $e->getMessage(),
            ];
        }
    }

    private static function prepareIntent(array $user, string $intent, array $params, array $context): array
    {
        switch ($intent) {
            case 'get_incident_status':
            case 'verify_incident':
            case 'update_incident_priority':
            case 'update_incident_status':
                $ref = $params['incident_ref'] ?? null;
                if (!$ref) {
                    throw new InvalidArgumentException('Please specify an incident ID or number (e.g., incident 1042).');
                }
                $inc = IncidentService::resolveIncidentRow($ref);
                if (!$inc) {
                    throw new RuntimeException("Incident '{$ref}' was not found in the database.");
                }
                $params['incident_id'] = (int)$inc['id'];
                $params['incident_number'] = $inc['incident_number'];
                $preview = "Update incident {$inc['incident_number']} ({$inc['title']})";
                if ($intent === 'update_incident_priority') {
                    $preview = "Change priority of {$inc['incident_number']} ({$inc['title']}) from {$inc['priority']} to {$params['priority']}.";
                } elseif ($intent === 'update_incident_status') {
                    $preview = "Change status of {$inc['incident_number']} ({$inc['title']}) from {$inc['status']} to {$params['status']}.";
                } elseif ($intent === 'verify_incident') {
                    $preview = "Mark incident {$inc['incident_number']} ({$inc['title']}) as Verified.";
                }
                return ['params' => $params, 'preview_summary' => $preview, 'target_table' => 'incidents', 'target_id' => (int)$inc['id']];

            case 'assign_response_team':
                $ref = $params['incident_ref'] ?? null;
                if (!$ref) {
                    throw new InvalidArgumentException('Specify an incident number to assign a response team (e.g., "Assign response team to incident 1042").');
                }
                $inc = IncidentService::resolveIncidentRow($ref);
                if (!$inc) {
                    throw new RuntimeException("Incident '{$ref}' not found.");
                }
                $availableTeams = ResourceService::listResponseTeams('Available');
                if (count($availableTeams) === 0) {
                    throw new RuntimeException('No response teams currently have status Available in the database.');
                }
                $selectedTeam = null;
                if (!empty($params['team_code'])) {
                    foreach ($availableTeams as $t) {
                        if (strcasecmp($t['team_code'], $params['team_code']) === 0) {
                            $selectedTeam = $t;
                            break;
                        }
                    }
                    if (!$selectedTeam) {
                        throw new RuntimeException("Response team {$params['team_code']} is not Available or does not exist.");
                    }
                } else {
                    $selectedTeam = $availableTeams[0];
                }
                $params['incident_id'] = (int)$inc['id'];
                $params['incident_number'] = $inc['incident_number'];
                $params['team_id'] = (int)$selectedTeam['id'];
                $params['team_code'] = $selectedTeam['team_code'];
                $params['team_name'] = $selectedTeam['name'];
                $preview = "Assign response team {$selectedTeam['team_code']} ({$selectedTeam['name']}, status: {$selectedTeam['status']}) to incident {$inc['incident_number']} ({$inc['title']}).";
                return ['params' => $params, 'preview_summary' => $preview, 'target_table' => 'response_teams', 'target_id' => (int)$selectedTeam['id']];

            case 'dispatch_nearest_ambulance':
                $inc = null;
                $targetLat = $params['lat'] ?? null;
                $targetLon = $params['lon'] ?? null;
                if (!empty($params['incident_ref'])) {
                    $inc = IncidentService::resolveIncidentRow($params['incident_ref']);
                    if (!$inc) {
                        throw new RuntimeException("Incident '{$params['incident_ref']}' not found.");
                    }
                    if ($inc['latitude'] !== null && $inc['longitude'] !== null) {
                        $targetLat = (float)$inc['latitude'];
                        $targetLon = (float)$inc['longitude'];
                    }
                }
                if ($targetLat === null || $targetLon === null) {
                    throw new InvalidArgumentException('Target coordinates or an incident with verified coordinates are required to calculate nearest ambulance.');
                }
                $amb = ResourceService::findNearestAvailableAmbulance((float)$targetLat, (float)$targetLon);
                if (!$amb) {
                    throw new RuntimeException('No Available ambulances with verified GPS/base coordinates exist in the database.');
                }
                if (!$inc) {
                    throw new InvalidArgumentException("Nearest available ambulance is {$amb['unit_code']} (" . round((float)$amb['distance_km'], 2) . " km away). Please specify target incident number to dispatch (e.g., 'Dispatch the nearest ambulance to incident 1042').");
                }
                $params['incident_id'] = (int)$inc['id'];
                $params['incident_number'] = $inc['incident_number'];
                $params['ambulance_id'] = (int)$amb['id'];
                $params['unit_code'] = $amb['unit_code'];
                $params['distance_km'] = round((float)$amb['distance_km'], 2);
                $params['location_source'] = $amb['location_source'];
                $params['location_timestamp'] = $amb['location_timestamp'];
                $preview = "Dispatch ambulance {$amb['unit_code']} ({$amb['vehicle_type']}, {$params['distance_km']} km from incident, location source: {$amb['location_source']}) to incident {$inc['incident_number']} ({$inc['title']}).";
                return ['params' => $params, 'preview_summary' => $preview, 'target_table' => 'ambulances', 'target_id' => (int)$amb['id']];

            case 'notify_response_team':
                $ref = $params['incident_ref'] ?? null;
                if (!$ref) {
                    throw new InvalidArgumentException('Specify an incident number to notify its assigned response team (e.g., "Notify the assigned response team for incident 1042").');
                }
                $inc = IncidentService::resolveIncidentRow($ref);
                if (!$inc) {
                    throw new RuntimeException("Incident '{$ref}' not found.");
                }
                $details = IncidentService::getIncidentDetails($user, $inc['id']);
                $unitCount = count($details['assigned_teams']) + count($details['assigned_ambulances']);
                if ($unitCount === 0) {
                    throw new RuntimeException("Incident {$inc['incident_number']} currently has no assigned response teams or ambulances.");
                }
                $params['incident_id'] = (int)$inc['id'];
                $params['incident_number'] = $inc['incident_number'];
                $preview = "Send official command notification to {$unitCount} assigned unit(s) on incident {$inc['incident_number']}: \"{$params['message']}\"";
                return ['params' => $params, 'preview_summary' => $preview, 'target_table' => 'incidents', 'target_id' => (int)$inc['id']];

            case 'issue_evacuation_notice':
                $area = trim((string)($params['area'] ?? ''));
                if ($area === '' && empty($params['incident_ref'])) {
                    throw new InvalidArgumentException('Specify a target area or incident number for the evacuation announcement.');
                }
                $incId = null;
                if (!empty($params['incident_ref'])) {
                    $inc = IncidentService::resolveIncidentRow($params['incident_ref']);
                    if ($inc) {
                        $incId = (int)$inc['id'];
                        $params['incident_id'] = $incId;
                        $params['incident_number'] = $inc['incident_number'];
                        if ($area === '') {
                            $area = (string)($inc['location_name'] ?: $inc['district_city'] ?: $inc['incident_number']);
                            $params['area'] = $area;
                        }
                    }
                }
                $preview = "Broadcast official evacuation notice for '{$area}' across command notifications and real-time operator alerts.";
                return ['params' => $params, 'preview_summary' => $preview, 'target_table' => 'notifications', 'target_id' => $incId];

            case 'create_incident':
                $preview = "Create new incident report: '" . ($params['title'] ?: 'Untitled') . "' (Priority: {$params['priority']}).";
                return ['params' => $params, 'preview_summary' => $preview, 'target_table' => 'incidents', 'target_id' => null];

            default:
                return ['params' => $params, 'preview_summary' => 'Execute command ' . $intent];
        }
    }

    private static function executePrepared(array $user, string $intent, array $params): array
    {
        $pdo = Database::getConnection();

        switch ($intent) {
            case 'help_commands':
                $cmds = array_values(CommandRegistry::all());
                return [
                    'summary' => 'Loaded ' . count($cmds) . ' registered commands.',
                    'spoken_summary' => 'Command registry loaded. You can query incidents, resources, weather, or issue dispatch commands.',
                    'view_hint' => 'overview',
                    'data_type' => 'command_help',
                    'data' => $cmds,
                ];

            case 'show_active_emergencies':
                $rows = IncidentService::listIncidents($user, ['active_only' => true]);
                $count = count($rows);
                return [
                    'summary' => "Found {$count} active unresolved emergency incident(s).",
                    'spoken_summary' => $count === 0 ? 'There are currently zero active emergency incidents recorded.' : "Showing {$count} active emergency incidents.",
                    'view_hint' => 'incidents',
                    'data_type' => 'incidents',
                    'data' => $rows,
                ];

            case 'find_incidents':
                $rows = IncidentService::listIncidents($user, $params);
                $count = count($rows);
                return [
                    'summary' => "Query returned {$count} matching incident(s).",
                    'spoken_summary' => "Found {$count} matching incidents.",
                    'view_hint' => 'incidents',
                    'data_type' => 'incidents',
                    'data' => $rows,
                ];

            case 'get_incident_status':
                $inc = IncidentService::getIncidentDetails($user, $params['incident_id']);
                return [
                    'summary' => "Incident {$inc['incident_number']}: Status {$inc['status']}, Priority {$inc['priority']}, Verification {$inc['verification_status']}.",
                    'spoken_summary' => "Incident {$inc['incident_number']} is currently {$inc['status']} with {$inc['priority']} priority.",
                    'view_hint' => 'incidents',
                    'data_type' => 'incident_detail',
                    'data' => $inc,
                ];

            case 'list_available_ambulances':
                $rows = ResourceService::listAmbulances('Available');
                $count = count($rows);
                return [
                    'summary' => "Found {$count} ambulance(s) with status Available.",
                    'spoken_summary' => $count === 0 ? 'No ambulances are currently registered as available.' : "There are {$count} available ambulances.",
                    'view_hint' => 'medical',
                    'data_type' => 'ambulances',
                    'data' => $rows,
                ];

            case 'find_hospitals':
                $rows = ResourceService::listHospitals((bool)($params['available_capacity_only'] ?? false), $params['city'] ?? null);
                $count = count($rows);
                return [
                    'summary' => "Found {$count} hospital record(s) matching criteria.",
                    'spoken_summary' => "Found {$count} hospitals.",
                    'view_hint' => 'medical',
                    'data_type' => 'hospitals',
                    'data' => $rows,
                ];

            case 'find_nearest_shelter':
                $shelter = ResourceService::findNearestAvailableShelter(
                    isset($params['lat']) ? (float)$params['lat'] : null,
                    isset($params['lon']) ? (float)$params['lon'] : null,
                    $params['city'] ?? null
                );
                if (!$shelter) {
                    return [
                        'summary' => 'No open shelters with verified available capacity found.',
                        'spoken_summary' => 'No open shelters with available capacity were found.',
                        'view_hint' => 'evacuation',
                        'data_type' => 'shelters',
                        'data' => [],
                    ];
                }
                return [
                    'summary' => "Nearest open shelter: {$shelter['name']} ({$shelter['available_capacity']} capacity available).",
                    'spoken_summary' => "Nearest available shelter is {$shelter['name']} with {$shelter['available_capacity']} spaces available.",
                    'view_hint' => 'evacuation',
                    'data_type' => 'shelters',
                    'data' => [$shelter],
                ];

            case 'show_team_availability':
                $rows = ResourceService::listResponseTeams();
                $avail = count(array_filter($rows, fn($r) => $r['status'] === 'Available'));
                return [
                    'summary' => count($rows) . " response team(s) registered; {$avail} Available.",
                    'spoken_summary' => "{$avail} of " . count($rows) . " response teams are currently available.",
                    'view_hint' => 'resources',
                    'data_type' => 'response_teams',
                    'data' => $rows,
                ];

            case 'show_resource_shortages':
                $rows = ResourceService::listResourceShortages();
                return [
                    'summary' => count($rows) . " resource shortage(s) detected against minimum thresholds.",
                    'spoken_summary' => count($rows) === 0 ? 'No resource shortages detected.' : count($rows) . ' emergency resource shortages detected.',
                    'view_hint' => 'resources',
                    'data_type' => 'resources',
                    'data' => $rows,
                ];

            case 'show_weather_warnings':
                $rows = $pdo->query('SELECT * FROM weather_alerts WHERE is_active = 1 ORDER BY effective_at DESC LIMIT 50')->fetchAll();
                return [
                    'summary' => count($rows) . ' active weather alert/observation record(s) from connected feeds.',
                    'spoken_summary' => count($rows) === 0 ? 'No active weather warnings recorded. Sync weather feeds to update.' : 'Found ' . count($rows) . ' weather records.',
                    'view_hint' => 'alerts',
                    'data_type' => 'weather_alerts',
                    'data' => $rows,
                ];

            case 'show_disaster_events':
                $rows = $pdo->query('SELECT * FROM disaster_events ORDER BY occurred_at DESC LIMIT 50')->fetchAll();
                return [
                    'summary' => count($rows) . ' external disaster event(s) in database.',
                    'spoken_summary' => 'Found ' . count($rows) . ' disaster events.',
                    'view_hint' => 'disasters',
                    'data_type' => 'disaster_events',
                    'data' => $rows,
                ];

            case 'list_missing_persons':
                $canRestricted = AuthService::hasPermission($user, 'incidents.read_restricted');
                $sql = $canRestricted
                    ? 'SELECT * FROM missing_person_cases ORDER BY created_at DESC LIMIT 50'
                    : 'SELECT id, case_number, case_type, person_name, age, gender, last_seen_location, last_seen_at, verification_status, created_at FROM missing_person_cases WHERE is_restricted = 0 ORDER BY created_at DESC LIMIT 50';
                $rows = $pdo->query($sql)->fetchAll();
                return [
                    'summary' => count($rows) . ' missing person case(s) retrieved.',
                    'spoken_summary' => 'Found ' . count($rows) . ' missing person cases.',
                    'view_hint' => 'missing-persons',
                    'data_type' => 'missing_persons',
                    'data' => $rows,
                ];

            case 'list_cyber_incidents':
                $rows = $pdo->query('SELECT * FROM cyber_incidents ORDER BY detected_at DESC LIMIT 50')->fetchAll();
                return [
                    'summary' => count($rows) . ' cyber incident(s) retrieved.',
                    'spoken_summary' => 'Found ' . count($rows) . ' cyber security incidents.',
                    'view_hint' => 'cyber',
                    'data_type' => 'cyber_incidents',
                    'data' => $rows,
                ];

            case 'list_utility_outages':
                $rows = $pdo->query('SELECT * FROM infrastructure_incidents ORDER BY reported_at DESC LIMIT 50')->fetchAll();
                return [
                    'summary' => count($rows) . ' utility / infrastructure outage record(s).',
                    'spoken_summary' => 'Found ' . count($rows) . ' utility outage records.',
                    'view_hint' => 'infrastructure',
                    'data_type' => 'infrastructure_incidents',
                    'data' => $rows,
                ];

            case 'generate_sitrep':
                $sitrep = [
                    'generated_at_utc' => gmdate('Y-m-d H:i:s'),
                    'generated_by' => $user['full_name'],
                    'active_incidents' => (int)$pdo->query("SELECT COUNT(*) FROM incidents WHERE status NOT IN ('Resolved','Closed')")->fetchColumn(),
                    'critical_incidents' => (int)$pdo->query("SELECT COUNT(*) FROM incidents WHERE priority = 'Critical' AND status NOT IN ('Resolved','Closed')")->fetchColumn(),
                    'unverified_incidents' => (int)$pdo->query("SELECT COUNT(*) FROM incidents WHERE verification_status IN ('unverified','pending_verification')")->fetchColumn(),
                    'available_teams' => (int)$pdo->query("SELECT COUNT(*) FROM response_teams WHERE status = 'Available' AND is_active = 1")->fetchColumn(),
                    'available_ambulances' => (int)$pdo->query("SELECT COUNT(*) FROM ambulances WHERE status = 'Available'")->fetchColumn(),
                    'open_shelters' => (int)$pdo->query("SELECT COUNT(*) FROM shelters WHERE status = 'Open'")->fetchColumn(),
                    'active_weather_alerts' => (int)$pdo->query("SELECT COUNT(*) FROM weather_alerts WHERE is_active = 1")->fetchColumn(),
                    'external_disaster_events' => (int)$pdo->query("SELECT COUNT(*) FROM disaster_events WHERE status = 'Active'")->fetchColumn(),
                    'connected_data_sources' => (int)$pdo->query("SELECT COUNT(*) FROM data_sources WHERE connection_status = 'connected'")->fetchColumn(),
                ];
                AuditService::log($user['id'], $user['username'], 'report.sitrep_generated', 'analytics', 'sitrep', null, 'READ', $sitrep, 'success');
                return [
                    'summary' => "SitRep generated: {$sitrep['active_incidents']} active incidents ({$sitrep['critical_incidents']} critical), {$sitrep['available_teams']} available teams, {$sitrep['available_ambulances']} available ambulances.",
                    'spoken_summary' => "Situation report generated. {$sitrep['active_incidents']} active incidents, {$sitrep['critical_incidents']} critical.",
                    'view_hint' => 'reports',
                    'data_type' => 'sitrep',
                    'data' => $sitrep,
                ];

            case 'sync_data_sources':
                $syncResults = ExternalDataSyncService::syncAll($user, $params['provider_code'] ?? null, 'command');
                return [
                    'summary' => 'External data synchronization completed across ' . count($syncResults) . ' provider(s).',
                    'spoken_summary' => 'External data synchronization completed.',
                    'view_hint' => 'data-sources',
                    'data_type' => 'sync_results',
                    'data' => $syncResults,
                ];

            case 'create_incident':
                $inc = IncidentService::createIncident($user, $params);
                return [
                    'summary' => "Created incident {$inc['incident_number']}: {$inc['title']} ({$inc['priority']}).",
                    'spoken_summary' => "Incident {$inc['incident_number']} created.",
                    'view_hint' => 'incidents',
                    'data_type' => 'incident_detail',
                    'data' => $inc,
                ];

            case 'update_incident_priority':
                $inc = IncidentService::updatePriority($user, $params['incident_id'], $params['priority'], 'Updated via Command Engine');
                return [
                    'summary' => "Updated incident {$inc['incident_number']} priority to {$inc['priority']}.",
                    'spoken_summary' => "Incident {$inc['incident_number']} priority updated to {$inc['priority']}.",
                    'view_hint' => 'incidents',
                    'data_type' => 'incident_detail',
                    'data' => $inc,
                ];

            case 'update_incident_status':
                $inc = IncidentService::updateStatus($user, $params['incident_id'], $params['status'], 'Updated via Command Engine');
                return [
                    'summary' => "Updated incident {$inc['incident_number']} status to {$inc['status']}.",
                    'spoken_summary' => "Incident {$inc['incident_number']} status updated to {$inc['status']}.",
                    'view_hint' => 'incidents',
                    'data_type' => 'incident_detail',
                    'data' => $inc,
                ];

            case 'verify_incident':
                $inc = IncidentService::verifyIncident($user, $params['incident_id'], 'verified', 'Verified via Command Engine');
                return [
                    'summary' => "Incident {$inc['incident_number']} verified.",
                    'spoken_summary' => "Incident {$inc['incident_number']} verified.",
                    'view_hint' => 'incidents',
                    'data_type' => 'incident_detail',
                    'data' => $inc,
                ];

            case 'assign_response_team':
                $res = ResourceService::dispatchTeamToIncident($user, (int)$params['incident_id'], (int)$params['team_id']);
                return [
                    'summary' => "Assigned team {$res['team']['team_code']} to incident {$res['incident']['incident_number']}.",
                    'spoken_summary' => "Team {$res['team']['team_code']} assigned to incident {$res['incident']['incident_number']}.",
                    'view_hint' => 'incidents',
                    'data_type' => 'dispatch_result',
                    'data' => $res,
                ];

            case 'dispatch_nearest_ambulance':
                $res = ResourceService::dispatchAmbulanceToIncident($user, (int)$params['incident_id'], (int)$params['ambulance_id']);
                return [
                    'summary' => "Dispatched ambulance {$res['ambulance']['unit_code']} to incident {$res['incident']['incident_number']}.",
                    'spoken_summary' => "Ambulance {$res['ambulance']['unit_code']} dispatched to incident {$res['incident']['incident_number']}.",
                    'view_hint' => 'medical',
                    'data_type' => 'dispatch_result',
                    'data' => $res,
                ];

            case 'notify_response_team':
                $res = ResourceService::notifyAssignedTeams($user, (int)$params['incident_id'], (string)$params['message']);
                return [
                    'summary' => "Notified assigned unit(s): " . implode(', ', $res['notified_units']) . ".",
                    'spoken_summary' => "Assigned units notified for incident {$res['incident']['incident_number']}.",
                    'view_hint' => 'incidents',
                    'data_type' => 'notification_result',
                    'data' => $res,
                ];

            case 'issue_evacuation_notice':
                $area = (string)($params['area'] ?? 'Target Zone');
                $incId = $params['incident_id'] ?? null;
                $pdo->prepare(
                    'INSERT INTO notifications (incident_id, severity, channel, title, message, created_by_user_id)
                     VALUES (:iid, "critical", "alert_broadcast", :title, :msg, :uid)'
                )->execute([
                    ':iid' => $incId,
                    ':title' => $params['headline'] ?? "Evacuation Notice: {$area}",
                    ':msg' => "OFFICIAL EVACUATION ORDER issued for {$area}. Direct civilians to verified open shelters immediately.",
                    ':uid' => $user['id'],
                ]);
                AuditService::log($user['id'], $user['username'], 'alert.evacuation_issued', 'evacuation', 'area', $area, 'HIGH_IMPACT', $params, 'success');
                AuditService::emitRealtimeEvent('alert.evacuation', 'evacuation', ['area' => $area, 'incident_id' => $incId]);
                return [
                    'summary' => "Official evacuation announcement issued for {$area}.",
                    'spoken_summary' => "Evacuation announcement issued for {$area}.",
                    'view_hint' => 'alerts',
                    'data_type' => 'evacuation_notice',
                    'data' => ['area' => $area, 'issued_at_utc' => gmdate('Y-m-d H:i:s')],
                ];

            default:
                throw new RuntimeException("No execution handler for intent {$intent}.");
        }
    }

    private static function createConfirmationRecord(
        int $userId,
        string $intent,
        string $riskLevel,
        string $rawCommand,
        string $sourceChannel,
        array $resolvedParams,
        string $previewSummary,
        ?string $targetTable,
        ?int $targetId
    ): array {
        $pdo = Database::getConnection();
        $ttl = (int)($pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'confirmation_ttl_seconds'")->fetchColumn() ?: 300);
        $token = bin2hex(random_bytes(32));
        $expiresAt = (new DateTimeImmutable('+' . max(60, $ttl) . ' seconds', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $stmt = $pdo->prepare(
            'INSERT INTO command_confirmations (confirmation_token, user_id, intent, risk_level, raw_command, source_channel, resolved_params_json, preview_summary, target_table, target_id, status, expires_at)
             VALUES (:tok, :uid, :intent, :risk, :raw, :ch, :params, :prev, :tt, :tid, "pending", :exp)'
        );
        $stmt->execute([
            ':tok' => $token,
            ':uid' => $userId,
            ':intent' => $intent,
            ':risk' => $riskLevel,
            ':raw' => $rawCommand,
            ':ch' => $sourceChannel,
            ':params' => json_encode($resolvedParams, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':prev' => $previewSummary,
            ':tt' => $targetTable,
            ':tid' => $targetId,
            ':exp' => $expiresAt,
        ]);

        return [
            'id' => (int)$pdo->lastInsertId(),
            'confirmation_token' => $token,
            'expires_at' => $expiresAt,
        ];
    }

    private static function logCommand(
        ?int $userId,
        string $channel,
        string $rawText,
        ?float $speechConfidence,
        ?string $intent,
        array $params,
        ?string $riskLevel,
        bool $permissionGranted,
        ?int $confirmationId,
        string $execStatus,
        ?string $resultSummary,
        ?string $errorMessage,
        int $elapsedMs
    ): void {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare(
                'INSERT INTO command_logs (user_id, source_channel, raw_text, speech_confidence, recognized_intent, extracted_params_json, risk_level, permission_granted, confirmation_id, execution_status, result_summary, error_message, execution_time_ms, ip_address)
                 VALUES (:uid, :ch, :raw, :conf, :intent, :params, :risk, :perm, :cid, :estatus, :res, :err, :ms, :ip)'
            );
            $stmt->execute([
                ':uid' => $userId,
                ':ch' => $channel,
                ':raw' => $rawText,
                ':conf' => $speechConfidence,
                ':intent' => $intent,
                ':params' => json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':risk' => $riskLevel,
                ':perm' => $permissionGranted ? 1 : 0,
                ':cid' => $confirmationId,
                ':estatus' => $execStatus,
                ':res' => $resultSummary,
                ':err' => $errorMessage,
                ':ms' => $elapsedMs,
                ':ip' => $_SERVER['REMOTE_ADDR'] ?? 'cli',
            ]);
        } catch (Throwable $e) {
            error_log('CommandEngine::logCommand failed: ' . $e->getMessage());
        }
    }
}
