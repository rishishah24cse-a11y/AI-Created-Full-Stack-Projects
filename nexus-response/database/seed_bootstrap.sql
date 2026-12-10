-- NEXUS RESPONSE - System Reference Bootstrap Data
-- Contains ONLY RBAC roles, permissions, department definitions,
-- incident categories (Domains A-L), external provider registries,
-- and configuration settings. NO fabricated incidents or mock telemetry.

USE `nexus_response`;

-- 1. Roles (11 enterprise roles)
INSERT IGNORE INTO `roles` (`code`, `name`, `description`, `hierarchy_level`) VALUES
('super_admin', 'Super Administrator', 'Full platform administration, user management, settings, and emergency command authority.', 1),
('emergency_command_officer', 'Emergency Command Officer', 'Cross-domain incident command, verification, dispatch, and evacuation authorization.', 2),
('disaster_management_officer', 'Disaster Management Officer', 'Natural disaster monitoring, shelter coordination, and disaster response operations.', 3),
('medical_coordinator', 'Medical Coordinator', 'Medical emergency coordination, ambulance dispatch, and hospital capacity management.', 3),
('fire_rescue_coordinator', 'Fire & Rescue Coordinator', 'Fire incident command, fire station coordination, and rescue team dispatch.', 3),
('police_liaison', 'Police Liaison', 'Public safety coordination, restricted law enforcement records, and missing persons.', 3),
('infrastructure_coordinator', 'Infrastructure Coordinator', 'Utilities, water, power, gas, transportation disruptions, and cyber crisis coordination.', 3),
('resource_manager', 'Resource Manager', 'Operational resource inventory, equipment allocation, and relief supply tracking.', 4),
('field_response_team', 'Field Response Team', 'Field status reporting, incident notes, and assigned rescue updates.', 5),
('volunteer_coordinator', 'Volunteer Coordinator', 'Volunteer onboarding, verification, and relief distribution tracking.', 5),
('read_only_observer', 'Read-only Observer', 'Authorized monitoring of non-restricted situational dashboards and analytics.', 10);

-- 2. Permissions
INSERT IGNORE INTO `permissions` (`code`, `module`, `description`) VALUES
('incidents.read', 'incidents', 'View non-restricted incidents and timelines'),
('incidents.read_restricted', 'incidents', 'View restricted law enforcement, cyber, and sensitive missing person details'),
('incidents.create', 'incidents', 'Create new incident reports'),
('incidents.update', 'incidents', 'Update incident notes, priority, and status'),
('incidents.verify', 'incidents', 'Verify or reject reported incidents'),
('incidents.close_critical', 'incidents', 'Close critical incidents (high-impact)'),
('dispatch.execute', 'dispatch', 'Assign and dispatch response teams and ambulances (high-impact)'),
('alerts.broadcast', 'alerts', 'Issue official emergency and evacuation alerts (high-impact)'),
('medical.read', 'medical', 'View hospitals, ambulances, and medical emergency records'),
('medical.manage', 'medical', 'Update hospital capacities, ambulances, and medical transfers'),
('fire.read', 'fire_rescue', 'View fire incidents, stations, and rescue status'),
('fire.manage', 'fire_rescue', 'Manage fire stations, apparatus, and rescue updates'),
('public_safety.read', 'public_safety', 'View restricted public safety and police coordination records'),
('public_safety.manage', 'public_safety', 'Manage police units and public safety incidents'),
('transport.manage', 'transportation', 'Manage road closures, traffic disruptions, and emergency routes'),
('infrastructure.manage', 'infrastructure', 'Manage water, power, gas, and utility outage records'),
('cyber.read', 'cyber_crisis', 'View restricted cyber crisis incidents'),
('cyber.manage', 'cyber_crisis', 'Create and manage cyber crisis response records'),
('shelters.read', 'evacuation', 'View emergency shelters and capacities'),
('shelters.manage', 'evacuation', 'Manage emergency shelters, capacities, and evacuation routes'),
('resources.read', 'resources', 'View operational resources and shortages'),
('resources.manage', 'resources', 'Manage inventory, allocations, and relief supplies'),
('volunteers.manage', 'volunteers', 'Verify volunteers and log relief distributions'),
('missing_persons.read', 'missing_persons', 'View missing person cases (masked unless restricted access)'),
('missing_persons.manage', 'missing_persons', 'Register, verify, and update missing person cases'),
('analytics.read', 'analytics', 'View real-data reports and SitReps'),
('datasources.read', 'data_sources', 'View external data provider statuses and sync logs'),
('datasources.sync', 'data_sources', 'Trigger manual synchronization of external data providers'),
('datasources.configure', 'data_sources', 'Configure data provider endpoints and API keys'),
('commands.execute', 'commands', 'Execute unified text and voice commands'),
('users.manage', 'users', 'Create and manage users and role assignments'),
('audit.read', 'audit', 'View immutable security, command, and system audit logs'),
('settings.manage', 'settings', 'Modify system-wide operational settings');

-- 3. Role -> Permission Mappings
-- Super Admin gets ALL permissions
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p WHERE r.code = 'super_admin';

-- Emergency Command Officer (all except user/settings management)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.code = 'emergency_command_officer'
  AND p.code NOT IN ('users.manage', 'settings.manage');

-- Disaster Management Officer
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.code = 'disaster_management_officer'
  AND p.code IN ('incidents.read','incidents.create','incidents.update','incidents.verify','incidents.close_critical','dispatch.execute','alerts.broadcast','medical.read','fire.read','shelters.read','shelters.manage','resources.read','resources.manage','analytics.read','datasources.read','datasources.sync','commands.execute');

-- Medical Coordinator
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.code = 'medical_coordinator'
  AND p.code IN ('incidents.read','incidents.create','incidents.update','incidents.verify','dispatch.execute','medical.read','medical.manage','shelters.read','resources.read','analytics.read','datasources.read','commands.execute');

-- Fire & Rescue Coordinator
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.code = 'fire_rescue_coordinator'
  AND p.code IN ('incidents.read','incidents.create','incidents.update','incidents.verify','dispatch.execute','fire.read','fire.manage','shelters.read','resources.read','analytics.read','datasources.read','commands.execute');

-- Police Liaison
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.code = 'police_liaison'
  AND p.code IN ('incidents.read','incidents.read_restricted','incidents.create','incidents.update','incidents.verify','dispatch.execute','public_safety.read','public_safety.manage','transport.manage','missing_persons.read','missing_persons.manage','analytics.read','datasources.read','commands.execute');

-- Infrastructure Coordinator
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.code = 'infrastructure_coordinator'
  AND p.code IN ('incidents.read','incidents.read_restricted','incidents.create','incidents.update','incidents.verify','transport.manage','infrastructure.manage','cyber.read','cyber.manage','resources.read','analytics.read','datasources.read','datasources.sync','commands.execute');

-- Resource Manager
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.code = 'resource_manager'
  AND p.code IN ('incidents.read','medical.read','fire.read','shelters.read','shelters.manage','resources.read','resources.manage','volunteers.manage','analytics.read','datasources.read','commands.execute');

-- Field Response Team
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.code = 'field_response_team'
  AND p.code IN ('incidents.read','incidents.create','incidents.update','medical.read','fire.read','shelters.read','resources.read','datasources.read','commands.execute');

-- Volunteer Coordinator
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.code = 'volunteer_coordinator'
  AND p.code IN ('incidents.read','shelters.read','shelters.manage','resources.read','volunteers.manage','missing_persons.read','analytics.read','commands.execute');

-- Read-only Observer
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.code = 'read_only_observer'
  AND p.code IN ('incidents.read','medical.read','fire.read','shelters.read','resources.read','analytics.read','datasources.read','commands.execute');

-- 4. Emergency Departments
INSERT IGNORE INTO `emergency_departments` (`code`, `name`, `domain`, `jurisdiction`) VALUES
('CMD-HQ', 'Central Crisis Command Headquarters', 'command', 'Multi-Jurisdiction'),
('FIRE-RESCUE', 'Fire & Emergency Rescue Services', 'fire_rescue', 'Municipal / State'),
('MED-EMS', 'Emergency Medical & Ambulance Services', 'medical', 'Regional Health Network'),
('NDMA-DISASTER', 'Disaster Management & Civil Defense', 'disaster', 'State / National'),
('PUB-SAFETY', 'Law Enforcement & Public Safety Liaison', 'public_safety', 'Police / Traffic Control'),
('TRANS-DOT', 'Transportation & Roadways Control', 'transportation', 'Highways & Urban Transit'),
('INFRA-UTIL', 'Water, Power & Gas Infrastructure Control', 'infrastructure', 'Utility Operations'),
('CYBER-CERT', 'Cybersecurity Incident Response Team (CSIRT)', 'cyber_crisis', 'Critical Digital Infrastructure'),
('ENV-HAZMAT', 'Environmental & HAZMAT Monitoring Unit', 'environmental', 'Pollution & Chemical Control'),
('RELIEF-SHELTER', 'Shelter, Evacuation & Humanitarian Relief', 'evacuation', 'Civil Relief Operations');

-- 5. Incident Categories (Domains A through L)
INSERT IGNORE INTO `incident_categories` (`code`, `name`, `domain_code`, `domain_name`, `default_department_code`, `restricted_to_authorized`, `description`) VALUES
('FIRE_STRUCTURE', 'Structural / Urban Fire', 'A', 'Fire & Rescue Management', 'FIRE-RESCUE', 0, 'Building, commercial, or residential fire emergency'),
('FIRE_FOREST', 'Forest / Wildfire', 'A', 'Fire & Rescue Management', 'FIRE-RESCUE', 0, 'Wildland or forest fire detected by report or satellite'),
('FIRE_RESCUE_OP', 'Technical & Fire Rescue Operation', 'A', 'Fire & Rescue Management', 'FIRE-RESCUE', 0, 'Collapsed structure, trapped persons, or rescue operation'),
('MED_TRAUMA', 'Medical Trauma / Cardiac Emergency', 'B', 'Medical Emergency Management', 'MED-EMS', 0, 'Life-threatening medical emergency requiring EMS'),
('MED_MASS_CASUALTY', 'Mass Casualty Incident', 'B', 'Medical Emergency Management', 'MED-EMS', 0, 'Multi-patient medical surge requiring hospital coordination'),
('DIS_FLOOD', 'Flood / Flash Flood', 'C', 'Natural Disaster Management', 'NDMA-DISASTER', 0, 'Flooding, river overflow, or urban inundation'),
('DIS_EARTHQUAKE', 'Earthquake / Seismic Event', 'C', 'Natural Disaster Management', 'NDMA-DISASTER', 0, 'Seismic event or aftershock hazard'),
('DIS_CYCLONE_STORM', 'Cyclone / Severe Storm', 'C', 'Natural Disaster Management', 'NDMA-DISASTER', 0, 'Cyclonic storm, severe thunderstorm, or gale'),
('DIS_LANDSLIDE', 'Landslide / Mudslide', 'C', 'Natural Disaster Management', 'NDMA-DISASTER', 0, 'Slope failure or landslide hazard'),
('DIS_HEATWAVE', 'Extreme Heatwave Advisory', 'C', 'Natural Disaster Management', 'NDMA-DISASTER', 0, 'Severe heatwave impacting public health'),
('SAFETY_LAW_ENF', 'Public Safety / Law Enforcement Incident', 'D', 'Public Safety & Law Enforcement', 'PUB-SAFETY', 1, 'Sensitive public safety or law enforcement coordination case'),
('SAFETY_CROWD', 'Crowd Safety / Stampede Risk', 'D', 'Public Safety & Law Enforcement', 'PUB-SAFETY', 0, 'High-density crowd safety incident'),
('TRANS_ACCIDENT', 'Major Road Accident', 'E', 'Transportation & Road Emergency', 'TRANS-DOT', 0, 'Vehicular collision requiring emergency clearance'),
('TRANS_CLOSURE', 'Road Closure / Transit Disruption', 'E', 'Transportation & Road Emergency', 'TRANS-DOT', 0, 'Blocked corridor affecting emergency routing'),
('UTIL_WATER', 'Water Supply Disruption', 'F', 'Water & Utility Crisis', 'INFRA-UTIL', 0, 'Main break, contamination, or major water outage'),
('UTIL_POWER', 'Electricity Grid Outage', 'F', 'Water & Utility Crisis', 'INFRA-UTIL', 0, 'Substation failure or widespread power outage'),
('UTIL_GAS_LEAK', 'Gas Pipeline Leak', 'F', 'Water & Utility Crisis', 'INFRA-UTIL', 0, 'Hazardous natural gas or LPG leak'),
('CYBER_OUTAGE', 'Critical Cyber / System Outage', 'G', 'Cybersecurity Crisis', 'CYBER-CERT', 1, 'Cyberattack, ransomware, or critical infrastructure outage'),
('ENV_HAZMAT', 'Chemical Spill / Air Quality Hazard', 'H', 'Environmental Emergency', 'ENV-HAZMAT', 0, 'Hazardous chemical release or severe air pollution event'),
('SHELTER_EVAC', 'Evacuation & Shelter Surge', 'I', 'Emergency Shelter & Evacuation', 'RELIEF-SHELTER', 0, 'Evacuation order or shelter capacity emergency'),
('RELIEF_SHORTAGE', 'Humanitarian Supply Shortage', 'J', 'Humanitarian & Relief Management', 'RELIEF-SHELTER', 0, 'Critical shortage of food, water, or medical relief'),
('MISSING_PERSON', 'Missing / Unaccounted Person Alert', 'K', 'Missing Persons & Reunification', 'PUB-SAFETY', 1, 'Missing person or family reunification case'),
('IND_WORKPLACE', 'Industrial / Factory Accident', 'L', 'Industrial & Workplace Emergencies', 'FIRE-RESCUE', 0, 'Industrial plant fire, explosion, or hazmat incident');

-- 6. Real-World Data Sources & Authorized Agency Adapter Registry
INSERT IGNORE INTO `data_sources` (
  `provider_code`, `provider_name`, `category`, `base_endpoint`, `auth_type`,
  `api_key_setting_key`, `is_enabled`, `sync_interval_seconds`, `connection_status`,
  `freshness_status`, `source_attribution`, `license_info`, `docs_url`
) VALUES
(
  'usgs_earthquake',
  'USGS Earthquake Hazards Program (GeoJSON Feed)',
  'Natural Disaster / Seismic',
  'https://earthquake.usgs.gov/earthquakes/feed/v1.0/summary/2.5_day.geojson',
  'none', NULL, 1, 300, 'uninitialized', 'unknown',
  'U.S. Geological Survey (USGS) Earthquake Hazards Program',
  'Public Domain (U.S. Government)',
  'https://earthquake.usgs.gov/earthquakes/feed/v1.0/geojson.php'
),
(
  'open_meteo_weather',
  'Open-Meteo Weather & Severe WMO Conditions API',
  'Meteorological / Weather',
  'https://api.open-meteo.com/v1/forecast',
  'none', NULL, 1, 600, 'uninitialized', 'unknown',
  'Open-Meteo.com (DWD / NOAA / ECMWF open meteorological models)',
  'CC BY 4.0 (Non-commercial / Attribution)',
  'https://open-meteo.com/en/docs'
),
(
  'open_meteo_air_quality',
  'Open-Meteo Air Quality & Particulate Monitoring API',
  'Environmental / Air Quality',
  'https://air-quality-api.open-meteo.com/v1/air-quality',
  'none', NULL, 1, 900, 'uninitialized', 'unknown',
  'Open-Meteo / Copernicus Atmosphere Monitoring Service (CAMS)',
  'CC BY 4.0',
  'https://open-meteo.com/en/docs/air-quality-api'
),
(
  'nasa_eonet',
  'NASA EONET (Earth Observatory Natural Event Tracker v3)',
  'Natural Disasters & Wildfires',
  'https://eonet.gsfc.nasa.gov/api/v3/events?status=open&limit=50',
  'none', NULL, 1, 900, 'uninitialized', 'unknown',
  'NASA Earth Observatory Natural Event Tracker (EONET)',
  'NASA Open Data Policy',
  'https://eonet.gsfc.nasa.gov/docs/v3'
),
(
  'nasa_firms',
  'NASA FIRMS (Satellite Thermal Fire Detections)',
  'Fire & Wildfire Satellite Feed',
  'https://firms.modaps.eosdis.nasa.gov/api/area/csv',
  'api_key', 'api_key_nasa_firms', 0, 900, 'unconfigured', 'unavailable',
  'NASA Fire Information for Resource Management System (FIRMS)',
  'NASA LANCE / Free MAP_KEY Registration Required',
  'https://firms.modaps.eosdis.nasa.gov/api/'
),
(
  'osm_nominatim',
  'OpenStreetMap Nominatim Geocoding Service',
  'GIS / Geographic Search',
  'https://nominatim.openstreetmap.org/search',
  'none', NULL, 1, 86400, 'uninitialized', 'unknown',
  'OpenStreetMap Contributors (ODbL)',
  'ODbL - Usage Policy Requires User-Agent & Rate Limit',
  'https://nominatim.org/release-docs/latest/api/Search/'
),
(
  'imd_warnings_adapter',
  'India Meteorological Department (IMD) Official Warnings Adapter',
  'Official Meteorological Warnings (India)',
  'https://mausam.imd.gov.in/',
  'agency_credentials', 'api_key_imd', 0, 600, 'unconfigured', 'unavailable',
  'India Meteorological Department (Ministry of Earth Sciences)',
  'Requires Authorized Government / Institutional Feed Access',
  'https://mausam.imd.gov.in/'
),
(
  'ndma_sachet_cap_adapter',
  'NDMA SACHET Common Alerting Protocol (CAP) Adapter',
  'National Disaster Alerts (India)',
  'https://sachet.ndma.gov.in/',
  'agency_credentials', 'api_key_ndma_sachet', 0, 300, 'unconfigured', 'unavailable',
  'National Disaster Management Authority (NDMA India)',
  'Requires Authorized CAP Feed Subscription / Institutional Whitelisting',
  'https://sachet.ndma.gov.in/'
),
(
  'cpcb_aqi_adapter',
  'Central Pollution Control Board (CPCB) CAAQMS Adapter',
  'Environmental / Air Quality (India)',
  'https://api.data.gov.in/resource/',
  'api_key', 'api_key_data_gov_in', 0, 1800, 'unconfigured', 'unavailable',
  'Central Pollution Control Board / Open Government Data Platform India',
  'Requires data.gov.in API Key',
  'https://data.gov.in/'
),
(
  'hospital_fhir_adapter',
  'Authorized Hospital Capacity & Bed Integration (HL7 FHIR / HMIS)',
  'Medical / Hospital Capacity',
  'https://localhost/unconfigured-hmis-fhir-endpoint',
  'oauth2', 'api_key_hospital_fhir', 0, 300, 'unconfigured', 'unavailable',
  'Connected Hospital Management Information Systems',
  'Requires Authorized Hospital Network Credentials',
  'https://hl7.org/fhir/'
),
(
  'cad_ambulance_adapter',
  'Authorized Ambulance CAD / AVL GPS Telemetry Adapter',
  'Medical / Live Fleet Telemetry',
  'https://localhost/unconfigured-cad-avl-endpoint',
  'bearer', 'api_key_cad_avl', 0, 60, 'unconfigured', 'unavailable',
  'Emergency Medical Services CAD / AVL Dispatch System',
  'Requires Authorized Dispatch Agency Token',
  'https://localhost/docs/cad-adapter'
);

-- 7. System Settings
INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`, `value_type`, `is_sensitive`, `description`) VALUES
('platform_name', 'NEXUS RESPONSE – Centralized Crisis Command Center', 'string', 0, 'System display title'),
('default_monitored_regions', '[{"name":"Ahmedabad","state":"Gujarat","lat":23.0225,"lon":72.5714},{"name":"Mumbai","state":"Maharashtra","lat":19.0760,"lon":72.8777},{"name":"New Delhi","state":"Delhi","lat":28.6139,"lon":77.2090},{"name":"Chennai","state":"Tamil Nadu","lat":13.0827,"lon":80.2707},{"name":"Bengaluru","state":"Karnataka","lat":12.9716,"lon":77.5946}]', 'json', 0, 'Geographic monitoring coordinates for weather and environmental API sync'),
('default_map_center', '{"lat":23.0225,"lon":72.5714,"zoom":6}', 'json', 0, 'Default GIS command map viewport'),
('voice_default_language', 'en-IN', 'string', 0, 'Default Web Speech recognition & synthesis language'),
('voice_supported_languages', '["en-IN","en-US","en-GB","hi-IN","gu-IN"]', 'json', 0, 'Selectable voice recognition languages'),
('sync_interval_seconds', '300', 'int', 0, 'Default background external feed sync cadence'),
('confirmation_ttl_seconds', '300', 'int', 0, 'Expiry window for high-impact command confirmation tokens'),
('api_key_nasa_firms', '', 'secret', 1, 'NASA FIRMS MAP_KEY for satellite thermal fire detections'),
('api_key_data_gov_in', '', 'secret', 1, 'data.gov.in API key for CPCB environmental feeds'),
('api_key_imd', '', 'secret', 1, 'Authorized IMD feed credential/endpoint token'),
('api_key_ndma_sachet', '', 'secret', 1, 'Authorized NDMA SACHET CAP feed credential'),
('api_key_hospital_fhir', '', 'secret', 1, 'Authorized Hospital HMIS/FHIR endpoint bearer token'),
('api_key_cad_avl', '', 'secret', 1, 'Authorized Ambulance CAD/AVL telemetry token');
