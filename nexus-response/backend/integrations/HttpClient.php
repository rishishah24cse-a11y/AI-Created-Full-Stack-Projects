<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

final class HttpClient
{
    public static function get(string $url, array $headers = [], int $timeoutSeconds = NEXUS_HTTP_TIMEOUT): array
    {
        $defaultHeaders = [
            'User-Agent: NEXUS-RESPONSE-CommandCenter/1.0 (Emergency Operations Platform)',
            'Accept: application/json, application/xml, text/csv;q=0.9, */*;q=0.8',
        ];
        $allHeaders = array_merge($defaultHeaders, $headers);

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_TIMEOUT => $timeoutSeconds,
                CURLOPT_CONNECTTIMEOUT => min(8, $timeoutSeconds),
                CURLOPT_HTTPHEADER => $allHeaders,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($errno !== 0 || $body === false) {
                return [
                    'ok' => false,
                    'status' => $status,
                    'body' => '',
                    'error' => $err !== '' ? $err : "cURL error {$errno}",
                ];
            }

            return [
                'ok' => $status >= 200 && $status < 300,
                'status' => $status,
                'body' => (string)$body,
                'error' => ($status >= 200 && $status < 300) ? null : "HTTP status {$status}",
            ];
        }

        // Fallback to stream context if curl extension is unavailable
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", $allHeaders),
                'timeout' => $timeoutSeconds,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        $status = 0;
        if (!empty($http_response_header[0]) && preg_match('/HTTP\/\S+\s+(\d{3})/', $http_response_header[0], $m)) {
            $status = (int)$m[1];
        }
        if ($body === false) {
            return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'HTTP stream request failed'];
        }
        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'body' => $body,
            'error' => ($status >= 200 && $status < 300) ? null : "HTTP status {$status}",
        ];
    }
}
