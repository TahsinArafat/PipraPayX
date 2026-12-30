<?php declare(strict_types=1);

if (!defined('PipraPay_INIT')) {
    http_response_code(403);
    exit;
}

function pp_ensure_enum_value(string $tableSuffix, string $column, string $expectedToken, string $columnDefinition): void
{
    static $checked = [];
    $key = $tableSuffix . '.' . $column . '.' . $expectedToken;
    if (isset($checked[$key])) return;
    $checked[$key] = true;
    try {
        global $db_prefix;
        if (!function_exists('connectDatabase')) return;
        $pdo = connectDatabase();
        if (!$pdo) return;
        $table = '`' . $db_prefix . $tableSuffix . '`';
        $safeCol = str_replace("'", "''", $column);
        $colInfo = $pdo->query("SHOW COLUMNS FROM $table LIKE '$safeCol'")->fetch(PDO::FETCH_ASSOC);
        if ($colInfo && stripos((string)($colInfo['Type'] ?? ''), $expectedToken) === false) {
            $pdo->exec("ALTER TABLE $table MODIFY $columnDefinition");
        }
    } catch (Throwable $ignore) {}
}

function pp_ensure_sms_data_bank_type(): void
{
    pp_ensure_enum_value(
        'sms_data',
        'type',
        "'Bank'",
        "`type` ENUM('Personal','Agent','Merchant','Bank') NOT NULL DEFAULT 'Personal'"
    );
}

function pp_ensure_transaction_expired_enum(): void
{
    pp_ensure_enum_value(
        'transaction',
        'status',
        "'expired'",
        "`status` ENUM('completed','pending','refunded','initiated','canceled','expired') NOT NULL DEFAULT 'initiated'"
    );
}

function pp_ensure_legacy_admin_roles(): void
{
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        global $db_prefix;
        if (!function_exists('connectDatabase')) return;
        $pdo = connectDatabase();
        if (!$pdo) return;
        $table = '`' . $db_prefix . 'admin`';
        $pdo->exec("UPDATE $table SET `role` = 'admin' WHERE `role` = '' OR `role` IS NULL");
    } catch (Throwable $ignore) {}
}
