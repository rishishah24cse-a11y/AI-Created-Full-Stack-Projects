# NEXUS RESPONSE – Centralized Crisis Command Center

**NEXUS RESPONSE** is a production-oriented, full-stack crisis command center and emergency management coordination platform built with **PHP 8+**, **MySQL / MariaDB (PDO)**, **HTML5 / CSS3 / Vanilla JavaScript**, **Leaflet.js + OpenStreetMap**, **Chart.js**, **Web Speech API**, and **Server-Sent Events (SSE)**.

## Core Architectural Principles

1. **Zero Fabricated / Mock Emergency Data**: Every incident, resource, ambulance, hospital capacity, weather alert, and disaster event originates exclusively from verified external APIs or authenticated human operator records persisted in MySQL.
2. **Unified Two-Command Control Architecture**:
   - **Text Command Console** and **Voice Command Interface** (`Web Speech API` + `SpeechSynthesis`) share ONE single backend `CommandEngine` (`backend/commands/CommandEngine.php`), `CommandRegistry`, `CommandParser`, RBAC permission validator, and audit logger.
   - **Command Safety**: Operations are classified as `READ`, `LOW_WRITE`, or `HIGH_IMPACT`. All `HIGH_IMPACT` operations (and voice-originated writes) generate a server-side `command_confirmations` token with an exact target preview and execute only after explicit operator confirmation.
3. **Real-Time External Data Integrations**:
   - **USGS Earthquake Hazards Program** (`usgs_earthquake`): Live GeoJSON seismic feed.
   - **Open-Meteo Weather & Forecast API** (`open_meteo_weather`): Live WMO meteorological observations & severe weather advisories for configured regions.
   - **Open-Meteo Air Quality / CAMS** (`open_meteo_air_quality`): Live US/EU AQI, PM2.5, PM10, NO2, SO2, O3, CO readings.
   - **NASA EONET v3** (`nasa_eonet`): Open global natural disaster events (wildfires, severe storms, floods, volcanoes, landslides).
   - **OpenStreetMap Nominatim** (`osm_nominatim`): Live geographic place & coordinate lookup.
   - **NASA FIRMS** (`nasa_firms`): Configured adapter requiring a NASA `MAP_KEY` (`api_key_nasa_firms` in System Settings). Reports `unconfigured` when absent without inventing fire detections.
   - **India & Institutional Adapters** (`imd_warnings_adapter`, `ndma_sachet_cap_adapter`, `cpcb_aqi_adapter`, `hospital_fhir_adapter`, `cad_ambulance_adapter`): Pre-registered adapter interfaces reporting true `unconfigured` / `unavailable` status until authorized agency credentials/endpoints are supplied.

## Project Structure

- `index.html`, `login.html`, `dashboard.html` – Frontend entry, operator authentication / initial setup, and 20-module Command Center UI
- `assets/css/nexus.css` – Enterprise deep-navy crisis operations styling
- `assets/js/` – `api.js`, `voice.js`, `map.js`, `analytics.js`, `app.js`
- `backend/config/config.php` – Environment & application configuration
- `backend/database/` – `Database.php` (PDO singleton + transactions) and `bootstrap_admin.php`
- `backend/auth/AuthService.php` – Bcrypt password verification, account lockout, SHA-256 session tokens, RBAC permission resolution
- `backend/middleware/Security.php` – CSRF protection, rate limiting, input validation, security headers
- `backend/commands/` – `CommandRegistry.php`, `CommandParser.php`, `CommandEngine.php`
- `backend/services/` – `IncidentService.php`, `ResourceService.php`, `AuditService.php`
- `backend/integrations/` – `HttpClient.php`, `ExternalDataSyncService.php`
- `backend/api/` – `auth.php`, `commands.php`, `incidents.php`, `resources.php`, `domains.php`, `datasources.php`, `analytics.php`, `admin.php`, `map.php`, `stream.php`
- `database/schema.sql`, `database/seed_bootstrap.sql` – Normalized MySQL/MariaDB relational schema and RBAC/category/provider reference bootstrap
- `tests/run_tests.php` – Automated end-to-end integration & security test suite

## Setup & Running Locally (XAMPP / PHP 8+ & MariaDB/MySQL)

1. Start MariaDB/MySQL on `127.0.0.1:3306`.
2. Initialize schema and initial Super Administrator:
   ```powershell
   C:\xampp\php\php.exe backend\database\bootstrap_admin.php cmd_admin "YourStrongPass!2026"
   ```
   (Or open `login.html` after loading `schema.sql`/`seed_bootstrap.sql` to complete the First-Time Setup form.)
3. Start the PHP server from the `nexus-response` directory:
   ```powershell
   C:\xampp\php\php.exe -S 127.0.0.1:8080 -t .
   ```
4. Open `http://127.0.0.1:8080/login.html`.
5. Run automated tests:
   ```powershell
   C:\xampp\php\php.exe tests\run_tests.php
   ```
