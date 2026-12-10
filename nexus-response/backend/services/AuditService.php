<?php
declare(strict_types=1);

require_once __DIR__ . '/../database/Database.php';

final class AuditService
{
    public static function log(
        ?int $userId,
        ?string $username,
        string $action,
        string $module,
        ?string $targetType = null,
        ?string $targetId = null,
        string $riskLevel = 'READ',
        array $details = [],
        string $result = 'success'
    ): void {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare(
                'INSERT INTO audit_logs (user_id, username, action, module, target_type, target_id, risk_level, details_json, result, ip_address, user_agent)
                 VALUES (:uid, :uname, :action, :module, :ttype, :tid, :risk, :details, :res, :ip, :ua)'
            );
            $stmt->execute([
                ':uid' => $userId,
                ':uname' => $username,
                ':action' => $action,
                ':module' => $module,
                ':ttype' => $targetType,
                ':tid' => $targetId,
                ':risk' => $riskLevel,
                ':details' => json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':res' => $result,
                ':ip' => $_SERVER['REMOTE_ADDR'] ?? 'cli',
                ':ua' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'cli'), 0, 255),
            ]);
        } catch (Throwable $e) {
            error_log('AuditService::log failed: ' . $e->getMessage());
        }
    }

    public static function emitRealtimeEvent(string $eventType, string $module, array $payload): void
    {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare(
                'INSERT INTO realtime_events (event_type, module, payload_json) VALUES (:etype, :mod, :payload)'
            );
            $stmt->execute([
                ':etype' => $eventType,
                ':mod' => $module,
                ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        } catch (Throwable $e) {
            error_log('AuditService::emitRealtimeEvent failed: ' . $e->getMessage());
        }
    }
}
