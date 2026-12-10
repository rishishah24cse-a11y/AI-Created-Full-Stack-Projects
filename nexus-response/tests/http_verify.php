<?php
declare(strict_types=1);

function httpReq(string $url, string $method = 'GET', ?string $body = null, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 25,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, (string)$resp];
}

[$c1] = httpReq('http://127.0.0.1:8080/login.html');
[$c2] = httpReq('http://127.0.0.1:8080/dashboard.html');
[$c3, $b3] = httpReq('http://127.0.0.1:8080/backend/api/auth.php?action=setup_status');
[$c4, $b4] = httpReq(
    'http://127.0.0.1:8080/backend/api/auth.php?action=login',
    'POST',
    json_encode(['username' => 'test_cmd_admin', 'password' => 'NexusTestPass!2026']),
    ['Content-Type: application/json']
);

$login = json_decode($b4, true);
$tok = $login['user']['session_token'] ?? '';
$csrf = $login['user']['csrf_token'] ?? '';

[$c5, $b5] = httpReq(
    'http://127.0.0.1:8080/backend/api/commands.php?action=execute',
    'POST',
    json_encode(['raw_text' => 'Show all active emergencies', 'source_channel' => 'text']),
    ['Content-Type: application/json', "Authorization: Bearer {$tok}"]
);

[$c6, $b6] = httpReq(
    'http://127.0.0.1:8080/backend/api/commands.php?action=execute',
    'POST',
    json_encode(['raw_text' => 'Show all active emergencies', 'source_channel' => 'text']),
    ['Content-Type: application/json', "Authorization: Bearer {$tok}", "X-CSRF-Token: {$csrf}"]
);

[$c7, $b7] = httpReq(
    'http://127.0.0.1:8080/backend/api/datasources.php?action=sync',
    'POST',
    '{}',
    ['Content-Type: application/json', "Authorization: Bearer {$tok}", "X-CSRF-Token: {$csrf}"]
);

[$c8, $b8] = httpReq('http://127.0.0.1:8080/backend/api/map.php', 'GET', null, ["Authorization: Bearer {$tok}"]);
[$c9, $b9] = httpReq('http://127.0.0.1:8080/backend/api/analytics.php?days=30', 'GET', null, ["Authorization: Bearer {$tok}"]);

$sync = json_decode($b7, true);
$map = json_decode($b8, true);
$ana = json_decode($b9, true);

echo "HTTP Statuses: login.html={$c1}, dashboard.html={$c2}, setup_status={$c3}, login={$c4}, csrf_block={$c5}, cmd_ok={$c6}, sync={$c7}, map={$c8}, analytics={$c9}\n";
foreach (($sync['results'] ?? []) as $r) {
    echo "PROVIDER {$r['provider_code']}: status={$r['status']} fetched=" . ($r['fetched'] ?? 0) . " inserted=" . ($r['inserted'] ?? 0) . " err=" . ($r['error_message'] ?? 'none') . "\n";
}
echo 'MAP layers: disasters=' . count($map['layers']['disasters'] ?? []) . ' weather=' . count($map['layers']['weather'] ?? []) . "\n";
echo 'ANALYTICS connected_sources=' . ($ana['kpis']['connected_sources'] ?? 0) . '/' . ($ana['kpis']['total_sources'] ?? 0) . "\n";

$ok = ($c1 === 200 && $c2 === 200 && $c3 === 200 && $c4 === 200 && $c5 === 403 && $c6 === 200 && $c7 === 200 && $c8 === 200 && $c9 === 200);
exit($ok ? 0 : 1);
