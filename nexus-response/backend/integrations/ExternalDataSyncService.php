<?php
declare(strict_types=1);

require_once __DIR__ . '/../database/Database.php';
require_once __DIR__ . '/../services/AuditService.php';
require_once __DIR__ . '/HttpClient.php';

final class ExternalDataSyncService
{
    public static function listDataSources(): array
    {
        $pdo = Database::getConnection();
        $sources = $pdo->query('SELECT * FROM data_sources ORDER BY id ASC')->fetchAll();
        foreach ($sources as &$s) {
            $lStmt = $pdo->prepare('SELECT * FROM data_sync_logs WHERE data_source_id = :id ORDER BY synced_at DESC LIMIT 5');
            $lStmt->execute([':id' => $s['id']]);
            $s['recent_logs'] = $lStmt->fetchAll();

            // Compute live freshness dynamically based on last_successful_sync_at vs 2x sync_interval_seconds
            if ($s['connection_status'] === 'unconfigured' || $s['connection_status'] === 'auth_required') {
                $s['freshness_status'] = 'unavailable';
            } elseif ($s['last_successful_sync_at'] === null) {
                $s['freshness_status'] = $s['connection_status'] === 'unavailable' ? 'unavailable' : 'unknown';
            } else {
                $lastSync = strtotime($s['last_successful_sync_at'] . ' UTC');
                $ageSec = time() - $lastSync;
                $staleLimit = max(300, (int)$s['sync_interval_seconds'] * 2);
                $s['freshness_status'] = ($ageSec <= $staleLimit) ? 'fresh' : 'stale';
            }
        }
        return $sources;
    }

    public static function syncAll(?array $user, ?string $onlyProviderCode = null, string $triggeredBy = 'manual'): array
    {
        $pdo = Database::getConnection();
        if ($onlyProviderCode !== null && $onlyProviderCode !== '') {
            $stmt = $pdo->prepare('SELECT * FROM data_sources WHERE provider_code = :pc LIMIT 1');
            $stmt->execute([':pc' => $onlyProviderCode]);
            $sources = $stmt->fetchAll();
        } else {
            $sources = $pdo->query('SELECT * FROM data_sources WHERE is_enabled = 1 ORDER BY id ASC')->fetchAll();
        }

        $results = [];
        foreach ($sources as $source) {
            $results[] = self::syncOne($source, $triggeredBy, $user);
        }

        AuditService::emitRealtimeEvent('datasources.synced', 'data_sources', [
            'count' => count($results),
            'provider' => $onlyProviderCode,
        ]);

        return $results;
    }

    public static function syncOne(array $source, string $triggeredBy = 'manual', ?array $user = null): array
    {
        $pdo = Database::getConnection();
        $started = microtime(true);
        $code = $source['provider_code'];
        $sourceId = (int)$source['id'];

        try {
            $outcome = match ($code) {
                'usgs_earthquake' => self::syncUsgsEarthquakes($source),
                'open_meteo_weather' => self::syncOpenMeteoWeather($source),
                'open_meteo_air_quality' => self::syncOpenMeteoAirQuality($source),
                'nasa_eonet' => self::syncNasaEonet($source),
                'nasa_firms' => self::syncNasaFirms($source),
                'osm_nominatim' => self::probeNominatim($source),
                default => self::syncAgencyAdapter($source),
            };

            $duration = (int)round((microtime(true) - $started) * 1000);
            $status = $outcome['status']; // success | partial | failed | skipped_unconfigured

            if ($status === 'success' || $status === 'partial') {
                $pdo->prepare(
                    'UPDATE data_sources
                     SET connection_status = "connected",
                         freshness_status = "fresh",
                         last_sync_attempt_at = UTC_TIMESTAMP(),
                         last_successful_sync_at = UTC_TIMESTAMP(),
                         latest_record_timestamp = COALESCE(:lrt, latest_record_timestamp),
                         last_error_message = NULL,
                         consecutive_failures = 0
                     WHERE id = :id'
                )->execute([
                    ':lrt' => $outcome['latest_record_timestamp'] ?? null,
                    ':id' => $sourceId,
                ]);
            } elseif ($status === 'skipped_unconfigured') {
                $pdo->prepare(
                    'UPDATE data_sources
                     SET connection_status = "unconfigured",
                         freshness_status = "unavailable",
                         last_sync_attempt_at = UTC_TIMESTAMP(),
                         last_error_message = :err
                     WHERE id = :id'
                )->execute([
                    ':err' => $outcome['error_message'],
                    ':id' => $sourceId,
                ]);
            } else {
                $pdo->prepare(
                    'UPDATE data_sources
                     SET connection_status = "unavailable",
                         freshness_status = "unavailable",
                         last_sync_attempt_at = UTC_TIMESTAMP(),
                         last_error_message = :err,
                         consecutive_failures = consecutive_failures + 1
                     WHERE id = :id'
                )->execute([
                    ':err' => $outcome['error_message'],
                    ':id' => $sourceId,
                ]);
            }

            $pdo->prepare(
                'INSERT INTO data_sync_logs (data_source_id, triggered_by, status, records_fetched, records_inserted, records_updated, http_status_code, duration_ms, error_message)
                 VALUES (:sid, :trig, :st, :rf, :ri, :ru, :http, :dur, :err)'
            )->execute([
                ':sid' => $sourceId,
                ':trig' => $triggeredBy,
                ':st' => $status,
                ':rf' => $outcome['fetched'] ?? 0,
                ':ri' => $outcome['inserted'] ?? 0,
                ':ru' => $outcome['updated'] ?? 0,
                ':http' => $outcome['http_status'] ?? null,
                ':dur' => $duration,
                ':err' => $outcome['error_message'] ?? null,
            ]);

            if ($user) {
                AuditService::log($user['id'], $user['username'], 'datasource.sync', 'data_sources', 'data_source', $code, 'LOW_WRITE', [
                    'status' => $status,
                    'fetched' => $outcome['fetched'] ?? 0,
                    'inserted' => $outcome['inserted'] ?? 0,
                ], $status === 'failed' ? 'failure' : 'success');
            }

            return [
                'provider_code' => $code,
                'provider_name' => $source['provider_name'],
                'status' => $status,
                'fetched' => $outcome['fetched'] ?? 0,
                'inserted' => $outcome['inserted'] ?? 0,
                'updated' => $outcome['updated'] ?? 0,
                'http_status' => $outcome['http_status'] ?? null,
                'latest_record_timestamp' => $outcome['latest_record_timestamp'] ?? null,
                'error_message' => $outcome['error_message'] ?? null,
                'duration_ms' => $duration,
            ];
        } catch (Throwable $e) {
            $duration = (int)round((microtime(true) - $started) * 1000);
            $pdo->prepare(
                'UPDATE data_sources
                 SET connection_status = "unavailable", freshness_status = "unavailable",
                     last_sync_attempt_at = UTC_TIMESTAMP(), last_error_message = :err,
                     consecutive_failures = consecutive_failures + 1
                 WHERE id = :id'
            )->execute([':err' => $e->getMessage(), ':id' => $sourceId]);

            $pdo->prepare(
                'INSERT INTO data_sync_logs (data_source_id, triggered_by, status, duration_ms, error_message)
                 VALUES (:sid, :trig, "failed", :dur, :err)'
            )->execute([':sid' => $sourceId, ':trig' => $triggeredBy, ':dur' => $duration, ':err' => $e->getMessage()]);

            return [
                'provider_code' => $code,
                'provider_name' => $source['provider_name'],
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'duration_ms' => $duration,
            ];
        }
    }

    private static function syncUsgsEarthquakes(array $source): array
    {
        $resp = HttpClient::get($source['base_endpoint']);
        if (!$resp['ok']) {
            return ['status' => 'failed', 'http_status' => $resp['status'], 'error_message' => $resp['error']];
        }
        $json = json_decode($resp['body'], true);
        if (!is_array($json) || !isset($json['features']) || !is_array($json['features'])) {
            return ['status' => 'failed', 'http_status' => $resp['status'], 'error_message' => 'Invalid USGS GeoJSON structure.'];
        }

        $pdo = Database::getConnection();
        $inserted = 0;
        $updated = 0;
        $latestTs = null;
        $features = array_slice($json['features'], 0, 100);

        $stmtCheck = $pdo->prepare('SELECT id FROM disaster_events WHERE provider_code = "usgs_earthquake" AND external_id = :eid LIMIT 1');
        $stmtIns = $pdo->prepare(
            'INSERT INTO disaster_events (external_id, provider_code, event_type, title, magnitude_or_scale, severity, status, location_name, latitude, longitude, occurred_at, source_url, source_updated_at, fetched_at)
             VALUES (:eid, "usgs_earthquake", "Earthquake", :title, :mag, :sev, "Active", :loc, :lat, :lon, :occ, :url, :supd, UTC_TIMESTAMP())'
        );
        $stmtUpd = $pdo->prepare(
            'UPDATE disaster_events SET title = :title, magnitude_or_scale = :mag, severity = :sev, location_name = :loc, latitude = :lat, longitude = :lon, source_updated_at = :supd, fetched_at = UTC_TIMESTAMP()
             WHERE id = :id'
        );

        foreach ($features as $f) {
            $eid = (string)($f['id'] ?? '');
            $props = $f['properties'] ?? [];
            $coords = $f['geometry']['coordinates'] ?? [];
            if ($eid === '' || count($coords) < 2) {
                continue;
            }
            $lon = round((float)$coords[0], 7);
            $lat = round((float)$coords[1], 7);
            $mag = isset($props['mag']) ? (float)$props['mag'] : 0.0;
            $sev = $mag >= 6.0 ? 'Critical' : ($mag >= 5.0 ? 'High' : ($mag >= 4.0 ? 'Medium' : 'Low'));
            $occSec = isset($props['time']) ? (int)floor(((float)$props['time']) / 1000) : time();
            $occStr = gmdate('Y-m-d H:i:s', $occSec);
            $updSec = isset($props['updated']) ? (int)floor(((float)$props['updated']) / 1000) : $occSec;
            $updStr = gmdate('Y-m-d H:i:s', $updSec);
            if ($latestTs === null || $occStr > $latestTs) {
                $latestTs = $occStr;
            }
            $title = (string)($props['title'] ?? ("M{$mag} Earthquake - " . ($props['place'] ?? 'Unknown')));
            $loc = (string)($props['place'] ?? 'Unknown');
            $url = (string)($props['url'] ?? '');

            $stmtCheck->execute([':eid' => $eid]);
            $existingId = $stmtCheck->fetchColumn();
            if ($existingId) {
                $stmtUpd->execute([
                    ':title' => substr($title, 0, 255),
                    ':mag' => "M " . number_format($mag, 1),
                    ':sev' => $sev,
                    ':loc' => substr($loc, 0, 255),
                    ':lat' => $lat,
                    ':lon' => $lon,
                    ':supd' => $updStr,
                    ':id' => $existingId,
                ]);
                $updated++;
            } else {
                $stmtIns->execute([
                    ':eid' => $eid,
                    ':title' => substr($title, 0, 255),
                    ':mag' => "M " . number_format($mag, 1),
                    ':sev' => $sev,
                    ':loc' => substr($loc, 0, 255),
                    ':lat' => $lat,
                    ':lon' => $lon,
                    ':occ' => $occStr,
                    ':url' => $url,
                    ':supd' => $updStr,
                ]);
                $inserted++;
            }
        }

        return [
            'status' => 'success',
            'http_status' => $resp['status'],
            'fetched' => count($features),
            'inserted' => $inserted,
            'updated' => $updated,
            'latest_record_timestamp' => $latestTs,
        ];
    }

    private static function getMonitoredRegions(): array
    {
        $pdo = Database::getConnection();
        $raw = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'default_monitored_regions'")->fetchColumn();
        $regions = $raw ? json_decode((string)$raw, true) : null;
        if (!is_array($regions) || count($regions) === 0) {
            return [['name' => 'Ahmedabad', 'state' => 'Gujarat', 'lat' => 23.0225, 'lon' => 72.5714]];
        }
        return $regions;
    }

    private static function syncOpenMeteoWeather(array $source): array
    {
        $regions = self::getMonitoredRegions();
        $pdo = Database::getConnection();
        $fetched = 0;
        $inserted = 0;
        $updated = 0;
        $latestTs = null;
        $lastHttp = 200;
        $errors = [];

        $stmtUpsert = $pdo->prepare(
            'INSERT INTO weather_alerts (external_id, provider_code, alert_type, severity, headline, description, region_name, latitude, longitude, effective_at, expires_at, raw_payload_json, source_url, fetched_at, is_active)
             VALUES (:eid, "open_meteo_weather", :atype, :sev, :head, :desc, :reg, :lat, :lon, :eff, DATE_ADD(:eff2, INTERVAL 3 HOUR), :raw, :url, UTC_TIMESTAMP(), 1)
             ON DUPLICATE KEY UPDATE
               alert_type = VALUES(alert_type), severity = VALUES(severity), headline = VALUES(headline),
               description = VALUES(description), effective_at = VALUES(effective_at), expires_at = VALUES(expires_at),
               raw_payload_json = VALUES(raw_payload_json), fetched_at = UTC_TIMESTAMP(), is_active = 1'
        );

        foreach ($regions as $r) {
            $lat = (float)($r['lat'] ?? 0);
            $lon = (float)($r['lon'] ?? 0);
            $name = (string)($r['name'] ?? 'Region');
            $url = $source['base_endpoint'] . "?latitude={$lat}&longitude={$lon}&current=temperature_2m,relative_humidity_2m,apparent_temperature,precipitation,rain,weather_code,wind_speed_10m,wind_gusts_10m&timezone=UTC";
            $resp = HttpClient::get($url);
            $lastHttp = $resp['status'];
            if (!$resp['ok']) {
                $errors[] = "{$name}: {$resp['error']}";
                continue;
            }
            $data = json_decode($resp['body'], true);
            $curr = $data['current'] ?? null;
            if (!is_array($curr)) {
                $errors[] = "{$name}: missing current weather payload";
                continue;
            }
            $fetched++;
            $wmo = (int)($curr['weather_code'] ?? 0);
            $temp = (float)($curr['temperature_2m'] ?? 0);
            $wind = (float)($curr['wind_speed_10m'] ?? 0);
            $gust = (float)($curr['wind_gusts_10m'] ?? 0);
            $rain = (float)($curr['rain'] ?? 0);
            $obsTime = str_replace('T', ' ', (string)($curr['time'] ?? gmdate('Y-m-d H:i'))) . ':00';
            if (strlen($obsTime) > 19) {
                $obsTime = substr($obsTime, 0, 19);
            }
            if ($latestTs === null || $obsTime > $latestTs) {
                $latestTs = $obsTime;
            }

            [$severity, $alertType] = self::classifyWmoWeather($wmo, $temp, $wind, $gust, $rain);
            $headline = "{$name}: {$alertType} ({$temp}°C, Wind {$wind} km/h, Rain {$rain} mm)";
            $desc = sprintf(
                'Open-Meteo Live Observation at %s UTC — Temp: %.1f°C (Feels %.1f°C), Humidity: %s%%, Wind: %.1f km/h (Gusts %.1f km/h), Rain: %.1f mm, WMO Code: %d.',
                $obsTime,
                $temp,
                (float)($curr['apparent_temperature'] ?? $temp),
                (string)($curr['relative_humidity_2m'] ?? 'N/A'),
                $wind,
                $gust,
                $rain,
                $wmo
            );

            $eid = 'omw_' . strtolower(preg_replace('/[^a-z0-9]+/i', '_', $name) ?? 'region');
            $stmtUpsert->execute([
                ':eid' => $eid,
                ':atype' => $alertType,
                ':sev' => $severity,
                ':head' => substr($headline, 0, 255),
                ':desc' => $desc,
                ':reg' => $name . (!empty($r['state']) ? ', ' . $r['state'] : ''),
                ':lat' => $lat,
                ':lon' => $lon,
                ':eff' => $obsTime,
                ':eff2' => $obsTime,
                ':raw' => $resp['body'],
                ':url' => $url,
            ]);
            $affected = $stmtUpsert->rowCount();
            if ($affected === 1) {
                $inserted++;
            } else {
                $updated++;
            }
        }

        if ($fetched === 0) {
            return ['status' => 'failed', 'http_status' => $lastHttp, 'error_message' => implode('; ', $errors)];
        }
        return [
            'status' => count($errors) > 0 ? 'partial' : 'success',
            'http_status' => $lastHttp,
            'fetched' => $fetched,
            'inserted' => $inserted,
            'updated' => $updated,
            'latest_record_timestamp' => $latestTs,
            'error_message' => count($errors) > 0 ? implode('; ', $errors) : null,
        ];
    }

    private static function classifyWmoWeather(int $wmo, float $temp, float $wind, float $gust, float $rain): array
    {
        if (in_array($wmo, [95, 96, 99], true) || $gust >= 75 || $rain >= 50) {
            return ['Severe', 'Severe Thunderstorm / High Wind'];
        }
        if (in_array($wmo, [65, 82], true) || $rain >= 15) {
            return ['Moderate', 'Heavy Rain Advisory'];
        }
        if ($temp >= 43.0) {
            return ['Severe', 'Extreme Heat Advisory'];
        }
        if ($temp >= 40.0) {
            return ['Moderate', 'Heatwave Watch'];
        }
        if ($wind >= 45.0) {
            return ['Moderate', 'Strong Wind Advisory'];
        }
        $wmoDesc = match (true) {
            $wmo === 0 => 'Clear Sky Observation',
            in_array($wmo, [1, 2, 3], true) => 'Cloudy Sky Observation',
            in_array($wmo, [45, 48], true) => 'Fog / Low Visibility',
            in_array($wmo, [51, 53, 55, 61, 63, 80, 81], true) => 'Rainfall Observation',
            default => 'Meteorological Observation',
        };
        return ['Advisory', $wmoDesc];
    }

    private static function syncOpenMeteoAirQuality(array $source): array
    {
        $regions = self::getMonitoredRegions();
        $pdo = Database::getConnection();
        $fetched = 0;
        $inserted = 0;
        $updated = 0;
        $latestTs = null;
        $lastHttp = 200;
        $errors = [];

        $stmtIns = $pdo->prepare(
            'INSERT INTO environmental_readings (provider_code, station_name, city, latitude, longitude, aqi_us, aqi_eu, pm25, pm10, no2, so2, o3, co, hazard_level, measured_at, fetched_at, source_url)
             VALUES ("open_meteo_air_quality", :st, :city, :lat, :lon, :us, :eu, :pm25, :pm10, :no2, :so2, :o3, :co, :haz, :meas, UTC_TIMESTAMP(), :url)
             ON DUPLICATE KEY UPDATE aqi_us = VALUES(aqi_us), aqi_eu = VALUES(aqi_eu), pm25 = VALUES(pm25), pm10 = VALUES(pm10), hazard_level = VALUES(hazard_level), fetched_at = UTC_TIMESTAMP()'
        );

        foreach ($regions as $r) {
            $lat = (float)($r['lat'] ?? 0);
            $lon = (float)($r['lon'] ?? 0);
            $name = (string)($r['name'] ?? 'Region');
            $url = $source['base_endpoint'] . "?latitude={$lat}&longitude={$lon}&current=us_aqi,european_aqi,pm10,pm2_5,carbon_monoxide,nitrogen_dioxide,sulphur_dioxide,ozone&timezone=UTC";
            $resp = HttpClient::get($url);
            $lastHttp = $resp['status'];
            if (!$resp['ok']) {
                $errors[] = "{$name}: {$resp['error']}";
                continue;
            }
            $data = json_decode($resp['body'], true);
            $curr = $data['current'] ?? null;
            if (!is_array($curr)) {
                continue;
            }
            $fetched++;
            $usAqi = isset($curr['us_aqi']) ? (int)$curr['us_aqi'] : 0;
            $haz = match (true) {
                $usAqi >= 301 => 'Hazardous',
                $usAqi >= 201 => 'Very Unhealthy',
                $usAqi >= 151 => 'Unhealthy',
                $usAqi >= 101 => 'Unhealthy Sensitive',
                $usAqi >= 51 => 'Moderate',
                default => 'Good',
            };
            $measTime = substr(str_replace('T', ' ', (string)($curr['time'] ?? gmdate('Y-m-d H:i'))) . ':00', 0, 19);
            if ($latestTs === null || $measTime > $latestTs) {
                $latestTs = $measTime;
            }

            $stmtIns->execute([
                ':st' => "CAMS/Open-Meteo {$name}",
                ':city' => $name,
                ':lat' => $lat,
                ':lon' => $lon,
                ':us' => $usAqi,
                ':eu' => isset($curr['european_aqi']) ? (int)$curr['european_aqi'] : null,
                ':pm25' => $curr['pm2_5'] ?? null,
                ':pm10' => $curr['pm10'] ?? null,
                ':no2' => $curr['nitrogen_dioxide'] ?? null,
                ':so2' => $curr['sulphur_dioxide'] ?? null,
                ':o3' => $curr['ozone'] ?? null,
                ':co' => $curr['carbon_monoxide'] ?? null,
                ':haz' => $haz,
                ':meas' => $measTime,
                ':url' => $url,
            ]);
            if ($stmtIns->rowCount() === 1) {
                $inserted++;
            } else {
                $updated++;
            }
        }

        if ($fetched === 0) {
            return ['status' => 'failed', 'http_status' => $lastHttp, 'error_message' => implode('; ', $errors)];
        }
        return [
            'status' => count($errors) > 0 ? 'partial' : 'success',
            'http_status' => $lastHttp,
            'fetched' => $fetched,
            'inserted' => $inserted,
            'updated' => $updated,
            'latest_record_timestamp' => $latestTs,
            'error_message' => count($errors) > 0 ? implode('; ', $errors) : null,
        ];
    }

    private static function syncNasaEonet(array $source): array
    {
        $resp = HttpClient::get($source['base_endpoint']);
        if (!$resp['ok']) {
            return ['status' => 'failed', 'http_status' => $resp['status'], 'error_message' => $resp['error']];
        }
        $json = json_decode($resp['body'], true);
        if (!is_array($json) || !isset($json['events']) || !is_array($json['events'])) {
            return ['status' => 'failed', 'http_status' => $resp['status'], 'error_message' => 'Invalid NASA EONET JSON response.'];
        }

        $pdo = Database::getConnection();
        $inserted = 0;
        $updated = 0;
        $latestTs = null;

        $stmtCheck = $pdo->prepare('SELECT id FROM disaster_events WHERE provider_code = "nasa_eonet" AND external_id = :eid LIMIT 1');
        $stmtIns = $pdo->prepare(
            'INSERT INTO disaster_events (external_id, provider_code, event_type, title, severity, status, location_name, latitude, longitude, occurred_at, source_url, source_updated_at, fetched_at)
             VALUES (:eid, "nasa_eonet", :etype, :title, :sev, "Active", :loc, :lat, :lon, :occ, :url, :supd, UTC_TIMESTAMP())'
        );
        $stmtUpd = $pdo->prepare(
            'UPDATE disaster_events SET title = :title, latitude = :lat, longitude = :lon, source_updated_at = :supd, fetched_at = UTC_TIMESTAMP() WHERE id = :id'
        );

        foreach ($json['events'] as $ev) {
            $eid = (string)($ev['id'] ?? '');
            if ($eid === '' || empty($ev['geometry'][0]['coordinates'])) {
                continue;
            }
            $geom = end($ev['geometry']);
            $coords = $geom['coordinates'] ?? null;
            if (!is_array($coords) || count($coords) < 2 || !is_numeric($coords[0]) || !is_numeric($coords[1])) {
                continue;
            }
            $lon = round((float)$coords[0], 7);
            $lat = round((float)$coords[1], 7);
            $catTitle = strtolower((string)($ev['categories'][0]['title'] ?? 'other'));
            $etype = match (true) {
                str_contains($catTitle, 'wildfire') => 'Wildfire',
                str_contains($catTitle, 'storm') => 'Severe Storm',
                str_contains($catTitle, 'flood') => 'Flood',
                str_contains($catTitle, 'volcano') => 'Volcano',
                str_contains($catTitle, 'landslide') => 'Landslide',
                default => 'Other',
            };
            $sev = ($etype === 'Wildfire' || $etype === 'Severe Storm' || $etype === 'Flood') ? 'High' : 'Medium';
            $dateRaw = (string)($geom['date'] ?? gmdate('Y-m-d\TH:i:s\Z'));
            $occTs = strtotime($dateRaw) ?: time();
            $occStr = gmdate('Y-m-d H:i:s', $occTs);
            if ($latestTs === null || $occStr > $latestTs) {
                $latestTs = $occStr;
            }
            $title = (string)($ev['title'] ?? 'NASA EONET Event');
            $url = (string)($ev['sources'][0]['url'] ?? $ev['link'] ?? '');

            $stmtCheck->execute([':eid' => $eid]);
            $existingId = $stmtCheck->fetchColumn();
            if ($existingId) {
                $stmtUpd->execute([
                    ':title' => substr($title, 0, 255),
                    ':lat' => $lat,
                    ':lon' => $lon,
                    ':supd' => $occStr,
                    ':id' => $existingId,
                ]);
                $updated++;
            } else {
                $stmtIns->execute([
                    ':eid' => $eid,
                    ':etype' => $etype,
                    ':title' => substr($title, 0, 255),
                    ':sev' => $sev,
                    ':loc' => substr($title, 0, 255),
                    ':lat' => $lat,
                    ':lon' => $lon,
                    ':occ' => $occStr,
                    ':url' => $url,
                    ':supd' => $occStr,
                ]);
                $inserted++;
            }
        }

        return [
            'status' => 'success',
            'http_status' => $resp['status'],
            'fetched' => count($json['events']),
            'inserted' => $inserted,
            'updated' => $updated,
            'latest_record_timestamp' => $latestTs,
        ];
    }

    private static function syncNasaFirms(array $source): array
    {
        $pdo = Database::getConnection();
        $key = (string)($pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'api_key_nasa_firms'")->fetchColumn() ?: '');
        if ($key === '') {
            return [
                'status' => 'skipped_unconfigured',
                'error_message' => 'NASA FIRMS MAP_KEY not configured in System Settings (api_key_nasa_firms). No fabricated fire detections inserted.',
            ];
        }
        // India bounding box: 68,6,98,37 (1 day VIIRS_SNPP_NRT)
        $url = rtrim($source['base_endpoint'], '/') . '/' . rawurlencode($key) . '/VIIRS_SNPP_NRT/68,6,98,37/1';
        $resp = HttpClient::get($url);
        if (!$resp['ok']) {
            return ['status' => 'failed', 'http_status' => $resp['status'], 'error_message' => $resp['error']];
        }
        $lines = preg_split('/\r\n|\r|\n/', trim($resp['body'])) ?: [];
        if (count($lines) < 2) {
            return ['status' => 'success', 'http_status' => $resp['status'], 'fetched' => 0, 'inserted' => 0, 'updated' => 0];
        }
        $headers = str_getcsv(array_shift($lines));
        $inserted = 0;
        $latestTs = null;
        $stmtIns = $pdo->prepare(
            'INSERT IGNORE INTO disaster_events (external_id, provider_code, event_type, title, magnitude_or_scale, severity, status, location_name, latitude, longitude, occurred_at, source_url, fetched_at)
             VALUES (:eid, "nasa_firms", "Wildfire", :title, :mag, :sev, "Active", :loc, :lat, :lon, :occ, "https://firms.modaps.eosdis.nasa.gov/", UTC_TIMESTAMP())'
        );
        foreach (array_slice($lines, 0, 100) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $row = @array_combine($headers, str_getcsv($line));
            if (!$row || !isset($row['latitude'], $row['longitude'])) {
                continue;
            }
            $lat = round((float)$row['latitude'], 7);
            $lon = round((float)$row['longitude'], 7);
            $date = $row['acq_date'] ?? gmdate('Y-m-d');
            $time = str_pad((string)($row['acq_time'] ?? '0000'), 4, '0', STR_PAD_LEFT);
            $occ = "{$date} " . substr($time, 0, 2) . ':' . substr($time, 2, 2) . ':00';
            if ($latestTs === null || $occ > $latestTs) {
                $latestTs = $occ;
            }
            $frp = $row['frp'] ?? '0';
            $conf = (string)($row['confidence'] ?? 'nominal');
            $eid = sha1("firms_{$lat}_{$lon}_{$occ}");
            $stmtIns->execute([
                ':eid' => $eid,
                ':title' => "Satellite Thermal Detection ({$conf} conf.)",
                ':mag' => "FRP {$frp} MW",
                ':sev' => ((float)$frp >= 50.0) ? 'High' : 'Medium',
                ':loc' => "{$lat}, {$lon}",
                ':lat' => $lat,
                ':lon' => $lon,
                ':occ' => $occ,
            ]);
            $inserted += $stmtIns->rowCount();
        }
        return [
            'status' => 'success',
            'http_status' => $resp['status'],
            'fetched' => count($lines),
            'inserted' => $inserted,
            'updated' => 0,
            'latest_record_timestamp' => $latestTs,
        ];
    }

    private static function probeNominatim(array $source): array
    {
        $url = $source['base_endpoint'] . '?q=Ahmedabad,India&format=json&limit=1';
        $resp = HttpClient::get($url);
        if (!$resp['ok']) {
            return ['status' => 'failed', 'http_status' => $resp['status'], 'error_message' => $resp['error']];
        }
        return [
            'status' => 'success',
            'http_status' => $resp['status'],
            'fetched' => 1,
            'inserted' => 0,
            'updated' => 0,
            'latest_record_timestamp' => gmdate('Y-m-d H:i:s'),
        ];
    }

    private static function syncAgencyAdapter(array $source): array
    {
        $pdo = Database::getConnection();
        $keyName = $source['api_key_setting_key'] ?? '';
        $cred = '';
        if ($keyName !== '') {
            $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :k LIMIT 1');
            $stmt->execute([':k' => $keyName]);
            $cred = (string)($stmt->fetchColumn() ?: '');
        }
        if ($cred === '') {
            return [
                'status' => 'skipped_unconfigured',
                'error_message' => "Authorized agency credentials/API key ({$keyName}) not configured. Adapter ready for verified endpoint connection; no simulated data generated.",
            ];
        }
        $resp = HttpClient::get($source['base_endpoint'], ['Authorization: Bearer ' . $cred]);
        if (!$resp['ok']) {
            return ['status' => 'failed', 'http_status' => $resp['status'], 'error_message' => $resp['error']];
        }
        return [
            'status' => 'success',
            'http_status' => $resp['status'],
            'fetched' => 1,
            'inserted' => 0,
            'updated' => 0,
            'latest_record_timestamp' => gmdate('Y-m-d H:i:s'),
        ];
    }

    public static function geocodeQuery(string $query): array
    {
        $clean = trim($query);
        if ($clean === '') {
            return ['ok' => false, 'results' => [], 'error' => 'Empty location query.'];
        }
        $url = 'https://nominatim.openstreetmap.org/search?format=json&limit=6&q=' . rawurlencode($clean);
        $resp = HttpClient::get($url);
        if (!$resp['ok']) {
            return ['ok' => false, 'results' => [], 'error' => 'OSM Nominatim unreachable: ' . $resp['error']];
        }
        $data = json_decode($resp['body'], true);
        if (!is_array($data)) {
            return ['ok' => false, 'results' => [], 'error' => 'Invalid Nominatim response.'];
        }
        $results = array_map(fn($item) => [
            'display_name' => $item['display_name'] ?? '',
            'lat' => (float)($item['lat'] ?? 0),
            'lon' => (float)($item['lon'] ?? 0),
            'type' => $item['type'] ?? 'place',
            'source' => 'OpenStreetMap Nominatim',
        ], $data);
        return ['ok' => true, 'results' => $results];
    }
}
