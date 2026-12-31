<?php
declare(strict_types=1);

if (!defined('PipraPay_INIT')) {
    http_response_code(403);
    exit;
}

/**
 * Send a payment alert to the brand's Telegram chat(s).
 *
 * With two-way mode on, a pending payment's alert carries Approve / Reject
 * buttons whose callback data the /api/telegram-webhook route handles.
 */
    function ppSendTelegramAlert(string $brandId, string $title, string $message, string $eventType = 'completed', ?array $overrideConfig = null, string $txRef = ''): array {
        if ($brandId === '' && $overrideConfig === null) {
            return ['ok' => false, 'error' => 'Missing brand ID'];
        }
        try {
            if ($overrideConfig !== null) {
                $status = (string)($overrideConfig['status'] ?? 'enabled');
                $botToken = trim((string)($overrideConfig['bot_token'] ?? ''));
                $chatId = trim((string)($overrideConfig['chat_id'] ?? ''));
                $allowCompleted = true;
                $allowPending = true;
            } else {
                $status = (string)get_env('telegram_alert_status', $brandId, 'disabled');
                if ($status !== 'enabled') {
                    return ['ok' => false, 'error' => 'Disabled'];
                }
                $botToken = trim((string)get_env('telegram_bot_token', $brandId, ''));
                $chatId = trim((string)get_env('telegram_chat_id', $brandId, ''));
                $allowCompleted = get_env('telegram_alert_completed', $brandId, '1') !== '0';
                $allowPending = get_env('telegram_alert_pending', $brandId, '1') !== '0';
                if ($eventType === 'completed' && !$allowCompleted) {
                    return ['ok' => false, 'error' => 'Completed alerts disabled'];
                }
                if ($eventType === 'pending' && !$allowPending) {
                    return ['ok' => false, 'error' => 'Pending alerts disabled'];
                }
            }

            if ($botToken === '' || $botToken === '--' || $chatId === '' || $chatId === '--') {
                return ['ok' => false, 'error' => 'Bot Token and Chat ID are required.'];
            }
            if (!preg_match('/^\d+:[A-Za-z0-9_-]{20,}$/', $botToken)) {
                return ['ok' => false, 'error' => 'Invalid Telegram Bot Token format.'];
            }
            $chatParts = preg_split('/[\s,;]+/', trim($chatId)) ?: [];
            $chatIds = [];
            foreach ($chatParts as $cp) {
                $cp = trim($cp);
                if ($cp === '' || $cp === '--') continue;
                if (!preg_match('/^(-?\d{5,20}|@[A-Za-z0-9_]{5,64})$/', $cp)) {
                    return ['ok' => false, 'error' => 'Invalid Telegram Chat ID format: ' . $cp];
                }
                $chatIds[$cp] = $cp;
            }
            $chatIds = array_values($chatIds);
            if (empty($chatIds)) {
                return ['ok' => false, 'error' => 'At least one valid Telegram Chat ID is required.'];
            }

            global $db_prefix;
            $brandName = 'PipraPay';
            $tz = 'Asia/Dhaka';
            if ($brandId !== '') {
                $bRes = json_decode(getData($db_prefix . 'brands', 'WHERE brand_id = :bid', '* FROM', [':bid' => $brandId]), true);
                if (!empty($bRes['status']) && !empty($bRes['response'][0])) {
                    $bRow = $bRes['response'][0];
                    $bn = trim((string)($bRow['name'] ?? ''));
                    if ($bn !== '' && $bn !== '--') {
                        $brandName = $bn;
                    } elseif (!empty($bRow['identify_name'])) {
                        $brandName = (string)$bRow['identify_name'];
                    }
                    $btz = trim((string)($bRow['timezone'] ?? ''));
                    if ($btz !== '' && $btz !== '--') $tz = $btz;
                }
            }

            $badge = $eventType === 'pending' ? '🟡' : ($eventType === 'test' ? '🔔' : '✅');
            $timeStr = convertUTCtoUserTZ(getCurrentDatetime('Y-m-d H:i:s'), $tz, 'd M Y, h:i A');
            $boxLines = [];
            $hasSlip = false;

            if ($txRef !== '' && $eventType !== 'test' && preg_match('/^[A-Za-z0-9_\-]{6,64}$/', $txRef)) {
                $txRes = json_decode(getData($db_prefix . 'transaction', 'WHERE ref = :ref', '* FROM', [':ref' => $txRef]), true);
                if (!empty($txRes['status']) && !empty($txRes['response'][0])) {
                    $tx = $txRes['response'][0];
                    $netAmt = money_sub(money_add($tx['amount'] ?? 0, $tx['processing_fee'] ?? 0), $tx['discount_amount'] ?? 0);
                    $fmtAmt = rtrim(rtrim(number_format((float)$netAmt, 2, '.', ','), '0'), '.');
                    $cur = trim((string)($tx['currency'] ?? 'BDT'));
                    if ($cur === '' || $cur === '--') $cur = 'BDT';

                    $gwName = '';
                    $gwId = trim((string)($tx['gateway_id'] ?? ''));
                    if ($gwId !== '' && $gwId !== '--') {
                        $gwRes = json_decode(getData($db_prefix . 'gateways', 'WHERE gateway_id = :gid', 'name FROM', [':gid' => $gwId]), true);
                        $gwName = trim((string)($gwRes['response'][0]['name'] ?? ''));
                    }
                    if ($gwName === '' || $gwName === '--') {
                        $msgParts = array_map('trim', explode('|', $message));
                        $gwName = (string)($msgParts[1] ?? 'Payment');
                    }

                    $senderVal = trim((string)($tx['sender'] ?? ''));
                    $trxVal    = trim((string)($tx['trx_id'] ?? ''));
                    $slipVal   = trim((string)($tx['trx_slip'] ?? ''));
                    $hasSlip   = ($slipVal !== '' && $slipVal !== '--');
                    $custArr   = json_decode((string)($tx['customer_info'] ?? '{}'), true) ?: [];
                    $custName  = trim((string)($custArr['name'] ?? ''));

                    $boxLines[] = '💰 <b>Amount:</b> <b>' . htmlspecialchars($fmtAmt . ' ' . $cur, ENT_QUOTES, 'UTF-8') . '</b>';
                    $boxLines[] = '🏦 <b>Method:</b> ' . htmlspecialchars($gwName, ENT_QUOTES, 'UTF-8');
                    if ($senderVal !== '' && $senderVal !== '--') {
                        $boxLines[] = '📱 <b>Sender:</b> <code>' . htmlspecialchars($senderVal, ENT_QUOTES, 'UTF-8') . '</code>';
                    }
                    if ($trxVal !== '' && $trxVal !== '--') {
                        $boxLines[] = '🔑 <b>TrxID:</b> <code>' . htmlspecialchars($trxVal, ENT_QUOTES, 'UTF-8') . '</code>';
                    }
                    if ($hasSlip) {
                        $boxLines[] = '📎 <b>Proof Slip:</b> Attached';
                    }
                    if ($custName !== '' && $custName !== '--') {
                        $boxLines[] = '👤 <b>Customer:</b> ' . htmlspecialchars($custName, ENT_QUOTES, 'UTF-8');
                    }
                    $boxLines[] = '🧾 <b>Ref:</b> <code>' . htmlspecialchars($txRef, ENT_QUOTES, 'UTF-8') . '</code>';
                }
            }

            if (empty($boxLines)) {
                $parts = array_values(array_filter(array_map('trim', explode('|', $message)), static function ($p) {
                    return $p !== '' && $p !== '--';
                }));
                if (count($parts) >= 2 && $eventType !== 'test') {
                    $boxLines[] = '💰 <b>Amount:</b> <b>' . htmlspecialchars($parts[0], ENT_QUOTES, 'UTF-8') . '</b>';
                    $boxLines[] = '🏦 <b>Method:</b> ' . htmlspecialchars($parts[1], ENT_QUOTES, 'UTF-8');
                    if (isset($parts[2])) {
                        $boxLines[] = '🔑 <b>Info:</b> <code>' . htmlspecialchars($parts[2], ENT_QUOTES, 'UTF-8') . '</code>';
                    }
                } else {
                    $boxLines[] = '💳 ' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
                }
                if ($txRef !== '') {
                    $boxLines[] = '🧾 <b>Ref:</b> <code>' . htmlspecialchars($txRef, ENT_QUOTES, 'UTF-8') . '</code>';
                }
            }

            $text = $badge . ' <b>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</b> · <i>' . htmlspecialchars($brandName, ENT_QUOTES, 'UTF-8') . "</i>\n\n"
                . '<blockquote>' . implode("\n", $boxLines) . "</blockquote>\n\n"
                . '🕒 <i>' . htmlspecialchars($timeStr, ENT_QUOTES, 'UTF-8') . '</i>';

            $inlineKeyboard = [];
            if ($txRef !== '' && $overrideConfig === null
                && get_env('telegram_two_way_enabled', $brandId, '0') === '1'
                && preg_match('/^[A-Za-z0-9_\-]{6,64}$/', $txRef)) {
                if ($eventType === 'pending') {
                    $inlineKeyboard[] = [
                        ['text' => '✅ Approve', 'callback_data' => 'pp_app:' . $txRef],
                        ['text' => '❌ Reject',  'callback_data' => 'pp_rej:' . $txRef],
                    ];
                }
                if ($eventType === 'pending' || $eventType === 'completed') {
                    $inlineKeyboard[] = [
                        ['text' => '📄 Payment Details', 'callback_data' => 'pp_det:' . $txRef],
                        ['text' => '👤 Customer Info',   'callback_data' => 'pp_cus:' . $txRef],
                    ];
                    if ($hasSlip) {
                        $inlineKeyboard[] = [
                            ['text' => '🖼️ Proof Slip', 'callback_data' => 'pp_slp:' . $txRef],
                        ];
                    }
                }
            }

            $sentAny = false;
            $lastErr = 'Telegram API rejected the request.';
            foreach ($chatIds as $targetChat) {
                $tgPayload = [
                    'chat_id' => $targetChat,
                    'text' => $text,
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => true,
                ];
                if (!empty($inlineKeyboard)) {
                    $tgPayload['reply_markup'] = ['inline_keyboard' => $inlineKeyboard];
                }

                $ch = curl_init('https://api.telegram.org/bot' . $botToken . '/sendMessage');
                if ($ch === false) {
                    $lastErr = 'Could not initialize cURL.';
                    continue;
                }
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 2,
                    CURLOPT_TIMEOUT => 3,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_POSTFIELDS => json_encode($tgPayload, JSON_UNESCAPED_UNICODE),
                ]);
                $raw = curl_exec($ch);
                $curlErr = curl_error($ch);
                curl_close($ch);

                if ($raw === false) {
                    $lastErr = $curlErr !== '' ? $curlErr : 'Network error';
                    continue;
                }
                $decoded = json_decode((string)$raw, true);
                if (is_array($decoded) && !empty($decoded['ok'])) {
                    $sentAny = true;
                } else {
                    $lastErr = (string)($decoded['description'] ?? $lastErr);
                }
            }

            if ($sentAny) {
                return ['ok' => true];
            }
            return ['ok' => false, 'error' => $lastErr];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
