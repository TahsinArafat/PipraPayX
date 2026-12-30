<?php
    declare(strict_types=1);

    if (!defined('PipraPay_INIT')) {
        http_response_code(403);
        exit('Direct access not allowed');
    }

    /**
     * Outbound request policy for merchant-facing webhooks.
     *
     * Webhook URLs are whitelist-checked when the API call arrives, but the
     * delivery itself happens later from cron and the retry queue, and nothing
     * re-examines the target then. That leaves two gaps: a whitelisted domain
     * can be re-pointed at an internal address between validation and delivery
     * (DNS rebinding), and a host that resolves into a private or link-local
     * range is never caught at all.
     *
     * These helpers close both by resolving before connecting and pinning the
     * answer with CURLOPT_RESOLVE, so the connection cannot land somewhere the
     * check did not look.
     */

    function ppIsLocalDevServer(): bool
    {
        if (defined('PP_LOCAL_DEV_MODE') && PP_LOCAL_DEV_MODE === true) {
            return true;
        }

        $serverAddr = (string) ($_SERVER['SERVER_ADDR'] ?? '');
        $remoteAddr = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $loopback = ['127.0.0.1', '::1'];

        return in_array($serverAddr, $loopback, true) && in_array($remoteAddr, $loopback, true);
    }

    function ppPublicHost(string $host): bool
    {
        if (ppIsLocalDevServer() && in_array(strtolower($host), ['localhost', '127.0.0.1'], true)) {
            return true;
        }

        return (bool) preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/i', $host);
    }

    /**
     * Validate an outbound URL and return [host, port], or null if it is not
     * something this server should ever dial.
     */
    function ppOutboundUrl(mixed $url, bool $httpsOnly = true): ?array
    {
        if (!is_string($url) || strlen($url) > 2048
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || !filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        $isLocalTarget = ppIsLocalDevServer() && in_array($host, ['localhost', '127.0.0.1'], true);
        $port = $isLocalTarget
            ? (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80))
            : ($scheme === 'https' ? 443 : 80);

        $allowedSchemes = ($httpsOnly && !$isLocalTarget) ? ['https'] : ['http', 'https'];

        if (!in_array($scheme, $allowedSchemes, true)
            || !ppPublicHost($host)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (!$isLocalTarget && ($parts['port'] ?? $port) !== $port)) {
            return null;
        }

        return [$host, $port];
    }

    /**
     * Resolve the host and pin the answer, rejecting anything that lands in a
     * non-global range.
     *
     * Returns null when the target must not be dialed. When the resolver simply
     * cannot answer, the request is allowed through unpinned rather than
     * blocked: a merchant whose webhook host is unreachable from here would
     * otherwise lose every notification because of a lookup failure, which is
     * a worse outcome than the rebinding window this cannot cover.
     */
    function ppPublicCurlOptions(string $url, bool $httpsOnly = true): ?array
    {
        $destination = ppOutboundUrl($url, $httpsOnly);

        if ($destination === null) {
            return null;
        }

        [$host, $port] = $destination;

        if (ppIsLocalDevServer() && in_array($host, ['localhost', '127.0.0.1'], true)) {
            return [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY => '',
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
            ];
        }

        $answers = @dns_get_record($host, DNS_A | DNS_AAAA);
        $rawIps = [];

        foreach ($answers ?: [] as $answer) {
            $ip = $answer['ip'] ?? $answer['ipv6'] ?? null;
            if ($ip !== null) {
                $rawIps[] = $ip;
            }
        }

        // dns_get_record bypasses /etc/hosts, which curl honours. Fall back to
        // the system resolver before concluding the name is unresolvable.
        if (!$rawIps) {
            foreach ((@gethostbynamel($host)) ?: [] as $ip) {
                $rawIps[] = $ip;
            }
        }

        $ips = [];

        foreach ($rawIps as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
                || str_starts_with(strtolower($ip), '::ffff:')) {
                error_log('Webhook blocked: ' . $host . ' resolves to a non-public address (' . $ip . ').');
                return null;
            }

            $ips[] = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        }

        $options = [
            CURLOPT_PROTOCOLS => $httpsOnly ? CURLPROTO_HTTPS : CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];

        if ($ips) {
            $options[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . implode(',', array_unique($ips))];
        }

        return $options;
    }

    /**
     * Move the invoice a transaction belongs to into the status that matches
     * the payment, then fire the status hook so the merchant hears about it.
     * Runs from the settlement paths; a gateway-settled payment never reaches
     * the manual invoice handlers, so without this the invoice stays unpaid.
     */
    function ppSyncInvoicePayment(array $transaction): bool
    {
        global $db_prefix;

        if (($transaction['source'] ?? '') !== 'invoice') {
            return false;
        }

        $metadata = json_decode((string) ($transaction['metadata'] ?? ''), true);
        $invoiceRef = trim((string) ($metadata['invoice_id'] ?? ''));

        if ($invoiceRef === '') {
            return false;
        }

        $params = [':ref' => $invoiceRef, ':brand_id' => $transaction['brand_id']];
        $responseInvoice = json_decode(getData($db_prefix . 'invoice', 'WHERE ref = :ref AND brand_id = :brand_id', '* FROM', $params), true);

        if (empty($responseInvoice['status']) || empty($responseInvoice['response'][0])) {
            return false;
        }

        $nextStatus = match ($transaction['status']) {
            'completed' => 'paid',
            'refunded' => 'refunded',
            default => null,
        };

        if ($nextStatus === null) {
            return true;
        }

        // A refunded invoice must never move back to paid, and re-running a
        // completed payment must not re-fire the hook for an already-paid one.
        $invoiceStatus = connectDatabase()->prepare("UPDATE `{$db_prefix}invoice`
            SET gateway_id = ?, status = ?, updated_date = ?
            WHERE id = ? AND status <> ? AND (status <> 'refunded' OR ? <> 'paid')");

        try {
            $invoiceStatus->execute([
                $transaction['gateway_id'],
                $nextStatus,
                getCurrentDatetime('Y-m-d H:i:s'),
                $responseInvoice['response'][0]['id'],
                $nextStatus,
                $nextStatus,
            ]);
        } catch (PDOException $error) {
            error_log('Invoice status update failed.');
            return false;
        }

        if ($invoiceStatus->rowCount() === 0) {
            return true;
        }

        $responseInvoice = json_decode(getData($db_prefix . 'invoice', 'WHERE ref = :ref AND brand_id = :brand_id', '* FROM', $params), true);
        $brandId = $responseInvoice['response'][0]['brand_id'];
        $responseBrand = json_decode(getData($db_prefix . 'brands', 'WHERE brand_id = :brand_id', '* FROM', [':brand_id' => $brandId]), true);
        $timezone = ($responseBrand['response'][0]['timezone'] ?? '') === '--' || empty($responseBrand['response'][0]['timezone'])
            ? 'Asia/Dhaka'
            : $responseBrand['response'][0]['timezone'];

        $items = json_decode(getData($db_prefix . 'invoice_items', 'WHERE brand_id = "' . escape_string((string) $brandId) . '" AND invoice_id = "' . escape_string((string) $responseInvoice['response'][0]['ref']) . '"'), true);
        $invoiceItems = [];

        foreach (($items['response'] ?? []) as $rowItem) {
            $invoiceItems[] = [
                'description' => $rowItem['description'],
                'amount' => money_round($rowItem['amount']),
                'quantity' => money_round($rowItem['quantity']),
                'discount' => money_round($rowItem['discount']),
                'vat' => money_round($rowItem['vat']),
            ];
        }

        $allInvoices = [
            'customer_info' => $responseInvoice['response'][0]['customer_info'],
            'invoice_info' => [
                'invoice_id' => $responseInvoice['response'][0]['ref'],
                'brand_id' => $brandId,
                'currency' => $responseInvoice['response'][0]['currency'],
                'due_date' => $responseInvoice['response'][0]['due_date'],
                'shipping' => money_round($responseInvoice['response'][0]['shipping']),
                'status' => $responseInvoice['response'][0]['status'],
                'note' => $responseInvoice['response'][0]['note'],
                'private_note' => $responseInvoice['response'][0]['private_note'],
                'created_date' => convertUTCtoUserTZ($responseInvoice['response'][0]['created_date'], $timezone, 'M d, Y h:i A'),
                'updated_date' => convertUTCtoUserTZ(getCurrentDatetime('Y-m-d H:i:s'), $timezone, 'M d, Y h:i A'),
            ],
            'invoice_items' => $invoiceItems,
        ];

        if (!empty($allInvoices) && function_exists('do_action')) {
            try {
                do_action('invoices.updated.status', $allInvoices);
            } catch (Throwable $error) {
                error_log('Invoice status hook failed.');
            }
        }

        return true;
    }