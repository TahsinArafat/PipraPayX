<?php
declare(strict_types=1);

if (!defined('PipraPay_INIT')) {
    http_response_code(403);
    exit;
}

function ppAuthTable(PDO $db, string $prefix): string
{
    if (!preg_match('/\A[a-zA-Z0-9_]*\z/', $prefix)) throw new RuntimeException('Invalid database prefix.');
    $table = "`{$prefix}auth_state`";
    static $ready = [];
    if (!isset($ready[$table])) {
        try {
            $db->query("SELECT 1 FROM $table LIMIT 0");
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1146 || $db->inTransaction()) throw $error;
            $db->exec("CREATE TABLE IF NOT EXISTS $table (
                state_key CHAR(64) CHARACTER SET ascii PRIMARY KEY,
                expires_at BIGINT UNSIGNED NOT NULL,
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                secret_hash VARCHAR(255) CHARACTER SET ascii NULL,
                KEY expires_at (expires_at)
            ) ENGINE=InnoDB");
        }
        $ready[$table] = true;
    }
    return $table;
}

/**
 * Fixed-window attempt counter. Returns true while the caller is under the
 * limit. Each call records an attempt, and the window restarts once the
 * stored expiry has passed.
 */
function ppAuthThrottle(string $scope, string $identity, int $limit, int $seconds): bool
{
    global $db_prefix;
    $db = connectDatabase();
    $table = ppAuthTable($db, $db_prefix);
    $key = hash('sha256', $scope."\0".strtolower($identity));
    $now = time();
    $update = $db->prepare("INSERT INTO $table (state_key, expires_at, attempts) VALUES (?, ?, 1)
        ON DUPLICATE KEY UPDATE attempts = IF(expires_at <= ?, 1, LEAST(attempts + 1, ?)),
        expires_at = IF(expires_at <= ?, VALUES(expires_at), expires_at)");
    $update->execute([$key, $now + $seconds, $now, $limit + 1, $now]);
    $read = $db->prepare("SELECT attempts FROM $table WHERE state_key = ?");
    $read->execute([$key]);
    if (random_int(1, 100) === 1) {
        $delete = $db->prepare("DELETE FROM $table WHERE expires_at <= ? LIMIT 1000");
        $delete->execute([$now]);
    }
    return (int) $read->fetchColumn() <= $limit;
}
