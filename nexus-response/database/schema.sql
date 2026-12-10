-- NEXUS RESPONSE - Centralized Crisis Command Center
-- Relational Database Schema (MySQL 8+ / MariaDB 10.4+)
-- Strictly normalized, foreign-key enforced, InnoDB / utf8mb4

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE DATABASE IF NOT EXISTS `nexus_response`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `nexus_response`;

-- ============================================================
-- 1. RBAC, USERS & SECURITY
-- ============================================================

CREATE TABLE IF NOT EXISTS `roles` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(64) NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `hierarchy_level` TINYINT UNSIGNED NOT NULL DEFAULT 10,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_roles_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `permissions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(100) NOT NULL,
  `module` VARCHAR(64) NOT NULL,
  `description` VARCHAR(255) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_permissions_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `role_permissions` (
  `role_id` INT UNSIGNED NOT NULL,
  `permission_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`role_id`, `permission_id`),
  CONSTRAINT `fk_rp_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rp_perm` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `emergency_departments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(40) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `domain` VARCHAR(64) NOT NULL,
  `contact_phone` VARCHAR(40) DEFAULT NULL,
  `contact_email` VARCHAR(150) DEFAULT NULL,
  `jurisdiction` VARCHAR(150) DEFAULT NULL,
  `headquarters_address` VARCHAR(255) DEFAULT NULL,
  `latitude` DECIMAL(10,7) DEFAULT NULL,
  `longitude` DECIMAL(10,7) DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_dept_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(64) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `full_name` VARCHAR(150) NOT NULL,
  `department_id` INT UNSIGNED DEFAULT NULL,
  `phone` VARCHAR(40) DEFAULT NULL,
  `badge_number` VARCHAR(64) DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `failed_login_attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` DATETIME DEFAULT NULL,
  `last_login_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_users_username` (`username`),
  UNIQUE KEY `uk_users_email` (`email`),
  CONSTRAINT `fk_users_dept` FOREIGN KEY (`department_id`) REFERENCES `emergency_departments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_roles` (
  `user_id` INT UNSIGNED NOT NULL,
  `role_id` INT UNSIGNED NOT NULL,
  `assigned_by` INT UNSIGNED DEFAULT NULL,
  `assigned_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `role_id`),
  CONSTRAINT `fk_ur_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ur_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ur_assigned_by` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_sessions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `session_token_hash` CHAR(64) NOT NULL,
  `csrf_token` CHAR(64) NOT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `user_agent` VARCHAR(255) DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_session_hash` (`session_token_hash`),
  KEY `idx_session_user` (`user_id`),
  KEY `idx_session_exp` (`expires_at`),
  CONSTRAINT `fk_session_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rate_limits` (
  `rate_key` VARCHAR(128) NOT NULL,
  `hits` INT UNSIGNED NOT NULL DEFAULT 1,
  `window_start` DATETIME NOT NULL,
  PRIMARY KEY (`rate_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 2. INCIDENT MANAGEMENT ENGINE
-- ============================================================

CREATE TABLE IF NOT EXISTS `incident_categories` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(48) NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `domain_code` CHAR(1) NOT NULL,
  `domain_name` VARCHAR(100) NOT NULL,
  `default_department_code` VARCHAR(40) DEFAULT NULL,
  `restricted_to_authorized` TINYINT(1) NOT NULL DEFAULT 0,
  `description` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cat_code` (`code`),
  KEY `idx_cat_domain` (`domain_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `incidents` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `incident_number` VARCHAR(32) NOT NULL,
  `category_id` INT UNSIGNED NOT NULL,
  `title` VARCHAR(200) NOT NULL,
  `description` TEXT NOT NULL,
  `priority` ENUM('Critical','High','Medium','Low') NOT NULL DEFAULT 'Medium',
  `status` ENUM('Reported','Pending Verification','Verified','Assigned','Response In Progress','Contained','Resolved','Closed') NOT NULL DEFAULT 'Reported',
  `verification_status` ENUM('unverified','pending_verification','verified','rejected') NOT NULL DEFAULT 'unverified',
  `reporting_source` VARCHAR(80) NOT NULL DEFAULT 'human_operator',
  `external_ref_id` VARCHAR(128) DEFAULT NULL,
  `source_url` VARCHAR(500) DEFAULT NULL,
  `reported_by_user_id` INT UNSIGNED DEFAULT NULL,
  `verified_by_user_id` INT UNSIGNED DEFAULT NULL,
  `verified_at` DATETIME DEFAULT NULL,
  `assigned_department_id` INT UNSIGNED DEFAULT NULL,
  `is_restricted` TINYINT(1) NOT NULL DEFAULT 0,
  `location_name` VARCHAR(255) DEFAULT NULL,
  `district_city` VARCHAR(120) DEFAULT NULL,
  `state_region` VARCHAR(120) DEFAULT NULL,
  `country` VARCHAR(80) DEFAULT 'India',
  `latitude` DECIMAL(10,7) DEFAULT NULL,
  `longitude` DECIMAL(10,7) DEFAULT NULL,
  `coordinate_source` VARCHAR(100) DEFAULT NULL,
  `coordinate_timestamp` DATETIME DEFAULT NULL,
  `reported_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `resolved_at` DATETIME DEFAULT NULL,
  `closed_at` DATETIME DEFAULT NULL,
  `resolution_summary` TEXT DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_incident_number` (`incident_number`),
  UNIQUE KEY `uk_incident_ext` (`reporting_source`, `external_ref_id`),
  KEY `idx_inc_status` (`status`),
  KEY `idx_inc_priority` (`priority`),
  KEY `idx_inc_city` (`district_city`),
  KEY `idx_inc_reported_at` (`reported_at`),
  KEY `idx_inc_coords` (`latitude`, `longitude`),
  CONSTRAINT `fk_inc_cat` FOREIGN KEY (`category_id`) REFERENCES `incident_categories` (`id`),
  CONSTRAINT `fk_inc_reporter` FOREIGN KEY (`reported_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_inc_verifier` FOREIGN KEY (`verified_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_inc_dept` FOREIGN KEY (`assigned_department_id`) REFERENCES `emergency_departments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `incident_locations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `incident_id` BIGINT UNSIGNED NOT NULL,
  `location_type` ENUM('point','affected_area','evacuation_zone','staging') NOT NULL DEFAULT 'point',
  `label` VARCHAR(150) NOT NULL,
  `address` VARCHAR(255) DEFAULT NULL,
  `latitude` DECIMAL(10,7) NOT NULL,
  `longitude` DECIMAL(10,7) NOT NULL,
  `radius_meters` INT UNSIGNED DEFAULT NULL,
  `geojson_area` LONGTEXT DEFAULT NULL,
  `source` VARCHAR(100) NOT NULL,
  `recorded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_iloc_inc` (`incident_id`),
  CONSTRAINT `fk_iloc_inc` FOREIGN KEY (`incident_id`) REFERENCES `incidents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `incident_updates` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `incident_id` BIGINT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED DEFAULT NULL,
  `update_type` ENUM('created','status_change','priority_change','assignment','verification','field_note','resolution','external_sync') NOT NULL,
  `previous_value` VARCHAR(120) DEFAULT NULL,
  `new_value` VARCHAR(120) DEFAULT NULL,
  `note` TEXT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_iupd_inc` (`incident_id`, `created_at`),
  CONSTRAINT `fk_iupd_inc` FOREIGN KEY (`incident_id`) REFERENCES `incidents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_iupd_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `incident_evidence` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `incident_id` BIGINT UNSIGNED NOT NULL,
  `uploaded_by_user_id` INT UNSIGNED DEFAULT NULL,
  `file_name` VARCHAR(255) NOT NULL,
  `stored_path` VARCHAR(500) NOT NULL,
  `mime_type` VARCHAR(100) NOT NULL,
  `file_size_bytes` INT UNSIGNED NOT NULL,
  `sha256_hash` CHAR(64) NOT NULL,
  `caption` VARCHAR(255) DEFAULT NULL,
  `uploaded_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_iev_inc` (`incident_id`),
  CONSTRAINT `fk_iev_inc` FOREIGN KEY (`incident_id`) REFERENCES `incidents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_iev_user` FOREIGN KEY (`uploaded_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 3. RESPONSE TEAMS & EMERGENCY FACILITIES
-- ============================================================

CREATE TABLE IF NOT EXISTS `response_teams` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `team_code` VARCHAR(40) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `department_id` INT UNSIGNED NOT NULL,
  `team_type` ENUM('medical','fire_rescue','police','disaster_rescue','utility','cyber','volunteer_relief') NOT NULL,
  `status` ENUM('Available','Assigned','Deployed','Unavailable','Under Maintenance') NOT NULL DEFAULT 'Available',
  `base_location` VARCHAR(255) DEFAULT NULL,
  `current_latitude` DECIMAL(10,7) DEFAULT NULL,
  `current_longitude` DECIMAL(10,7) DEFAULT NULL,
  `location_source` VARCHAR(100) DEFAULT NULL,
  `location_timestamp` DATETIME DEFAULT NULL,
  `assigned_incident_id` BIGINT UNSIGNED DEFAULT NULL,
  `contact_channel` VARCHAR(100) DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_team_code` (`team_code`),
  KEY `idx_team_status` (`status`),
  CONSTRAINT `fk_team_dept` FOREIGN KEY (`department_id`) REFERENCES `emergency_departments` (`id`),
  CONSTRAINT `fk_team_inc` FOREIGN KEY (`assigned_incident_id`) REFERENCES `incidents` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `team_members` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `team_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED DEFAULT NULL,
  `full_name` VARCHAR(150) NOT NULL,
  `role_in_team` VARCHAR(100) NOT NULL,
  `certification` VARCHAR(150) DEFAULT NULL,
  `phone` VARCHAR(40) DEFAULT NULL,
  `status` ENUM('Active','On Leave','Deployed','Off Duty') NOT NULL DEFAULT 'Active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_tm_team` (`team_id`),
  CONSTRAINT `fk_tm_team` FOREIGN KEY (`team_id`) REFERENCES `response_teams` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tm_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `hospitals` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `facility_code` VARCHAR(48) NOT NULL,
  `name` VARCHAR(200) NOT NULL,
  `address` VARCHAR(255) DEFAULT NULL,
  `city` VARCHAR(120) DEFAULT NULL,
  `state` VARCHAR(120) DEFAULT NULL,
  `latitude` DECIMAL(10,7) DEFAULT NULL,
  `longitude` DECIMAL(10,7) DEFAULT NULL,
  `phone` VARCHAR(40) DEFAULT NULL,
  `emergency_department_open` TINYINT(1) NOT NULL DEFAULT 1,
  `total_beds` INT UNSIGNED DEFAULT NULL,
  `available_beds` INT UNSIGNED DEFAULT NULL,
  `icu_beds_available` INT UNSIGNED DEFAULT NULL,
  `trauma_level` VARCHAR(32) DEFAULT NULL,
  `capacity_verified` TINYINT(1) NOT NULL DEFAULT 0,
  `verification_source` VARCHAR(120) NOT NULL DEFAULT 'manual_registry',
  `source_updated_at` DATETIME DEFAULT NULL,
  `updated_by_user_id` INT UNSIGNED DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_hosp_code` (`facility_code`),
  KEY `idx_hosp_city` (`city`),
  CONSTRAINT `fk_hosp_user` FOREIGN KEY (`updated_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ambulances` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `unit_code` VARCHAR(48) NOT NULL,
  `registration_number` VARCHAR(48) DEFAULT NULL,
  `hospital_id` INT UNSIGNED DEFAULT NULL,
  `team_id` INT UNSIGNED DEFAULT NULL,
  `vehicle_type` ENUM('ALS','BLS','Air','Neonatal','Rescue') NOT NULL DEFAULT 'ALS',
  `status` ENUM('Available','Assigned','Deployed','Unavailable','Under Maintenance') NOT NULL DEFAULT 'Available',
  `current_latitude` DECIMAL(10,7) DEFAULT NULL,
  `current_longitude` DECIMAL(10,7) DEFAULT NULL,
  `location_source` VARCHAR(100) DEFAULT NULL,
  `location_timestamp` DATETIME DEFAULT NULL,
  `assigned_incident_id` BIGINT UNSIGNED DEFAULT NULL,
  `crew_count` TINYINT UNSIGNED DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_amb_code` (`unit_code`),
  KEY `idx_amb_status` (`status`),
  CONSTRAINT `fk_amb_hosp` FOREIGN KEY (`hospital_id`) REFERENCES `hospitals` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_amb_team` FOREIGN KEY (`team_id`) REFERENCES `response_teams` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_amb_inc` FOREIGN KEY (`assigned_incident_id`) REFERENCES `incidents` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fire_stations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `station_code` VARCHAR(48) NOT NULL,
  `name` VARCHAR(200) NOT NULL,
  `address` VARCHAR(255) DEFAULT NULL,
  `city` VARCHAR(120) DEFAULT NULL,
  `state` VARCHAR(120) DEFAULT NULL,
  `latitude` DECIMAL(10,7) DEFAULT NULL,
  `longitude` DECIMAL(10,7) DEFAULT NULL,
  `phone` VARCHAR(40) DEFAULT NULL,
  `apparatus_count` INT UNSIGNED DEFAULT NULL,
  `personnel_count` INT UNSIGNED DEFAULT NULL,
  `source` VARCHAR(120) NOT NULL DEFAULT 'manual_registry',
  `source_updated_at` DATETIME DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_fs_code` (`station_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `police_units` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `unit_code` VARCHAR(48) NOT NULL,
  `station_name` VARCHAR(200) NOT NULL,
  `jurisdiction` VARCHAR(150) DEFAULT NULL,
  `address` VARCHAR(255) DEFAULT NULL,
  `city` VARCHAR(120) DEFAULT NULL,
  `state` VARCHAR(120) DEFAULT NULL,
  `latitude` DECIMAL(10,7) DEFAULT NULL,
  `longitude` DECIMAL(10,7) DEFAULT NULL,
  `contact_phone` VARCHAR(40) DEFAULT NULL,
  `unit_type` VARCHAR(80) DEFAULT 'Station',
  `status` ENUM('Available','Assigned','Deployed','Unavailable','Under Maintenance') NOT NULL DEFAULT 'Available',
  `is_restricted` TINYINT(1) NOT NULL DEFAULT 1,
  `source` VARCHAR(120) NOT NULL DEFAULT 'manual_registry',
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_pol_code` (`unit_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 4. RESOURCES, SHELTERS & HUMANITARIAN RELIEF
-- ============================================================

CREATE TABLE IF NOT EXISTS `resources` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `resource_code` VARCHAR(48) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `category` ENUM('fire_vehicle','rescue_equipment','medical_equipment','medical_supply','food_supply','drinking_water','generator_utility','communication_gear','other') NOT NULL,
  `department_id` INT UNSIGNED DEFAULT NULL,
  `unit_of_measure` VARCHAR(40) NOT NULL DEFAULT 'units',
  `quantity_total` INT UNSIGNED NOT NULL DEFAULT 0,
  `quantity_available` INT UNSIGNED NOT NULL DEFAULT 0,
  `minimum_threshold` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('Available','Assigned','Deployed','Unavailable','Under Maintenance') NOT NULL DEFAULT 'Available',
  `storage_location` VARCHAR(200) DEFAULT NULL,
  `latitude` DECIMAL(10,7) DEFAULT NULL,
  `longitude` DECIMAL(10,7) DEFAULT NULL,
  `source` VARCHAR(120) NOT NULL DEFAULT 'manual_registry',
  `last_verified_at` DATETIME DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_res_code` (`resource_code`),
  KEY `idx_res_cat` (`category`),
  KEY `idx_res_status` (`status`),
  CONSTRAINT `fk_res_dept` FOREIGN KEY (`department_id`) REFERENCES `emergency_departments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `resource_assignments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `resource_id` INT UNSIGNED NOT NULL,
  `incident_id` BIGINT UNSIGNED DEFAULT NULL,
  `team_id` INT UNSIGNED DEFAULT NULL,
  `quantity_assigned` INT UNSIGNED NOT NULL DEFAULT 1,
  `assigned_by_user_id` INT UNSIGNED DEFAULT NULL,
  `status` ENUM('Assigned','Deployed','Returned','Consumed') NOT NULL DEFAULT 'Assigned',
  `assigned_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `returned_at` DATETIME DEFAULT NULL,
  `notes` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ra_res` (`resource_id`),
  KEY `idx_ra_inc` (`incident_id`),
  CONSTRAINT `fk_ra_res` FOREIGN KEY (`resource_id`) REFERENCES `resources` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ra_inc` FOREIGN KEY (`incident_id`) REFERENCES `incidents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ra_team` FOREIGN KEY (`team_id`) REFERENCES `response_teams` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ra_user` FOREIGN KEY (`assigned_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shelters` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `shelter_code` VARCHAR(48) NOT NULL,
  `name` VARCHAR(200) NOT NULL,
  `facility_type` ENUM('Emergency Shelter','Relief Camp','Evacuation Center','Medical Camp') NOT NULL DEFAULT 'Emergency Shelter',
  `address` VARCHAR(255) DEFAULT NULL,
  `city` VARCHAR(120) DEFAULT NULL,
  `state` VARCHAR(120) DEFAULT NULL,
  `latitude` DECIMAL(10,7) DEFAULT NULL,
  `longitude` DECIMAL(10,7) DEFAULT NULL,
  `wheelchair_accessible` TINYINT(1) NOT NULL DEFAULT 0,
  `medical_support` TINYINT(1) NOT NULL DEFAULT 0,
  `food_water_available` TINYINT(1) NOT NULL DEFAULT 0,
  `status` ENUM('Open','Full','Standby','Closed') NOT NULL DEFAULT 'Standby',
  `contact_person` VARCHAR(150) DEFAULT NULL,
  `contact_phone` VARCHAR(40) DEFAULT NULL,
  `source` VARCHAR(120) NOT NULL DEFAULT 'manual_registry',
  `last_verified_at` DATETIME DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shelter_code` (`shelter_code`),
  KEY `idx_shelter_city` (`city`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shelter_capacity` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `shelter_id` INT UNSIGNED NOT NULL,
  `total_capacity` INT UNSIGNED NOT NULL,
  `current_occupancy` INT UNSIGNED NOT NULL DEFAULT 0,
  `available_capacity` INT UNSIGNED NOT NULL,
  `recorded_by_user_id` INT UNSIGNED DEFAULT NULL,
  `source` VARCHAR(120) NOT NULL DEFAULT 'manual_registry',
  `recorded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_scap_shelter` (`shelter_id`, `recorded_at`),
  CONSTRAINT `fk_scap_shelter` FOREIGN KEY (`shelter_id`) REFERENCES `shelters` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_scap_user` FOREIGN KEY (`recorded_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 5. EXTERNAL FEEDS & DOMAIN-SPECIFIC MODULES
-- ============================================================

CREATE TABLE IF NOT EXISTS `weather_alerts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `external_id` VARCHAR(150) NOT NULL,
  `provider_code` VARCHAR(64) NOT NULL,
  `alert_type` VARCHAR(100) NOT NULL,
  `severity` ENUM('Extreme','Severe','Moderate','Minor','Advisory') NOT NULL DEFAULT 'Moderate',
  `headline` VARCHAR(255) NOT NULL,
  `description` TEXT DEFAULT NULL,
  `region_name` VARCHAR(150) DEFAULT NULL,
  `latitude` DECIMAL(10,7) DEFAULT NULL,
  `longitude` DECIMAL(10,7) DEFAULT NULL,
  `effective_at` DATETIME NOT NULL,
  `expires_at` DATETIME DEFAULT NULL,
  `raw_payload_json` LONGTEXT DEFAULT NULL,
  `source_url` VARCHAR(500) DEFAULT NULL,
  `fetched_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_wa_ext` (`provider_code`, `external_id`),
  KEY `idx_wa_active` (`is_active`, `effective_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `disaster_events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `external_id` VARCHAR(150) NOT NULL,
  `provider_code` VARCHAR(64) NOT NULL,
  `event_type` ENUM('Earthquake','Flood','Cyclone','Wildfire','Severe Storm','Landslide','Heatwave','Volcano','Tsunami','Other') NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `magnitude_or_scale` VARCHAR(64) DEFAULT NULL,
  `severity` ENUM('Critical','High','Medium','Low') NOT NULL DEFAULT 'Medium',
  `status` ENUM('Active','Monitoring','Closed') NOT NULL DEFAULT 'Active',
  `location_name` VARCHAR(255) DEFAULT NULL,
  `latitude` DECIMAL(10,7) DEFAULT NULL,
  `longitude` DECIMAL(10,7) DEFAULT NULL,
  `geojson_geometry` LONGTEXT DEFAULT NULL,
  `occurred_at` DATETIME NOT NULL,
  `source_url` VARCHAR(500) DEFAULT NULL,
  `source_updated_at` DATETIME DEFAULT NULL,
  `fetched_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `linked_incident_id` BIGINT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_de_ext` (`provider_code`, `external_id`),
  KEY `idx_de_type` (`event_type`, `occurred_at`),
  CONSTRAINT `fk_de_inc` FOREIGN KEY (`linked_incident_id`) REFERENCES `incidents` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `environmental_readings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `provider_code` VARCHAR(64) NOT NULL,
  `station_name` VARCHAR(150) NOT NULL,
  `city` VARCHAR(120) DEFAULT NULL,
  `latitude` DECIMAL(10,7) NOT NULL,
  `longitude` DECIMAL(10,7) NOT NULL,
  `aqi_us` INT DEFAULT NULL,
  `aqi_eu` INT DEFAULT NULL,
  `pm25` DECIMAL(8,2) DEFAULT NULL,
  `pm10` DECIMAL(8,2) DEFAULT NULL,
  `no2` DECIMAL(8,2) DEFAULT NULL,
  `so2` DECIMAL(8,2) DEFAULT NULL,
  `o3` DECIMAL(8,2) DEFAULT NULL,
  `co` DECIMAL(8,2) DEFAULT NULL,
  `hazard_level` ENUM('Good','Moderate','Unhealthy Sensitive','Unhealthy','Very Unhealthy','Hazardous') DEFAULT NULL,
  `measured_at` DATETIME NOT NULL,
  `fetched_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `source_url` VARCHAR(500) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_env_reading` (`provider_code`, `station_name`, `measured_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `transportation_disruptions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `incident_id` BIGINT UNSIGNED DEFAULT NULL,
  `disruption_type` ENUM('Road Closure','Accident','Bridge Damage','Public Transit Disruption','Hazard Route') NOT NULL,
  `road_or_route_name` VARCHAR(200) NOT NULL,
  `direction` VARCHAR(80) DEFAULT NULL,
  `city` VARCHAR(120) DEFAULT NULL,
  `latitude` DECIMAL(10,7) DEFAULT NULL,
  `longitude` DECIMAL(10,7) DEFAULT NULL,
  `severity` ENUM('Critical','High','Medium','Low') NOT NULL DEFAULT 'Medium',
  `status` ENUM('Active','Cleared','Monitoring') NOT NULL DEFAULT 'Active',
  `detour_notes` TEXT DEFAULT NULL,
  `source` VARCHAR(120) NOT NULL DEFAULT 'human_operator',
  `reported_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `cleared_at` DATETIME DEFAULT NULL,
  `reported_by_user_id` INT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_td_inc` FOREIGN KEY (`incident_id`) REFERENCES `incidents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_td_user` FOREIGN KEY (`reported_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `infrastructure_incidents` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `incident_id` BIGINT UNSIGNED DEFAULT NULL,
  `utility_type` ENUM('Water Supply','Electricity','Gas Leak','Telecommunications','Sewage','Structural') NOT NULL,
  `provider_name` VARCHAR(150) DEFAULT NULL,
  `affected_area` VARCHAR(200) NOT NULL,
  `estimated_affected_customers` INT UNSIGNED DEFAULT NULL,
  `severity` ENUM('Critical','High','Medium','Low') NOT NULL DEFAULT 'Medium',
  `status` ENUM('Reported','Assessing','Repair In Progress','Restored','Closed') NOT NULL DEFAULT 'Reported',
  `latitude` DECIMAL(10,7) DEFAULT NULL,
  `longitude` DECIMAL(10,7) DEFAULT NULL,
  `restoration_eta` DATETIME DEFAULT NULL,
  `reported_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `restored_at` DATETIME DEFAULT NULL,
  `reported_by_user_id` INT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_infra_inc` FOREIGN KEY (`incident_id`) REFERENCES `incidents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_infra_user` FOREIGN KEY (`reported_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cyber_incidents` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `incident_id` BIGINT UNSIGNED DEFAULT NULL,
  `case_code` VARCHAR(48) NOT NULL,
  `title` VARCHAR(200) NOT NULL,
  `category` ENUM('Ransomware','DDoS','Data Breach','Unauthorized Access','Critical System Outage','Phishing','Malware') NOT NULL,
  `target_system` VARCHAR(200) NOT NULL,
  `severity` ENUM('Critical','High','Medium','Low') NOT NULL DEFAULT 'High',
  `containment_status` ENUM('Detected','Triaging','Contained','Eradicating','Recovering','Closed') NOT NULL DEFAULT 'Detected',
  `affected_services` TEXT DEFAULT NULL,
  `lead_analyst_user_id` INT UNSIGNED DEFAULT NULL,
  `detected_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `contained_at` DATETIME DEFAULT NULL,
  `recovered_at` DATETIME DEFAULT NULL,
  `recovery_notes` TEXT DEFAULT NULL,
  `is_restricted` TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cyber_code` (`case_code`),
  CONSTRAINT `fk_cyber_inc` FOREIGN KEY (`incident_id`) REFERENCES `incidents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cyber_lead` FOREIGN KEY (`lead_analyst_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `volunteer_profiles` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED DEFAULT NULL,
  `full_name` VARCHAR(150) NOT NULL,
  `phone` VARCHAR(40) NOT NULL,
  `email` VARCHAR(150) DEFAULT NULL,
  `city` VARCHAR(120) DEFAULT NULL,
  `skills` VARCHAR(255) NOT NULL,
  `certifications` VARCHAR(255) DEFAULT NULL,
  `availability_status` ENUM('Available','Deployed','Standby','Inactive') NOT NULL DEFAULT 'Available',
  `verification_status` ENUM('Pending','Verified','Suspended') NOT NULL DEFAULT 'Pending',
  `assigned_incident_id` BIGINT UNSIGNED DEFAULT NULL,
  `assigned_shelter_id` INT UNSIGNED DEFAULT NULL,
  `registered_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `verified_by_user_id` INT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_vol_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_vol_inc` FOREIGN KEY (`assigned_incident_id`) REFERENCES `incidents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_vol_shelter` FOREIGN KEY (`assigned_shelter_id`) REFERENCES `shelters` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_vol_verifier` FOREIGN KEY (`verified_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `relief_distributions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `incident_id` BIGINT UNSIGNED DEFAULT NULL,
  `shelter_id` INT UNSIGNED DEFAULT NULL,
  `distribution_type` ENUM('Food','Drinking Water','Medical Supplies','Hygiene Kits','Shelter Kits','Donation') NOT NULL,
  `item_description` VARCHAR(255) NOT NULL,
  `quantity` DECIMAL(12,2) NOT NULL,
  `unit` VARCHAR(40) NOT NULL,
  `recipient_count` INT UNSIGNED DEFAULT NULL,
  `distributed_by_user_id` INT UNSIGNED DEFAULT NULL,
  `distributed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `notes` TEXT DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_rd_inc` FOREIGN KEY (`incident_id`) REFERENCES `incidents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_rd_shelter` FOREIGN KEY (`shelter_id`) REFERENCES `shelters` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_rd_user` FOREIGN KEY (`distributed_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `missing_person_cases` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `case_number` VARCHAR(40) NOT NULL,
  `incident_id` BIGINT UNSIGNED DEFAULT NULL,
  `case_type` ENUM('Missing','Found') NOT NULL DEFAULT 'Missing',
  `person_name` VARCHAR(150) NOT NULL,
  `age` SMALLINT UNSIGNED DEFAULT NULL,
  `gender` VARCHAR(32) DEFAULT NULL,
  `physical_description` TEXT NOT NULL,
  `last_seen_location` VARCHAR(255) DEFAULT NULL,
  `last_seen_latitude` DECIMAL(10,7) DEFAULT NULL,
  `last_seen_longitude` DECIMAL(10,7) DEFAULT NULL,
  `last_seen_at` DATETIME DEFAULT NULL,
  `reporter_name` VARCHAR(150) NOT NULL,
  `reporter_contact` VARCHAR(150) NOT NULL,
  `verification_status` ENUM('Pending Verification','Verified','Matched','Reunited','Closed') NOT NULL DEFAULT 'Pending Verification',
  `reunification_notes` TEXT DEFAULT NULL,
  `reported_by_user_id` INT UNSIGNED DEFAULT NULL,
  `verified_by_user_id` INT UNSIGNED DEFAULT NULL,
  `is_restricted` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_mp_case` (`case_number`),
  CONSTRAINT `fk_mp_inc` FOREIGN KEY (`incident_id`) REFERENCES `incidents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_mp_reporter` FOREIGN KEY (`reported_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_mp_verifier` FOREIGN KEY (`verified_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 6. COMMAND EXECUTION ENGINE, DATA SOURCES, NOTIFICATIONS & AUDIT
-- ============================================================

CREATE TABLE IF NOT EXISTS `notifications` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED DEFAULT NULL,
  `role_id` INT UNSIGNED DEFAULT NULL,
  `incident_id` BIGINT UNSIGNED DEFAULT NULL,
  `severity` ENUM('info','warning','critical') NOT NULL DEFAULT 'info',
  `channel` ENUM('dashboard','alert_broadcast','team_dispatch') NOT NULL DEFAULT 'dashboard',
  `title` VARCHAR(200) NOT NULL,
  `message` TEXT NOT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `acknowledged_at` DATETIME DEFAULT NULL,
  `created_by_user_id` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notif_user` (`user_id`, `is_read`),
  CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_notif_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_notif_inc` FOREIGN KEY (`incident_id`) REFERENCES `incidents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_notif_creator` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `command_confirmations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `confirmation_token` CHAR(64) NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `intent` VARCHAR(100) NOT NULL,
  `risk_level` ENUM('READ','LOW_WRITE','HIGH_IMPACT') NOT NULL,
  `raw_command` TEXT NOT NULL,
  `source_channel` ENUM('text','voice') NOT NULL,
  `resolved_params_json` LONGTEXT NOT NULL,
  `preview_summary` TEXT NOT NULL,
  `target_table` VARCHAR(64) DEFAULT NULL,
  `target_id` BIGINT UNSIGNED DEFAULT NULL,
  `status` ENUM('pending','confirmed','cancelled','expired','executed') NOT NULL DEFAULT 'pending',
  `expires_at` DATETIME NOT NULL,
  `confirmed_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cc_token` (`confirmation_token`),
  KEY `idx_cc_user` (`user_id`, `status`),
  CONSTRAINT `fk_cc_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `command_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED DEFAULT NULL,
  `source_channel` ENUM('text','voice') NOT NULL,
  `raw_text` TEXT NOT NULL,
  `speech_confidence` DECIMAL(4,3) DEFAULT NULL,
  `recognized_intent` VARCHAR(100) DEFAULT NULL,
  `extracted_params_json` LONGTEXT DEFAULT NULL,
  `risk_level` ENUM('READ','LOW_WRITE','HIGH_IMPACT') DEFAULT NULL,
  `permission_granted` TINYINT(1) NOT NULL DEFAULT 0,
  `confirmation_id` BIGINT UNSIGNED DEFAULT NULL,
  `execution_status` ENUM('success','confirmation_required','denied','validation_error','unrecognized','failed') NOT NULL,
  `result_summary` TEXT DEFAULT NULL,
  `error_message` TEXT DEFAULT NULL,
  `execution_time_ms` INT UNSIGNED DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_cl_user` (`user_id`, `created_at`),
  KEY `idx_cl_intent` (`recognized_intent`),
  CONSTRAINT `fk_cl_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cl_conf` FOREIGN KEY (`confirmation_id`) REFERENCES `command_confirmations` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `data_sources` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `provider_code` VARCHAR(64) NOT NULL,
  `provider_name` VARCHAR(150) NOT NULL,
  `category` VARCHAR(80) NOT NULL,
  `base_endpoint` VARCHAR(500) NOT NULL,
  `auth_type` ENUM('none','api_key','bearer','oauth2','agency_credentials') NOT NULL DEFAULT 'none',
  `api_key_setting_key` VARCHAR(100) DEFAULT NULL,
  `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `sync_interval_seconds` INT UNSIGNED NOT NULL DEFAULT 300,
  `connection_status` ENUM('uninitialized','connected','degraded','unavailable','unconfigured','auth_required') NOT NULL DEFAULT 'uninitialized',
  `freshness_status` ENUM('fresh','stale','unknown','unavailable') NOT NULL DEFAULT 'unknown',
  `last_sync_attempt_at` DATETIME DEFAULT NULL,
  `last_successful_sync_at` DATETIME DEFAULT NULL,
  `latest_record_timestamp` DATETIME DEFAULT NULL,
  `last_error_message` TEXT DEFAULT NULL,
  `consecutive_failures` INT UNSIGNED NOT NULL DEFAULT 0,
  `source_attribution` VARCHAR(255) NOT NULL,
  `license_info` VARCHAR(255) DEFAULT NULL,
  `docs_url` VARCHAR(500) DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_ds_code` (`provider_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `data_sync_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `data_source_id` INT UNSIGNED NOT NULL,
  `triggered_by` ENUM('scheduler','manual','command','startup') NOT NULL DEFAULT 'manual',
  `status` ENUM('success','partial','failed','skipped_unconfigured') NOT NULL,
  `records_fetched` INT UNSIGNED NOT NULL DEFAULT 0,
  `records_inserted` INT UNSIGNED NOT NULL DEFAULT 0,
  `records_updated` INT UNSIGNED NOT NULL DEFAULT 0,
  `http_status_code` SMALLINT UNSIGNED DEFAULT NULL,
  `duration_ms` INT UNSIGNED DEFAULT NULL,
  `error_message` TEXT DEFAULT NULL,
  `synced_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_dsl_source` (`data_source_id`, `synced_at`),
  CONSTRAINT `fk_dsl_source` FOREIGN KEY (`data_source_id`) REFERENCES `data_sources` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED DEFAULT NULL,
  `username` VARCHAR(64) DEFAULT NULL,
  `action` VARCHAR(100) NOT NULL,
  `module` VARCHAR(64) NOT NULL,
  `target_type` VARCHAR(64) DEFAULT NULL,
  `target_id` VARCHAR(64) DEFAULT NULL,
  `risk_level` ENUM('READ','LOW_WRITE','HIGH_IMPACT','SECURITY') NOT NULL DEFAULT 'READ',
  `details_json` LONGTEXT DEFAULT NULL,
  `result` ENUM('success','failure','denied') NOT NULL DEFAULT 'success',
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `user_agent` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_user` (`user_id`, `created_at`),
  KEY `idx_audit_module` (`module`, `created_at`),
  CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `realtime_events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_type` VARCHAR(80) NOT NULL,
  `module` VARCHAR(64) NOT NULL,
  `payload_json` LONGTEXT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_rte_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_settings` (
  `setting_key` VARCHAR(100) NOT NULL,
  `setting_value` TEXT DEFAULT NULL,
  `value_type` ENUM('string','int','bool','json','secret') NOT NULL DEFAULT 'string',
  `is_sensitive` TINYINT(1) NOT NULL DEFAULT 0,
  `description` VARCHAR(255) DEFAULT NULL,
  `updated_by_user_id` INT UNSIGNED DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`),
  CONSTRAINT `fk_set_user` FOREIGN KEY (`updated_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
