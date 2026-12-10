<?php
declare(strict_types=1);

final class CommandParser
{
    public static function parse(string $rawText, array $context = []): array
    {
        $text = trim(preg_replace('/\s+/', ' ', $rawText) ?? '');
        $lower = mb_strtolower($text, 'UTF-8');

        if ($text === '') {
            return ['matched' => false, 'reason' => 'Empty command.'];
        }

        // 1. Help
        if (preg_match('/^(help|commands|show available commands|list commands)\b/i', $lower)) {
            return ['matched' => true, 'intent' => 'help_commands', 'params' => []];
        }

        // 2. Dispatch nearest ambulance (HIGH_IMPACT)
        if (preg_match('/\b(dispatch|send)\b.*\b(nearest|closest)\b.*\bambulance\b/i', $lower)
            || preg_match('/\bdispatch\b.*\bambulance\b/i', $lower)) {
            $incRef = self::extractIncidentRef($text) ?? ($context['selected_incident_id'] ?? null);
            return [
                'matched' => true,
                'intent' => 'dispatch_nearest_ambulance',
                'params' => [
                    'incident_ref' => $incRef,
                    'lat' => $context['selected_lat'] ?? null,
                    'lon' => $context['selected_lon'] ?? null,
                ],
            ];
        }

        // 3. Assign response team to incident (HIGH_IMPACT)
        if (preg_match('/\b(assign|dispatch)\b.*\b(response\s+team|team)\b/i', $lower)) {
            $incRef = self::extractIncidentRef($text) ?? ($context['selected_incident_id'] ?? null);
            $teamCode = null;
            if (preg_match('/\bteam\s+([A-Z]{1,6}[-_]\d{1,4})\b/i', $text, $tm)) {
                $teamCode = strtoupper($tm[1]);
            }
            return [
                'matched' => true,
                'intent' => 'assign_response_team',
                'params' => [
                    'incident_ref' => $incRef,
                    'team_code' => $teamCode,
                ],
            ];
        }

        // 4. Notify assigned response team (HIGH_IMPACT)
        if (preg_match('/\bnotify\b.*\b(assigned\s+)?(response\s+)?team\b/i', $lower)) {
            $incRef = self::extractIncidentRef($text) ?? ($context['selected_incident_id'] ?? null);
            $msg = '';
            if (preg_match('/(?::|message\s+|saying\s+)(.+)$/i', $text, $mm)) {
                $msg = trim($mm[1]);
            }
            return [
                'matched' => true,
                'intent' => 'notify_response_team',
                'params' => [
                    'incident_ref' => $incRef,
                    'message' => $msg !== '' ? $msg : 'Command center status check and immediate response readiness confirmation requested.',
                ],
            ];
        }

        // 5. Issue evacuation announcement (HIGH_IMPACT)
        if (preg_match('/\b(issue|send|broadcast|initiate)\b.*\b(evacuation|emergency\s+alert|official\s+alert)\b/i', $lower)) {
            $area = '';
            if (preg_match('/\b(?:for|in|at)\s+([A-Za-z0-9\s,\-\.]+)$/i', $text, $am)) {
                $area = trim($am[1]);
            }
            $incRef = self::extractIncidentRef($text) ?? ($context['selected_incident_id'] ?? null);
            return [
                'matched' => true,
                'intent' => 'issue_evacuation_notice',
                'params' => [
                    'area' => $area,
                    'incident_ref' => $incRef,
                    'headline' => $area !== '' ? "Evacuation Notice: {$area}" : 'Official Emergency Evacuation Announcement',
                ],
            ];
        }

        // 6. Update incident priority
        if (preg_match('/\b(update|set|change)\b.*\bpriority\b.*\b(critical|high|medium|low)\b/i', $lower, $pm)) {
            $incRef = self::extractIncidentRef($text) ?? ($context['selected_incident_id'] ?? null);
            return [
                'matched' => true,
                'intent' => 'update_incident_priority',
                'params' => [
                    'incident_ref' => $incRef,
                    'priority' => ucfirst(strtolower($pm[2])),
                ],
            ];
        }

        // 7. Close / Update incident status
        if (preg_match('/\bclose\b.*\bincident\b/i', $lower)) {
            $incRef = self::extractIncidentRef($text) ?? ($context['selected_incident_id'] ?? null);
            return [
                'matched' => true,
                'intent' => 'update_incident_status',
                'params' => [
                    'incident_ref' => $incRef,
                    'status' => 'Closed',
                ],
            ];
        }

        if (preg_match('/\b(update|set|change|mark)\b.*\bstatus\b.*\b(reported|pending verification|verified|assigned|response in progress|contained|resolved|closed)\b/i', $lower, $sm)) {
            $incRef = self::extractIncidentRef($text) ?? ($context['selected_incident_id'] ?? null);
            $statusMap = [
                'reported' => 'Reported',
                'pending verification' => 'Pending Verification',
                'verified' => 'Verified',
                'assigned' => 'Assigned',
                'response in progress' => 'Response In Progress',
                'contained' => 'Contained',
                'resolved' => 'Resolved',
                'closed' => 'Closed',
            ];
            return [
                'matched' => true,
                'intent' => 'update_incident_status',
                'params' => [
                    'incident_ref' => $incRef,
                    'status' => $statusMap[strtolower($sm[2])] ?? 'Response In Progress',
                ],
            ];
        }

        // 8. Verify incident
        if (preg_match('/\bverify\b.*\bincident\b/i', $lower)) {
            $incRef = self::extractIncidentRef($text) ?? ($context['selected_incident_id'] ?? null);
            return [
                'matched' => true,
                'intent' => 'verify_incident',
                'params' => ['incident_ref' => $incRef],
            ];
        }

        // 9. Create incident report
        if (preg_match('/\b(create|report|log|file)\b.*\b(new\s+)?incident(\s+report)?\b/i', $lower)) {
            $payload = self::extractIncidentCreationParams($text, $context);
            return [
                'matched' => true,
                'intent' => 'create_incident',
                'params' => $payload,
            ];
        }

        // 10. Sync external data sources
        if (preg_match('/\b(sync|refresh|fetch|update)\b.*\b(data\s+sources|external\s+feeds|usgs|weather|eonet|providers)\b/i', $lower)) {
            $provider = null;
            if (str_contains($lower, 'usgs') || str_contains($lower, 'earthquake')) {
                $provider = 'usgs_earthquake';
            } elseif (str_contains($lower, 'weather') || str_contains($lower, 'meteo')) {
                $provider = 'open_meteo_weather';
            } elseif (str_contains($lower, 'air') || str_contains($lower, 'aqi')) {
                $provider = 'open_meteo_air_quality';
            } elseif (str_contains($lower, 'eonet') || str_contains($lower, 'nasa')) {
                $provider = 'nasa_eonet';
            }
            return [
                'matched' => true,
                'intent' => 'sync_data_sources',
                'params' => ['provider_code' => $provider],
            ];
        }

        // 11. Generate SitRep
        if (preg_match('/\b(generate|create|show)\b.*\b(situation\s+report|sitrep|emergency\s+report)\b/i', $lower)) {
            return ['matched' => true, 'intent' => 'generate_sitrep', 'params' => []];
        }

        // 12. Weather warnings
        if (preg_match('/\b(weather\s+warnings?|weather\s+alerts?|latest\s+weather)\b/i', $lower)) {
            return ['matched' => true, 'intent' => 'show_weather_warnings', 'params' => []];
        }

        // 13. Disaster events
        if (preg_match('/\b(earthquakes?|seismic|wildfires?|disaster\s+events?|cyclones?)\b/i', $lower) && !str_contains($lower, 'incident')) {
            return ['matched' => true, 'intent' => 'show_disaster_events', 'params' => []];
        }

        // 14. Available ambulances
        if (preg_match('/\b(available|free|show|display|list)\b.*\bambulances?\b/i', $lower)) {
            return ['matched' => true, 'intent' => 'list_available_ambulances', 'params' => ['status' => 'Available']];
        }

        // 15. Hospitals with capacity
        if (preg_match('/\bhospitals?\b/i', $lower)) {
            $city = self::extractCity($text);
            return [
                'matched' => true,
                'intent' => 'find_hospitals',
                'params' => [
                    'available_capacity_only' => str_contains($lower, 'available') || str_contains($lower, 'capacity'),
                    'city' => $city,
                ],
            ];
        }

        // 16. Nearest emergency shelter
        if (preg_match('/\b(shelter|shelters|relief\s+camp|evacuation\s+center)\b/i', $lower)) {
            $city = self::extractCity($text);
            return [
                'matched' => true,
                'intent' => 'find_nearest_shelter',
                'params' => [
                    'lat' => $context['selected_lat'] ?? null,
                    'lon' => $context['selected_lon'] ?? null,
                    'city' => $city,
                ],
            ];
        }

        // 17. Response team availability
        if (preg_match('/\b(response\s+team|teams?)\b.*\b(availability|available|status)\b/i', $lower)
            || preg_match('/\b(show|display|list)\b.*\bresponse\s+teams?\b/i', $lower)) {
            return ['matched' => true, 'intent' => 'show_team_availability', 'params' => []];
        }

        // 18. Resource shortages
        if (preg_match('/\b(resource\s+shortages?|shortages?|low\s+inventory)\b/i', $lower)) {
            return ['matched' => true, 'intent' => 'show_resource_shortages', 'params' => []];
        }

        // 19. Missing persons
        if (preg_match('/\bmissing\s+persons?\b/i', $lower)) {
            return ['matched' => true, 'intent' => 'list_missing_persons', 'params' => []];
        }

        // 20. Cyber incidents
        if (preg_match('/\bcyber(\s+security)?\s+(incidents?|crises|outages?)\b/i', $lower)) {
            return ['matched' => true, 'intent' => 'list_cyber_incidents', 'params' => []];
        }

        // 21. Utility outages
        if (preg_match('/\b(water|power|electricity|gas|utility)\b.*\b(outages?|disruptions?|leaks?)\b/i', $lower)) {
            return ['matched' => true, 'intent' => 'list_utility_outages', 'params' => []];
        }

        // 22. Specific incident / rescue operation status
        if (preg_match('/\b(status|details|info|show)\b.*\b(rescue\s+operation|incident)\s*(?:number|no\.?|#)?\s*([A-Z]{0,4}-?\d+)\b/i', $text, $im)) {
            return [
                'matched' => true,
                'intent' => 'get_incident_status',
                'params' => ['incident_ref' => $im[3]],
            ];
        }

        // 23. Show all active / unresolved emergencies
        if (preg_match('/\b(all\s+active|all\s+unresolved|active\s+emergencies|unresolved\s+incidents)\b/i', $lower)
            && !str_contains($lower, ' in ')
            && !str_contains($lower, ' near ')
            && !str_contains($lower, 'last ')) {
            return [
                'matched' => true,
                'intent' => 'show_active_emergencies',
                'params' => ['active_only' => true],
            ];
        }

        // 24. Filtered incident queries (fire in Ahmedabad, flood-affected areas, critical near selected location, last 30 minutes)
        if (preg_match('/\b(incidents?|emergencies|fire|flood|medical|rescue|areas?|critical)\b/i', $lower)) {
            $filters = ['active_only' => true];

            if (str_contains($lower, 'fire')) {
                $filters['domain_code'] = 'A';
            } elseif (str_contains($lower, 'medical') || str_contains($lower, 'ambulance')) {
                $filters['domain_code'] = 'B';
            } elseif (str_contains($lower, 'flood')) {
                $filters['category_code'] = 'DIS_FLOOD';
            } elseif (str_contains($lower, 'earthquake')) {
                $filters['category_code'] = 'DIS_EARTHQUAKE';
            }

            if (str_contains($lower, 'critical')) {
                $filters['priority'] = 'Critical';
            } elseif (str_contains($lower, 'high')) {
                $filters['priority'] = 'High';
            }

            $city = self::extractCity($text);
            if ($city !== null) {
                $filters['city'] = $city;
            }

            if (preg_match('/\blast\s+(\d+)\s+(minute|minutes|min|hour|hours|hr)\b/i', $lower, $tm)) {
                $val = (int)$tm[1];
                if (str_starts_with(strtolower($tm[2]), 'h')) {
                    $val *= 60;
                }
                $filters['since_minutes'] = $val;
            }

            if (str_contains($lower, 'near') && isset($context['selected_lat'], $context['selected_lon'])) {
                $filters['lat'] = (float)$context['selected_lat'];
                $filters['lon'] = (float)$context['selected_lon'];
                $filters['radius_km'] = 50;
            }

            return [
                'matched' => true,
                'intent' => 'find_incidents',
                'params' => $filters,
            ];
        }

        return [
            'matched' => false,
            'reason' => 'Unrecognized command syntax. Try "Help" or e.g. "Show all active emergencies", "Find all fire incidents in Ahmedabad", "Dispatch the nearest ambulance to incident 1042".',
        ];
    }

    private static function extractIncidentRef(string $text): ?string
    {
        if (preg_match('/\b(?:incident|operation|case)\s*(?:number|no\.?|id|#)?\s*([A-Z]{2,5}-\d+|\d+)\b/i', $text, $m)) {
            return strtoupper($m[1]);
        }
        if (preg_match('/\b(INC-\d+)\b/i', $text, $m)) {
            return strtoupper($m[1]);
        }
        return null;
    }

    private static function extractCity(string $text): ?string
    {
        if (preg_match('/\bin\s+([A-Za-z][A-Za-z\s]{1,40}?)(?:\s+(?:last|near|with|priority|status)|\s*$)/i', $text, $m)) {
            $candidate = trim($m[1]);
            $ignore = ['the last', 'progress', 'the area', 'my area'];
            if (!in_array(strtolower($candidate), $ignore, true)) {
                return $candidate;
            }
        }
        return null;
    }

    private static function extractIncidentCreationParams(string $text, array $context): array
    {
        $title = '';
        if (preg_match('/:\s*(.+)$/', $text, $m)) {
            $title = trim($m[1]);
        }
        $priority = 'Medium';
        if (preg_match('/\bpriority\s+(critical|high|medium|low)\b/i', $text, $pm)) {
            $priority = ucfirst(strtolower($pm[1]));
            $title = trim(preg_replace('/\bpriority\s+(critical|high|medium|low)\b/i', '', $title) ?? $title);
        }
        $category = 'FIRE_STRUCTURE';
        $lower = strtolower($text);
        if (str_contains($lower, 'medical') || str_contains($lower, 'cardiac') || str_contains($lower, 'injury')) {
            $category = 'MED_TRAUMA';
        } elseif (str_contains($lower, 'flood')) {
            $category = 'DIS_FLOOD';
        } elseif (str_contains($lower, 'gas')) {
            $category = 'UTIL_GAS_LEAK';
        } elseif (str_contains($lower, 'power') || str_contains($lower, 'electric')) {
            $category = 'UTIL_POWER';
        } elseif (str_contains($lower, 'accident') || str_contains($lower, 'road')) {
            $category = 'TRANS_ACCIDENT';
        } elseif (str_contains($lower, 'cyber')) {
            $category = 'CYBER_OUTAGE';
        }

        return [
            'title' => $title,
            'description' => $title !== '' ? $title : '',
            'priority' => $priority,
            'category_code' => $category,
            'district_city' => self::extractCity($text),
            'latitude' => $context['selected_lat'] ?? null,
            'longitude' => $context['selected_lon'] ?? null,
        ];
    }
}
