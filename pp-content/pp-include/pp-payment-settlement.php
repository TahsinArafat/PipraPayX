<?php
declare(strict_types=1);

if (!defined('PipraPay_INIT')) {
    http_response_code(403);
    exit;
}

function ppSettlementGateway(PDO $db, string $prefix, string $gatewayId, string $brand): ?array
{
    $query = $db->prepare("SELECT * FROM `{$prefix}gateways` WHERE gateway_id = ? AND brand_id = ? AND status = 'active' LIMIT 2");
    $query->execute([$gatewayId, $brand]);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    return count($rows) === 1 ? $rows[0] : null;
}

function ppGatewayPayment(string $reference, array $context): ?array
{
    global $db_prefix;
    $gateway = $context['gateway'] ?? [];
    $brand = (string) ($context['brand']['id'] ?? $context['brand']['brand_id'] ?? '');
    if ($brand === '' || empty($gateway['gateway_id']) || !preg_match('/\A[A-Za-z0-9_-]{1,50}\z/', $reference)) return null;
    $query = connectDatabase()->prepare("SELECT * FROM `{$db_prefix}transaction` WHERE ref = ? AND brand_id = ? AND (gateway_id = ? OR gateway_id IN ('','--')) LIMIT 2");
    $query->execute([$reference, $brand, $gateway['gateway_id']]);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    return count($rows) === 1 ? $rows[0] : null;
}

function ppGatewayIntentTable(PDO $db, string $prefix): string
{
    $table = "`{$prefix}gateway_intent`";
    static $ready = false;
    if (!$ready) {
        try {
            $db->query("SELECT 1 FROM $table LIMIT 0");
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1146 || $db->inTransaction()) throw $error;
            $db->exec("CREATE TABLE IF NOT EXISTS $table (
                brand_id VARCHAR(15) NOT NULL, gateway_id VARCHAR(50) NOT NULL,
                provider_ref VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                payment_ref VARCHAR(30) NOT NULL, amount DECIMAL(20,8) NOT NULL,
                fee DECIMAL(20,8) NOT NULL, discount DECIMAL(20,8) NOT NULL,
                currency VARCHAR(12) CHARACTER SET ascii NOT NULL,
                PRIMARY KEY (brand_id, gateway_id, provider_ref)
            ) ENGINE=InnoDB");
        }
        $ready = true;
    }
    return $table;
}

function ppStoreGatewayIntent(array $context, string $providerRef): bool
{
    global $db_prefix;
    $transaction = $context['transaction'] ?? [];
    $reference = (string) ($transaction['ref'] ?? '');
    $payment = ppGatewayPayment($reference, $context);
    if (!$payment || $payment['status'] !== 'initiated' || !preg_match('/\A[A-Za-z0-9_.:-]{1,100}\z/', $providerRef)) return false;
    $amount = (string) ($transaction['local_net_amount'] ?? '');
    $currency = strtoupper((string) ($transaction['local_currency'] ?? ''));
    $fee = (string) ($transaction['processing_fee'] ?? '0');
    $discount = (string) ($transaction['discount_amount'] ?? '0');
    $decimal = '/\A[0-9]{1,12}(?:\.[0-9]{1,8})?\z/';
    if (!preg_match($decimal, $amount) || !preg_match($decimal, $fee) || !preg_match($decimal, $discount)
        || bccomp($amount, '0', 8) <= 0 || !preg_match('/\A[A-Z0-9]{2,12}\z/', $currency)) return false;
    $db = connectDatabase();
    $table = ppGatewayIntentTable($db, $db_prefix);
    $insert = $db->prepare("INSERT INTO $table (brand_id, gateway_id, provider_ref, payment_ref, amount, currency, fee, discount) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE provider_ref = provider_ref");
    $insert->execute([$payment['brand_id'], $context['gateway']['gateway_id'], $providerRef, $reference, $amount, $currency, $fee, $discount]);
    $saved = ppFindGatewayIntent($reference, $providerRef, $context);
    return $saved !== null && ppSettlementAmountMatches($saved, $amount, $currency);
}

function ppFindGatewayIntent(string $reference, string $providerRef, array $context): ?array
{
    global $db_prefix;
    if (!preg_match('/\A[A-Za-z0-9_.:-]{1,100}\z/', $providerRef)) return null;
    $payment = ppGatewayPayment($reference, $context);
    if (!$payment) return null;
    $db = connectDatabase();
    $table = ppGatewayIntentTable($db, $db_prefix);
    $read = $db->prepare("SELECT amount, currency, fee, discount FROM $table WHERE brand_id = ? AND gateway_id = ? AND provider_ref = ? AND payment_ref = ?");
    $read->execute([$payment['brand_id'], $context['gateway']['gateway_id'], $providerRef, $reference]);
    $quote = $read->fetch(PDO::FETCH_ASSOC);
    if (!$quote) return null;
    $payment['local_net_amount'] = $quote['amount'];
    $payment['local_currency'] = $quote['currency'];
    $payment['processing_fee'] = $quote['fee'];
    $payment['discount_amount'] = $quote['discount'];
    $payment['provider_quote'] = true;
    return $payment;
}

function ppSettlementAmountMatches(array $payment, mixed $amount, mixed $currency): bool
{
    $expected = $payment['local_net_amount'] ?? '';
    if ((!is_string($amount) && !is_int($amount) && !is_float($amount)) || !is_string($currency)
        || !is_numeric($expected) || !is_numeric($amount) || !is_finite((float) $amount)) return false;
    $received = is_float($amount) ? sprintf('%.8F', $amount) : (string) $amount;
    if (!preg_match('/\A[0-9]{1,12}(?:\.[0-9]{1,8})?\z/', $received) || bccomp((string) $expected, '0', 8) <= 0) return false;
    return strtoupper($currency) === strtoupper((string) ($payment['local_currency'] ?? ''))
        && bccomp((string) $expected, $received, 8) === 0;
}

function ppCommitPayment(
    array $payment,
    array $gateway,
    array $changes,
    array $allowedStatuses = ['initiated'],
    ?array $sms = null,
    array $aliases = [],
    bool $acceptUnbrandedEvidence = false
): bool {
    global $db_prefix;
    $id = (int) ($payment['id'] ?? 0);
    $brand = (string) ($payment['brand_id'] ?? '');
    $gatewayId = (string) ($gateway['gateway_id'] ?? '');
    $provider = (string) ($gateway['slug'] ?? '');
    $providerReference = $changes['trx_id'] ?? '';
    if (!$id || $brand === '' || $gatewayId === '' || $provider === '' || (string) ($gateway['brand_id'] ?? '') !== $brand
        || !is_string($providerReference) || !in_array($changes['status'] ?? '', ['completed', 'pending'], true)) return false;

    $identifiers = [];
    foreach ([$providerReference, ...$aliases] as $identifier) {
        if (!is_string($identifier) || !preg_match('/\A[A-Za-z0-9_:.\/-]{1,70}\z/', $identifier) || $identifier === '--') return false;
        $identifiers[] = strtoupper($identifier);
    }
    $identifiers = array_values(array_unique($identifiers));
    // An unbranded ('--') receipt is acceptable only when the caller already
    // tied its uploading device to this brand; the brand is stamped onto the
    // row as it is consumed, so the evidence is scoped from here on.
    if ($sms !== null) {
        $smsBrand = (string) ($sms['brand_id'] ?? '');
        $unbranded = $acceptUnbrandedEvidence && ($smsBrand === '' || $smsBrand === '--');
        if (empty($sms['id']) || ($smsBrand !== $brand && !$unbranded)
            || !in_array(strtoupper((string) ($sms['trx_id'] ?? '')), $identifiers, true)) return false;
    }
    sort($identifiers, SORT_STRING);
    $validColumns = array_flip(['processing_fee','discount_amount','local_net_amount','local_currency','gateway_id','sender_key','sender_type','status','sender','trx_id','trx_slip','source_info','updated_date']);
    if (array_diff_key($changes, $validColumns)) return false;

    $db = connectDatabase();
    try {
        $claims = ppSecurityTable($db, $db_prefix);
        $db->beginTransaction();
        $lock = $db->prepare("SELECT status, gateway_id FROM `{$db_prefix}transaction` WHERE id = ? AND brand_id = ? FOR UPDATE");
        $lock->execute([$id, $brand]);
        $current = $lock->fetch(PDO::FETCH_ASSOC);
        // A pending payment may switch gateway (e.g. Bangla QR slip submitted
        // with a discount, then the customer pays the full amount via bKash):
        // the caller recomputes fee/discount/net for the new gateway, and the
        // SMS claim + consumption below stay atomic, so switching cannot
        // double-credit. An initiated payment stays bound to its gateway.
        $gatewaySwitch = $current && in_array($current['status'], ['pending', 'expired'], true)
            && in_array($current['status'], $allowedStatuses, true);
        if (!$current || !in_array($current['status'], $allowedStatuses, true)
            || (!$gatewaySwitch && !in_array((string) $current['gateway_id'], ['', '--', $gatewayId], true))) {
            $db->rollBack();
            return false;
        }

        foreach ($identifiers as $identifier) {
            ppClaimSecurityRequest($db, $claims, 'settlement', hash('sha256', $provider."\0".$identifier), hash('sha256', (string) $id));
        }

        $parameters = implode(',', array_fill(0, count($identifiers), '?'));
        $legacy = $db->prepare("SELECT 1 FROM `{$db_prefix}transaction` t LEFT JOIN `{$db_prefix}gateways` g
            ON g.brand_id = t.brand_id AND g.gateway_id = t.gateway_id
            WHERE (g.slug = ? OR g.slug IS NULL) AND UPPER(t.trx_id) IN ($parameters) AND t.id <> ? AND t.status IN ('completed','refunded') LIMIT 1");
        $legacy->execute([$provider, ...$identifiers, $id]);
        if ($legacy->fetchColumn()) {
            $db->rollBack();
            return false;
        }

        if ($sms !== null) {
            $consume = $db->prepare("UPDATE `{$db_prefix}sms_data` SET status = 'used', updated_date = ?, brand_id = ?
                WHERE id = ? AND trx_id = ? AND sender_key = ? AND type = ? AND brand_id = ? AND status = 'approved'");
            $consume->execute([getCurrentDatetime(), $brand, $sms['id'], $sms['trx_id'], $sms['sender_key'], $sms['type'], $sms['brand_id']]);
            if ($consume->rowCount() !== 1) {
                $db->rollBack();
                return false;
            }
        }
        $changes['gateway_id'] = $gatewayId;
        if ($gatewaySwitch && (string) $current['gateway_id'] !== $gatewayId && !array_key_exists('trx_slip', $changes)) {
            $changes['trx_slip'] = '--';
        }
        $assignments = implode(', ', array_map(static fn(string $field): string => "`$field` = ?", array_keys($changes)));
        $update = $db->prepare("UPDATE `{$db_prefix}transaction` SET $assignments WHERE id = ? AND brand_id = ? AND status = ?");
        $update->execute([...array_values($changes), $id, $brand, $current['status']]);
        if ($update->rowCount() !== 1) {
            $db->rollBack();
            return false;
        }
        $db->commit();
        if (function_exists('ppAdminAuditWriteResult')) ppAdminAuditWriteResult(1, false);
        ppQueuePaymentPushEvent($id, $brand, (string) ($payment['ref'] ?? ''), (string) $changes['status']);
        return true;
    } catch (InvalidArgumentException $error) {
        if ($db->inTransaction()) $db->rollBack();
        return false;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Payment settlement could not be committed.');
        return false;
    }
}

/**
 * Atomically move a payment to pending (manual review / unmatched submit).
 * Replaces check-then-updateData writes that could overwrite a payment a
 * concurrent request had just completed, or let the same TrxID be attached
 * to two payments. Returns 'ok', 'duplicate', or 'closed'.
 */
function ppMarkPaymentPending(array $payment, array $changes): string
{
    global $db_prefix;
    $id = (int) ($payment['id'] ?? 0);
    $brand = (string) ($payment['brand_id'] ?? '');
    if (!$id || $brand === '') return 'closed';
    $validColumns = array_flip(['processing_fee','discount_amount','local_net_amount','local_currency','gateway_id','sender_key','sender_type','status','sender','trx_id','trx_slip','updated_date']);
    if (array_diff_key($changes, $validColumns)) return 'closed';
    $changes['status'] = 'pending';
    $trxId = strtoupper(trim((string) ($changes['trx_id'] ?? '')));
    $checkTrx = $trxId !== '' && $trxId !== '--'
        && !str_starts_with($trxId, 'BQR-REQ-') && !str_starts_with($trxId, 'BNK-REQ-');
    $db = connectDatabase();
    try {
        $db->beginTransaction();
        $lock = $db->prepare("SELECT status FROM `{$db_prefix}transaction` WHERE id = ? AND brand_id = ? FOR UPDATE");
        $lock->execute([$id, $brand]);
        $current = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$current || !in_array($current['status'], ['initiated', 'pending'], true)) {
            $db->rollBack();
            return 'closed';
        }
        if ($checkTrx) {
            $dup = $db->prepare("SELECT 1 FROM `{$db_prefix}transaction`
                WHERE UPPER(trx_id) = ? AND id <> ? AND status IN ('completed','pending','refunded') LIMIT 1 FOR UPDATE");
            $dup->execute([$trxId, $id]);
            if ($dup->fetchColumn()) {
                $db->rollBack();
                return 'duplicate';
            }
        }
        $assignments = implode(', ', array_map(static fn(string $field): string => "`$field` = ?", array_keys($changes)));
        $update = $db->prepare("UPDATE `{$db_prefix}transaction` SET $assignments WHERE id = ? AND brand_id = ? AND status = ?");
        $update->execute([...array_values($changes), $id, $brand, $current['status']]);
        if ($update->rowCount() !== 1) {
            $db->rollBack();
            return 'closed';
        }
        $db->commit();
        ppQueuePaymentPushEvent($id, $brand, (string) ($payment['ref'] ?? ''), 'pending');
        return 'ok';
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Payment could not be marked pending.');
        return 'closed';
    }
}

function ppWebhookDelivered(int $status): bool
{
    return $status >= 200 && $status < 300;
}

/**
 * Approve a payment that was held for review, from either the admin bulk
 * action or the companion review app. When the payment carries a sender key
 * the matching approved SMS is consumed as evidence in the same
 * transaction. Returns ['ok' => bool, 'message' => string] for the caller
 * to surface.
 */
function ppApprovePendingPayment(array $payment): array
{
    global $db_prefix;

    if (!in_array($payment['status'] ?? '', ['pending', 'expired', 'initiated'], true)) {
        return ['ok' => false, 'message' => 'Only pending or expired payments can be approved.'];
    }

    $gateway = ppSettlementGateway(connectDatabase(), $db_prefix, (string) ($payment['gateway_id'] ?? ''), (string) ($payment['brand_id'] ?? ''));
    $trxId = trim((string) ($payment['trx_id'] ?? ''));

    if (!$gateway) {
        return ['ok' => false, 'message' => 'Payment cannot be approved without an active gateway.'];
    }

    if ($trxId === '' || $trxId === '--') {
        // Manual approval without a provider reference: a pending payment
        // only, never an expired one.
        $manual = connectDatabase()->prepare("UPDATE `{$db_prefix}transaction` SET status = 'completed', updated_date = ?
            WHERE id = ? AND brand_id = ? AND status = 'pending'");
        $manual->execute([getCurrentDatetime('Y-m-d H:i:s'), $payment['id'], $payment['brand_id']]);
        if ($manual->rowCount() !== 1) {
            return ['ok' => false, 'message' => 'Payment already claimed or unavailable for approval.'];
        }

        ppQueuePaymentPushEvent((int) $payment['id'], (string) $payment['brand_id'], (string) ($payment['ref'] ?? ''), 'completed');
        return ['ok' => true, 'message' => ''];
    }

    $sms = null;
    $senderKey = trim((string) ($payment['sender_key'] ?? ''));
    if ($senderKey !== '' && $senderKey !== '--') {
        $db = connectDatabase();
        $brand = (string) $payment['brand_id'];

        // A receipt stamped '--' predates brand scoping or was written by a
        // path that never stamped it. It still belongs to this brand when the
        // device that uploaded it resolves to this brand, so accept that case
        // — but never a receipt scoped to a different brand.
        $linkTable = $db_prefix . 'companion_review_devices';
        $hasLink = false;
        try {
            $probeLink = $db->prepare('SELECT 1 FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
            $probeLink->execute([$linkTable]);
            $hasLink = (bool) $probeLink->fetchColumn();
        } catch (Throwable $ignore) {
        }
        $ownedByDevice = $hasLink
            ? "EXISTS (SELECT 1 FROM `{$db_prefix}device` d
                 LEFT JOIN `{$linkTable}` l ON l.device_row = d.id
                 WHERE d.device_id = s.device_id AND (d.brand_id = ? OR l.brand_id = ?))"
            : "EXISTS (SELECT 1 FROM `{$db_prefix}device` d
                 WHERE d.device_id = s.device_id AND d.brand_id = ?)";
        $ownedParams = $hasLink ? [$brand, $brand] : [$brand];
        $unbranded = "(s.brand_id = '--' OR s.brand_id = '')";

        // Evidence tiers mirror the bulk-action reviewer: the exact receipt
        // first, then the same provider reference when the order's sender_key
        // drifted, then an unbranded receipt the uploading device ties to this
        // brand. Consumption inside ppCommitPayment stays atomic, so one
        // deterministic pick can never double-credit.
        $tiers = [
            ["s.brand_id = ? AND s.sender_key = ? AND s.trx_id = ?", [$brand, $senderKey, $trxId]],
            ["s.brand_id = ? AND s.trx_id = ?", [$brand, $trxId]],
            ["$unbranded AND s.sender_key = ? AND s.trx_id = ? AND $ownedByDevice",
                [$senderKey, $trxId, ...$ownedParams]],
            ["$unbranded AND s.trx_id = ? AND $ownedByDevice",
                [$trxId, ...$ownedParams]],
        ];
        foreach ($tiers as [$where, $params]) {
            $smsQuery = $db->prepare("SELECT s.* FROM `{$db_prefix}sms_data` s
                WHERE s.status = 'approved' AND $where ORDER BY s.id ASC LIMIT 1");
            $smsQuery->execute($params);
            $sms = $smsQuery->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($sms !== null) break;
        }

        if ($sms === null) {
            // Say why, so the reviewer can act instead of guessing: a receipt
            // held for review or stamped with another brand cannot be consumed.
            $detail = '';
            try {
                $probe = connectDatabase()->prepare("SELECT status, brand_id FROM `{$db_prefix}sms_data`
                    WHERE trx_id = ? ORDER BY id ASC LIMIT 3");
                $probe->execute([$trxId]);
                $found = $probe->fetchAll(PDO::FETCH_ASSOC);
                $detail = $found
                    ? ' Receipt found with status/brand: ' . implode(', ', array_unique(array_map(
                        static fn (array $row): string => $row['status'] . ' @ ' . $row['brand_id'], $found))).'.'
                    : ' No receipt with this TrxID has been received yet.';
            } catch (Throwable $ignore) {
            }
            return ['ok' => false, 'message' => 'No unique approved SMS evidence found for this payment.'.$detail];
        }
    }

    $changes = [
        'status'       => 'completed',
        'trx_id'       => $trxId,
        'updated_date' => getCurrentDatetime('Y-m-d H:i:s'),
    ];
    if ($sms !== null) {
        $changes['sender'] = (string) $sms['number'];
    }

    $acceptsUnbranded = $sms !== null && in_array((string) ($sms['brand_id'] ?? ''), ['', '--'], true);
    return ppCommitPayment($payment, $gateway, $changes, ['pending', 'expired'], $sms, [], $acceptsUnbranded)
        ? ['ok' => true, 'message' => '']
        : ['ok' => false, 'message' => 'Payment already claimed or unavailable for approval.'];
}

/**
 * Cancel a payment that is still open. Completed and refunded payments are
 * never overwritten: the status guard is part of the UPDATE, so a payment
 * completed by a concurrent request is left alone.
 */
function ppCancelPendingPayment(array $payment, array $allowedStatuses = ['pending', 'expired', 'initiated']): array
{
    global $db_prefix;

    if ($allowedStatuses === []) {
        return ['ok' => false, 'message' => 'Only pending, expired or initiated payments can be canceled.'];
    }

    $placeholders = implode(',', array_fill(0, count($allowedStatuses), '?'));
    $cancel = connectDatabase()->prepare("UPDATE `{$db_prefix}transaction` SET status = 'canceled', updated_date = ?
        WHERE id = ? AND brand_id = ? AND status IN ($placeholders)");
    $cancel->execute([getCurrentDatetime('Y-m-d H:i:s'), $payment['id'], $payment['brand_id'], ...$allowedStatuses]);

    return $cancel->rowCount() === 1
        ? ['ok' => true, 'message' => '']
        : ['ok' => false, 'message' => 'Only pending, expired or initiated payments can be canceled.'];
}
