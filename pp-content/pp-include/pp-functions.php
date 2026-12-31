<?php
declare(strict_types=1);

if (!defined('PipraPay_INIT')) {
    http_response_code(403);
    exit('Direct access not allowed');
}

if (date_default_timezone_get() !== 'UTC') {
    date_default_timezone_set('UTC');
}

$pp_functions_loaded = true;

require_once __DIR__ . '/pp-ensure.php';
require_once __DIR__ . '/pp-network-policy.php';
require_once __DIR__ . '/pp-api-monitor.php';
require_once __DIR__ . '/pp-device-info.php';
require_once __DIR__ . '/pp-browser-errors.php';
require_once __DIR__ . '/pp-admin-audit.php';
require_once __DIR__ . '/pp-security.php';
require_once __DIR__ . '/pp-payment-settlement.php';
require_once __DIR__ . '/pp-login-sessions.php';
require_once __DIR__ . '/pp-companion-payments.php';
require_once __DIR__ . '/pp-auth-policy.php';
require_once __DIR__ . '/pp-payment-push-outbox.php';
require_once __DIR__ . '/pp-telegram-alert.php';

function isSecureRequest()
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || $_SERVER['SERVER_PORT'] == 443
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
}

function pp_site_url($type = "Full")
{
    // Detect protocol (honor the proxy/Cloudflare forwarded scheme)
    $protocol = isSecureRequest() ? "https://" : "http://";

    // Full host with subdomain
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

    // Request URI (path after domain)
    $requestUri = $_SERVER['REQUEST_URI'] ?? '';

    // Extract main domain
    $hostParts = explode('.', $host);
    $numParts = count($hostParts);

    if ($numParts >= 2) {
        // Handles domains like example.com or sub.example.com
        $mainDomain = $hostParts[$numParts - 2] . '.' . $hostParts[$numParts - 1];
    } else {
        $mainDomain = $host; // fallback
    }

    switch (strtolower($type)) {
        case "fulldomain":
            return $protocol . $host; // subdomain + main domain
        case "maindomain":
            return $mainDomain; // main domain only
        case "full":
        default:
            return $protocol . $host . $requestUri; // full URL
    }
}

function getAdminPath($url)
{
    // Remove query string
    $url = explode('?', $url)[0];

    // Find position of admin/
    $pos = strpos($url, 'admin/');
    if ($pos === false)
        return ''; // admin/ not found

    // Get everything after admin/
    $path = substr($url, $pos + strlen('admin/'));

    // Remove leading/trailing slashes
    $path = trim($path, '/');

    return $path;
}

function getAuthorizationHeader()
{
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (isset($headers['MHS-PIPRAPAY-API-KEY'])) {
            return trim($headers['MHS-PIPRAPAY-API-KEY']);
        }
    }

    foreach ($_SERVER as $key => $value) {
        if (stripos($key, 'HTTP_MHS_PIPRAPAY_API_KEY') !== false) {
            return trim($value);
        }
    }

    return null;
}

function connectDatabase()
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    global $db_host, $db_user, $db_pass, $db_name;

    try {
        // Build DSN
        $dsn = "mysql:host=$db_host;dbname=$db_name;charset=utf8mb4";

        // Create PDO instance
        $pdo = new PDO($dsn, $db_user, $db_pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,      // Throw exceptions on error
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, // Fetch associative arrays
            PDO::ATTR_EMULATE_PREPARES => false               // Use native prepared statements
        ]);

        return $pdo;
    } catch (PDOException $e) {
        error_log('Database connection failed: ' . $e->getMessage());
        http_response_code(503);
        exit('Service temporarily unavailable.');
    }
}

function timeAgo($datetime)
{
    global $global_response_brand;

    // Determine user timezone or default to Dhaka
    $userTimezone = (!empty($global_response_brand['response'][0]['timezone']) && $global_response_brand['response'][0]['timezone'] !== '--')
        ? $global_response_brand['response'][0]['timezone']
        : 'Asia/Dhaka';

    // Create DateTime objects in the user's timezone
    $tz = new DateTimeZone($userTimezone);

    // Convert the input datetime (assumed UTC) to user's timezone
    $past = new DateTime($datetime, new DateTimeZone('UTC'));
    $past->setTimezone($tz);

    // Get current time in user's timezone
    $now = new DateTime('now', $tz);

    // Calculate difference
    $diff = $now->diff($past);

    if ($diff->y > 0) {
        return $diff->y . ' year' . ($diff->y > 1 ? 's' : '') . ' ago';
    } elseif ($diff->m > 0) {
        return $diff->m . ' month' . ($diff->m > 1 ? 's' : '') . ' ago';
    } elseif ($diff->d > 0) {
        return $diff->d . ' day' . ($diff->d > 1 ? 's' : '') . ' ago';
    } elseif ($diff->h > 0) {
        return $diff->h . ' hour' . ($diff->h > 1 ? 's' : '') . ' ago';
    } elseif ($diff->i > 0) {
        return $diff->i . ' minute' . ($diff->i > 1 ? 's' : '') . ' ago';
    } else {
        return 'Just now';
    }
}

function getCurrentDatetime($format = 'Y-m-d H:i:s')
{
    $currentDatetime = new DateTime();

    return $currentDatetime->format($format);
}

function getUserDeviceInfo()
{
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';
    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';

    if (preg_match('/mobile/i', $userAgent)) {
        $deviceType = "Mobile";
    } elseif (preg_match('/tablet/i', $userAgent)) {
        $deviceType = "Tablet";
    } else {
        $deviceType = "Desktop";
    }

    if (preg_match('/Windows/i', $userAgent)) {
        $os = "Windows";
    } elseif (preg_match('/Mac/i', $userAgent)) {
        $os = "Mac OS";
    } elseif (preg_match('/Linux/i', $userAgent)) {
        $os = "Linux";
    } elseif (preg_match('/Android/i', $userAgent)) {
        $os = "Android";
    } elseif (preg_match('/iPhone|iPad/i', $userAgent)) {
        $os = "iOS";
    } else {
        $os = "Unknown OS";
    }

    if (preg_match('/MSIE|Trident/i', $userAgent)) {
        $browser = "Internet Explorer";
    } elseif (preg_match('/Firefox/i', $userAgent)) {
        $browser = "Firefox";
    } elseif (preg_match('/Chrome/i', $userAgent)) {
        $browser = "Chrome";
    } elseif (preg_match('/Safari/i', $userAgent)) {
        $browser = "Safari";
    } elseif (preg_match('/Opera|OPR/i', $userAgent)) {
        $browser = "Opera";
    } elseif (preg_match('/Edge/i', $userAgent)) {
        $browser = "Edge";
    } else {
        $browser = "Unknown Browser";
    }

    return [
        'ip_address' => $ipAddress,
        'device' => $deviceType,
        'os' => $os,
        'browser' => $browser
    ];
}

// Set a cookie securely (supports all panels)
function setsCookie($cookieName, $cookieValue, $days = 365)
{
    $expiryTime = time() + ($days * 24 * 60 * 60);

    $isSecure = isSecureRequest();

    setcookie($cookieName, $cookieValue, [
        'expires' => $expiryTime,
        'path' => '/',
        'secure' => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax', // Use 'None' if cross-domain needed (and use HTTPS)
    ]);
}

// Get the value of a cookie
function getCookie($cookieName)
{
    return $_COOKIE[$cookieName] ?? null;
}

// Logout: clear all cookies and destroy session
function logoutCookie()
{
    // Expire all cookies
    foreach ($_COOKIE as $name => $value) {
        setcookie($name, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }

    // Clear session
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    session_unset();
    session_destroy();
}

function escape_string($value)
{
    // MySQL-compatible escaping for values interpolated into SQL text
    // (both '...' and "..." quoting styles). Matches what the old
    // mysqli_real_escape_string() did, now on PDO.
    if (!is_string($value)) {
        return $value;
    }

    return str_replace(
        ["\\", "\0", "\n", "\r", "'", '"', "\x1a"],
        ["\\\\", "\\0", "\\n", "\\r", "\\'", '\\"', "\\Z"],
        $value
    );
}

function getData($tableName, $column_name, $type = "* FROM", $params = [])
{
    $pdo = connectDatabase(); // PDO connection

    // Build SQL
    $sql = "SELECT $type `$tableName` $column_name";

    try {
        $stmt = $pdo->prepare($sql); // prepare statement

        // Bind parameters if any
        foreach ($params as $key => $value) {
            // Detect integer for proper PDO type
            $pdoType = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $stmt->bindValue(is_int($key) ? $key + 1 : $key, $value, $pdoType);
        }

        $stmt->execute(); // execute

        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($data as &$row) {
            foreach ($row as $col => $val) {
                if (is_null($val)) {
                    $row[$col] = '--';
                }
            }
        }

        if ($data) {
            return json_encode(['status' => true, 'response' => $data]);
        } else {
            return json_encode(['status' => false, 'response' => []]);
        }

    } catch (PDOException $e) {
        error_log("getData PDO Error: " . $e->getMessage());
        return json_encode(['status' => false, 'response' => []]);
    }
}

function insertData($tableName, $columns, $values)
{
    $pdo = connectDatabase();

    // Cache the schema per table so repeated inserts don't re-run SHOW COLUMNS
    static $schemaCache = [];

    try {
        if (!isset($schemaCache[$tableName])) {
            $stmtColumns = $pdo->prepare("SHOW COLUMNS FROM `$tableName`");
            $stmtColumns->execute();
            $schemaCache[$tableName] = $stmtColumns->fetchAll(PDO::FETCH_ASSOC);
        }
        $tableCols = $schemaCache[$tableName];

        $finalColumns = [];
        $finalValues = [];
        $placeholders = [];

        $userData = array_combine($columns, $values);

        foreach ($tableCols as $col) {
            $colName = $col['Field'];

            if (strpos(strtolower($col['Extra']), 'auto_increment') !== false && !isset($userData[$colName])) {
                continue;
            }

            $finalColumns[] = $colName;
            $placeholders[] = ":val_$colName";

            if (isset($userData[$colName])) {
                $finalValues[$colName] = $userData[$colName];
            } else {
                if ($col['Default'] !== null) {
                    $finalValues[$colName] = $col['Default'];
                } else {
                    $finalValues[$colName] = "--";
                }
            }
        }

        $sql = "INSERT INTO `$tableName` (" . implode(", ", $finalColumns) . ") VALUES (" . implode(", ", $placeholders) . ")";
        $stmt = $pdo->prepare($sql);

        foreach ($finalValues as $colName => $val) {
            $stmt->bindValue(":val_$colName", $val);
        }

        return $stmt->execute();

    } catch (PDOException $e) {
        error_log("Insert failed: " . $e->getMessage());
        return false;
    }
}

function updateData($tableName, $columns, $values, $condition)
{
    $pdo = connectDatabase();

    $setClauses = [];
    foreach ($columns as $index => $col) {
        $setClauses[] = "$col = :val$index";
    }
    $setString = implode(", ", $setClauses);

    $sql = "UPDATE `$tableName` SET $setString WHERE $condition";

    try {
        $stmt = $pdo->prepare($sql);

        foreach ($values as $index => $value) {
            if ($value === "" || is_null($value)) {
                $value = "--";
            }

            $stmt->bindValue(":val$index", $value);
        }

        return $stmt->execute();
    } catch (PDOException $e) {
        error_log("updateData PDO Error: " . $e->getMessage());
        return false;
    }
}

function deleteData($tableName, $condition)
{
    $pdo = connectDatabase(); // PDO connection

    $sql = "DELETE FROM `$tableName` WHERE $condition";

    try {
        $stmt = $pdo->prepare($sql);
        return $stmt->execute(); // returns true/false
    } catch (PDOException $e) {
        error_log("deleteData PDO Error: " . $e->getMessage());
        return false;
    }
}

function limit_checker($tableName, $db_prefix)
{
    $pdo = connectDatabase();

    $table = $tableName == "transactions" ? $db_prefix . 'transaction' : $db_prefix . 'domain';
    $where = $tableName == "transactions" ? ' WHERE status = "completed"' : '';

    try {
        $stmt = $pdo->query("SELECT COUNT(*) AS cnt FROM `$table`$where");
        return (int) $stmt->fetch(PDO::FETCH_ASSOC)['cnt'] + 1;
    } catch (PDOException $e) {
        error_log("limit_checker PDO Error: " . $e->getMessage());
        return 1;
    }
}

function generateStrongPassword($length = 8)
{
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789@#$%&!';
    return substr(str_shuffle(str_repeat($chars, 5)), 0, $length);
}

function generateItemID($length = 10, $maxLength = 10)
{
    // Ensure length does not exceed max
    $length = ($length > $maxLength) ? $maxLength : $length;

    $id = '';
    for ($i = 0; $i < $length; $i++) {
        $id .= mt_rand(0, 9);
    }

    return $id;
}

function getNameChars(string $fullName, int $length = 2): string
{
    $fullName = trim($fullName);

    if ($fullName === '' || $length <= 0) {
        return '';
    }

    // Split name by spaces (remove extra spaces)
    $parts = array_values(array_filter(explode(' ', $fullName)));

    // If multiple words, use first + last
    if (count($parts) > 1) {
        $first = $parts[0];
        $last = end($parts);

        $result = strtoupper(
            substr($first, 0, 1) .
            substr($last, 0, max(0, $length - 1))
        );
    } else {
        // Single name
        $result = strtoupper(substr($parts[0], 0, $length));
    }

    return $result;
}

function moneyToInt(string $amount, int $decimals = 2): int
{
    $amount = money_sanitize($amount);
    $multiplier = bcpow("10", (string) $decimals);
    return (int) bcmul($amount, $multiplier, 0);
}

function intToMoney(int $amount, int $decimals = 2): string
{
    $divisor = bcpow("10", (string) $decimals);
    return bcdiv((string) $amount, $divisor, $decimals);
}

function money_sanitize(string|int|float|null $value): string
{
    if (is_numeric($value)) {
        return (string) $value;
    }
    return "0";
}

function money_add($a, $b, int $scale = 8): string
{
    $a = money_sanitize($a);
    $b = money_sanitize($b);
    return bcadd($a, $b, $scale);
}

function money_sub($a, $b, int $scale = 8): string
{
    $a = money_sanitize($a);
    $b = money_sanitize($b);
    return bcsub($a, $b, $scale);
}

function money_mul($a, $b, int $scale = 8): string
{
    $a = money_sanitize($a);
    $b = money_sanitize($b);
    return bcmul($a, $b, $scale);
}

function money_div($a, $b, int $scale = 8): string
{
    $a = money_sanitize($a);
    $b = money_sanitize($b);
    if (bccomp($b, '0', $scale) === 0) {
        return "0";
    }
    return bcdiv($a, $b, $scale);
}

function money_round($amount, int $decimals = 2): string
{
    $amount = money_sanitize($amount);
    $factor = bcpow('10', (string) ($decimals + 1));
    $tmp = bcmul($amount, $factor, 0);
    $tmp = bcdiv($tmp, '10', 0);
    return bcdiv($tmp, bcpow('10', (string) $decimals), $decimals);
}

function verifyPaymentTolerance(string $checkout, string $paid, string $tolerance): bool
{
    $checkout = money_round($checkout);
    $paid = money_round($paid);
    $tolerance = money_round($tolerance);

    if (bccomp($checkout, "0", 8) <= 0 || bccomp($paid, "0", 8) <= 0) {
        return false;
    }

    // allowed range: [checkout - tolerance, checkout + tolerance]
    $minAllowed = money_sub($checkout, $tolerance);
    if (bccomp($minAllowed, "0", 8) < 0) {
        $minAllowed = "0";
    }
    $maxAllowed = money_add($checkout, $tolerance);

    return (
        bccomp($paid, $minAllowed, 8) >= 0 &&
        bccomp($paid, $maxAllowed, 8) <= 0
    );
}

/**
 * Reconcile any pending transactions against approved SMS records.
 * Can be invoked by cron or immediately upon incoming SMS ingestion.
 */
function reconcilePendingTransactions(): array
{
    global $db_prefix;

    if (empty($db_prefix)) {
        return [];
    }

    $response_pending = json_decode(getData($db_prefix.'transaction', 'WHERE status = "pending" AND sender_key NOT IN ("--", "") AND trx_id NOT IN ("--", "") ORDER BY id DESC'), true);
    if (empty($response_pending['status']) || empty($response_pending['response'])) {
        return [];
    }

    $all_transactions = [];
    $webhook_jobs = [];

    foreach ($response_pending['response'] as $row) {
        $trx_id = trim((string)($row['trx_id'] ?? ''));
        $sender_key = trim((string)($row['sender_key'] ?? ''));
        if ($trx_id === '' || $trx_id === '--' || $sender_key === '' || $sender_key === '--') {
            continue;
        }

        $sender_type = trim((string)($row['sender_type'] ?? ''));

        // First attempt: match with sender_type if available
        $response_sms = null;
        if ($sender_type !== '' && $sender_type !== '--') {
            $params = [ ':sender_key' => $sender_key, ':type' => $sender_type, ':trx_id' => $trx_id, ':status' => 'approved' ];
            $response_sms = json_decode(getData($db_prefix.'sms_data', 'WHERE sender_key = :sender_key AND type = :type AND trx_id = :trx_id AND status = :status', '* FROM', $params), true);
        }

        // Fallback: match by sender_key and trx_id regardless of sender_type (handles cases where sender_type was not stored)
        if (empty($response_sms['status']) || empty($response_sms['response'])) {
            $params = [ ':sender_key' => $sender_key, ':trx_id' => $trx_id, ':status' => 'approved' ];
            $response_sms = json_decode(getData($db_prefix.'sms_data', 'WHERE sender_key = :sender_key AND trx_id = :trx_id AND status = :status', '* FROM', $params), true);
        }

        if (!empty($response_sms['status']) && !empty($response_sms['response'][0])) {
            $sms = $response_sms['response'][0];

            $response_brand = json_decode(getData($db_prefix.'brands', 'WHERE brand_id = "'.escape_string((string)$row['brand_id']).'"'), true);
            if (!empty($response_brand['status']) && !empty($response_brand['response'][0])) {
                $brand = $response_brand['response'][0];

                if (verifyPaymentTolerance((string)$row['local_net_amount'], (string)$sms['amount'], (string)$brand['payment_tolerance'])) {
                    // Settle atomically: lock the row, claim the provider
                    // reference, consume the SMS and complete the payment in one
                    // transaction. Two cron runs, or a manual verify racing the
                    // sweep, could previously both pass the reads above and
                    // credit the same SMS twice.
                    $settlementGateway = ppSettlementGateway(connectDatabase(), $db_prefix, (string)$row['gateway_id'], (string)$row['brand_id']);
                    if (!$settlementGateway) {
                        continue;
                    }

                    $settleChanges = [
                        'status'       => 'completed',
                        'sender'       => $sms['number'],
                        'trx_id'       => $trx_id,
                        'updated_date' => getCurrentDatetime('Y-m-d H:i:s'),
                    ];
                    if (!empty($sms['type']) && (empty($row['sender_type']) || $row['sender_type'] === '--')) {
                        $settleChanges['sender_type'] = $sms['type'];
                    }

                    if (!ppCommitPayment($row, $settlementGateway, $settleChanges, ['pending'], $sms)) {
                        continue;
                    }

                    // Build notification payload
                    $metadata = json_decode((string)$row['metadata'], true) ?: [];
                    $response_gateway = json_decode(getData($db_prefix.'gateways', 'WHERE brand_id = "'.escape_string((string)$brand['brand_id']).'" AND gateway_id = "'.escape_string((string)$row['gateway_id']).'"'), true);
                    $gateway = $response_gateway['response'][0]['display'] ?? ($response_gateway['response'][0]['name'] ?? '');
                    $customer_info = json_decode((string)$row['customer_info'], true) ?: [];
                    $net = money_sub(money_add((string)$row['amount'], (string)$row['processing_fee']), (string)$row['discount_amount']);
                    $timezone = ($brand['timezone'] === '--' || empty($brand['timezone'])) ? 'Asia/Dhaka' : $brand['timezone'];

                    // Manual MFS and bank payments settle here rather than through
                    // pp_set_transaction_status(), so they need their own hook.
                    if (function_exists('addNotification')) {
                        addNotification("Payment Successful", money_round($net) . " " . ($row['currency'] ?? '') . " | " . ($gateway !== '' ? $gateway : 'Gateway') . " | " . ($row['ref'] ?? ''), "success", [
                            'brand_id' => $brand['brand_id'],
                            'category' => 'payments',
                            'tx_ref'   => $row['ref'] ?? '',
                        ]);
                    }

                    $row['status'] = 'completed';
                    $payload = buildTransactionPayload($row, $customer_info, $gateway, (string)$sms['number'], $net, $metadata, (string)$timezone);
                    $all_transactions[] = $payload;

                    if (!empty($row['webhook_url']) && $row['webhook_url'] !== '--') {
                        $webhook_jobs[] = [
                            'id'       => rand(),
                            'ref'      => $row['ref'],
                            'brand_id' => $row['brand_id'],
                            'url'      => $row['webhook_url'],
                            'payload'  => $payload,
                        ];
                    }
                }
            }
        }
    }

    if (!empty($all_transactions)) {
        do_action('transactions.updated', $all_transactions);
    }

    if (!empty($webhook_jobs)) {
        $results = sendIPNMulti($webhook_jobs);
        foreach ($webhook_jobs as $job) {
            $code = $results[$job['id']] ?? 0;
            $status = ($code === 200) ? 'completed' : 'pending';
            if ($status !== 'completed') {
                $payloadJson = json_encode($job['payload'], JSON_UNESCAPED_UNICODE);
                $columns = ['ref', 'brand_id', 'payload', 'url', 'created_date', 'updated_date'];
                $values = [$job['ref'], $job['brand_id'], $payloadJson, $job['url'], getCurrentDatetime('Y-m-d H:i:s'), getCurrentDatetime('Y-m-d H:i:s')];
                insertData($db_prefix.'webhook_log', $columns, $values);
            }
        }
    }

    return $all_transactions;
}

function dateformat($date, $format = 'd/m/Y')
{
    $d = DateTime::createFromFormat($format, $date);

    return $d && $d->format($format) === $date;
}

function convertUTCtoUserTZ($utc_time, $user_tz = 'UTC', $format = 'Y-m-d H:i:s')
{
    $dt = new DateTime($utc_time, new DateTimeZone('UTC'));
    $dt->setTimezone(new DateTimeZone($user_tz));
    return $dt->format($format);
}

function isExpired($expires_at)
{
    if (empty($expires_at) || $expires_at === '--') {
        return false;
    }

    $timestamp = strtotime($expires_at);

    if ($timestamp === false) {
        return true;
    }

    if (preg_match('/^\d{1,4}[-\/]\d{1,2}[-\/]\d{1,4}$/', $expires_at)) {
        $timestamp = strtotime(date('Y-m-d 23:59:59', $timestamp));
    }

    return time() > $timestamp;
}

function getParam(array $params, string $key): ?string
{
    if (!isset($params[$key]) || !is_string($params[$key])) {
        return null;
    }

    $value = trim($params[$key]);
    if ($value === '')
        return null;

    if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $value)) {
        return null;
    }

    return escape_string($value);
}

function getDomainValue($input)
{
    $input = trim($input);

    if ($input === '') {
        return false;
    }

    if (!preg_match('#^https?://#i', $input)) {
        $input = 'http://' . $input;
    }

    $host = parse_url($input, PHP_URL_HOST);
    if (!$host) {
        return false;
    }

    if (!preg_match('/^(?!-)(?:[a-z0-9-]{1,63}\.)+[a-z]{2,}$/i', $host)) {
        return false;
    }

    return strtolower($host);
}

/**
 * Text direction for the checkout language. Arabic and Urdu read right to left,
 * and the theme templates put this straight into the <html dir> attribute.
 */
function pp_lang_dir(?string $lang = null): string
{
    $code = strtolower(trim((string) ($lang ?: ($_SESSION['ui_language'] ?? $_COOKIE['pp_ui_lang'] ?? 'en'))));

    return in_array($code, ['ar', 'ur', 'fa', 'he'], true) ? 'rtl' : 'ltr';
}

/**
 * Read the stored option values for one gateway. Fields marked multiple have
 * their value JSON-encoded in the table, so they are decoded back to arrays.
 */
function pp_get_gateway_options($gateway_id = '', $brand_id = '')
{
    global $db_prefix;

    $options = [];

    if ($gateway_id === '' || $brand_id === '') {
        return $options;
    }

    $params = [':gateway_id' => $gateway_id, ':brand_id' => $brand_id];
    $response = json_decode(getData($db_prefix . 'gateways_parameter', 'WHERE gateway_id = :gateway_id AND brand_id = :brand_id', '* FROM', $params), true);

    if (($response['status'] ?? false) == true) {
        foreach ($response['response'] as $field) {
            $value = $field['value'];

            if (!empty($field['multiple']) && !empty($value)) {
                $value = is_array($value) ? $value : json_decode($value, true);
            }

            $options[$field['option_name']] = $value;
        }
    }

    return $options;
}

/**
 * Refund a bKash tokenized payment through the gateway module. Returns the
 * module's result array: status true with the refund data, or false with a
 * message explaining why the refund was not confirmed.
 */
function pp_bkash_tokenized_refund($transaction = [], $refund = [])
{
    $gateway_id = $transaction['gateway_id'] ?? '';
    $brand_id = $transaction['brand_id'] ?? '';

    if ($gateway_id === '' || $brand_id === '') {
        return [
            'status' => false,
            'message' => 'Gateway or brand not found.',
        ];
    }

    $options = $refund['options'] ?? pp_get_gateway_options($gateway_id, $brand_id);

    if (empty($options)) {
        return [
            'status' => false,
            'message' => 'bKash configuration is missing.',
        ];
    }

    if (isset($options['auto_refund']) && $options['auto_refund'] === 'off') {
        return [
            'status' => false,
            'message' => 'Auto refund is disabled for this gateway.',
        ];
    }

    $gateway_path = __DIR__ . '/../pp-modules/pp-gateways/bkash-api-tokenized/class.php';
    if (!file_exists($gateway_path)) {
        return [
            'status' => false,
            'message' => 'bKash gateway not installed.',
        ];
    }

    require_once $gateway_path;

    if (!class_exists('BkashApiTokenizedGateway')) {
        return [
            'status' => false,
            'message' => 'bKash gateway class not found.',
        ];
    }

    $gateway = new BkashApiTokenizedGateway();

    if (!method_exists($gateway, 'refund')) {
        return [
            'status' => false,
            'message' => 'Refund not supported by this gateway.',
        ];
    }

    return $gateway->refund([
        'transaction' => $transaction,
        'options' => $options,
        'refund' => $refund,
    ]);
}

/**
 * Validate a merchant-supplied invoice background image before it reaches a
 * style attribute. Rejects anything that could break out of the url() token or
 * carry markup, rather than escaping it at the point of use.
 */
function ppSafeInvoiceBackground(mixed $url): string
{
    if (!is_string($url)
        || !preg_match('~\A(?:https://[^/]+/|/(?!/))[^\s<>"\'\\\\();]+\z~i', $url)
        || strpbrk($url, "\"'\\();<>") !== false) {
        return '';
    }

    return $url;
}

function sendIPN(string $url, array $payload): int
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);

    $safeOptions = ppPublicCurlOptions($url);

    if ($safeOptions === null) {
        error_log('Webhook not sent: target failed outbound policy: ' . preg_replace('/[\x00-\x1f]/', '', substr((string) $url, 0, 200)));
        return 0;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, $safeOptions + [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Connection: close'
        ],
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_HEADER => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_FORBID_REUSE => true,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_WRITEFUNCTION => function ($ch, $data) {
            return strlen($data); },
    ]);

    $result = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($result === false) {
        $httpCode = 0;
    }

    curl_close($ch);

    ppLogWebhookFailure($url, (int) $httpCode);

    return $httpCode;
}

function sendIPNMulti(array $jobs): array
{
    $mh = curl_multi_init();
    $handles = [];
    $results = [];

    foreach ($jobs as $job) {
        $json = json_encode($job['payload'], JSON_UNESCAPED_UNICODE);

        $safeOptions = ppPublicCurlOptions($job['url']);

        if ($safeOptions === null) {
            error_log('Webhook not sent: target failed outbound policy: ' . preg_replace('/[\x00-\x1f]/', '', substr((string) $job['url'], 0, 200)));
            $results[$job['id']] = 0;
            continue;
        }

        $ch = curl_init($job['url']);
        curl_setopt_array($ch, $safeOptions + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Connection: close'
            ],
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => fn($ch, $data) => strlen($data),
        ]);

        curl_multi_add_handle($mh, $ch);
        $handles[(int) $ch] = [
            'handle' => $ch,
            'id' => $job['id'],
            'url' => (string) $job['url']
        ];
    }

    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh);
    } while ($running > 0);

    foreach ($handles as $item) {
        $ch = $item['handle'];
        $id = $item['id'];

        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($code === 0) {
            $code = 0;
        }

        $results[$id] = $code;

        ppLogWebhookFailure($item['url'], (int) $code);

        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }

    curl_multi_close($mh);

    return $results;
}

function senderWhitelist(?string $sender = null, ?string $providerKey = null, string $mode = 'provider', ?string $providerName = null)
{
    $providers = [
        'bkash' => [
            'name' => 'bKash',
            'currency' => 'BDT',
            'balance_verify' => 'true',
            'senders' => ['bkash'],
        ],
        'nagad' => [
            'name' => 'NAGAD',
            'currency' => 'BDT',
            'balance_verify' => 'true',
            'senders' => ['nagad', 'NAGAD'],
        ],
        'rocket' => [
            'name' => 'Rocket',
            'currency' => 'BDT',
            'balance_verify' => 'true',
            'senders' => ['16216'],
        ],
        'upay' => [
            'name' => 'Upay',
            'currency' => 'BDT',
            'balance_verify' => 'true',
            'senders' => ['upay'],
        ],
        'tap' => [
            'name' => 'Tap',
            'currency' => 'USD',
            'balance_verify' => 'true',
            'senders' => ['tap.'],
        ],
        'cellfin' => [
            'name' => 'Cellfin',
            'currency' => 'BDT',
            'balance_verify' => 'false',
            'senders' => ['ibbl .'],
        ],
        'okwallet' => [
            'name' => 'Ok Wallet',
            'currency' => 'BDT',
            'balance_verify' => 'true',
            'senders' => ['01847-348685'],
        ],
        'mcash' => [
            'name' => 'mCash',
            'currency' => 'BDT',
            'balance_verify' => 'true',
            'senders' => ['16259'],
        ],
        'pathaopay' => [
            'name' => 'Pathao Pay',
            'currency' => 'BDT',
            'balance_verify' => 'true',
            'senders' => ['pathaopay'],
        ],
        'telecash' => [
            'name' => 'TeleCash',
            'currency' => 'BDT',
            'balance_verify' => 'true',
            'senders' => ['telecash'],
        ],
        'ipay' => [
            'name' => 'Ipay',
            'currency' => 'BDT',
            'balance_verify' => 'true',
            'senders' => ['09638-900800'],
        ],
        // Bank senders. Without these the admin SMS form cannot create a bank
        // record at all (its Payment Method list is built from this array), so
        // a bank payment could never be matched to its SMS.
        'city_bank' => [
            'name' => 'City Bank',
            'currency' => 'BDT',
            'balance_verify' => 'false',
            'senders' => ['CITY BANK', 'CITYBANK'],
        ],
        'brac_bank' => [
            'name' => 'BRAC Bank',
            'currency' => 'BDT',
            'balance_verify' => 'false',
            'senders' => ['BRACBANK', 'BRAC BANK'],
        ],
        'dbbl_bank' => [
            'name' => 'Dutch-Bangla Bank',
            'currency' => 'BDT',
            'balance_verify' => 'false',
            'senders' => [],
        ],
        'dhaka_bank' => [
            'name' => 'Dhaka Bank',
            'currency' => 'BDT',
            'balance_verify' => 'false',
            'senders' => ['DHAKA BANK'],
        ],
        'bank_asia' => [
            'name' => 'Bank Asia',
            'currency' => 'BDT',
            'balance_verify' => 'false',
            'senders' => ['BANK ASIA'],
        ],
        'ab_bank' => [
            'name' => 'AB Bank',
            'currency' => 'BDT',
            'balance_verify' => 'false',
            'senders' => ['AB BANK', 'AB BANK PLC', 'ABBANK'],
        ],
        'eastern_bank' => [
            'name' => 'Eastern Bank',
            'currency' => 'BDT',
            'balance_verify' => 'false',
            'senders' => ['EBL', 'Eastern Bank'],
        ],
        'ucb_bank' => [
            'name' => 'UCB Bank',
            'currency' => 'BDT',
            'balance_verify' => 'false',
            'senders' => ['UCB', 'UCBL'],
        ],
        'janata_bank' => [
            'name' => 'Janata Bank',
            'currency' => 'BDT',
            'balance_verify' => 'false',
            'senders' => ['JANATA BANK', 'JANATABANK', 'JBPLC'],
        ],
        'prime_bank' => [
            'name' => 'Prime Bank',
            'currency' => 'BDT',
            'balance_verify' => 'false',
            'senders' => ['PRIME BANK', 'PRIMEBANK', 'Prime Bank', 'PrimeBank'],
        ],
    ];

    if ($mode === 'senders') {
        $allSenders = [];
        foreach ($providers as $provider) {
            $allSenders = array_merge($allSenders, $provider['senders']);
        }
        $allSenders = array_values(array_unique($allSenders));
        return $allSenders;
    }

    if ($sender !== null) {
        $sender = strtolower(trim($sender));
        foreach ($providers as $key => $provider) {
            foreach ($provider['senders'] as $s) {
                if (strtolower($s) === $sender) {
                    return [
                        'provider_key' => $key,
                        'name' => $provider['name'],
                        'currency' => $provider['currency'],
                        'balance_verify' => $provider['balance_verify'],
                        'sender' => $sender,
                    ];
                }
            }
        }
        return false;
    }

    if ($providerKey !== null) {
        return $providers[$providerKey] ?? false;
    }

    if ($providerName !== null) {
        $providerName = strtolower(trim($providerName));
        foreach ($providers as $key => $provider) {
            if (strtolower($provider['name']) === $providerName) {
                return [
                    'provider_key' => $key,
                    'name' => $provider['name'],
                    'currency' => $provider['currency'],
                    'balance_verify' => $provider['balance_verify'],
                    'senders' => $provider['senders'],
                ];
            }
        }
        return false;
    }

    return $providers;
}


function MFSMessageVerified(string $mfs, string $message)
{
    $message = trim(preg_replace('/\s+/', ' ', $message));

    $formats = [
        'bkash' => [
            // 🔹 PERSONAL (Most specific first)
            [
                'type' => 'Personal',
                'priority' => 100,
                'pattern' => '/You have received Tk ([\d,.]+) from (\d+)\.(?:\s*Ref[:\-]?\s*(\S+))? Fee Tk ([\d,.]+)\. Balance Tk ([\d,.]+)\. TrxID ([A-Z0-9]+) at ([\d\/:\s]+)/i',
                'map' => ['amount', 'sender', 'ref', 'fee', 'balance', 'trxid', 'datetime']
            ],
            [
                'type' => 'Personal',
                'priority' => 90,
                'pattern' => '/Cash In Tk ([\d,.]+) from (\d+) successful\. Fee Tk ([\d,.]+)\. Balance Tk ([\d,.]+)\. TrxID ([A-Z0-9]+) at ([\d\/:\s]+)/i',
                'map' => ['amount', 'sender', 'fee', 'balance', 'trxid', 'datetime']
            ],
            [
                'type' => 'Merchant',
                'priority' => 80,
                'pattern' => '/You have received payment Tk ([\d,.]+) from (\d+)\.(?:\s*Ref[:\-]?\s*(\S+))? Fee Tk ([\d,.]+)\. Balance Tk ([\d,.]+)\. TrxID ([A-Z0-9]+) at ([\d\/:\s]+)/i',
                'map' => ['amount', 'sender', 'ref', 'fee', 'balance', 'trxid', 'datetime']
            ],

            /*
            // 🔹 AGENT
            [
                'type'     => 'Agent',
                'priority' => 60,
                'pattern'  => '/Cash In Tk ([\d,.]+) from (\d+) successful\. Balance Tk ([\d,.]+)\. TrxID ([A-Z0-9]+)/i',
                'map'      => ['amount', 'sender', 'balance', 'trxid']
            ],*/
        ],
        'nagad' => [
            // 🔹 PERSONAL (Most specific first)
            [
                'type' => 'Personal',
                'priority' => 100,
                'pattern' => '/Money Received\. Amount: Tk ([\d,.]+) Sender: (\d+)(?:\s*Ref[:\-]?\s*(\S+))? TxnID: ([A-Z0-9]+) Balance: Tk ([\d,.]+) ([\d\/:\s]+)/i',
                'map' => ['amount', 'sender', 'ref', 'trxid', 'balance', 'datetime']
            ],
            [
                'type' => 'Personal',
                'priority' => 90,
                'pattern' => '/Cash In Received\. Amount: Tk ([\d,.]+) Uddokta: (\d+) TxnID: ([A-Z0-9]+) Balance: ([\d,.]+) ([\d\/:\s]+)/i',
                'map' => ['amount', 'sender', 'trxid', 'balance', 'datetime']
            ],

            /*
            [
                'type'     => 'Merchant',
                'priority' => 70,
                'pattern'  => '/received a payment of Tk ([\d,.]+) from (\d+)\. TrxID ([A-Z0-9]+) at ([\d\/:\s]+)/i',
                'map'      => ['amount', 'sender', 'trxid', 'datetime']
            ],

            // 🔹 AGENT
            [
                'type'     => 'Agent',
                'priority' => 60,
                'pattern'  => '/Cash In Tk ([\d,.]+) from (\d+) successful\. Balance Tk ([\d,.]+)\. TrxID ([A-Z0-9]+)/i',
                'map'      => ['amount', 'sender', 'balance', 'trxid']
            ],*/
        ],
        'rocket' => [
            // 🔹 PERSONAL (Most specific first)
            [
                'type' => 'Personal',
                'priority' => 100,
                'pattern' => '/Tk([\d,.]+) received from A\/C:([*\d]+) Fee:Tk([\d,.]+)\, Your A\/C Balance: Tk([\d,.]+) TxnId:([A-Z0-9]+)(?: Date:([\w\-:\s]+))?/i',
                'map' => ['amount', 'sender', 'fee', 'balance', 'trxid', 'datetime']
            ],

            /*
            [
                'type'     => 'Merchant',
                'priority' => 70,
                'pattern'  => '/received a payment of Tk ([\d,.]+) from (\d+)\. TrxID ([A-Z0-9]+) at ([\d\/:\s]+)/i',
                'map'      => ['amount', 'sender', 'trxid', 'datetime']
            ],

            // 🔹 AGENT
            [
                'type'     => 'Agent',
                'priority' => 60,
                'pattern'  => '/Cash In Tk ([\d,.]+) from (\d+) successful\. Balance Tk ([\d,.]+)\. TrxID ([A-Z0-9]+)/i',
                'map'      => ['amount', 'sender', 'balance', 'trxid']
            ],*/
        ],
        'upay' => [
            // 🔹 PERSONAL (Most specific first)
            [
                'type' => 'Personal',
                'priority' => 100,
                'pattern' => '/Tk\. ([\d,.]+) has been received from (\d+)\.(?:\s*Ref[:\-]?\s*(\S+))? Balance Tk\. ([\d,.]+)\. TrxID ([A-Z0-9]+) at ([\d\/:\s]+)\./i',
                'map' => ['amount', 'sender', 'ref', 'balance', 'trxid', 'datetime']
            ],

            /*
            [
                'type'     => 'Merchant',
                'priority' => 70,
                'pattern'  => '/received a payment of Tk ([\d,.]+) from (\d+)\. TrxID ([A-Z0-9]+) at ([\d\/:\s]+)/i',
                'map'      => ['amount', 'sender', 'trxid', 'datetime']
            ],

            // 🔹 AGENT
            [
                'type'     => 'Agent',
                'priority' => 60,
                'pattern'  => '/Cash In Tk ([\d,.]+) from (\d+) successful\. Balance Tk ([\d,.]+)\. TrxID ([A-Z0-9]+)/i',
                'map'      => ['amount', 'sender', 'balance', 'trxid']
            ],*/
        ],
        'tap' => [
            // 🔹 PERSONAL (Most specific first)
            [
                'type' => 'Personal',
                'priority' => 100,
                'pattern' => '/Received Tk ([\d,.]+) from (\d+)\. Balance Tk\. ([\d,.]+)\. TxID: ([A-Z0-9]+)\./i',
                'map' => ['amount', 'sender', 'balance', 'trxid']
            ],

            /*
            [
                'type'     => 'Merchant',
                'priority' => 70,
                'pattern'  => '/received a payment of Tk ([\d,.]+) from (\d+)\. TrxID ([A-Z0-9]+) at ([\d\/:\s]+)/i',
                'map'      => ['amount', 'sender', 'trxid', 'datetime']
            ],

            // 🔹 AGENT
            [
                'type'     => 'Agent',
                'priority' => 60,
                'pattern'  => '/Cash In Tk ([\d,.]+) from (\d+) successful\. Balance Tk ([\d,.]+)\. TrxID ([A-Z0-9]+)/i',
                'map'      => ['amount', 'sender', 'balance', 'trxid']
            ],*/
        ],
        'cellfin' => [
            // 🔹 PERSONAL (Most specific first)
            [
                'type' => 'Personal',
                'priority' => 100,
                'pattern' => '/Islami Bank CellFin Received ([\d,.]+) Tk From CellFin: (\d+) To CellFin: (\d+) TrxId: ([A-Z0-9]+)/i',
                'map' => ['amount', 'sender', 'receiver', 'trxid']
            ],

            /*
            [
                'type'     => 'Merchant',
                'priority' => 70,
                'pattern'  => '/received a payment of Tk ([\d,.]+) from (\d+)\. TrxID ([A-Z0-9]+) at ([\d\/:\s]+)/i',
                'map'      => ['amount', 'sender', 'trxid', 'datetime']
            ],

            // 🔹 AGENT
            [
                'type'     => 'Agent',
                'priority' => 60,
                'pattern'  => '/Cash In Tk ([\d,.]+) from (\d+) successful\. Balance Tk ([\d,.]+)\. TrxID ([A-Z0-9]+)/i',
                'map'      => ['amount', 'sender', 'balance', 'trxid']
            ],*/
        ],
        'okwallet' => [
            // 🔹 PERSONAL (Most specific first)
            [
                'type' => 'Personal',
                'priority' => 100,
                'pattern' => '/\(OK Wallet\) Successfully received Tk ([\d,.]+) from A\/C (\d+)\.(?:\s*Ref[:\-]?\s*(\S+))? Balance Tk ([\d,.]+)\. TrxID ([A-Z0-9]+)/i',
                'map' => ['amount', 'sender', 'ref', 'balance', 'trxid']
            ],

            /*
            [
                'type'     => 'Merchant',
                'priority' => 70,
                'pattern'  => '/received a payment of Tk ([\d,.]+) from (\d+)\. TrxID ([A-Z0-9]+) at ([\d\/:\s]+)/i',
                'map'      => ['amount', 'sender', 'trxid', 'datetime']
            ],

            // 🔹 AGENT
            [
                'type'     => 'Agent',
                'priority' => 60,
                'pattern'  => '/Cash In Tk ([\d,.]+) from (\d+) successful\. Balance Tk ([\d,.]+)\. TrxID ([A-Z0-9]+)/i',
                'map'      => ['amount', 'sender', 'balance', 'trxid']
            ],*/
        ],
        'mcash' => [
            // 🔹 PERSONAL (Most specific first)
            [
                'type' => 'Personal',
                'priority' => 100,
                'pattern' => '/IBBL mCash You have received Tk: ([\d,.]+) From: (\d+)(?:\s*Reference:\s*(\S*))? Balance Tk: ([\d,.]+) TrxID: ([A-Z0-9]+)/i',
                'map' => ['amount', 'sender', 'ref', 'balance', 'trxid']
            ],

            /*
            [
                'type'     => 'Merchant',
                'priority' => 70,
                'pattern'  => '/received a payment of Tk ([\d,.]+) from (\d+)\. TrxID ([A-Z0-9]+) at ([\d\/:\s]+)/i',
                'map'      => ['amount', 'sender', 'trxid', 'datetime']
            ],

            // 🔹 AGENT
            [
                'type'     => 'Agent',
                'priority' => 60,
                'pattern'  => '/Cash In Tk ([\d,.]+) from (\d+) successful\. Balance Tk ([\d,.]+)\. TrxID ([A-Z0-9]+)/i',
                'map'      => ['amount', 'sender', 'balance', 'trxid']
            ],*/
        ],
        'pathaopay' => [
            // 🔹 PERSONAL (Most specific first)
            [
                'type' => 'Personal',
                'priority' => 100,
                'pattern' => '/You have received BDT ([\d,.]+) from (\+?\d+)\. Balance BDT ([\d,.]+) TrxID ([A-Z0-9]+)/i',
                'map' => ['amount', 'sender', 'balance', 'trxid']
            ],

            /*
            [
                'type'     => 'Merchant',
                'priority' => 70,
                'pattern'  => '/received a payment of Tk ([\d,.]+) from (\d+)\. TrxID ([A-Z0-9]+) at ([\d\/:\s]+)/i',
                'map'      => ['amount', 'sender', 'trxid', 'datetime']
            ],

            // 🔹 AGENT
            [
                'type'     => 'Agent',
                'priority' => 60,
                'pattern'  => '/Cash In Tk ([\d,.]+) from (\d+) successful\. Balance Tk ([\d,.]+)\. TrxID ([A-Z0-9]+)/i',
                'map'      => ['amount', 'sender', 'balance', 'trxid']
            ],*/
        ],




    ];

    if (!isset($formats[strtolower($mfs)])) {
        return false;
    }

    // 🔥 Sort by priority (DESC)
    usort($formats[strtolower($mfs)], fn($a, $b) => $b['priority'] <=> $a['priority']);

    foreach ($formats[strtolower($mfs)] as $format) {
        if (preg_match($format['pattern'], $message, $matches)) {

            $data = [
                'mfs' => strtolower($mfs),
                'type' => $format['type'],
                'raw' => $message,
            ];

            // Map values safely
            foreach ($format['map'] as $i => $key) {
                $data[$key] = $matches[$i + 1] ?? null;
            }

            // Normalize numbers
            foreach (['amount', 'balance', 'fee'] as $field) {
                if (isset($data[$field]) && $data[$field] !== null) {
                    $data[$field] = str_replace(',', '', $data[$field]);
                }
            }

            return $data;
        }
    }

    return false;
}

function reconcileByLongestChain($device_id, $sender_key, $type)
{
    global $db_prefix;

    $resBalance = json_decode(getData($db_prefix . 'balance_verification', 'WHERE device_id="' . $device_id . '" AND sender_key="' . $sender_key . '" AND type="' . $type . '"'), true);

    $canonicalBalanceInt = 0;

    if (!empty($resBalance['response'][0]['current_balance'])) {
        $canonicalBalanceInt = moneyToInt($resBalance['response'][0]['current_balance']);
    }

    $res = json_decode(getData($db_prefix . 'sms_data', 'WHERE device_id="' . $device_id . '" AND sender_key="' . $sender_key . '" AND type="' . $type . '" AND status IN ("approved","awaiting-review") AND source IN ("app") ORDER BY id ASC'), true);

    $smsList = $res['response'] ?? [];
    if (count($smsList) < 1)
        return;

    foreach ($smsList as &$s) {
        $amountInt = moneyToInt($s['amount'] ?? "0");
        $balanceInt = moneyToInt($s['balance'] ?? "0");

        if ($amountInt <= 0 || $balanceInt <= 0)
            continue;

        $s['amount_int'] = $amountInt;
        $s['balance_int'] = $balanceInt;

        $s['prev'] = $balanceInt - $amountInt;
        $s['bal'] = $balanceInt;
    }
    unset($s);

    $next = [];

    foreach ($smsList as $s) {
        if (!isset($s['prev']))
            continue;
        $next[$s['prev']][] = $s;
    }

    $bestChain = [];
    $queue = [$canonicalBalanceInt];

    while (!empty($queue)) {

        $current = array_shift($queue);

        if (!isset($next[$current]))
            continue;

        foreach ($next[$current] as $sms) {
            $chain = [];
            $tempCurrent = $current;
            $tempNext = $next;

            while (isset($tempNext[$tempCurrent]) && count($tempNext[$tempCurrent]) > 0) {

                $smsInChain = array_shift($tempNext[$tempCurrent]);

                $chain[] = $smsInChain;
                $tempCurrent = $smsInChain['bal'];
            }

            if (count($chain) > count($bestChain)) {
                $bestChain = $chain;
            }
        }
    }

    if (count($bestChain) < 1)
        return;

    $idsToApprove = array_column($bestChain, 'id');

    if (!empty($idsToApprove)) {

        updateData($db_prefix . 'sms_data', ['status', 'reason', 'updated_date'], ['approved', '--', getCurrentDatetime('Y-m-d H:i:s')], 'id IN (' . implode(',', $idsToApprove) . ')');
    }

    $last = end($bestChain);
    $finalBalanceInt = $last['bal'];

    $finalBalance = intToMoney($finalBalanceInt, 2);

    updateData($db_prefix . 'balance_verification', ['current_balance', 'updated_date'], [$finalBalance, getCurrentDatetime('Y-m-d H:i:s')], 'device_id="' . $device_id . '" AND sender_key="' . $sender_key . '" AND type="' . $type . '"');
}

function permissionSchema()
{
    $permissionSchema = [
        'resources' => [
            'customers' => [
                'create' => true,
                'edit' => true,
                'delete' => true
            ],
            'transaction' => [
                'edit' => true,
                'delete' => true,
                'approve' => true,
                'cancel' => true,
                'refund' => true,
                'send_ipn' => true
            ],
            'invoice' => [
                'create' => true,
                'edit' => true,
                'delete' => true
            ],
            'payment_link' => [
                'create' => true,
                'edit' => true,
                'delete' => true
            ],
            'gateways' => [
                'create' => true,
                'edit' => true,
                'delete' => true
            ],
            'addons' => [
                'create' => true,
                'edit' => true,
                'delete' => true
            ],
            'brand_settings' => [
                'view' => true,
                'edit' => true
            ],
            'api_settings' => [
                'view' => true,
                'create' => true,
                'edit' => true,
                'delete' => true
            ],
            'theme_settings' => [
                'view' => true,
                'edit' => true
            ],
            'faq_settings' => [
                'view' => true,
                'create' => true,
                'edit' => true,
                'delete' => true
            ],
            'currency_settings' => [
                'view' => true,
                'sync_rate' => true,
                'import' => true,
                'edit' => true
            ],
            'sms_data' => [
                'create' => true,
                'edit' => true,
                'delete' => true
            ],
            'device' => [
                'connect' => true,
                'delete' => true,
                'balance_verification_for' => true
            ],
            'brands' => [
                'create' => true,
                'edit' => true,
                'delete' => true
            ],
            'staff' => [
                'create' => true,
                'edit' => true,
                'delete' => true,
                'assign_brand_to' => true,
                'edit_permission' => true,
                'view_permission_list' => true,
                'delete_permission_of' => true
            ],
            'domains' => [
                'whitelist' => true,
                'edit' => true,
                'delete' => true
            ],
            'system_settings' => [
                'manage_general' => true,
                'manage_cron' => true,
                'manage_update' => true,
                'manage_import' => true,
                'manage_backup' => true,
                'manage_notification' => true
            ],
        ],
        'pages' => [
            'dashboard' => true,
            'reports' => true,
            'customers' => true,
            'transaction' => true,
            'invoice' => true,
            'payment_link' => true,
            'gateways' => true,
            'addons' => true,
            'brand_settings' => true,
            'sms_data' => true,
            'device' => true,
            'brands' => true,
            'staff_management' => true,
            'domains' => true,
            'system_settings' => true,
        ]
    ];

    return $permissionSchema ?? [];
}

function countPermissions($tabKey, $tabData)
{
    $count = 0;

    if ($tabKey === 'resources') {
        foreach ($tabData as $module => $actions) {
            $count += count($actions);
        }
    }

    if ($tabKey === 'pages') {
        $count = count($tabData);
    }

    return $count;
}
function hasPermission($permissions, $module, $action = 'view', $adminType = 'staff')
{
    if ($adminType === 'admin') {
        return true;
    }

    return isset($permissions['resources'][$module][$action])
        && $permissions['resources'][$module][$action] === true;
}

function canAccessPage($permissions, $page, $adminType = 'staff')
{
    if ($adminType === 'admin') {
        return true;
    }

    return !empty($permissions['pages'][$page]);
}

function get_env($option_name, $brand_id = 'both')
{
    global $db_prefix;

    $option_name = (string) $option_name;
    $brand_id = (string) $brand_id;

    $params = [':brand_id' => $brand_id, ':option_name' => $option_name];

    $response_env = json_decode(getData($db_prefix . 'env', 'WHERE brand_id = :brand_id AND option_name = :option_name', '* FROM', $params), true);
    if ($response_env['status'] == true) {
        $value = $response_env['response'][0]['value'];

        if ($value == '--') {
            $value = '';
        }
    } else {
        $columns = ['brand_id', 'option_name', 'value', 'created_date', 'updated_date'];
        $values = [$brand_id, $option_name, '--', getCurrentDatetime('Y-m-d H:i:s'), getCurrentDatetime('Y-m-d H:i:s')];

        insertData($db_prefix . 'env', $columns, $values);

        $value = '';
    }

    return $value;
}

function set_env($option_name, $value, $brand_id = 'both')
{
    global $db_prefix;

    $option_name = (string) $option_name;
    $value = (string) $value;
    $brand_id = (string) $brand_id;

    $params = [':brand_id' => $brand_id, ':option_name' => $option_name];

    $response_env = json_decode(getData($db_prefix . 'env', 'WHERE brand_id = :brand_id AND option_name = :option_name', '* FROM', $params), true);
    if ($response_env['status'] == true) {
        $columns = ['brand_id', 'value', 'updated_date'];
        $values = [$brand_id, $value, getCurrentDatetime('Y-m-d H:i:s')];
        $condition = "id = '" . $response_env['response'][0]['id'] . "'";

        updateData($db_prefix . 'env', $columns, $values, $condition);
    } else {
        $columns = ['brand_id', 'option_name', 'value', 'created_date', 'updated_date'];
        $values = [$brand_id, $option_name, $value, getCurrentDatetime('Y-m-d H:i:s'), getCurrentDatetime('Y-m-d H:i:s')];

        insertData($db_prefix . 'env', $columns, $values);
    }

    return $value;
}

function generateRandomFilename($extension)
{
    $characters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    $randomString = '';
    for ($i = 0; $i < 30; $i++) {
        $randomString .= $characters[rand(0, strlen($characters) - 1)];
    }
    return $randomString . "." . $extension;
}

function uploadImage($file, $max_file_size)
{
    if (!is_dir(__DIR__ . '/../../pp-media/storage')) {
        if (mkdir(__DIR__ . '/../../pp-media/storage', 0755, true)) {
            $upload_directory = __DIR__ . '/../../pp-media/storage/';
        } else {
            return json_encode(['status' => false, 'message' => 'Failed to create folder!']);
        }
    } else {
        $upload_directory = __DIR__ . '/../../pp-media/storage/';
    }

    // ─────────── VALIDATION ───────────
    if (!isset($file) || $file['error'] !== UPLOAD_ERR_OK) {
        return json_encode(['status' => false, 'message' => 'No file uploaded or upload failed.']);
    }

    if ($file['size'] > $max_file_size) {
        return json_encode(['status' => false, 'message' => 'File size exceeds maximum allowed.']);
    }

    $allowed_extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    $file_info = pathinfo($file['name']);
    $file_extension = strtolower($file_info['extension']);

    if (!in_array($file_extension, $allowed_extensions)) {
        return json_encode(['status' => false, 'message' => 'Only JPG, PNG, GIF, and WEBP files are allowed.']);
    }

    // ─────────── FILE NAME ───────────
    $random_filename = generateRandomFilename($file_extension);
    $full_path = $upload_directory . $random_filename;

    // ─────────── TRY IMAGICK ───────────
    try {
        if (!extension_loaded('imagick')) {
            throw new Exception('Imagick extension not installed.');
        }

        $img = new Imagick($file['tmp_name']);

        $hasAlpha = $img->getImageAlphaChannel();

        if ($hasAlpha && Imagick::queryFormats('WEBP')) {
            $img->setImageFormat('webp');
            $img->setOption('webp:lossless', 'true');
            $img->setImageCompressionQuality(85);
            $random_filename = generateRandomFilename('webp');
        } elseif (!$hasAlpha && Imagick::queryFormats('JPEG')) {
            $img->setImageFormat('jpeg');
            $img->setImageCompression(Imagick::COMPRESSION_JPEG);
            $img->setImageCompressionQuality(75);
            $random_filename = generateRandomFilename('jpg');
        } else {
            throw new Exception('Required format not supported by Imagick.');
        }

        $full_path = $upload_directory . $random_filename;

        $img->stripImage();
        $img->writeImage($full_path);
        $img->clear();
        $img->destroy();

        return json_encode(['status' => true, 'file' => $random_filename]);

    } catch (Exception $e) {
        // ───── FALLBACK: MOVE FILE DIRECTLY ─────
        if (move_uploaded_file($file['tmp_name'], $full_path)) {
            return json_encode([
                'status' => true,
                'file' => $random_filename,
                'note' => 'Imagick not used. File uploaded without processing.'
            ]);
        } else {
            return json_encode(['status' => false, 'message' => 'File upload failed without Imagick: ' . $e->getMessage()]);
        }
    }
}

function deleteImage($file)
{
    // Define the local image directory path
    $upload_directory = __DIR__ . '/../../pp-media/storage/'; // Update path if different

    // Sanitize the filename to prevent directory traversal attacks
    $filename = basename($file);
    $full_path = $upload_directory . $filename;

    // Check if the file exists
    if (!file_exists($full_path)) {
        return json_encode(["status" => false, "message" => "File not found."]);
    }

    // Attempt to delete the file
    if (unlink($full_path)) {
        return json_encode(["status" => true, "message" => "File deleted successfully!"]);
    } else {
        return json_encode(["status" => false, "message" => "Error deleting file."]);
    }
}


function deleteFolder($dir)
{
    if (!is_dir($dir))
        return;
    $files = array_diff(scandir($dir), ['.', '..']);
    foreach ($files as $file) {
        $path = "$dir/$file";
        is_dir($path) ? deleteFolder($path) : unlink($path);
    }
    rmdir($dir);
}

function copyFolder($src, $dst)
{
    $dir = opendir($src);
    if (!is_dir($dst) && !mkdir($dst, 0755, true) && !is_dir($dst)) {
        return false;
    }

    while (false !== ($file = readdir($dir))) {
        if (($file != '.') && ($file != '..')) {
            $srcPath = $src . '/' . $file;
            $dstPath = $dst . '/' . $file;

            if (is_dir($srcPath)) {
                copyFolder($srcPath, $dstPath);
            } else {
                copy($srcPath, $dstPath);
            }
        }
    }
    closedir($dir);
}

function zipFolder($source, $zipFile)
{
    $zip = new ZipArchive;
    $zip->open($zipFile, ZipArchive::CREATE);
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source)
    );

    foreach ($files as $file) {
        if (!$file->isDir()) {
            $zip->addFile($file, substr($file, strlen($source) + 1));
        }
    }
    $zip->close();
}

function runSql($file)
{
    $pdo = connectDatabase();

    if (!file_exists($file)) {
        throw new Exception("SQL file not found");
    }

    $sql = file_get_contents($file);

    try {
        $pdo->beginTransaction();

        // Split SQL safely
        $queries = array_filter(array_map('trim', explode(";\n", $sql)));

        foreach ($queries as $query) {
            if ($query !== '') {
                $pdo->exec($query);
            }
        }

        $pdo->commit();
        return true;

    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('Update SQL failed: ' . $e->getMessage());
        throw new Exception('Database update failed');
    }
}

function backupDatabasePDO($backupPath)
{
    $pdo = connectDatabase();
    $pdo->exec("SET NAMES utf8mb4");

    $fh = fopen($backupPath, 'w');

    fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\n\n");

    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);

    foreach ($tables as $table) {

        $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
        fwrite($fh, "DROP TABLE IF EXISTS `$table`;\n$create;\n\n");

        $stmt = $pdo->query("SELECT * FROM `$table`", PDO::FETCH_ASSOC);
        foreach ($stmt as $row) {
            $vals = [];
            foreach ($row as $val) {
                $vals[] = ($val === null) ? "NULL" : $pdo->quote($val);
            }
            fwrite($fh, "INSERT INTO `$table` VALUES (" . implode(',', $vals) . ");\n");
        }

        fwrite($fh, "\n");
    }

    fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
    fclose($fh);
}

function splitSqlQueries($sql)
{
    $queries = [];
    $current = '';
    $len = strlen($sql);
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $inLineComment = false;
    $inBlockComment = false;

    for ($i = 0; $i < $len; $i++) {
        $char = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLineComment) {
            if ($char === "\n") $inLineComment = false;
            continue;
        }

        if ($inBlockComment) {
            if ($char === '*' && $next === '/') { $inBlockComment = false; $i++; }
            continue;
        }

        if (!$inSingle && !$inDouble && !$inBacktick && $char === '-' && $next === '-') {
            $inLineComment = true;
            $i++;
            continue;
        }

        if (!$inSingle && !$inDouble && !$inBacktick && $char === '/' && $next === '*') {
            $inBlockComment = true;
            $i++;
            continue;
        }

        if ($char === "'" && !$inDouble && !$inBacktick) {
            $inSingle = !$inSingle;
            $current .= $char;
            continue;
        }

        if ($char === '"' && !$inSingle && !$inBacktick) {
            $inDouble = !$inDouble;
            $current .= $char;
            continue;
        }

        if ($char === '`' && !$inSingle && !$inDouble) {
            $inBacktick = !$inBacktick;
            $current .= $char;
            continue;
        }

        if ($char === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $trimmed = trim($current);
            if ($trimmed !== '') $queries[] = $trimmed;
            $current = '';
            continue;
        }

        $current .= $char;
    }

    $trimmed = trim($current);
    if ($trimmed !== '') $queries[] = $trimmed;

    return $queries;
}

function restoreDatabasePDO($file)
{
    $pdo = connectDatabase();
    $pdo->exec("SET NAMES utf8mb4");

    if (!file_exists($file)) {
        throw new Exception("SQL file not found");
    }

    $sql = file_get_contents($file);
    if ($sql === false || trim($sql) === '') {
        throw new Exception("SQL file is empty");
    }

    $queries = splitSqlQueries($sql);

    foreach ($queries as $query) {
        $pdo->exec($query);
    }

    return true;
}

function extractUpdate($zipFile, $destination)
{
    $zip = new ZipArchive;
    if ($zip->open($zipFile) !== true) {
        throw new Exception("Cannot open ZIP file");
    }

    // Detect top-level folder in zip
    $topFolder = '';
    if ($zip->numFiles > 0) {
        $firstFile = $zip->getNameIndex(0);
        $parts = explode('/', $firstFile);
        if (count($parts) > 1)
            $topFolder = $parts[0] . '/';
    }

    // Extract each file manually to remove top-level folder
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entry = $zip->getNameIndex($i);

        // Remove top folder prefix
        if ($topFolder && str_starts_with($entry, $topFolder)) {
            $entryNew = substr($entry, strlen($topFolder));
        } else {
            $entryNew = $entry;
        }

        if ($entryNew === '')
            continue; // skip folder itself

        $targetPath = $destination . '/' . $entryNew;

        if (substr($entry, -1) === '/') { // folder
            if (!is_dir($targetPath)) {
                mkdir($targetPath, 0755, true);
            }
        } else { // file
            if (!is_dir(dirname($targetPath))) {
                mkdir(dirname($targetPath), 0755, true);
            }
            copy("zip://$zipFile#$entry", $targetPath);
        }
    }

    $zip->close();
}

function addQueryParams($url, $params = [])
{
    // Parse existing URL
    $parsedUrl = parse_url($url);

    // Get existing query params (if any)
    $existingParams = [];
    if (!empty($parsedUrl['query'])) {
        parse_str($parsedUrl['query'], $existingParams);
    }

    // Merge new params
    $finalParams = array_merge($existingParams, $params);

    // Rebuild query string
    $queryString = http_build_query($finalParams);

    // Rebuild full URL
    $baseUrl =
        ($parsedUrl['scheme'] ?? '') . ($parsedUrl['scheme'] ? '://' : '') .
        ($parsedUrl['host'] ?? '') .
        ($parsedUrl['path'] ?? '');

    return $baseUrl . '?' . $queryString;
}































function pp_set_lang($lang)
{
    $_SESSION['ui_language'] = preg_replace('/[^a-z]/', '', $lang);
}

function pp_site_address()
{
    global $site_url;

    return $site_url;
}

function pp_callback_url()
{
    $url = pp_site_url();

    $separator = (parse_url($url, PHP_URL_QUERY) ? '&' : '?');
    $url .= $separator . 'pp_callback';

    return $url;
}

function pp_ipn_url($gatewayid)
{
    global $site_url;

    return $site_url . 'ipn/' . $gatewayid;
}

function pp_check_transaction($ppid = '')
{
    global $db_prefix;

    $params = [':ref' => $ppid];

    $response_transaciton = json_decode(getData($db_prefix . 'transaction', 'WHERE ref = :ref', '* FROM', $params), true);

    if ($response_transaciton['status'] === true) {
        return true;
    } else {
        return false;
    }
}

function pp_check_transaction_id($trxid = '')
{
    global $db_prefix;

    $params = [':trx_id' => $trxid];

    $response_transaciton = json_decode(getData($db_prefix . 'transaction', 'WHERE trx_id = :trx_id', '* FROM', $params), true);

    if ($response_transaciton['status'] === true) {
        return true;
    } else {
        return false;
    }
}

function pp_set_transaction_status($transactionid, $status = '', $gateway_id = '', $trxid = '', $source_info = [])
{
    global $db_prefix;

    $params = [':ref' => $transactionid, ':status' => 'initiated'];

    $response_transaciton = json_decode(getData($db_prefix . 'transaction', 'WHERE ref = :ref AND status = :status', '* FROM', $params), true);

    if ($response_transaciton['status'] === true) {
        if ($status == "canceled") {
            $columns = ['status', 'updated_date'];
            $values = ['canceled', getCurrentDatetime('Y-m-d H:i:s')];
            $condition = 'id ="' . $response_transaciton['response'][0]['id'] . '"';

            updateData($db_prefix . 'transaction', $columns, $values, $condition);

            return true;
        }

        if ($status == "completed") {
            $final_source_info = '--';

            if (is_array($source_info) && !empty($source_info)) {
                $valid = true;

                foreach ($source_info as $item) {
                    if (
                        !is_array($item) ||
                        empty($item['label']) ||
                        empty($item['value'])
                    ) {
                        $valid = false;
                        break;
                    }
                }

                if ($valid) {
                    $final_source_info = json_encode($source_info, JSON_UNESCAPED_UNICODE);
                }
            }

            $params = [':gateway_id' => $gateway_id, ':brand_id' => $response_transaciton['response'][0]['brand_id']];

            $response_gateway = json_decode(getData($db_prefix . 'gateways', 'WHERE gateway_id = :gateway_id AND brand_id = :brand_id  AND status = "active"', '* FROM', $params), true);
            if ($response_gateway['status'] == true) {
                $currencyRates = [];

                $currencyRes = json_decode(getData($db_prefix . 'currency', ' WHERE brand_id = "' . $response_gateway['response'][0]['brand_id'] . '"'), true);

                if (!empty($currencyRes['response'])) {
                    foreach ($currencyRes['response'] as $c) {
                        $currencyRates[$c['code']] = money_sanitize($c['rate']);
                    }
                }

                $txnAmount = money_sanitize($response_transaciton['response'][0]['amount']);
                $txnCurrency = $response_transaciton['response'][0]['currency'];
                $gatewayCurrency = $response_gateway['response'][0]['currency'];

                if ($txnCurrency === $gatewayCurrency) {
                    $convertedAmount = $txnAmount;
                } else {
                    if (isset($currencyRates[$gatewayCurrency])) {
                        $convertedAmount = money_div($txnAmount, $currencyRates[$gatewayCurrency]);
                    } else {
                        $convertedAmount = "0";
                    }
                }

                $fixed_discount = money_sanitize($response_gateway['response'][0]['fixed_discount']);
                $percentage_discount = money_sanitize($response_gateway['response'][0]['percentage_discount']);

                $fixed_charge = money_sanitize($response_gateway['response'][0]['fixed_charge']);
                $percentage_charge = money_sanitize($response_gateway['response'][0]['percentage_charge']);

                $percentageDiscountAmount = money_div(money_mul($convertedAmount, $percentage_discount, 8), "100", 8);
                $totalDiscount = money_add($fixed_discount, $percentageDiscountAmount, 8);

                $percentageChargeAmount = money_div(money_mul($convertedAmount, $percentage_charge, 8), "100", 8);
                $totalProcessingFee = money_add($fixed_charge, $percentageChargeAmount, 8);

                $convertedAmount = money_add(money_sub($convertedAmount, $totalDiscount, 8), $totalProcessingFee, 8);

                if ($txnCurrency !== $gatewayCurrency && isset($currencyRates[$gatewayCurrency])) {
                    $totalDiscount = money_mul($totalDiscount, $currencyRates[$gatewayCurrency]);
                    $totalProcessingFee = money_mul($totalProcessingFee, $currencyRates[$gatewayCurrency]);
                }
            } else {
                return false;
            }

            $columns = ['processing_fee', 'discount_amount', 'local_net_amount', 'local_currency', 'gateway_id', 'status', 'trx_id', 'source_info', 'updated_date'];
            $values = [$totalProcessingFee, $totalDiscount, $convertedAmount, $response_gateway['response'][0]['currency'], $gateway_id, 'completed', $trxid, $final_source_info, getCurrentDatetime('Y-m-d H:i:s')];
            $condition = 'id ="' . $response_transaciton['response'][0]['id'] . '"';

            updateData($db_prefix . 'transaction', $columns, $values, $condition);

            ppQueuePaymentPushEvent(
                (int) $response_transaciton['response'][0]['id'],
                (string) $response_transaciton['response'][0]['brand_id'],
                (string) $response_transaciton['response'][0]['ref'],
                'completed'
            );

            $params = [':ref' => $response_transaciton['response'][0]['ref'], ':status' => 'completed'];

            $response_transaction = json_decode(getData($db_prefix . 'transaction', 'WHERE ref = :ref AND status = :status ', '* FROM', $params), true);

            $metadata = json_decode($response_transaction['response'][0]['metadata'], true) ?: [];

            $response_gateway = json_decode(getData($db_prefix . 'gateways', ' WHERE brand_id ="' . $response_transaction['response'][0]['brand_id'] . '" AND gateway_id = "' . $gateway_id . '"'), true);

            $gateway = $response_gateway['response'][0]['display'] ?? '';

            $customer_info = json_decode($response_transaction['response'][0]['customer_info'], true) ?: [];

            $response_brand = json_decode(getData($db_prefix . 'brands', ' WHERE brand_id ="' . $response_transaction['response'][0]['brand_id'] . '"'), true);

            $net = money_sub(money_add($response_transaction['response'][0]['amount'], $response_transaction['response'][0]['processing_fee']), $response_transaction['response'][0]['discount_amount']);

            // Every API gateway settles through here, so this single point covers
            // their completions for the admin notification bell.
            if (function_exists('addNotification')) {
                addNotification("Payment Successful", money_round($net) . " " . ($response_transaction['response'][0]['currency'] ?? '') . " | " . ($gateway !== '' ? $gateway : 'Gateway') . " | " . ($response_transaction['response'][0]['ref'] ?? ''), "success", [
                    'brand_id' => $response_transaction['response'][0]['brand_id'] ?? '',
                    'category' => 'payments',
                    'tx_ref'   => $response_transaction['response'][0]['ref'] ?? '',
                ]);
            }

            $all_transactions = [];

            $all_transactions[] = [
                "pp_id" => $response_transaction['response'][0]['ref'],
                "full_name" => $customer_info['name'] ?? 'N/A',
                "email_address" => $customer_info['email'] ?? 'N/A',
                "mobile_number" => $customer_info['mobile'] ?? 'N/A',
                "gateway" => $gateway,
                "amount" => money_round($response_transaction['response'][0]['amount']),
                "fee" => money_round($response_transaction['response'][0]['processing_fee']),
                "discount_amount" => money_round($response_transaction['response'][0]['discount_amount']),
                "total" => money_round($net),
                "local_net_amount" => money_round($response_transaction['response'][0]['local_net_amount']),
                "currency" => $response_transaction['response'][0]['currency'],
                "local_currency" => $response_transaction['response'][0]['local_currency'],
                "metadata" => $metadata, // ← AS-IS
                "sender" => $response_transaction['response'][0]['sender'],
                "transaction_id" => $response_transaction['response'][0]['trx_id'],
                "status" => $response_transaction['response'][0]['status'],
                "date" => convertUTCtoUserTZ($response_transaction['response'][0]['created_date'], ($response_brand['response'][0]['timezone'] === '--' || $response_brand['response'][0]['timezone'] === '') ? 'Asia/Dhaka' : $response_brand['response'][0]['timezone'], "M d, Y h:i A")
            ];

            if ($response_transaction['response'][0]['webhook_url'] == "" || $response_transaction['response'][0]['webhook_url'] == "--") {

            } else {
                $ipnData = [
                    "pp_id" => $response_transaction['response'][0]['ref'],
                    "full_name" => $customer_info['name'] ?? 'N/A',
                    "email_address" => $customer_info['email'] ?? 'N/A',
                    "mobile_number" => $customer_info['mobile'] ?? 'N/A',
                    "gateway" => $gateway,
                    "amount" => money_round($response_transaction['response'][0]['amount']),
                    "fee" => money_round($response_transaction['response'][0]['processing_fee']),
                    "discount_amount" => money_round($response_transaction['response'][0]['discount_amount']),
                    "total" => money_round($net),
                    "local_net_amount" => money_round($response_transaction['response'][0]['local_net_amount']),
                    "currency" => $response_transaction['response'][0]['currency'],
                    "local_currency" => $response_transaction['response'][0]['local_currency'],
                    "metadata" => $metadata, // ← AS-IS
                    "sender" => $response_transaction['response'][0]['sender'],
                    "transaction_id" => $response_transaction['response'][0]['trx_id'],
                    "status" => $response_transaction['response'][0]['status'],
                    "date" => convertUTCtoUserTZ($response_transaction['response'][0]['created_date'], ($response_brand['response'][0]['timezone'] === '--' || $response_brand['response'][0]['timezone'] === '') ? 'Asia/Dhaka' : $response_brand['response'][0]['timezone'], "M d, Y h:i A")
                ];

                $payload = json_encode($ipnData, JSON_UNESCAPED_UNICODE);

                $jobs = [
                    [
                        'id' => rand(),
                        'url' => $response_transaction['response'][0]['webhook_url'],
                        'payload' => json_decode($payload, true),
                    ]
                ];

                $results = sendIPNMulti($jobs);

                foreach ($jobs as $job) {
                    $code = $results[$job['id']] ?? 0;
                    $status = ($code === 200) ? 'completed' : 'pending';

                    if ($status == 'completed') {

                    } else {
                        $columns = ['ref', 'brand_id', 'payload', 'url', 'created_date', 'updated_date'];
                        $values = [rand(), $response_brand['response'][0]['brand_id'], $payload, $response_transaction['response'][0]['webhook_url'], getCurrentDatetime('Y-m-d H:i:s'), getCurrentDatetime('Y-m-d H:i:s')];

                        insertData($db_prefix . 'webhook_log', $columns, $values);
                    }
                }
            }

            if (!empty($all_transactions)) {
                do_action('transactions.updated', $all_transactions);
            }

            return true;
        }

    } else {
        return false;
    }
}

function pp_checkout_address($paymentid = '')
{
    global $path_payment, $paymentId;

    if ($paymentid !== "") {
        $paymentId = $paymentid ?? '';
    } else {
        $paymentId = $paymentId ?? '';
    }

    return pp_site_address() . $path_payment . '/' . $paymentId;
}

function pp_hexToRgba($hex, $opacity = 1)
{
    $hex = str_replace('#', '', $hex);
    if (strlen($hex) == 3) {
        $r = hexdec($hex[0] . $hex[0]);
        $g = hexdec($hex[1] . $hex[1]);
        $b = hexdec($hex[2] . $hex[2]);
    } else {
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));
    }
    return "rgba($r,$g,$b,$opacity)";
}

function pp_assets($position = '')
{
    global $site_url;

    if ($position == "head") {
        echo '
                <link rel="stylesheet" href="' . $site_url . 'assets/css/tabler.min.css?v=1.7" />
                <link rel="stylesheet" href="' . $site_url . 'assets/css/choices.min.css">

                <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/core@1.4.0/dist/css/tabler-flags.min.css" />
                <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/core@1.4.0/dist/css/tabler-payments.min.css" />
                <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/core@1.4.0/dist/css/tabler-social.min.css" />
                <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/core@1.4.0/dist/css/tabler-vendors.min.css" />

                <style>
                    @import url("' . $site_url . 'assets/css/inter.css");
                </style>
            ';
    } else {
        echo '
                <script src="' . $site_url . 'assets/js/tabler.min.js"></script>
                <script src="' . $site_url . 'assets/js/jquery-3.6.4.min.js"></script>
                <script src="' . $site_url . 'assets/js/custom-toast.js?v=1.2"></script>
                <script src="' . $site_url . 'assets/js/choices.min.js"></script>
                <script src="https://cdn.jsdelivr.net/npm/hugerte@1/hugerte.min.js"></script>
            ';
    }
}

/**
 * Build the brand payload shared by checkout and IPN responses.
 * $withFallbacks swaps the '--' logo/favicon sentinel for remote defaults
 * and prefers identify_name when name is unset.
 */
function buildBrandPayload(array $brandRow, string $language, bool $withFallbacks = false): array
{
    if ($withFallbacks) {
        $name = ($brandRow['name'] == "--") ? $brandRow['identify_name'] : $brandRow['name'];
        $logo = $brandRow['logo'] !== '--' ? $brandRow['logo'] : 'https://help.piprapay.com/storage/branding_media/8a5c6ee4-8eba-401d-bffb-c43006d5f65d.png';
        $favicon = $brandRow['favicon'] !== '--' ? $brandRow['favicon'] : 'https://help.piprapay.com/favicon/icon-144x144.png';
    } else {
        $name = $brandRow['name'];
        $logo = $brandRow['logo'] !== '--' ? $brandRow['logo'] : null;
        $favicon = $brandRow['favicon'] !== '--' ? $brandRow['favicon'] : null;
    }

    return [
        'id'            => $brandRow['brand_id'],
        'name'          => $name,
        'identifyName'  => $brandRow['identify_name'],
        'logo'          => $logo,
        'favicon'       => $favicon,

        'support' => [
            'email'     => $brandRow['support_email_address'],
            'phone'     => $brandRow['support_phone_number'],
            'website'   => $brandRow['support_website'],
            'whatsapp'  => $brandRow['whatsapp_number'],
            'telegram'  => 'https://t.me/'.$brandRow['telegram'],
            'messenger' => 'https://m.me/'.$brandRow['facebook_messenger'],
            'fb_page'   => 'https://facebook.com/'.$brandRow['facebook_page'],
        ],

        'address' => [
            'street'  => $brandRow['street_address'],
            'city'    => $brandRow['city_town'],
            'postal'  => $brandRow['postal_code'],
            'country' => $brandRow['country'],
        ],

        'locale' => [
            'timezone' => $brandRow['timezone'],
            'language' => $language,
            'currency' => $brandRow['currency_code'],
        ],
    ];
}

/**
 * Build the transaction payload shared by the transaction list and webhook IPN.
 */
function buildTransactionPayload(array $row, array $customer_info, string $gateway, string $sender, string $net, array $metadata, string $timezone): array
{
    return [
        "pp_id" => $row['ref'],
        "full_name" => $customer_info['name'] ?? 'N/A',
        "email_address" => $customer_info['email'] ?? 'N/A',
        "mobile_number" => $customer_info['mobile'] ?? 'N/A',
        "gateway" => $gateway,
        "amount" => money_round($row['amount']),
        "fee" => money_round($row['processing_fee']),
        "discount_amount" => money_round($row['discount_amount']),
        "total" => money_round($net),
        "local_net_amount" => money_round($row['local_net_amount']),
        "currency" => $row['currency'],
        "local_currency" => $row['local_currency'],
        "metadata" => $metadata, // ← AS-IS
        "sender" => $sender,
        "transaction_id" => $row['trx_id'],
        "status" => $row['status'],
        "date" => convertUTCtoUserTZ($row['created_date'], ($timezone === '--' || $timezone === '') ? 'Asia/Dhaka' : $timezone, "M d, Y h:i A")
    ];
}

function pp_downloadReceiptPDF($data = [])
{

    if (!$data) {
        http_response_code(404);
        exit('Invalid transaction');
    }

    $tx = $data['transaction'] ?? [];
    $brand = $data['brand'] ?? [];

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $amountPaid = money_add(money_sub($tx['amount'] ?? 0, $tx['discount_amount'] ?? 0), $tx['processing_fee'] ?? 0);

    $pdf = new FPDF('P', 'mm', 'A4');
    $pdf->AddPage();
    $pdf->SetAutoPageBreak(true, 15);

    $logo = $brand['logo'] ?? '';
    if ($logo !== '') {
        $imageInfo = @getimagesize($logo);
        $isSupported = $imageInfo && in_array($imageInfo[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF], true);
        if ($isSupported) {
            $pdf->Image($logo, 10, 10, 35);
        }
    }

    $pdf->SetFont('Arial', 'B', 14);
    $pdf->SetXY(50, 12);
    $pdf->Cell(0, 8, $brand['name'] ?? 'N/A', 0, 1);

    $pdf->SetFont('Arial', '', 10);
    $pdf->SetX(50);
    $brandCity = $brand['address']['city'] ?? '';
    $brandCountry = $brand['address']['country'] ?? '';
    $brandLocation = trim($brandCity . ($brandCity && $brandCountry ? ', ' : '') . $brandCountry);
    $pdf->Cell(0, 6, $brandLocation !== '' ? $brandLocation : 'N/A', 0, 1);

    $pdf->Ln(10);

    $pdf->SetFont('Arial', 'B', 16);
    $pdf->Cell(0, 10, 'Payment Receipt', 0, 1, 'C');

    $status = strtoupper($tx['status'] ?? 'pending');

    $statusColors = [
        'COMPLETED' => [46, 204, 113],
        'PENDING' => [241, 196, 15],
        'REFUNDED' => [52, 152, 219],
        'CANCELED' => [231, 76, 60],
    ];

    $color = $statusColors[$status] ?? [120, 120, 120];

    $pdf->Ln(3);
    $pdf->SetFont('Arial', 'B', 12);
    $pdf->SetTextColor($color[0], $color[1], $color[2]);
    $pdf->Cell(0, 8, 'STATUS: ' . $status, 0, 1, 'C');
    $pdf->SetTextColor(0, 0, 0);

    $pdf->Ln(6);
    $pdf->SetFont('Arial', '', 11);
    $pdf->Cell(0, 6, 'Amount Paid', 0, 1, 'C');

    $pdf->SetFont('Arial', 'B', 22);
    $pdf->Cell(0, 12, money_round($amountPaid, 2), 0, 1, 'C');

    $pdf->Ln(2);
    $pdf->SetFont('Arial', '', 11);
    $pdf->Cell(0, 6, 'Local Net Amount: ' . money_round($tx['local_net_amount'] ?? 0, 2) . ' ' . ($tx['local_currency'] ?? ''), 0, 1, 'C');

    $pdf->Ln(6);
    $pdf->Line(10, $pdf->GetY(), 200, $pdf->GetY());
    $pdf->Ln(6);

    sectionTitle($pdf, 'Transaction Details');
    infoRow($pdf, 'Transaction Ref', $tx['ref'] ?? 'N/A');
    infoRow($pdf, 'Payment Method', $tx['payment_method'] ?? 'N/A');
    $brandTimezone = $brand['locale']['timezone'] ?? 'Asia/Dhaka';
    if ($brandTimezone === '--' || $brandTimezone === '') {
        $brandTimezone = 'Asia/Dhaka';
    }
    infoRow($pdf, 'Created Date', isset($tx['created_date']) ? convertUTCtoUserTZ($tx['created_date'], $brandTimezone, "M d, Y h:i A") : 'N/A');

    $pdf->Ln(3);
    sectionTitle($pdf, 'Customer Details');
    $customer = $tx['customer'] ?? [];
    infoRow($pdf, 'Name', $customer['name'] ?? 'N/A');
    infoRow($pdf, 'Email', $customer['email'] ?? 'N/A');
    infoRow($pdf, 'Mobile', $customer['mobile'] ?? 'N/A');

    $pdf->Ln(3);
    sectionTitle($pdf, 'Payment Breakdown');
    infoRow($pdf, 'Amount', money_round($tx['amount'] ?? 0, 2) . ' ' . ($tx['currency'] ?? ''));
    infoRow($pdf, 'Discount', money_round($tx['discount_amount'] ?? 0, 2) . ' ' . ($tx['currency'] ?? ''));
    infoRow($pdf, 'Processing Fee', money_round($tx['processing_fee'] ?? 0, 2) . ' ' . ($tx['currency'] ?? ''));


    $pdf->Ln(10);
    $pdf->SetFont('Arial', 'I', 9);
    $pdf->Cell(0, 6, 'This is a system generated receipt.', 0, 1, 'C');

    $pdf->Output('D', 'Receipt-' . ($tx['ref'] ?? 'payment') . '.pdf');
    exit;
}

function sectionTitle($pdf, $title)
{
    $pdf->SetFont('Arial', 'B', 13);
    $pdf->Cell(0, 8, $title, 0, 1);
}

function infoRow($pdf, $label, $value)
{
    $pdf->SetFont('Arial', 'B', 11);
    $pdf->Cell(60, 8, $label, 0);
    $pdf->SetFont('Arial', '', 11);
    $pdf->Cell(0, 8, $value, 0, 1);
}

function resolveModuleLanguage($brandLanguage, array $supportedLanguages)
{
    if (!empty($_SESSION['ui_language'])) {
        $sessionLang = $_SESSION['ui_language'];
        if (isset($supportedLanguages[$sessionLang])) {
            return $sessionLang;
        }
    }

    if (isset($supportedLanguages[$brandLanguage])) {
        return $brandLanguage;
    }

    return array_key_first($supportedLanguages);
}

function buildLangArray(array $langText, ?string $language = 'en')
{
    $lang = [];

    foreach ($langText as $key => $translations) {
        $lang[$key] = $translations[$language]
            ?? reset($translations);
    }

    return $lang;
}

function pp_gateways($tab = '', $data = [])
{
    global $db_prefix;

    $params = [':tab' => $tab, ':brand_id' => $data['brand']['id']];

    $response_gateway = json_decode(getData($db_prefix . 'gateways', 'WHERE tab = :tab AND brand_id = :brand_id AND status = "active"', '* FROM', $params), true);

    $gatewayList = [];

    if ($response_gateway['status'] === true) {
        $currencyRates = [];

        $currencyRes = json_decode(getData($db_prefix . 'currency', ' WHERE brand_id = "' . $data['brand']['id'] . '"'), true);

        if (!empty($currencyRes['response'])) {
            foreach ($currencyRes['response'] as $c) {
                $currencyRates[$c['code']] = $c['rate'];
            }
        }

        foreach ($response_gateway['response'] as $row) {
            $txnAmount = money_sanitize($data['transaction']['amount']);
            $txnCurrency = $data['transaction']['currency'];

            if ($txnCurrency === $row['currency']) {
                $convertedAmount = $txnAmount;
            } else {
                if (isset($currencyRates[$row['currency']])) {
                    $convertedAmount = money_div($txnAmount, $currencyRates[$row['currency']]);
                } else {
                    $convertedAmount = "0";
                }
            }

            $fixed_discount = money_sanitize($response_gateway['response'][0]['fixed_discount']);
            $percentage_discount = money_sanitize($response_gateway['response'][0]['percentage_discount']);

            $fixed_charge = money_sanitize($response_gateway['response'][0]['fixed_charge']);
            $percentage_charge = money_sanitize($response_gateway['response'][0]['percentage_charge']);

            $percentageDiscountAmount = money_div(money_mul($convertedAmount, $percentage_discount, 8), "100", 8);
            $totalDiscount = money_add($fixed_discount, $percentageDiscountAmount, 8);

            $percentageChargeAmount = money_div(money_mul($convertedAmount, $percentage_charge, 8), "100", 8);
            $totalProcessingFee = money_add($fixed_charge, $percentageChargeAmount, 8);

            $convertedAmount = money_add(money_sub($convertedAmount, $totalDiscount, 8), $totalProcessingFee, 8);

            $min = money_sanitize($row['min_allow']);
            $max = money_sanitize($row['max_allow']);

            $hasNoMax = bccomp($max, '0', 2) <= 0 || $max === '' || $max === '--';

            $isAboveMin = bccomp(money_round($convertedAmount), $min, 2) >= 0;
            $isBelowMax = $hasNoMax ? true : (bccomp(money_round($convertedAmount), $max, 2) <= 0);

            if ($isAboveMin && $isBelowMax) {
                $gatewayList[] = [
                    'gateway_id' => $row['gateway_id'],
                    'slug' => $row['slug'],
                    'name' => $row['name'],
                    'display' => $row['display'],
                    'logo' => $row['logo'],
                    'currency' => $row['currency'],
                    'min_allow' => money_round($row['min_allow']),
                    'max_allow' => money_round($row['max_allow']),
                    'fixed_discount' => money_round($row['fixed_discount']),
                    'percentage_discount' => money_round($row['percentage_discount']),
                    'fixed_charge' => money_round($row['fixed_charge']),
                    'percentage_charge' => money_round($row['percentage_charge']),
                    'primary_color' => $row['primary_color'],
                    'text_color' => $row['text_color'],
                    'btn_color' => $row['btn_color'],
                    'btn_text_color' => $row['btn_text_color'],
                ];
            }
        }

        return [
            'status' => true,
            'gateway' => $gatewayList
        ];
    }

    return [
        'status' => false,
        'gateway' => []
    ];
}

function pp_gateway_info($gateway_id = '', $data = [])
{
    global $db_prefix;

    $params = [':gateway_id' => $gateway_id, ':brand_id' => $data['brand']['id']];

    $response_gateway = json_decode(getData($db_prefix . 'gateways', 'WHERE gateway_id = :gateway_id AND brand_id = :brand_id AND status = "active"', '* FROM', $params), true);

    if ($response_gateway['status'] === true) {
        $row = $response_gateway['response'][0];
        $currencyRates = [];

        $currencyRes = json_decode(getData($db_prefix . 'currency', ' WHERE brand_id = "' . $data['brand']['id'] . '"'), true);

        if (!empty($currencyRes['response'])) {
            foreach ($currencyRes['response'] as $c) {
                $currencyRates[$c['code']] = $c['rate'];
            }
        }

        $txnAmount = money_sanitize($data['transaction']['amount']);
        $txnCurrency = $data['transaction']['currency'];

        if ($txnCurrency === $row['currency']) {
            $convertedAmount = $txnAmount;
        } else {
            if (isset($currencyRates[$row['currency']])) {
                $convertedAmount = money_div($txnAmount, $currencyRates[$row['currency']]);
            } else {
                $convertedAmount = "0";
            }
        }

        $fixed_discount = money_sanitize($response_gateway['response'][0]['fixed_discount']);
        $percentage_discount = money_sanitize($response_gateway['response'][0]['percentage_discount']);

        $fixed_charge = money_sanitize($response_gateway['response'][0]['fixed_charge']);
        $percentage_charge = money_sanitize($response_gateway['response'][0]['percentage_charge']);

        $percentageDiscountAmount = money_div(money_mul($convertedAmount, $percentage_discount, 8), "100", 8);
        $totalDiscount = money_add($fixed_discount, $percentageDiscountAmount, 8);

        $percentageChargeAmount = money_div(money_mul($convertedAmount, $percentage_charge, 8), "100", 8);
        $totalProcessingFee = money_add($fixed_charge, $percentageChargeAmount, 8);

        $convertedAmount = money_add(money_sub($convertedAmount, $totalDiscount, 8), $totalProcessingFee, 8);

        $min = money_sanitize($row['min_allow']);
        $max = money_sanitize($row['max_allow']);

        $hasNoMax = bccomp($max, '0', 2) <= 0 || $max === '' || $max === '--';

        $isAboveMin = bccomp(money_round($convertedAmount), $min, 2) >= 0;
        $isBelowMax = $hasNoMax ? true : (bccomp(money_round($convertedAmount), $max, 2) <= 0);

        if ($isAboveMin && $isBelowMax) {
            $gateway = pp_load_gateway($response_gateway['response'][0]['slug']);

            if ($gateway !== null) {
                $gateway_info = $gateway->info();

                if (method_exists($gateway, 'supported_languages')) {
                    $supported_languages = $gateway->supported_languages();
                } else {
                    $supported_languages = [];
                }
            } else {
                if ($response_gateway['response'][0]['tab'] == 'bank') {
                    $supported_languages = [
                        'en' => 'English',
                        'bn' => 'বাংলা',
                        'hi' => 'हिन्दी',
                        'ur' => 'اردو',
                        'ar' => 'العربية',
                    ];
                } else {
                    $supported_languages = [];
                }
            }

            $gatewayList = [
                'gateway_id' => $row['gateway_id'],
                'slug' => $row['slug'],
                'name' => $row['name'],
                'display' => $row['display'],
                'logo' => $row['logo'],
                'currency' => $row['currency'],
                'min_allow' => money_round($row['min_allow']),
                'max_allow' => money_round($row['max_allow']),
                'fixed_discount' => money_round($row['fixed_discount']),
                'percentage_discount' => money_round($row['percentage_discount']),
                'fixed_charge' => money_round($row['fixed_charge']),
                'percentage_charge' => money_round($row['percentage_charge']),
                'primary_color' => $row['primary_color'],
                'text_color' => $row['text_color'],
                'btn_color' => $row['btn_color'],
                'btn_text_color' => $row['btn_text_color'],
            ];

            return [
                'status' => true,
                'gateway' => $gatewayList,
                'supported_languages' => $supported_languages
            ];
        } else {
            return [
                'status' => false,
                'gateway' => []
            ];
        }
    }

    return [
        'status' => false,
        'gateway' => []
    ];
}

function pp_gateway_render($gateway_id = '', $data = [])
{
    global $db_prefix;

    unset($data['options'], $data['lang']);

    $params = [':gateway_id' => $gateway_id, ':brand_id' => $data['brand']['id']];

    $response_gateway = json_decode(getData($db_prefix . 'gateways', 'WHERE gateway_id = :gateway_id AND brand_id = :brand_id  AND status = "active"', '* FROM', $params), true);
    if ($response_gateway['status'] == true) {

        $options = [];

        $params = [':gateway_id' => $gateway_id];
        $response_gateways_parameter = json_decode(getData($db_prefix . 'gateways_parameter', 'WHERE gateway_id = :gateway_id', '* FROM', $params), true);
        foreach ($response_gateways_parameter['response'] as $field) {
            $value = $field['value'];

            if (!empty($field['multiple']) && !empty($value)) {
                $value = is_array($value) ? $value : json_decode($value, true);
            }

            $options[$field['option_name']] = $value;
        }

        $data['options'] = $options;

        $gatewayInfo = [
            'gateway_id' => $response_gateway['response'][0]['gateway_id'],
            'slug' => $response_gateway['response'][0]['slug'],
            'name' => $response_gateway['response'][0]['name'],
            'display' => $response_gateway['response'][0]['display'],
            'logo' => $response_gateway['response'][0]['logo'],
            'currency' => $response_gateway['response'][0]['currency'],
            'min_allow' => money_round($response_gateway['response'][0]['min_allow']),
            'max_allow' => money_round($response_gateway['response'][0]['max_allow']),

            'fixed_discount' => money_round($response_gateway['response'][0]['fixed_discount']),
            'percentage_discount' => money_round($response_gateway['response'][0]['percentage_discount']),
            'fixed_charge' => money_round($response_gateway['response'][0]['fixed_charge']),
            'percentage_charge' => money_round($response_gateway['response'][0]['percentage_charge']),

            'primary_color' => $response_gateway['response'][0]['primary_color'],
            'text_color' => $response_gateway['response'][0]['text_color'],
            'btn_color' => $response_gateway['response'][0]['btn_color'],
            'btn_text_color' => $response_gateway['response'][0]['btn_text_color'],
        ];

        $data['gateway'] = $gatewayInfo;

        $currencyRates = [];

        $currencyRes = json_decode(getData($db_prefix . 'currency', ' WHERE brand_id = "' . $response_gateway['response'][0]['brand_id'] . '"'), true);

        if (!empty($currencyRes['response'])) {
            foreach ($currencyRes['response'] as $c) {
                $currencyRates[$c['code']] = $c['rate'];
            }
        }

        $txnAmount = money_sanitize($data['transaction']['amount']);
        $txnCurrency = $data['transaction']['currency'];
        $gatewayCurrency = $response_gateway['response'][0]['currency'];

        if ($txnCurrency === $gatewayCurrency) {
            $convertedAmount = $txnAmount;
        } else {
            if (isset($currencyRates[$gatewayCurrency])) {
                $convertedAmount = money_div($txnAmount, $currencyRates[$gatewayCurrency]);
            } else {
                $convertedAmount = "0";
            }
        }

        $fixed_discount = money_sanitize($response_gateway['response'][0]['fixed_discount']);
        $percentage_discount = money_sanitize($response_gateway['response'][0]['percentage_discount']);

        $fixed_charge = money_sanitize($response_gateway['response'][0]['fixed_charge']);
        $percentage_charge = money_sanitize($response_gateway['response'][0]['percentage_charge']);

        $percentageDiscountAmount = money_div(money_mul($convertedAmount, $percentage_discount, 8), "100", 8);
        $totalDiscount = money_add($fixed_discount, $percentageDiscountAmount, 8);

        $percentageChargeAmount = money_div(money_mul($convertedAmount, $percentage_charge, 8), "100", 8);
        $totalProcessingFee = money_add($fixed_charge, $percentageChargeAmount, 8);

        $convertedAmount = money_add(money_sub($convertedAmount, $totalDiscount, 8), $totalProcessingFee, 8);

        if ($txnCurrency !== $gatewayCurrency && isset($currencyRates[$gatewayCurrency])) {
            $totalDiscount = money_mul($totalDiscount, $currencyRates[$gatewayCurrency], 8);
            $totalProcessingFee = money_mul($totalProcessingFee, $currencyRates[$gatewayCurrency], 8);
        }

        $data['transaction']['amount'] = money_round($txnAmount, 2);
        $data['transaction']['processing_fee'] = money_round($totalProcessingFee, 2);
        $data['transaction']['discount_amount'] = money_round($totalDiscount, 2);
        $data['transaction']['local_net_amount'] = money_round($convertedAmount, 2);
        $data['transaction']['local_currency'] = $gatewayCurrency;

        $gateway = pp_load_gateway($response_gateway['response'][0]['slug']);

        if ($gateway !== null) {
            $gateway_info = $gateway->info();

            if (method_exists($gateway, 'supported_languages')) {
                $supported_languages = $gateway->supported_languages();
            } else {
                $supported_languages = [];
            }

            if (method_exists($gateway, 'lang_text')) {
                $lang_text = $gateway->lang_text();
            } else {
                $lang_text = [];
            }
        } else {
            if ($response_gateway['response'][0]['tab'] == 'bank') {
                $gateway = '';

                $supported_languages = [
                    'en' => 'English',
                    'bn' => 'বাংলা',
                    'hi' => 'हिन्दी',
                    'ur' => 'اردو',
                    'ar' => 'العربية',
                ];

                $lang_text = [
                    'bank_step_bank_name' => [
                        'en' => 'Bank Name: {bank_name}',
                        'bn' => 'ব্যাংকের নাম: {bank_name}',
                        'hi' => 'बैंक का नाम: {bank_name}',
                        'ur' => 'بینک کا نام: {bank_name}',
                        'ar' => 'اسم البنك: {bank_name}',
                    ],

                    'bank_step_account_name' => [
                        'en' => 'Account Name: {account_holder_name}',
                        'bn' => 'অ্যাকাউন্টের নাম: {account_holder_name}',
                        'hi' => 'खाते का नाम: {account_holder_name}',
                        'ur' => 'اکاؤنٹ کا نام: {account_holder_name}',
                        'ar' => 'اسم الحساب: {account_holder_name}',
                    ],

                    'bank_step_account_number' => [
                        'en' => 'Account Number: {account_number}',
                        'bn' => 'অ্যাকাউন্ট নম্বর: {account_number}',
                        'hi' => 'खाता संख्या: {account_number}',
                        'ur' => 'اکاؤنٹ نمبر: {account_number}',
                        'ar' => 'رقم الحساب: {account_number}',
                    ],

                    'bank_step_branch_name' => [
                        'en' => 'Branch Name: {branch_name}',
                        'bn' => 'শাখার নাম: {branch_name}',
                        'hi' => 'शाखा का नाम: {branch_name}',
                        'ur' => 'برانچ کا نام: {branch_name}',
                        'ar' => 'اسم الفرع: {branch_name}',
                    ],

                    'bank_step_routing_number' => [
                        'en' => 'Routing Number: {routing_number}',
                        'bn' => 'রাউটিং নম্বর: {routing_number}',
                        'hi' => 'रूटिंग नंबर: {routing_number}',
                        'ur' => 'روٹنگ نمبر: {routing_number}',
                        'ar' => 'رقم التوجيه: {routing_number}',
                    ],

                    'bank_step_swift_code' => [
                        'en' => 'Swift Code: {swift_code}',
                        'bn' => 'সুইফট কোড: {swift_code}',
                        'hi' => 'स्विफ्ट कोड: {swift_code}',
                        'ur' => 'سوئفٹ کوڈ: {swift_code}',
                        'ar' => 'رمز السويفت: {swift_code}',
                    ],

                    'bank_step_amount' => [
                        'en' => 'Amount: {amount} {currency}',
                        'bn' => 'পরিমাণ: {amount} {currency}',
                        'hi' => 'राशि: {amount} {currency}',
                        'ur' => 'رقم: {amount} {currency}',
                        'ar' => 'المبلغ: {amount} {currency}',
                    ],

                    'bank_step_slip' => [
                        'en' => 'Upload the Payment Slip in the box below and press Submit',
                        'bn' => 'নিচের বক্সে পেমেন্ট স্লিপ আপলোড করুন এবং জমা দিন চাপুন।',
                        'hi' => 'नीचे दिए गए बॉक्स में भुगतान रसीद अपलोड करें और "सबमिट" दबाएँ।',
                        'ur' => 'نیچے دیے گئے باکس میں ادائیگی کی رسید اپ لوڈ کریں اور "Submit" دبائیں۔',
                        'ar' => 'قم برفع إيصال الدفع في المربع أدناه ثم اضغط على "إرسال".',
                    ],
                ];

                $instructions = [
                    [
                        'icon' => '',
                        'text' => 'bank_step_bank_name',
                        'copy' => true,
                        'value' => $data['options']['bank_name'],
                        'vars' => [
                            '{bank_name}' => $data['options']['bank_name']
                        ]
                    ],
                    [
                        'icon' => '',
                        'text' => 'bank_step_account_name',
                        'copy' => true,
                        'value' => $data['options']['account_holder_name'],
                        'vars' => [
                            '{account_holder_name}' => $data['options']['account_holder_name']
                        ]
                    ],
                    [
                        'icon' => '',
                        'text' => 'bank_step_account_number',
                        'copy' => true,
                        'value' => $data['options']['account_number'],
                        'vars' => [
                            '{account_number}' => $data['options']['account_number']
                        ]
                    ],
                    [
                        'icon' => '',
                        'text' => 'bank_step_branch_name',
                        'copy' => true,
                        'value' => $data['options']['branch_name'],
                        'vars' => [
                            '{branch_name}' => $data['options']['branch_name']
                        ]
                    ],
                    [
                        'icon' => '',
                        'text' => 'bank_step_routing_number',
                        'copy' => true,
                        'value' => $data['options']['routing_number'],
                        'vars' => [
                            '{routing_number}' => $data['options']['routing_number']
                        ]
                    ],
                    [
                        'icon' => '',
                        'text' => 'bank_step_swift_code',
                        'copy' => true,
                        'value' => $data['options']['swift_code'],
                        'vars' => [
                            '{swift_code}' => $data['options']['swift_code']
                        ]
                    ],
                    [
                        'icon' => '',
                        'text' => 'bank_step_amount',
                        'copy' => true,
                        'value' => $data['transaction']['local_net_amount'],
                        'vars' => [
                            '{amount}' => number_format($data['transaction']['local_net_amount'], 2),
                            '{currency}' => $data['transaction']['local_currency']
                        ]
                    ],
                    [
                        'icon' => '',
                        'text' => 'bank_step_slip',
                        'copy' => false,
                    ],
                ];

                $gateway_info = [
                    'gateway_type' => 'manual',
                    'verify_by' => 'slip',
                ];
            } else {
                return false;
            }
        }

        $lang_text['verify'] = [
            'en' => 'Verify',
            'bn' => 'যাচাই করুন',
            'hi' => 'सत्यापित करें',
            'ur' => 'تصدیق کریں',
            'ar' => 'تحقق',
        ];

        $lang_text['transaction_id'] = [
            'en' => 'Transaction ID',
            'bn' => 'ট্রানজ্যাকশন আইডি',
            'hi' => 'लेन-देन आईडी',
            'ur' => 'لین دین آئی ڈی',
            'ar' => 'معرّف المعاملة',
        ];

        $lang_text['enter_transaction_id'] = [
            'en' => 'Enter transaction ID',
            'bn' => 'ট্রানজ্যাকশন আইডি লিখুন',
            'hi' => 'लेन-देन आईडी दर्ज करें',
            'ur' => 'لین دین آئی ڈی درج کریں',
            'ar' => 'أدخل معرّف المعاملة',
        ];

        $lang_text['upload_slip'] = [
            'en' => 'Upload Payment Slip',
            'bn' => 'পেমেন্ট স্লিপ আপলোড করুন',
            'hi' => 'भुगतान स्लिप अपलोड करें',
            'ur' => 'ادائیگی سلپ اپ لوڈ کریں',
            'ar' => 'ارفع إيصال الدفع',
        ];

        $lang_text['mobile_number'] = [
            'en' => 'Mobile Number',
            'bn' => 'মোবাইল নম্বর',
            'hi' => 'मोबाइल नंबर',
            'ur' => 'موبائل نمبر',
            'ar' => 'رقم الجوال',
        ];

        $lang_text['submit'] = [
            'en' => 'Submit',
            'bn' => 'জমা দিন',
            'hi' => 'जमा करें',
            'ur' => 'جمع کریں',
            'ar' => 'إرسال',
        ];

        $language = resolveModuleLanguage($data['brand']['locale']['language'], $supported_languages);

        // Build $lang array for developer
        $lang = buildLangArray($lang_text, $language);

        $data['lang'] = $lang; // or whatever new value

        // If you also want to keep discount in sync (optional)
        //$data['transaction']['discount_amount'] = number_format((float)$data['transaction']['discount_amount'],2,'.','');

        if (is_callable([$gateway, 'instructions'])) {
            $instructions = $gateway->instructions($data);
        }

        if (isset($instructions)) {
            echo '<ol class="payment-instructions">';

            $rowli = 0;

            foreach ($instructions as $step) {
                $rowli = $rowli + 1;

                // Resolve language directly
                $text = $lang[$step['text']] ?? $step['text'];

                // Replace variables
                if (!empty($step['vars'])) {
                    foreach ($step['vars'] as $k => $v) {
                        $text = str_replace($k, '<span class="dynamic-value">' . $v . '</span>', $text);
                    }
                }

                echo '<li class="li-' . $rowli . '">';
                echo ($step['icon'] == "") ? '<div class="dot"></div>' : $step['icon'];

                echo '<p>';
                echo $text;

                /* Copy button */
                if (!empty($step['copy']) && isset($step['value'])) {
                    echo ' <span class="button-icon"
                            onclick="copy_value(\'' . htmlspecialchars($step['value'], ENT_QUOTES) . '\')">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path stroke="none" d="M0 0h24v24H0z" fill="none"/>
                                <path d="M7 9.667a2.667 2.667 0 0 1 2.667 -2.667h8.666a2.667 2.667 0 0 1 2.667 2.667v8.666a2.667 2.667 0 0 1 -2.667 2.667h-8.666a2.667 2.667 0 0 1 -2.667 -2.667l0 -8.666"/>
                                <path d="M4.012 16.737a2.005 2.005 0 0 1 -1.012 -1.737v-10c0 -1.1 .9 -2 2 -2h10c.75 0 1.158 .385 1.5 1"/>
                            </svg>
                        </span>';
                }

                /* Action button */
                if (!empty($step['action'])) {
                    $action = $step['action'];

                    if ($action['type'] === 'image' && !empty($action['value'])) {
                        echo ' <span class="button-icon"
                                onclick="pp_show_image(\'' . htmlspecialchars($action['value'], ENT_QUOTES) . '\')">
                                ' . $action['label'] . '
                            </span>';
                    } else {
                        echo '<style>.li-' . $rowli . '{display: none !important;}</style>';
                    }
                }

                echo '</p>';
                echo '</li>';

            }

            echo '</ol>';

            echo '
                    <div id="pp-image-modal" class="pp-modal" style="display:none;">
                        <div class="pp-modal-content">
                            <span class="pp-close" onclick="pp_close_image()">&times;</span>
                            <div class="pp-model-image-b"><img id="pp-modal-image" src="" alt="Preview"></div>
                        </div>
                    </div>

                    <script data-cfasync="false">
                        function pp_show_image(src) {
                            const modal = document.getElementById("pp-image-modal");
                            const img = document.getElementById("pp-modal-image");

                            img.src = src;
                            modal.style.display = "flex";
                        }

                        function pp_close_image() {
                            document.getElementById("pp-image-modal").style.display = "none";
                        }
                    </script>
                ';
        }

        if (isset($gateway_info)) {
            if (isset($gateway_info['gateway_type']) && $gateway_info['gateway_type'] == "automation") {
                echo '
                        <form class="payment-form-submit" method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="action-v2" value="transaction-verify">
                            <input type="hidden" name="gateway-id" value="' . $data['gateway']['gateway_id'] . '">
                            <input type="hidden" name="transaction-id" value="' . $data['transaction']['ref'] . '">

                            <div class="form-group  mt-3" style="display: none">
                                <label class="form-label">' . $data['lang']['mobile_number'] . '</label>
                                <div class="form-control-wrap">
                                    <input type="text" class="form-control" name="mobile_number" placeholder="' . $data['lang']['mobile_number'] . '">
                                </div>
                            </div>

                            <div class="form-group  mt-3">
                                <label class="form-label">' . $data['lang']['transaction_id'] . '</label>
                                <div class="form-control-wrap">
                                    <input type="text" class="form-control" name="trxid" placeholder="' . $data['lang']['enter_transaction_id'] . '" required="">
                                </div>
                            </div>

                            <button class="btn btn-primary w-100 payment-form-btn mt-3" type="submit">' . $data['lang']['verify'] . '</button>
                        </form>

                        <script data-cfasync="false">
                            document.addEventListener("DOMContentLoaded", function() {
                                const form = document.querySelector(".payment-form-submit");
                                const mobileWrapper = form.querySelector(`.form-group[style*="display: none"]`);
                                const submitBtn = form.querySelector(".payment-form-btn");

                                form.addEventListener("submit", function(e) {
                                    e.preventDefault();

                                    const formData = new FormData(form);

                                    submitBtn.innerHTML = `<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>`;

                                    fetch("", { // replace "" with your PHP AJAX URL if needed
                                        method: "POST",
                                        body: formData
                                    })
                                    .then(res => res.json())
                                    .then(data => {
                                        submitBtn.innerHTML = `' . $data['lang']['verify'] . '`;

                                        if(data.status === "true") {
                                            // Verified successfully
                                            success(data); // pass data if needed
                                        } else if(data.status === "false") {
                                            // Failed verification
                                            if(data.visible_number && data.visible_number === "true") {
                                                mobileWrapper.style.display = "block";
                                            }
                                            // Call failed handler with title & message
                                            failed(data.title, data.message);
                                        } else {
                                            // Unexpected response
                                            failed("Unexpected Response", "Please try again later.");
                                        }
                                    })
                                    .catch(err => {
                                        submitBtn.innerHTML = `' . $data['lang']['verify'] . '`;
                                        console.error(err);
                                        failed("Request Error", "Something went wrong. Please try again.");
                                    });
                                });
                            });

                        </script>

                    ';
            }
            if (isset($gateway_info['gateway_type']) && $gateway_info['gateway_type'] == "manual") {
                if (isset($gateway_info['verify_by']) && $gateway_info['verify_by'] == "trxid") {
                    // When the gateway is set to auto, remember the expected amount
                    // so an incoming bank SMS can be matched back to this order
                    // while it is still open.
                    if (($gateway_info['tab'] ?? '') === 'bank'
                        && !empty($gateway_info['sender_key'])
                        && ($data['options']['verification_mode'] ?? 'manual') === 'auto') {
                        try {
                            pp_register_bank_auto_checkout(
                                (string) $data['transaction']['ref'],
                                $data['gateway'],
                                $data['transaction']['local_net_amount'] ?? $data['transaction']['amount'] ?? 0,
                                $data['transaction']['processing_fee'] ?? 0,
                                $data['transaction']['discount_amount'] ?? 0
                            );
                        } catch (Throwable $error) {
                            error_log('Could not register bank checkout for SMS verification: ' . $error->getMessage());
                        }
                    }

                    echo '
                            <form class="payment-form-submit" method="POST" enctype="multipart/form-data">
                                <input type="hidden" name="action-v2" value="transaction-verify">
                                <input type="hidden" name="gateway-id" value="' . $data['gateway']['gateway_id'] . '">
                                <input type="hidden" name="transaction-id" value="' . $data['transaction']['ref'] . '">

                                <div class="form-group  mt-3">
                                    <label class="form-label">' . $data['lang']['transaction_id'] . '</label>
                                    <div class="form-control-wrap">
                                        <input type="text" class="form-control" name="trxid" placeholder="' . $data['lang']['enter_transaction_id'] . '" required="">
                                    </div>
                                </div>

                                <button class="btn btn-primary w-100 payment-form-btn mt-3" type="submit">' . $data['lang']['submit'] . '</button>
                            </form>

                            <script data-cfasync="false">
                                document.addEventListener("DOMContentLoaded", function() {
                                    const form = document.querySelector(".payment-form-submit");
                                    const mobileWrapper = form.querySelector(`.form-group[style*="display: none"]`);
                                    const submitBtn = form.querySelector(".payment-form-btn");

                                    form.addEventListener("submit", function(e) {
                                        e.preventDefault();

                                        const formData = new FormData(form);

                                        submitBtn.innerHTML = `<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>`;

                                        fetch("", { // replace "" with your PHP AJAX URL if needed
                                            method: "POST",
                                            body: formData
                                        })
                                        .then(res => res.json())
                                        .then(data => {
                                            submitBtn.innerHTML = `' . $data['lang']['verify'] . '`;

                                            if(data.status === "true") {
                                                // Verified successfully
                                                success(data); // pass data if needed
                                            } else if(data.status === "false") {
                                                // Call failed handler with title & message
                                                failed(data.title, data.message);
                                            } else {
                                                // Unexpected response
                                                failed("Unexpected Response", "Please try again later.");
                                            }
                                        })
                                        .catch(err => {
                                            submitBtn.innerHTML = `' . $data['lang']['verify'] . '`;
                                            console.error(err);
                                            failed("Request Error", "Something went wrong. Please try again.");
                                        });
                                    });
                                });

                            </script>
                        ';
                } else {
                    if (isset($gateway_info['verify_by']) && $gateway_info['verify_by'] == "slip") {
                        echo '
                                <form class="payment-form-submit" method="POST" enctype="multipart/form-data">
                                    <input type="hidden" name="action-v2" value="transaction-verify">
                                    <input type="hidden" name="gateway-id" value="' . $data['gateway']['gateway_id'] . '">
                                    <input type="hidden" name="transaction-id" value="' . $data['transaction']['ref'] . '">

                                    <div class="form-group  mt-3">
                                        <label class="form-label">' . $data['lang']['upload_slip'] . '</label>
                                        <div class="form-control-wrap">
                                            <input type="file" class="form-control" name="slip" accept = "image/*" placeholder="' . $data['lang']['upload_slip'] . '" required="">
                                        </div>
                                    </div>

                                    <button class="btn btn-primary w-100 payment-form-btn mt-3" type="submit">' . $data['lang']['submit'] . '</button>
                                </form>

                                <script data-cfasync="false">
                                    document.addEventListener("DOMContentLoaded", function() {
                                        const form = document.querySelector(".payment-form-submit");
                                        const mobileWrapper = form.querySelector(`.form-group[style*="display: none"]`);
                                        const submitBtn = form.querySelector(".payment-form-btn");

                                        form.addEventListener("submit", function(e) {
                                            e.preventDefault();

                                            const formData = new FormData(form);

                                            submitBtn.innerHTML = `<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>`;

                                            fetch("", { // replace "" with your PHP AJAX URL if needed
                                                method: "POST",
                                                body: formData
                                            })
                                            .then(res => res.json())
                                            .then(data => {
                                                submitBtn.innerHTML = `' . $data['lang']['verify'] . '`;

                                                if(data.status === "true") {
                                                    // Verified successfully
                                                    success(data); // pass data if needed
                                                } else if(data.status === "false") {
                                                    // Call failed handler with title & message
                                                    failed(data.title, data.message);
                                                } else {
                                                    // Unexpected response
                                                    failed("Unexpected Response", "Please try again later.");
                                                }
                                            })
                                            .catch(err => {
                                                submitBtn.innerHTML = `' . $data['lang']['verify'] . '`;
                                                console.error(err);
                                                failed("Request Error", "Something went wrong. Please try again.");
                                            });
                                        });
                                    });

                                </script>
                            ';
                    }
                }
            }
        }

        if (isset($_GET['pp_callback'])) {
            if (is_callable([$gateway, 'callback'])) {
                $gateway->callback($data);
            }
        } else {
            if (is_callable([$gateway, 'process_payment'])) {
                $gateway->process_payment($data);
            }
        }
    } else {
        return false;
    }
}

function pp_renderFormFields(string $type = '', array $data = [])
{
    if ($type == "payment-link") {
        $paymentLinkID = $data['paymentLink']['pid'] ?? '';
        $fields = $data['paymentLink']['fields'] ?? '';

        echo "<input type='hidden' name='action-v2' value='payment-link'>";
        echo "<input type='hidden' name='itemid' value='" . $paymentLinkID . "'>";

        echo '<div class="mb-3">';
        echo "<label class='form-label' for='full-name'>" . $data['lang']['full_name'] . " <span class='text-danger'>*</span></label>";
        echo "<input type='text' name='full-name' id='full-name' class='form-control' required>";
        echo '</div>';

        echo '<div class="mb-3">';
        echo "<label class='form-label' for='email-address'>" . $data['lang']['email_address'] . " <span class='text-danger'>*</span></label>";
        echo "<input type='email' name='email-address' id='email-address' class='form-control' required>";
        echo '</div>';

        echo '<div class="mb-3">';
        echo "<label class='form-label' for='mobile-number'>" . $data['lang']['mobile_number'] . " <span class='text-danger'>*</span></label>";
        echo "<input type='text' name='mobile-number' id='mobile-number' class='form-control' required>";
        echo '</div>';

        echo '<div class="mb-3">';
        echo "<label class='form-label' for='mobile-number'>" . $data['lang']['amount'] . " <span class='text-danger'>*</span></label>";
        echo '
                    <div class="input-group mb-2">
                        <span class="input-group-text"> ' . $data['paymentLink']['currency'] . ' </span>
                        <input type="text" class="form-control" placeholder="Amount" value="' . money_round($data['paymentLink']['total'], 2) . '" autocomplete="off" readonly>
                    </div>';
        echo '</div>';

        foreach ($fields as $field) {
            $name = htmlspecialchars($field['name']);
            $label = htmlspecialchars($field['label']);
            $type = $field['type'];
            $required = (!empty($field['required']) && $field['required'] !== 'false') ? 'required' : '';

            echo '<div class="mb-3">';

            // Show label for all except checkbox (we put label inside input for checkbox)
            if ($type == 'checkbox') {
                echo "<label class='form-label' for='{$name}'>{$label}";
                if ($required)
                    echo ' <span class="text-danger">*</span>';
                echo "</label>";
            }

            switch ($type) {

                case 'text':
                    echo "<input type='text' name='{$name}' id='{$name}' class='form-control' {$required}>";
                    break;

                case 'textarea':
                    echo "<textarea name='{$name}' id='{$name}' class='form-control' {$required}></textarea>";
                    break;

                case 'select':
                    echo "<select name='{$name}' id='{$name}' class='form-control' {$required}>";
                    if (!empty($field['options'])) {
                        foreach ($field['options'] as $opt) {
                            echo "<option value='" . htmlspecialchars($opt) . "'>" . htmlspecialchars($opt) . "</option>";
                        }
                    }
                    echo "</select>";
                    break;

                case 'checkbox':
                    if (!empty($field['options'])) {
                        foreach ($field['options'] as $opt) {

                            $optValue = htmlspecialchars($opt);
                            $optId = $name . '_' . preg_replace('/\s+/', '_', strtolower($opt));

                            echo "<div class='form-check'>";
                            echo "<input
                                        type='checkbox'
                                        name='{$name}[]'
                                        id='{$optId}'
                                        class='form-check-input'
                                        value='{$optValue}'
                                        {$required}
                                    >";
                            echo "<label class='form-check-label' for='{$optId}'>{$optValue}</label>";
                            echo "</div>";
                        }
                    }
                    break;

                case 'radio':
                    if (!empty($field['options'])) {
                        foreach ($field['options'] as $opt) {
                            $radioId = $name . '_' . preg_replace('/\s+/', '_', strtolower($opt));
                            echo "<div class='form-check'>";
                            echo "<input type='radio' name='{$name}' id='{$radioId}' class='form-check-input' value='" . htmlspecialchars($opt) . "' {$required}>";
                            echo "<label class='form-check-label' for='{$radioId}'>" . htmlspecialchars($opt) . "</label>";
                            echo "</div>";
                        }
                    }
                    break;

                case 'file':
                    $accept = '';
                    if (!empty($field['options'])) {
                        $exts = array_map(function ($e) {
                            return "." . $e; }, $field['options']);
                        $accept = 'accept="' . implode(',', $exts) . '"';
                    }
                    echo "<input type='file' name='{$name}' id='{$name}' class='form-control' {$accept} {$required}>";
                    break;

                default:
                    echo "<input type='text' name='{$name}' id='{$name}' class='form-control' {$required}>";
                    break;
            }

            // Optional context hint (for invoice, payment_link, etc.)
            if (!empty($field['hint'])) {
                echo "<small class='form-text text-muted'>{$field['hint']}</small>";
            }

            echo '</div>';
        }
    }

    if ($type == "payment-link-default") {
        $paymentLinkID = $data['paymentLink']['pid'] ?? '';
        $currency = $data['paymentLink']['currency'] ?? '';

        echo "<input type='hidden' name='action-v2' value='payment-link-default'>";
        echo "<input type='hidden' name='itemid' value='" . $paymentLinkID . "'>";

        echo '<div class="mb-3">';
        echo "<label class='form-label' for='full-name'>" . $data['lang']['full_name'] . " <span class='text-danger'>*</span></label>";
        echo "<input type='text' name='full-name' id='full-name' class='form-control' required>";
        echo '</div>';

        echo '<div class="mb-3">';
        echo "<label class='form-label' for='email-address'>" . $data['lang']['email_address'] . " <span class='text-danger'>*</span></label>";
        echo "<input type='email' name='email-address' id='email-address' class='form-control' required>";
        echo '</div>';

        echo '<div class="mb-3">';
        echo "<label class='form-label' for='mobile-number'>" . $data['lang']['mobile_number'] . " <span class='text-danger'>*</span></label>";
        echo "<input type='text' name='mobile-number' id='mobile-number' class='form-control' required>";
        echo '</div>';

        echo '<div class="mb-3">';
        echo "<label class='form-label' for='mobile-number'>" . $data['lang']['amount'] . " <span class='text-danger'>*</span></label>";
        echo '
                    <div class="input-group mb-2">
                        <span class="input-group-text"> ' . $data['paymentLink']['currency'] . ' </span>
                        <input type="number" name="amount" class="form-control" placeholder="Amount" value="0" autocomplete="off">
                    </div>';
        echo '</div>';
    }

    if ($type == "invoice") {
        $invoiceID = $data['invoice']['iid'] ?? '';

        echo "<input type='hidden' name='action-v2' value='invoice'>";
        echo "<input type='hidden' name='itemid' value='" . $invoiceID . "'>";
    }
}

$GLOBALS['__actions'] = [];
$GLOBALS['__filters'] = [];

function add_action(string $hook, callable $callback, int $priority = 10)
{
    $GLOBALS['__actions'][$hook][$priority][] = $callback;
}

function do_action(string $hook, ...$args)
{
    if (empty($GLOBALS['__actions'][$hook])) {
        return;
    }

    ksort($GLOBALS['__actions'][$hook]);

    foreach ($GLOBALS['__actions'][$hook] as $callbacks) {
        foreach ($callbacks as $callback) {
            try {
                call_user_func_array($callback, $args);
            } catch (Throwable $e) {
                // prevent plugin crash
                error_log('Action error [' . $hook . ']: ' . $e->getMessage());
            }
        }
    }
}

function add_filter(string $hook, callable $callback, int $priority = 10)
{
    $GLOBALS['__filters'][$hook][$priority][] = $callback;
}

function apply_filters(string $hook, $value, ...$args)
{
    if (empty($GLOBALS['__filters'][$hook])) {
        return $value;
    }

    ksort($GLOBALS['__filters'][$hook]);

    foreach ($GLOBALS['__filters'][$hook] as $callbacks) {
        foreach ($callbacks as $callback) {
            try {
                $value = call_user_func($callback, $value, ...$args);
            } catch (Throwable $e) {
                error_log('Filter error [' . $hook . ']: ' . $e->getMessage());
            }
        }
    }

    return $value;
}

/*
add_filter('invoice.total', function ($total, $invoice) {
    return $total + 10;
});
add_action('invoice.updated', function ($invoice) {
    error_log('Wallet credited for invoice '.$invoice['id']);
});
*/

/*
 * Notification & Instant Alert Channels (ported from samsusiyam/PipraPay)
 * These back the System Settings -> Notification page and the
 * system-settings-notification-* adapter actions. Credentials default to
 * the get_env() option store, but can be overridden per-call.
 */

    function pp_send_telegram($text, $chatId = null, $botToken = null, $topicId = null) {
        $token = !empty($botToken) ? $botToken : get_env('notification_telegram_token');
        $chat = !empty($chatId) ? $chatId : get_env('notification_telegram_chat_id');
        $topic = !empty($topicId) ? $topicId : get_env('notification_telegram_topic_id');

        if (empty($token) || $token === '--' || empty($chat) || $chat === '--') {
            return ['status' => false, 'message' => 'Telegram bot token or chat ID is not configured.'];
        }

        $url = "https://api.telegram.org/bot" . trim($token) . "/sendMessage";
        $payload = [
            'chat_id' => trim($chat),
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => false
        ];

        if (!empty($topic) && $topic !== '--') {
            $payload['message_thread_id'] = trim($topic);
        }

        if (!function_exists('curl_init')) {
            return ['status' => false, 'message' => 'PHP cURL extension is required for Telegram notifications.'];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT => 'PipraPay-Notification/3.0'
        ]);
        $res = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        $json = json_decode($res, true);
        if ($httpCode === 200 && isset($json['ok']) && $json['ok'] == true) {
            return ['status' => true, 'message' => 'Telegram message sent successfully.'];
        }
        return ['status' => false, 'message' => $json['description'] ?? ($err ?: "Telegram API returned HTTP $httpCode: $res")];
    }

    function pp_send_discord($title, $description, $fields = [], $color = 3066993, $webhookUrl = null) {
        $url = !empty($webhookUrl) ? $webhookUrl : get_env('notification_discord_webhook');
        if (empty($url) || $url === '--') {
            return ['status' => false, 'message' => 'Discord webhook URL is not configured.'];
        }

        $botName = get_env('notification_discord_bot_name') ?: 'PipraPay Alerts';
        if ($botName === '--') $botName = 'PipraPay Alerts';

        $embed = [
            'title' => $title,
            'description' => $description,
            'color' => $color,
            'fields' => $fields,
            'timestamp' => date('c'),
            'footer' => [
                'text' => 'PipraPay Notification Engine'
            ]
        ];

        $payload = [
            'username' => $botName,
            'embeds' => [$embed]
        ];

        if (!function_exists('curl_init')) {
            return ['status' => false, 'message' => 'PHP cURL extension is required for Discord webhook.'];
        }

        $ch = curl_init(trim($url));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT => 'PipraPay-Notification/3.0'
        ]);
        $res = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($httpCode >= 200 && $httpCode < 300) {
            return ['status' => true, 'message' => 'Discord notification sent successfully.'];
        }
        $json = json_decode($res, true);
        return ['status' => false, 'message' => $json['message'] ?? ($err ?: "Discord returned HTTP $httpCode: $res")];
    }

    function pp_send_whatsapp($phone, $message, $config = []) {
        $apiUrl = !empty($config['api_url']) ? $config['api_url'] : get_env('notification_whatsapp_api_url');
        $apiKey = !empty($config['api_key']) ? $config['api_key'] : get_env('notification_whatsapp_api_key');
        $sender = !empty($config['sender_id']) ? $config['sender_id'] : get_env('notification_whatsapp_sender');

        if (empty($apiUrl) || $apiUrl === '--') {
            return ['status' => false, 'message' => 'WhatsApp API URL is not configured.'];
        }

        if (empty($phone) || $phone === '--') {
            return ['status' => false, 'message' => 'WhatsApp target recipient phone number is missing.'];
        }

        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
        $url = str_replace(
            ['{phone}', '{to}', '{number}', '{message}', '{api_key}'],
            [urlencode($cleanPhone), urlencode($cleanPhone), urlencode($cleanPhone), urlencode($message), urlencode($apiKey)],
            $apiUrl
        );

        if (!function_exists('curl_init')) {
            return ['status' => false, 'message' => 'PHP cURL extension is required for WhatsApp API.'];
        }

        $ch = curl_init();
        if (strpos($apiUrl, '{phone}') !== false || strpos($apiUrl, '{to}') !== false || strpos($apiUrl, '{message}') !== false) {
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        } else {
            curl_setopt($ch, CURLOPT_URL, $apiUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            $postData = [
                'to' => $cleanPhone,
                'phone' => $cleanPhone,
                'number' => $cleanPhone,
                'message' => $message,
                'text' => $message,
                'api_key' => $apiKey,
                'token' => $apiKey,
                'sender' => $sender
            ];
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($postData));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
        curl_setopt($ch, CURLOPT_TIMEOUT, 12);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_USERAGENT, 'PipraPay-Notification/3.0');
        $res = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($httpCode >= 200 && $httpCode < 300) {
            return ['status' => true, 'message' => 'WhatsApp message sent successfully.'];
        }
        return ['status' => false, 'message' => $err ?: "WhatsApp API returned HTTP $httpCode: $res"];
    }

    function pp_send_email($to, $subject, $htmlBody, $config = []) {
        $fromName = !empty($config['from_name']) ? $config['from_name'] : (get_env('notification_email_from_name') ?: 'PipraPay');
        $fromEmail = !empty($config['from_email']) ? $config['from_email'] : (get_env('notification_email_from') ?: 'noreply@' . ($_SERVER['HTTP_HOST'] ?? 'piprapay.com'));
        if ($fromName === '--') $fromName = 'PipraPay';
        if ($fromEmail === '--') $fromEmail = 'noreply@' . ($_SERVER['HTTP_HOST'] ?? 'piprapay.com');

        $smtpHost = !empty($config['smtp_host']) ? $config['smtp_host'] : get_env('notification_email_smtp_host');
        $smtpPort = !empty($config['smtp_port']) ? $config['smtp_port'] : get_env('notification_email_smtp_port');
        $smtpUser = !empty($config['smtp_user']) ? $config['smtp_user'] : get_env('notification_email_smtp_user');
        $smtpPass = !empty($config['smtp_pass']) ? $config['smtp_pass'] : get_env('notification_email_smtp_pass');
        $smtpEnc  = !empty($config['smtp_enc']) ? $config['smtp_enc'] : get_env('notification_email_smtp_enc'); // ssl or tls

        // If SMTP credentials provided, try direct SMTP connection
        if (!empty($smtpHost) && $smtpHost !== '--') {
            try {
                $port = (!empty($smtpPort) && $smtpPort !== '--') ? (int)$smtpPort : 587;
                $scheme = ($smtpEnc === 'ssl' || $port === 465) ? 'ssl://' : '';
                $socket = @fsockopen($scheme . $smtpHost, $port, $errno, $errstr, 8);
                if (!$socket) {
                    return ['status' => false, 'message' => "Cannot connect to SMTP server ({$smtpHost}:{$port}). Error: {$errstr} ({$errno})"];
                }

                $read = function($sock) {
                    $s = '';
                    while ($line = fgets($sock, 515)) {
                        $s .= $line;
                        if (substr($line, 3, 1) === ' ') break;
                    }
                    return $s;
                };
                $write = function($sock, $cmd) {
                    fputs($sock, $cmd . "\r\n");
                };

                $read($socket);
                $write($socket, "EHLO " . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
                $read($socket);

                if ($smtpEnc === 'tls' || $port === 587) {
                    $write($socket, "STARTTLS");
                    $tlsRes = $read($socket);
                    if (strpos($tlsRes, '220') !== false) {
                        stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                        $write($socket, "EHLO " . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
                        $read($socket);
                    }
                }

                if (!empty($smtpUser) && $smtpUser !== '--') {
                    $write($socket, "AUTH LOGIN");
                    $read($socket);
                    $write($socket, base64_encode($smtpUser));
                    $read($socket);
                    $write($socket, base64_encode($smtpPass));
                    $authRes = $read($socket);

                    if (strpos($authRes, '235') === false) {
                        fclose($socket);
                        return ['status' => false, 'message' => "SMTP Authentication failed: " . trim($authRes)];
                    }
                }

                $write($socket, "MAIL FROM: <$fromEmail>");
                $fromRes = $read($socket);
                $write($socket, "RCPT TO: <$to>");
                $rcptRes = $read($socket);
                $write($socket, "DATA");
                $dataPrompt = $read($socket);

                $headers = "MIME-Version: 1.0\r\n";
                $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
                $headers .= "From: $fromName <$fromEmail>\r\n";
                $headers .= "To: <$to>\r\n";
                $headers .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
                $headers .= "Date: " . date('r') . "\r\n";

                $write($socket, $headers . "\r\n" . $htmlBody . "\r\n.");
                $dataRes = $read($socket);
                $write($socket, "QUIT");
                fclose($socket);

                if (strpos($dataRes, '250') !== false) {
                    return ['status' => true, 'message' => 'Email sent successfully via SMTP.'];
                }
                return ['status' => false, 'message' => "SMTP Error delivering message: " . trim($dataRes)];
            } catch (Throwable $e) {
                return ['status' => false, 'message' => "SMTP Exception: " . $e->getMessage()];
            }
        }

        // Fallback to PHP native mail() only if explicitly desired
        $headers  = "MIME-Version: 1.0\r\n";
        $headers .= "Content-type: text/html; charset=UTF-8\r\n";
        $headers .= "From: $fromName <$fromEmail>\r\n";
        $headers .= "Reply-To: $fromEmail\r\n";
        $headers .= "X-Mailer: PHP/" . phpversion();

        $sent = @mail($to, $subject, $htmlBody, $headers);
        if ($sent) {
            return ['status' => true, 'message' => 'Email sent successfully via server mail().'];
        }
        return ['status' => false, 'message' => 'No SMTP configured and PHP mail() is unavailable. Please configure SMTP host & credentials.'];
    }

    function pp_send_sms($to, $message, $config = []) {
        $gatewayUrl = !empty($config['api_url']) ? $config['api_url'] : get_env('notification_sms_api_url');
        $apiKey     = !empty($config['api_key']) ? $config['api_key'] : get_env('notification_sms_api_key');
        $senderId   = !empty($config['sender_id']) ? $config['sender_id'] : get_env('notification_sms_sender_id');

        if (empty($gatewayUrl) || $gatewayUrl === '--') {
            return ['status' => false, 'message' => 'SMS Gateway API URL is not configured.'];
        }

        if (empty($to) || $to === '--') {
            return ['status' => false, 'message' => 'Target phone number is missing.'];
        }

        $cleanPhone = preg_replace('/[^0-9]/', '', $to);
        $url = str_replace(
            ['{to}', '{phone}', '{number}', '{message}', '{api_key}', '{sender_id}'],
            [urlencode($cleanPhone), urlencode($cleanPhone), urlencode($cleanPhone), urlencode($message), urlencode($apiKey), urlencode($senderId)],
            $gatewayUrl
        );

        if (!function_exists('curl_init')) {
            return ['status' => false, 'message' => 'PHP cURL extension is required for SMS Gateway.'];
        }

        $ch = curl_init();
        if (strpos($gatewayUrl, '{to}') !== false || strpos($gatewayUrl, '{phone}') !== false || strpos($gatewayUrl, '{message}') !== false) {
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        } else {
            curl_setopt($ch, CURLOPT_URL, $gatewayUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            $postData = [
                'api_key'   => $apiKey,
                'to'        => $cleanPhone,
                'number'    => $cleanPhone,
                'message'   => $message,
                'sender_id' => $senderId
            ];
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
        }
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_USERAGENT, 'PipraPay-Notification/3.0');
        $res = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($httpCode >= 200 && $httpCode < 300) {
            return ['status' => true, 'message' => 'SMS dispatched successfully.'];
        }
        return ['status' => false, 'message' => $err ?: "SMS API returned HTTP $httpCode: $res"];
    }

class DB
{
    protected static ?PDO $pdo = null;

    protected static function pdo(): PDO
    {
        if (!self::$pdo) {
            self::$pdo = connectDatabase(); // your existing function
        }
        return self::$pdo;
    }

    public static function table(string $table): QueryBuilder
    {
        global $db_prefix;
        return new QueryBuilder($db_prefix . $table, self::pdo());
    }

    /* ========================
    TRANSACTIONS
    ======================== */

    public static function beginTransaction(): void
    {
        self::pdo()->beginTransaction();
    }

    public static function commit(): void
    {
        self::pdo()->commit();
    }

    public static function rollBack(): void
    {
        self::pdo()->rollBack();
    }
}
class QueryBuilder
{
    protected PDO $pdo;
    protected string $table;

    protected array $wheres = [];
    protected array $bindings = [];
    protected array $orders = [];

    protected ?int $limit = null;
    protected ?int $offset = null;

    public function __construct(string $table, PDO $pdo)
    {
        $this->table = $table;
        $this->pdo = $pdo;
    }

    /* ========================
    WHERE
    ======================== */

    public function where(string $column, $operator, $value = null): self
    {
        if ($value === null) {
            $value = $operator;
            $operator = '=';
        }

        $this->wheres[] = ['AND', "$column $operator ?"];
        $this->bindings[] = $value;

        return $this;
    }

    public function orWhere(string $column, $operator, $value = null): self
    {
        if ($value === null) {
            $value = $operator;
            $operator = '=';
        }

        $this->wheres[] = ['OR', "$column $operator ?"];
        $this->bindings[] = $value;

        return $this;
    }

    public function whereIn(string $column, array $values): self
    {
        $placeholders = implode(',', array_fill(0, count($values), '?'));

        $this->wheres[] = ['AND', "$column IN ($placeholders)"];
        $this->bindings = array_merge($this->bindings, $values);

        return $this;
    }

    /* ========================
    ORDER / LIMIT
    ======================== */

    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $this->orders[] = "$column " . strtoupper($direction);
        return $this;
    }

    public function limit(int $limit): self
    {
        $this->limit = $limit;
        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offset = $offset;
        return $this;
    }

    /* ========================
    READ
    ======================== */

    public function get(): array
    {
        $sql = $this->buildSelect();
        $rows = $this->run($sql, true, true);
        $this->reset();

        return $rows;
    }

    public function first(): ?object
    {
        $this->limit = 1;
        $sql = $this->buildSelect();

        $row = $this->run($sql, true, false);
        $this->reset();

        return $row ?: null;
    }

    public function count(): int
    {
        $sql = "SELECT COUNT(*) AS total FROM {$this->table}";
        $sql .= $this->compileWhere();

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($this->bindings);

        $this->reset();
        return (int) $stmt->fetch(PDO::FETCH_OBJ)->total;
    }

    public function exists(): bool
    {
        return $this->count() > 0;
    }

    /* ========================
    INSERT
    ======================== */

    public function insert(array $data): bool
    {
        $columns = array_keys($data);
        $placeholders = implode(',', array_fill(0, count($columns), '?'));

        $sql = "INSERT INTO {$this->table} (" .
            implode(',', $columns) .
            ") VALUES ($placeholders)";

        return $this->run($sql, false, false, array_values($data));
    }

    /* ========================
    UPDATE
    ======================== */

    public function update(array $data): bool
    {
        $sets = [];

        foreach ($data as $col => $val) {
            $sets[] = "$col = ?";
            $this->bindings[] = $val;
        }

        $sql = "UPDATE {$this->table} SET " . implode(', ', $sets);
        $sql .= $this->compileWhere();

        $result = $this->run($sql, false, false);
        $this->reset();

        return $result;
    }

    /* ========================
    DELETE
    ======================== */

    public function delete(): bool
    {
        $sql = "DELETE FROM {$this->table}";
        $sql .= $this->compileWhere();

        $result = $this->run($sql, false, false);
        $this->reset();

        return $result;
    }

    /* ========================
    INTERNAL
    ======================== */

    protected function buildSelect(): string
    {
        $sql = "SELECT * FROM {$this->table}";
        $sql .= $this->compileWhere();

        if ($this->orders) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orders);
        }

        if ($this->limit !== null) {
            $sql .= " LIMIT {$this->limit}";
        }

        if ($this->offset !== null) {
            $sql .= " OFFSET {$this->offset}";
        }

        return $sql;
    }

    protected function compileWhere(): string
    {
        if (!$this->wheres) {
            return '';
        }

        $sql = ' WHERE ';
        foreach ($this->wheres as $i => [$type, $condition]) {
            $sql .= ($i === 0 ? '' : " $type ") . $condition;
        }

        return $sql;
    }

    protected function run(
        string $sql,
        bool $fetch,
        bool $fetchAll,
        array $bindings = []
    ) {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bindings ?: $this->bindings);

        if (!$fetch) {
            return true;
        }

        return $fetchAll
            ? $stmt->fetchAll(PDO::FETCH_OBJ)
            : $stmt->fetch(PDO::FETCH_OBJ);
    }

    protected function reset(): void
    {
        $this->wheres = [];
        $this->bindings = [];
        $this->orders = [];
        $this->limit = null;
        $this->offset = null;
    }
}


/**
 * Record an in-admin notification.
 *
 * Distinct from the outbound alert channels in System Settings -> Notification:
 * those push to Telegram, Discord, WhatsApp and mail, while this fills the
 * notification bell inside the admin panel.
 *
 * Lazily requires its module so the common case, where nothing is being
 * recorded, pays no cost.
 */
function addNotification($title, $message, $type = "info", $context = [])
{
    require_once __DIR__ . '/pp-notifications.php';

    $stored = storeNotification($title, $message, $type, $context);

    // Mirror payment notifications to the brand's Telegram chat(s). Failure
    // here must never affect the stored notification.
    try {
        $brandId = trim((string) ($context['brand_id'] ?? ''));
        if ($brandId !== '') {
            $tLower = strtolower((string) $title);
            $txRef = trim((string) ($context['tx_ref'] ?? ''));
            if (strpos($tLower, 'payment successful') !== false || strpos($tLower, 'payment received') !== false || strpos($tLower, 'payment approved') !== false) {
                ppSendTelegramAlert($brandId, (string) $title, (string) $message, 'completed', null, $txRef);
            } elseif (strpos($tLower, 'pending review') !== false || strpos($tLower, 'payment pending') !== false) {
                ppSendTelegramAlert($brandId, (string) $title, (string) $message, 'pending', null, $txRef);
            }
        }
    } catch (Throwable $ignore) {
    }

    return $stored;
}
function pp_match_masked_account(string $fullAccount, string $maskedAccount): bool {
    $full   = preg_replace('/[\s\-]+/', '', trim($fullAccount));
    $masked = preg_replace('/[\s\-]+/', '', trim($maskedAccount));
    if ($full === '' || $masked === '') return false;
    if (strcasecmp($full, $masked) === 0) return true;

    
    $parts = preg_split('/[*xX\x{00D7}]+/u', $masked);
    if (!$parts || count($parts) < 2) {
        return strcasecmp($full, $masked) === 0;
    }
    $escaped = array_map(fn($p) => preg_quote($p, '/'), $parts);
    $regex   = '/^' . implode('.*', $escaped) . '$/i';
    return (bool)preg_match($regex, $full);
}

function pp_bank_auto_checkout_table(): string {
    global $db_prefix;
    static $table;
    if ($table !== null) return $table;
    if (!preg_match('/\A[a-zA-Z0-9_]*\z/', $db_prefix)) {
        throw new RuntimeException('Invalid database prefix.');
    }
    $name = "`{$db_prefix}bank_auto_checkout`";
    $db = connectDatabase();
    try {
        $db->query("SELECT 1 FROM $name LIMIT 0");
        return $table = $name;
    } catch (PDOException $error) {
        if ((int) ($error->errorInfo[1] ?? 0) !== 1146) throw $error;
    }
    $db->exec("CREATE TABLE IF NOT EXISTS $name (
        transaction_id BIGINT UNSIGNED NOT NULL,
        gateway_id VARCHAR(50) NOT NULL,
        expected_amount DECIMAL(20,8) NOT NULL,
        processing_fee DECIMAL(20,8) NOT NULL,
        discount_amount DECIMAL(20,8) NOT NULL,
        expires_at DATETIME NOT NULL,
        PRIMARY KEY (transaction_id, gateway_id),
        KEY gateway_expiry (gateway_id, expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $table = $name;
}

function pp_register_bank_auto_checkout(string $reference, array $gateway, $amount, $fee, $discount): void {
    global $db_prefix;
    $table = pp_bank_auto_checkout_table();
    $db = connectDatabase();
    $checkoutMinutes = (int) get_env('checkout_expiry_time', $gateway['brand_id']);
    $window = $checkoutMinutes > 0 ? min(10, $checkoutMinutes) : 10;
    $now = getCurrentDatetime();
    $expiry = gmdate('Y-m-d H:i:s', time() + $window * 60);
    $oldest = $checkoutMinutes > 0
        ? gmdate('Y-m-d H:i:s', time() - $checkoutMinutes * 60)
        : '1970-01-01 00:00:00';
    $expiryExpression = $checkoutMinutes > 0
        ? "LEAST(?, TIMESTAMPADD(MINUTE, $checkoutMinutes, created_date))"
        : '?';
    $stmt = $db->prepare("INSERT INTO $table
        (transaction_id, gateway_id, expected_amount, processing_fee, discount_amount, expires_at)
        SELECT id, ?, ?, ?, ?, $expiryExpression FROM `{$db_prefix}transaction`
        WHERE brand_id = ? AND ref = ? AND status = 'initiated' AND created_date BETWEEN ? AND ?
          AND gateway_id IN ('', '--', ?)
        ON DUPLICATE KEY UPDATE
          gateway_id = VALUES(gateway_id),
          expected_amount = VALUES(expected_amount),
          processing_fee = VALUES(processing_fee),
          discount_amount = VALUES(discount_amount),
          expires_at = VALUES(expires_at)");
    $stmt->execute([$gateway['gateway_id'], money_round($amount, 2), $fee, $discount, $expiry,
        $gateway['brand_id'], $reference, $oldest, $now, $gateway['gateway_id']]);
}

function pp_bank_sms_date_matches_order(string $senderKey, string $smsMessage, string $orderCreatedUtc, ?int $nowTs = null): bool {
    $parsed = MFSMessageVerified($senderKey, $smsMessage);
    $temporal = pp_parse_sms_body_temporal(is_array($parsed) ? $parsed : [], $smsMessage);
    if ($temporal['mode'] === 'none') return true;

    $now = $nowTs ?? time();
    $tz = new DateTimeZone('Asia/Dhaka');
    $dhakaNow = (new DateTimeImmutable('@' . $now))->setTimezone($tz);
    $today = $dhakaNow->format('Y-m-d');

    if ($temporal['mode'] === 'datetime' && $temporal['ts'] !== null) {
        if ($temporal['ts'] > $now + 180) return false;
        $orderTs = strtotime($orderCreatedUtc . ' UTC');
        if ($orderTs !== false && $temporal['ts'] < $orderTs - 60) return false;
        return true;
    }

    $receiptDay = $temporal['day'];
    if ($receiptDay === null) return true;
    if ($receiptDay > $today) return false;

    $orderDay = convertUTCtoUserTZ($orderCreatedUtc, 'Asia/Dhaka', 'Y-m-d');
    if ($receiptDay === $orderDay) return true;

    // Allow yesterday ONLY if the order was created within 3 minutes of midnight (00:00-00:03 Asia/Dhaka)
    $orderTimeStr = convertUTCtoUserTZ($orderCreatedUtc, 'Asia/Dhaka', 'H:i:s');
    $yesterday = (new DateTimeImmutable($orderDay . ' 00:00:00', $tz))->modify('-1 day')->format('Y-m-d');
    if ($receiptDay === $yesterday && $orderTimeStr <= '00:03:00') {
        return true;
    }
    return false;
}

function pp_parse_sms_body_temporal(array $parsedResult, string $rawBody): array {
    $tzDhaka = new DateTimeZone('Asia/Dhaka');
    $candidates = [];
    $bodyDt = trim((string)($parsedResult['datetime'] ?? ''));
    if ($bodyDt !== '' && $bodyDt !== '--') {
        $candidates[] = $bodyDt;
    }
    $text = trim($rawBody !== '' ? $rawBody : (string)($parsedResult['raw'] ?? ''));
    if ($text !== '') {
        $dtPatterns = [
            '/\b(\d{4}[-\/]\d{1,2}[-\/]\d{1,2}[\s,T@]+\d{1,2}:\d{2}(?::\d{2})?(?:\s*[AP]M)?)\b/i',
            '/\b(\d{1,2}[-\/]\d{1,2}[-\/]\d{2,4}[\s,@]+\d{1,2}:\d{2}(?::\d{2})?\s*[AP]M)\b/i',
            '/\b(\d{1,2}[-\/]\d{1,2}[-\/]\d{2,4}[\s,@]+\d{1,2}:\d{2}(?::\d{2})?)\b/i',
            '/\b(\d{1,2}\s+[A-Za-z]{3,9}\s+\d{2,4}[\s,@]+\d{1,2}:\d{2}(?::\d{2})?(?:\s*[AP]M)?)\b/i',
            '/\b(\d{1,2}-[A-Za-z]{3,9}-\d{2,4}[\s,@]+\d{1,2}:\d{2}(?::\d{2})?(?:\s*[AP]M)?)\b/i',
        ];
        foreach ($dtPatterns as $rp) {
            if (preg_match($rp, $text, $rm)) {
                $candidates[] = trim($rm[1]);
            }
        }
    }

    // Phase 1: Try full Date + Time formats first
    $fullFormats = [
        'Y-m-d H:i:s', 'Y-m-d H:i', 'Y/m/d H:i:s', 'Y/m/d H:i',
        'Y-m-d h:i:s A', 'Y-m-d h:i A',
        'd-m-Y h:i:s A', 'd-m-Y h:i A', 'd/m/Y h:i:s A', 'd/m/Y h:i A',
        'd-m-y h:i:s A', 'd-m-y h:i A', 'd/m/y h:i:s A', 'd/m/y h:i A',
        'd-m-Y H:i:s',   'd-m-Y H:i',   'd/m/Y H:i:s',   'd/m/Y H:i',
        'd-m-y H:i:s',   'd-m-y H:i',   'd/m/y H:i:s',   'd/m/y H:i',
        'd M y H:i:s',   'j M y H:i:s', 'd M Y H:i:s',   'j M Y H:i:s',
        'd M y H:i',     'j M y H:i',   'd M Y H:i',     'j M Y H:i',
        'd M y h:i:s A', 'j M y h:i:s A', 'd M Y h:i:s A', 'j M Y h:i:s A',
        'd M y h:i A',   'j M y h:i A', 'd M Y h:i A',   'j M Y h:i A',
        'd-M-y H:i:s',   'j-M-y H:i:s', 'd-M-Y H:i:s',   'j-M-Y H:i:s',
        'd-M-y H:i',     'j-M-y H:i',   'd-M-Y H:i',     'j-M-Y H:i',
        'd-M-y h:i:s A', 'j-M-y h:i:s A', 'd-M-Y h:i:s A', 'j-M-Y h:i:s A',
        'd-M-y h:i A',   'j-M-y h:i A', 'd-M-Y h:i A',   'j-M-Y h:i A',
    ];
    foreach (array_unique($candidates) as $cand) {
        $clean = preg_replace('/\s+/', ' ', str_replace(['@', ',', 'T'], ' ', trim($cand)));
        if (strpos($clean, ':') === false) continue;
        foreach ($fullFormats as $fmt) {
            $dt = DateTimeImmutable::createFromFormat('!' . $fmt, $clean, $tzDhaka);
            if ($dt !== false) {
                $errs = DateTimeImmutable::getLastErrors();
                if (empty($errs['warning_count']) && empty($errs['error_count'])) {
                    $ts = $dt->getTimestamp();
                    if ($ts > 1577836800) {
                        return ['mode' => 'datetime', 'ts' => $ts, 'day' => $dt->format('Y-m-d'), 'raw' => $clean];
                    }
                }
            }
        }
    }

    // Phase 2: Try Date-Only formats (letter month OR numeric month)
    $dateCandidates = [];
    if ($bodyDt !== '' && $bodyDt !== '--' && strpos($bodyDt, ':') === false) {
        $dateCandidates[] = $bodyDt;
    }
    if ($text !== '') {
        $datePatterns = [
            '/\b(\d{1,2}-[A-Za-z]{3}-\d{2,4})\b/i',
            '/\b(\d{1,2}\s+[A-Za-z]{3}\s+\d{2,4})\b/i',
            '/\b(\d{4}[-\/]\d{1,2}[-\/]\d{1,2})\b/',
            '/\b(\d{1,2}[-\/]\d{1,2}[-\/]\d{2,4})\b/',
        ];
        foreach ($datePatterns as $dp) {
            if (preg_match($dp, $text, $dm)) {
                $dateCandidates[] = trim($dm[1]);
            }
        }
    }
    $dateOnlyFormats = [
        'j-M-Y', 'd-M-Y', 'j-M-y', 'd-M-y',
        'j M Y', 'd M Y', 'j M y', 'd M y',
        'Y-m-d', 'Y/m/d',
        'd-m-Y', 'd/m/Y', 'd-m-y', 'd/m/y',
    ];
    foreach (array_unique($dateCandidates) as $cand) {
        $clean = preg_replace('/\s+/', ' ', trim($cand));
        foreach ($dateOnlyFormats as $fmt) {
            $dt = DateTimeImmutable::createFromFormat('!' . $fmt, $clean, $tzDhaka);
            if ($dt !== false) {
                $errs = DateTimeImmutable::getLastErrors();
                if (empty($errs['warning_count']) && empty($errs['error_count'])) {
                    $y = (int)$dt->format('Y');
                    if ($y >= 2020 && $y <= 2100) {
                        return ['mode' => 'date_only', 'ts' => null, 'day' => $dt->format('Y-m-d'), 'raw' => $clean];
                    }
                }
            }
        }
    }

    return ['mode' => 'none', 'ts' => null, 'day' => null, 'raw' => null];
}

function pp_try_auto_verify_pending_bank_sms(string $sender_key, string $masked_account, $amount, string $sms_trx_id, ?string $requiredRef = null): bool {
    global $db_prefix;
    if ($sender_key === '' || $masked_account === '') return false;

    $slugMap = [
        'city_bank'    => 'city-bank',
        'brac_bank'    => 'brac-bank',
        'dbbl_bank'    => 'dutch-bangla-bank',
        'dhaka_bank'   => 'dhaka-bank',
        'bank_asia'    => 'bank-asia',
        'ab_bank'      => 'ab-bank',
        'eastern_bank' => 'eastern-bank',
        'ucb_bank'     => 'ucb-bank',
        'janata_bank'  => 'janata-bank',
        'prime_bank'   => 'prime-bank',
    ];
    if (!isset($slugMap[$sender_key])) return false;
    $slug = $slugMap[$sender_key];

    $db = connectDatabase();
    $smsStmt = $db->prepare("SELECT * FROM `{$db_prefix}sms_data`
        WHERE sender_key = ? AND trx_id = ? AND type = 'Bank' AND status = 'approved' LIMIT 1");
    $smsStmt->execute([$sender_key, $sms_trx_id]);
    $smsRow = $smsStmt->fetch(PDO::FETCH_ASSOC);
    $receivedAt = $smsRow['created_date'] ?? '';
    if (!$smsRow || $receivedAt === '' || $receivedAt === '--') return false;

    $table = pp_bank_auto_checkout_table();
    $gwRes = json_decode(getData($db_prefix.'gateways', 'WHERE slug = :slug AND status = "active"', '* FROM', [':slug' => $slug]), true);
    if (empty($gwRes['status']) || empty($gwRes['response'])) return false;

    $matchedCandidates = [];
    foreach ($gwRes['response'] as $gw) {
        $gwId    = $gw['gateway_id'];
        $brandId = $gw['brand_id'];

        
        $pRes = json_decode(getData($db_prefix.'gateways_parameter', 'WHERE gateway_id = :gid AND brand_id = :bid', '* FROM', [':gid' => $gwId, ':bid' => $brandId]), true);
        $opts = [];
        if (!empty($pRes['status']) && !empty($pRes['response'])) {
            foreach ($pRes['response'] as $p) {
                $opts[$p['option_name']] = $p['value'];
            }
        }

        if (($opts['verification_mode'] ?? 'manual') !== 'auto') continue;
        if (!pp_match_masked_account((string)($opts['account_number'] ?? ''), $masked_account)) continue;

        
        $validHours = (int) get_env('sms_data_validity', $brandId);
        if ($validHours <= 0) $validHours = 1;
        $now = getCurrentDatetime();
        $cutoff = gmdate('Y-m-d H:i:s', time() - $validHours * 3600);
        if ($receivedAt < $cutoff) continue;
        $receivedTs = strtotime($receivedAt . ' UTC');
        $receivedGrace = $receivedTs ? gmdate('Y-m-d H:i:s', $receivedTs + 60) : $receivedAt;
        $orders = $db->prepare("SELECT t.*, c.expected_amount AS bank_amount,
                c.processing_fee AS bank_fee, c.discount_amount AS bank_discount
            FROM `{$db_prefix}transaction` t
            LEFT JOIN $table c ON c.transaction_id = t.id AND c.gateway_id = ?
            WHERE t.brand_id = ? AND t.created_date <= ?
              AND ((t.status = 'initiated' AND t.gateway_id IN ('', '--', ?) AND c.expires_at >= ?)
                OR (t.status = 'pending' AND t.gateway_id = ? AND t.updated_date >= ?))
            ORDER BY t.id ASC");
        $orders->execute([$gwId, $brandId, $receivedGrace, $gwId, $now, $gwId, $cutoff]);

        $brandRes  = json_decode(getData($db_prefix.'brands', 'WHERE brand_id = :bid', '* FROM', [':bid' => $brandId]), true);
        $tolerance = $brandRes['response'][0]['payment_tolerance'] ?? 0;

        foreach ($orders->fetchAll(PDO::FETCH_ASSOC) as $txn) {
            if (!pp_bank_sms_date_matches_order($sender_key, (string)($smsRow['message'] ?? ''), (string)($txn['created_date'] ?? ''))) {
                continue;
            }
            $reference = trim((string) ($txn['trx_id'] ?? ''));
            if ($txn['status'] === 'pending' && $reference !== '' && $reference !== '--'
                && !str_starts_with($reference, 'BNK-REQ-') && strcasecmp($reference, $sms_trx_id) !== 0) {
                continue;
            }
            $expectedAmt = $txn['status'] === 'initiated' ? $txn['bank_amount'] : $txn['local_net_amount'];
            if (bccomp(money_sanitize($expectedAmt), '0', 8) <= 0) continue;
            if (verifyPaymentTolerance($expectedAmt, $amount, $tolerance)) {
                $matchedCandidates[] = ['txn' => $txn, 'gw' => $gw, 'amount' => $expectedAmt];
            }
        }
    }

    
    // Security: ALWAYS reject if multiple active orders share the exact same
    // bank amount simultaneously — check BEFORE filtering by $requiredRef so
    // polling from one checkout tab can never bypass the ambiguity guard.
    if (count($matchedCandidates) !== 1) return false;

    if ($requiredRef !== null && ($matchedCandidates[0]['txn']['ref'] ?? '') !== $requiredRef) {
        return false;
    }

    $txn = $matchedCandidates[0]['txn'];
    $gw  = $matchedCandidates[0]['gw'];

    $finalTrxId = (string) $smsRow['trx_id'];
    $bankPayer = pp_extract_bank_sms_payer((string)($smsRow['message'] ?? ''), (string)($smsRow['type'] ?? 'Bank'), $masked_account);
    $aliases = (!empty($txn['trx_id']) && $txn['trx_id'] !== '--' && strcasecmp((string) $txn['trx_id'], $finalTrxId) !== 0)
        ? [(string) $txn['trx_id']]
        : [];

    // The fork commits through ppCommitPayment(), part of its payment
    // settlement module. That module is not ported, so this applies the same
    // change directly and consumes the SMS the way the existing
    // reconciliation path does.
    $commitCols = ['processing_fee', 'discount_amount', 'local_net_amount', 'local_currency', 'sender_key', 'status', 'sender', 'trx_id', 'gateway_id', 'updated_date'];
    $commitVals = [
        $txn['bank_fee'] ?? $txn['processing_fee'],
        $txn['bank_discount'] ?? $txn['discount_amount'],
        $matchedCandidates[0]['amount'],
        $gw['currency'],
        $sender_key,
        'completed',
        $bankPayer,
        $finalTrxId,
        $gw['gateway_id'],
        getCurrentDatetime('Y-m-d H:i:s'),
    ];

    updateData($db_prefix . 'transaction', $commitCols, $commitVals, 'id = "' . (int) $txn['id'] . '"');

    updateData($db_prefix . 'sms_data', ['status', 'updated_date'], ['used', getCurrentDatetime('Y-m-d H:i:s')], 'id = "' . (int) $smsRow['id'] . '"');

    // Confirm the row actually moved before reporting success, because
    // insertData/updateData swallow their errors.
    $committed = json_decode(getData($db_prefix . 'transaction', 'WHERE id = "' . (int) $txn['id'] . '" AND status = "completed"'), true);

    if (empty($committed['status']) || empty($committed['response'])) {
        return false;
    }

    ppQueuePaymentPushEvent((int) $txn['id'], (string) $txn['brand_id'], (string) ($txn['ref'] ?? ''), 'completed');

    $txn['processing_fee'] = $txn['bank_fee'] ?? $txn['processing_fee'];
    $txn['discount_amount'] = $txn['bank_discount'] ?? $txn['discount_amount'];
    $txn['local_net_amount'] = $matchedCandidates[0]['amount'];
    $txn['local_currency'] = $gw['currency'];
    $txn['gateway_id'] = $gw['gateway_id'];
    $txn['status'] = 'completed';
    $txn['sender'] = $bankPayer;
    $txn['trx_id'] = $finalTrxId;
    if ($txn['source'] === 'invoice' && function_exists('ppSyncInvoicePayment')) ppSyncInvoicePayment($txn);

    if (function_exists('addNotification')) {
        $cleanAmount = floatval($amount);
        $notifMeta = $bankPayer !== '--' ? $bankPayer : $finalTrxId;
        addNotification("Payment Successful", "$cleanAmount " . ($gw['currency'] ?? 'BDT') . " | " . ($gw['name'] ?? 'Bank') . " | " . $notifMeta, "success", ['brand_id' => $txn['brand_id'] ?? '', 'tx_ref' => $txn['ref'] ?? '', 'event_key' => $txn['id'] ?? bin2hex(random_bytes(8))]);
    }

    
    $webhookUrl = (string) ($txn['webhook_url'] ?? '');
    if (($webhookUrl !== '' && $webhookUrl !== '--') || function_exists('sendCustomerEmailReceipt')) {
        $metadata = json_decode((string) ($txn['metadata'] ?? '{}'), true) ?: [];
        $customer_info = json_decode((string) ($txn['customer_info'] ?? '{}'), true) ?: [];
        $brandRow = json_decode(getData($db_prefix.'brands', 'WHERE brand_id = :bid', '* FROM', [':bid' => $txn['brand_id']]), true);
        $tz = $brandRow['response'][0]['timezone'] ?? 'Asia/Dhaka';
        if ($tz === '' || $tz === '--') { $tz = 'Asia/Dhaka'; }
        $net = money_sub(money_add($txn['amount'], $txn['processing_fee']), $txn['discount_amount']);
        $ipnData = [
            'pp_id'            => $txn['ref'],
            'full_name'        => $customer_info['name'] ?? 'N/A',
            'email_address'    => $customer_info['email'] ?? 'N/A',
            'mobile_number'    => $customer_info['mobile'] ?? 'N/A',
            'gateway'          => $gw['display'] ?? ($gw['name'] ?? ''),
            'amount'           => money_round($txn['amount']),
            'fee'              => money_round($txn['processing_fee']),
            'discount_amount'  => money_round($txn['discount_amount']),
            'total'            => money_round($net),
            'local_net_amount' => money_round($txn['local_net_amount']),
            'currency'         => $txn['currency'],
            'local_currency'   => $txn['local_currency'],
            'metadata'         => $metadata,
            'sender'           => $bankPayer,
            'transaction_id'   => $finalTrxId,
            'status'           => 'completed',
            'date'             => convertUTCtoUserTZ($txn['created_date'], $tz, 'M d, Y h:i A'),
        ];
        if (function_exists('sendCustomerEmailReceipt')) {
            try {
                sendCustomerEmailReceipt($ipnData, $brandRow['response'][0] ?? []);
            } catch (Throwable $error) {
                error_log('Completed bank payment receipt email could not be sent.');
            }
        }
        if ($webhookUrl === '' || $webhookUrl === '--' || $txn['source'] === 'invoice') return true;
        $payloadJson = json_encode($ipnData, JSON_UNESCAPED_UNICODE);
        $jobId = rand();
        $results = sendIPNMulti([['id' => $jobId, 'url' => $webhookUrl, 'payload' => $ipnData]]);
        $deliveredCode = (int) ($results[$jobId] ?? 0);
        if ($deliveredCode < 200 || $deliveredCode >= 300) {
            insertData(
                $db_prefix.'webhook_log',
                ['ref', 'brand_id', 'payload', 'url', 'created_date', 'updated_date'],
                [rand(), $txn['brand_id'], $payloadJson, $webhookUrl, getCurrentDatetime('Y-m-d H:i:s'), getCurrentDatetime('Y-m-d H:i:s')]
            );
        }
    }

    return true;
}

function pp_retry_bank_checkout_sms(array $order, string $senderKey, string $account, $amount, $tolerance): bool {
    global $db_prefix;
    $created = $order['created_date'] ?? '';
    if ($created === '' || $created === '--') return false;
    $brandId = (string)($order['brand_id'] ?? '');
    $createdTs = strtotime($created . ' UTC');
    $createdGrace = $createdTs ? gmdate('Y-m-d H:i:s', $createdTs - 60) : $created;
    $stmt = connectDatabase()->prepare("SELECT number, amount, trx_id, message FROM `{$db_prefix}sms_data`
        WHERE sender_key = ? AND type = 'Bank' AND status = 'approved'
          AND (brand_id = ? OR brand_id = '--' OR brand_id = '')
          AND created_date >= ? ORDER BY id ASC");
    $stmt->execute([$senderKey, $brandId, $createdGrace]);
    $match = null;
    while ($receipt = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (!pp_match_masked_account($account, $receipt['number'])
            || !verifyPaymentTolerance($amount, $receipt['amount'], $tolerance)) continue;
        if (!pp_bank_sms_date_matches_order($senderKey, (string)($receipt['message'] ?? ''), (string)$created)) continue;
        if ($match !== null) return false;
        $match = $receipt;
    }
    return $match !== null && pp_try_auto_verify_pending_bank_sms($senderKey, $match['number'],
        $match['amount'], $match['trx_id'], $order['ref']);
}


function pp_extract_bank_sms_payer(string $smsMessage, string $smsType = 'Bank', string $fallbackNumber = '--'): string {
    if (strcasecmp(trim($smsType), 'Bank') !== 0) {
        $fb = trim($fallbackNumber);
        return $fb !== '' ? $fb : '--';
    }
    $msg = trim((string)preg_replace('/\s+/', ' ', $smsMessage));
    if ($msg !== '' && preg_match('/\bfrom\s+([^.,;\r\n]+?)(?=\s+(?:at|on|via|through|thru|ref\b|bal(?:ance)?\b|avail|avl\b|fee\b|txn|trx|dt\b|date\b)|[.,;\r\n]|$)/i', $msg, $m)) {
        $payer = trim($m[1], " \t\n\r\0\x0B:-");
        if ($payer !== '' && strlen($payer) >= 2 && strcasecmp($payer, trim($fallbackNumber)) !== 0) {
            return function_exists('mb_substr') ? mb_substr($payer, 0, 60) : substr($payer, 0, 60);
        }
    }
    return '--';
}

/**
 * URL base path the application is served under.
 *
 * "/" when the app root is the document root, or "/subdir/" when it sits in a
 * subdirectory, derived from the real paths when they are available and from
 * the script name otherwise.
 */
function pp_application_base_path(array $server, ?string $application_root = null): string {
    $root = realpath($application_root ?? __DIR__ . '/../..');
    $document_root = !empty($server['DOCUMENT_ROOT']) ? realpath($server['DOCUMENT_ROOT']) : false;
    if ($root !== false && $document_root !== false) {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $document_root = rtrim(str_replace('\\', '/', $document_root), '/');
        $same = PHP_OS_FAMILY === 'Windows' ? strcasecmp($root, $document_root) === 0 : $root === $document_root;
        if ($same) return '/';
        $prefix = $document_root . '/';
        $inside = PHP_OS_FAMILY === 'Windows'
            ? strncasecmp($root, $prefix, strlen($prefix)) === 0
            : str_starts_with($root, $prefix);
        if ($inside) return '/' . substr($root, strlen($prefix)) . '/';
    }

    foreach (['SCRIPT_NAME', 'ORIG_SCRIPT_NAME', 'PHP_SELF'] as $key) {
        if (preg_match('#^(.*?/)index\.php(?:/.*)?$#i', (string) ($server[$key] ?? ''), $match)) {
            return $match[1];
        }
    }
    return '/';
}