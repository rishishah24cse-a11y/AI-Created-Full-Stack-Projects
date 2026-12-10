<?php
declare(strict_types=1);

final class CommandRegistry
{
    public const RISK_READ = 'READ';
    public const RISK_LOW_WRITE = 'LOW_WRITE';
    public const RISK_HIGH_IMPACT = 'HIGH_IMPACT';

    public static function all(): array
    {
        return [
            'help_commands' => [
                'intent' => 'help_commands',
                'risk_level' => self::RISK_READ,
                'permission' => 'commands.execute',
                'description' => 'List supported command intents, categories, and syntax examples.',
                'examples' => ['Help', 'Show available commands'],
            ],
            'show_active_emergencies' => [
                'intent' => 'show_active_emergencies',
                'risk_level' => self::RISK_READ,
                'permission' => 'incidents.read',
                'description' => 'Retrieve all active / unresolved emergency incidents from the database.',
                'examples' => ['Show all active emergencies', 'Display all unresolved incidents'],
            ],
            'find_incidents' => [
                'intent' => 'find_incidents',
                'risk_level' => self::RISK_READ,
                'permission' => 'incidents.read',
                'description' => 'Search incidents by category/domain (fire, flood, medical, cyber), city, priority, time window, or selected map coordinates.',
                'examples' => [
                    'Find all fire incidents in Ahmedabad',
                    'Show critical incidents near my selected location',
                    'Show all flood-affected areas',
                    'Show all incidents reported in the last 30 minutes',
                ],
            ],
            'get_incident_status' => [
                'intent' => 'get_incident_status',
                'risk_level' => self::RISK_READ,
                'permission' => 'incidents.read',
                'description' => 'Inspect full status, timeline, verification state, and assigned units for a specific incident.',
                'examples' => ['Show the current status of rescue operation 204', 'Show incident 1042'],
            ],
            'list_available_ambulances' => [
                'intent' => 'list_available_ambulances',
                'risk_level' => self::RISK_READ,
                'permission' => 'medical.read',
                'description' => 'Display ambulances with verified Available operational status.',
                'examples' => ['Display available ambulances'],
            ],
            'find_hospitals' => [
                'intent' => 'find_hospitals',
                'risk_level' => self::RISK_READ,
                'permission' => 'medical.read',
                'description' => 'Find hospitals with verified open emergency departments and available beds.',
                'examples' => ['Find hospitals with available emergency capacity'],
            ],
            'find_nearest_shelter' => [
                'intent' => 'find_nearest_shelter',
                'risk_level' => self::RISK_READ,
                'permission' => 'shelters.read',
                'description' => 'Find the nearest open emergency shelter with verified remaining capacity.',
                'examples' => ['Find the nearest available emergency shelter'],
            ],
            'show_team_availability' => [
                'intent' => 'show_team_availability',
                'risk_level' => self::RISK_READ,
                'permission' => 'incidents.read',
                'description' => 'Display operational status and availability of registered response teams.',
                'examples' => ['Show response team availability'],
            ],
            'show_resource_shortages' => [
                'intent' => 'show_resource_shortages',
                'risk_level' => self::RISK_READ,
                'permission' => 'resources.read',
                'description' => 'Identify operational resources and relief supplies at or below minimum threshold.',
                'examples' => ['Display emergency resource shortages'],
            ],
            'show_weather_warnings' => [
                'intent' => 'show_weather_warnings',
                'risk_level' => self::RISK_READ,
                'permission' => 'datasources.read',
                'description' => 'Display active weather alerts and severe meteorological conditions from connected providers.',
                'examples' => ['Show the latest weather warnings'],
            ],
            'show_disaster_events' => [
                'intent' => 'show_disaster_events',
                'risk_level' => self::RISK_READ,
                'permission' => 'datasources.read',
                'description' => 'Show external earthquake, wildfire, storm, and disaster feed events.',
                'examples' => ['Show recent earthquakes', 'Show disaster events'],
            ],
            'list_missing_persons' => [
                'intent' => 'list_missing_persons',
                'risk_level' => self::RISK_READ,
                'permission' => 'missing_persons.read',
                'description' => 'Show active missing and found person reunification cases.',
                'examples' => ['Show missing person cases'],
            ],
            'list_cyber_incidents' => [
                'intent' => 'list_cyber_incidents',
                'risk_level' => self::RISK_READ,
                'permission' => 'cyber.read',
                'description' => 'Show restricted cybersecurity crisis incidents.',
                'examples' => ['Show active cyber incidents'],
            ],
            'list_utility_outages' => [
                'intent' => 'list_utility_outages',
                'risk_level' => self::RISK_READ,
                'permission' => 'incidents.read',
                'description' => 'Show water, electricity, gas, and infrastructure outages.',
                'examples' => ['Show water and power outages'],
            ],
            'generate_sitrep' => [
                'intent' => 'generate_sitrep',
                'risk_level' => self::RISK_READ,
                'permission' => 'analytics.read',
                'description' => 'Generate a live Situation Report (SitRep) aggregated strictly from verified database records.',
                'examples' => ['Generate an emergency situation report'],
            ],
            'sync_data_sources' => [
                'intent' => 'sync_data_sources',
                'risk_level' => self::RISK_LOW_WRITE,
                'permission' => 'datasources.sync',
                'description' => 'Trigger live synchronization with configured external data providers (USGS, Open-Meteo, NASA EONET).',
                'examples' => ['Sync external data sources'],
            ],
            'create_incident' => [
                'intent' => 'create_incident',
                'risk_level' => self::RISK_LOW_WRITE,
                'permission' => 'incidents.create',
                'description' => 'Create a new verified-source incident record (requires title/description or opens structured form if incomplete).',
                'examples' => ['Create a new incident report: Fire at Industrial Estate Ahmedabad priority high'],
            ],
            'update_incident_priority' => [
                'intent' => 'update_incident_priority',
                'risk_level' => self::RISK_LOW_WRITE,
                'permission' => 'incidents.update',
                'description' => 'Update an incident priority (Critical, High, Medium, Low).',
                'examples' => ['Update incident 1042 priority to critical'],
            ],
            'update_incident_status' => [
                'intent' => 'update_incident_status',
                'risk_level' => self::RISK_LOW_WRITE,
                'permission' => 'incidents.update',
                'description' => 'Update an incident lifecycle status (closing critical incidents is promoted to HIGH_IMPACT).',
                'examples' => ['Update incident 1042 status to contained', 'Close incident 1042'],
            ],
            'verify_incident' => [
                'intent' => 'verify_incident',
                'risk_level' => self::RISK_LOW_WRITE,
                'permission' => 'incidents.verify',
                'description' => 'Mark a reported incident as verified.',
                'examples' => ['Verify incident 1042'],
            ],
            'assign_response_team' => [
                'intent' => 'assign_response_team',
                'risk_level' => self::RISK_HIGH_IMPACT,
                'permission' => 'dispatch.execute',
                'description' => 'Assign an available response team to an incident (requires explicit confirmation).',
                'examples' => ['Assign response team to incident number 1042', 'Assign team FT-01 to incident 1042'],
            ],
            'dispatch_nearest_ambulance' => [
                'intent' => 'dispatch_nearest_ambulance',
                'risk_level' => self::RISK_HIGH_IMPACT,
                'permission' => 'dispatch.execute',
                'description' => 'Locate and dispatch the nearest genuinely available ambulance to an incident or selected coordinates (requires confirmation).',
                'examples' => ['Dispatch the nearest ambulance to incident 1042', 'Dispatch the nearest ambulance'],
            ],
            'notify_response_team' => [
                'intent' => 'notify_response_team',
                'risk_level' => self::RISK_HIGH_IMPACT,
                'permission' => 'dispatch.execute',
                'description' => 'Send an official dispatch notification to units assigned to an incident (requires confirmation).',
                'examples' => ['Notify the assigned response team for incident 1042', 'Notify the assigned response team'],
            ],
            'issue_evacuation_notice' => [
                'intent' => 'issue_evacuation_notice',
                'risk_level' => self::RISK_HIGH_IMPACT,
                'permission' => 'alerts.broadcast',
                'description' => 'Broadcast an official evacuation or emergency alert notification (requires confirmation).',
                'examples' => ['Issue evacuation announcement for Sector 4 Ahmedabad'],
            ],
        ];
    }

    public static function get(string $intent): ?array
    {
        $all = self::all();
        return $all[$intent] ?? null;
    }
}
