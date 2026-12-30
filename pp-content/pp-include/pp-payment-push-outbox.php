<?php
declare(strict_types=1);

if (!defined('PipraPay_INIT')) {
    http_response_code(403);
    exit;
}

function ppInstallPaymentPushOutbox(PDO $db, string $prefix): void
{
    if (!preg_match('/\A[a-zA-Z0-9_]{1,32}\z/', $prefix)) {
        throw new InvalidArgumentException('Invalid payment table prefix.');
    }

    $events = "`{$prefix}payment_push_events`";
    $db->exec("CREATE TABLE IF NOT EXISTS $events (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        payment_id INT NOT NULL,
        brand_id VARCHAR(15) NOT NULL,
        payment_ref VARCHAR(30) NOT NULL,
        payment_status ENUM('pending','completed') NOT NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY payment_event (payment_id, payment_status),
        KEY brand_events (brand_id, id),
        KEY event_time (created_at)
    ) ENGINE=InnoDB");

    $db->exec("CREATE TABLE IF NOT EXISTS `{$prefix}payment_push_devices` (
        device_row INT NOT NULL PRIMARY KEY,
        token VARBINARY(4096) NOT NULL,
        token_hash CHAR(64) CHARACTER SET ascii NOT NULL,
        show_amount BOOLEAN NOT NULL DEFAULT FALSE,
        registered_at DATETIME NOT NULL,
        UNIQUE KEY registered_token (token_hash)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS `{$prefix}payment_push_deliveries` (
        event_id BIGINT UNSIGNED NOT NULL,
        device_row INT NOT NULL,
        state ENUM('ready','sending','sent','skipped','failed') NOT NULL DEFAULT 'ready',
        attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        next_attempt DATETIME NOT NULL,
        lease_id CHAR(32) CHARACTER SET ascii NULL,
        lease_until DATETIME NULL,
        PRIMARY KEY (event_id, device_row),
        KEY ready_delivery (state, next_attempt),
        KEY expired_lease (state, lease_until)
    ) ENGINE=InnoDB");
}

/**
 * Queue a payment alert for every paired companion device watching the
 * payment's brand.
 *
 * The fork captured this with AFTER INSERT/UPDATE triggers on pp_transaction.
 * Creating a trigger needs SUPER while binary logging is on, which a normal
 * application user does not have, so the event is written from here instead
 * and callers invoke this wherever a payment becomes pending or completed.
 *
 * A failure here must never break the payment, so everything is swallowed
 * into the error log. The unique key on (payment_id, payment_status) makes
 * the call idempotent: a payment can raise one alert per status.
 */
function ppQueuePaymentPushEvent(int $paymentId, string $brandId, string $ref, string $status): void
{
    global $db_prefix;

    if ($paymentId <= 0 || $brandId === '' || $ref === '' || !in_array($status, ['pending', 'completed'], true)) {
        return;
    }

    try {
        $db = connectDatabase();
        $insert = $db->prepare("INSERT IGNORE INTO `{$db_prefix}payment_push_events`
            (payment_id, brand_id, payment_ref, payment_status, created_at)
            VALUES (?, ?, ?, ?, UTC_TIMESTAMP())");
        $insert->execute([$paymentId, $brandId, $ref, $status]);
    } catch (Throwable $error) {
        error_log('Payment alert could not be queued: ' . $error->getMessage());
    }
}
