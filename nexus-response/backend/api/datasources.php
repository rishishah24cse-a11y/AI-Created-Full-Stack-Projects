<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/AuthService.php';
require_once __DIR__ . '/../middleware/Security.php';
require_once __DIR__ . '/../integrations/ExternalDataSyncService.php';

$method = Security::requireMethod(['GET', 'POST']);
$user = AuthService::requireAuth($method === 'POST');
$action = $_GET['action'] ?? ($method === 'GET' ? 'list' : 'sync');

try {
    if ($method === 'GET') {
        if ($action === 'geocode') {
            AuthService::requirePermission($user, 'incidents.read');
            $q = (string)($_GET['q'] ?? '');
            Security::jsonResponse(ExternalDataSyncService::geocodeQuery($q));
        }

        AuthService::requirePermission($user, 'datasources.read');
        Security::jsonResponse([
            'ok' => true,
            'sources' => ExternalDataSyncService::listDataSources(),
            'server_time_utc' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    $body = Security::readJsonBody();

    if ($action === 'sync') {
        AuthService::requirePermission($user, 'datasources.sync');
        $provider = !empty($body['provider_code']) ? (string)$body['provider_code'] : null;
        $results = ExternalDataSyncService::syncAll($user, $provider, 'manual');
        Security::jsonResponse([
            'ok' => true,
            'results' => $results,
            'sources' => ExternalDataSyncService::listDataSources(),
        ]);
    }

    if ($action === 'toggle') {
        AuthService::requirePermission($user, 'datasources.configure');
        $code = (string)($body['provider_code'] ?? '');
        $enabled = !empty($body['is_enabled']) ? 1 : 0;
        $pdo = Database::getConnection();
        $pdo->prepare('UPDATE data_sources SET is_enabled = :en WHERE provider_code = :pc')
            ->execute([':en' => $enabled, ':pc' => $code]);
        AuditService::log($user['id'], $user['username'], 'datasource.toggle', 'data_sources', 'data_source', $code, 'LOW_WRITE', ['is_enabled' => $enabled], 'success');
        Security::jsonResponse(['ok' => true, 'sources' => ExternalDataSyncService::listDataSources()]);
    }

    Security::jsonError('Unsupported datasources action.', 400, 'BAD_ACTION');
} catch (Throwable $e) {
    Security::jsonError('Data sources API error: ' . $e->getMessage(), 500, 'SERVER_ERROR');
}
