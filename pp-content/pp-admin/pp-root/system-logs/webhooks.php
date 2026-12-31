<?php
    if (!defined('PipraPay_INIT')) {
        http_response_code(403);
        exit('Direct access not allowed');
    }

    if (!canAccessPage(json_decode($global_response_permission['response'][0]['permission'], true), 'system_settings', $global_user_response['response'][0]['role'])) {
        echo '<div class="p-4 text-danger">Access denied.</div>';
        return;
    }

    // Webhook logs carry destination URLs and payloads, so this stays
    // owner-admin only rather than opening to every staff role.
    if (($global_user_response['response'][0]['role'] ?? '') !== 'admin') {
        echo '<div class="p-4 text-danger">Only the owner admin can view webhook logs.</div>';
        return;
    }

    $whLimit = get_env('geneal-application-settings-webhook_attempts_limit');
    $whLimit = ($whLimit === '' || $whLimit === '--' || (int) $whLimit < 1) ? 5 : (int) $whLimit;

    $whRows = [];
    $whError = null;
    $whCounts = ['all' => 0, 'completed' => 0, 'pending' => 0, 'canceled' => 0];

    try {
        $pdo = connectDatabase();
        $st = $pdo->query("SELECT id, ref, brand_id, payload, url, attempts, response_body, http_code, status, created_date, updated_date
            FROM `{$db_prefix}webhook_log` ORDER BY id DESC LIMIT 300");

        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $status = (string) ($r['status'] ?? 'pending');
            if (!isset($whCounts[$status])) {
                $status = 'pending';
            }
            $whCounts['all']++;
            $whCounts[$status]++;

            $payloadDecoded = json_decode((string) ($r['payload'] ?? ''), true);
            $whRows[] = [
                'id'            => (int) ($r['id'] ?? 0),
                'ref'           => (string) ($r['ref'] ?? ''),
                'pp_id'         => is_array($payloadDecoded) ? (string) ($payloadDecoded['pp_id'] ?? '') : '',
                'tx_status'     => is_array($payloadDecoded) ? (string) ($payloadDecoded['status'] ?? '') : '',
                'tx_amount'     => is_array($payloadDecoded) ? trim((string) ($payloadDecoded['amount'] ?? '') . ' ' . (string) ($payloadDecoded['currency'] ?? '')) : '',
                'url'           => (string) ($r['url'] ?? ''),
                'attempts'      => (int) ($r['attempts'] ?? 0),
                'http_code'     => (string) ($r['http_code'] ?? '0'),
                'status'        => $status,
                'payload'       => (string) ($r['payload'] ?? ''),
                'response_body' => (string) ($r['response_body'] ?? '--'),
                'time'          => (string) ($r['updated_date'] ?: ($r['created_date'] ?? '')),
            ];
        }
    } catch (Throwable $error) {
        $whError = $error->getMessage();
    }

    $whStatusBadge = static function (string $status): string {
        $map = ['completed' => 'bg-green', 'pending' => 'bg-yellow', 'canceled' => 'bg-red'];
        return $map[$status] ?? 'bg-secondary';
    };
?>

<style>
    .wh-url{max-width:320px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:block;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12.5px}
    .wh-mono{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-weight:600}
    .wh-payload{white-space:pre-wrap;overflow-wrap:anywhere;font-size:12.5px;margin:0}
</style>

<div class="page-header d-print-none" aria-label="Page header">
    <div class="container-xl">
        <div class="row g-2 align-items-center">
            <div class="col">
                <div class="page-pretitle">System Logs</div>
                <h2 class="page-title">Webhook Delivery Logs</h2>
            </div>
            <div class="col-auto ms-auto d-print-none">
                <div class="btn-list align-items-center">
                    <span class="global-loaderSpinner"></span>
                    <button type="button" class="btn" onclick="load_content('Webhook Logs','<?php echo $site_url.$path_admin ?>/system-logs/webhooks','nav-item-system-logs')">Refresh</button>
                    <button type="button" class="btn btn-primary" id="wh-retry-all-btn" <?= $whCounts['pending'] === 0 ? 'disabled' : '' ?>>Retry Pending (<?= (int) $whCounts['pending'] ?>)</button>
                    <button type="button" class="btn btn-outline-danger" id="wh-clear-completed-btn" <?= $whCounts['completed'] === 0 ? 'disabled' : '' ?>>Clear Delivered</button>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">

        <?php if ($whError !== null): ?>
            <div class="alert alert-warning" role="alert">
                Webhook logs are unavailable: <?= htmlspecialchars($whError, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <div class="row row-deck row-cards mb-3">
            <?php foreach (['all' => 'Total deliveries', 'completed' => 'Delivered', 'pending' => 'Pending', 'canceled' => 'Canceled'] as $key => $label): ?>
                <div class="col-6 col-md-3">
                    <div class="card">
                        <div class="card-body py-3">
                            <div class="fw-semibold"><?= (int) $whCounts[$key] ?></div>
                            <div class="text-secondary small"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="card">
            <div class="card-header">
                <h3 class="card-title">Deliveries <span class="text-secondary small">(max <?= (int) $whLimit ?> retries)</span></h3>
                <div class="card-actions">
                    <div class="btn-list">
                        <?php foreach (['all' => 'All', 'completed' => 'Delivered', 'pending' => 'Pending', 'canceled' => 'Canceled'] as $key => $label): ?>
                            <button type="button" class="btn btn-sm wh-status-filter <?= $key === 'all' ? 'active' : '' ?>" data-status="<?= $key === 'all' ? '' : $key ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></button>
                        <?php endforeach; ?>
                    </div>
                    <input type="search" id="wh-search-input" class="form-control form-control-sm ms-2" placeholder="Search URL, ref or HTTP..." autocomplete="off">
                </div>
            </div>

            <div class="table-responsive">
                <table class="table card-table table-vcenter text-nowrap">
                    <thead>
                        <tr>
                            <th>When</th>
                            <th>Payment</th>
                            <th>Status</th>
                            <th>URL</th>
                            <th>HTTP</th>
                            <th>Attempts</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody id="wh-tbody">
                        <?php if (!$whRows): ?>
                            <tr>
                                <td colspan="7" class="text-center text-secondary py-4">
                                    No webhook deliveries recorded yet.
                                </td>
                            </tr>
                        <?php endif; ?>

                        <?php foreach ($whRows as $index => $row): ?>
                            <tr class="wh-row"
                                data-status="<?= htmlspecialchars($row['status'], ENT_QUOTES, 'UTF-8') ?>"
                                data-search="<?= htmlspecialchars(strtolower($row['ref'] . ' ' . $row['url'] . ' ' . $row['http_code']), ENT_QUOTES, 'UTF-8') ?>">
                                <td class="text-secondary small"><?= htmlspecialchars($row['time'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <div class="wh-mono"><?= htmlspecialchars($row['ref'] !== '' ? $row['ref'] : ($row['pp_id'] !== '' ? $row['pp_id'] : '--'), ENT_QUOTES, 'UTF-8') ?></div>
                                    <?php if ($row['tx_amount'] !== ''): ?>
                                        <div class="text-secondary small"><?= htmlspecialchars($row['tx_amount'], ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars($row['tx_status'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge <?= $whStatusBadge($row['status']) ?>"><?= htmlspecialchars(ucfirst($row['status']), ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td><span class="wh-url" title="<?= htmlspecialchars($row['url'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($row['url'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td><span class="wh-mono"><?= htmlspecialchars($row['http_code'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td><?= (int) $row['attempts'] ?></td>
                                <td>
                                    <div class="btn-list">
                                        <button type="button" class="btn btn-sm wh-btn-inspect" data-idx="<?= (int) $index ?>">Inspect</button>
                                        <button type="button" class="btn btn-sm wh-btn-resend" data-id="<?= (int) $row['id'] ?>">Resend</button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($whRows): ?>
                <div class="card-footer text-secondary small" id="wh-visible-count">
                    Showing <?= count($whRows) ?> delivery record<?= count($whRows) === 1 ? '' : 's' ?>.
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="modal modal-blur fade" id="wh-inspect-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Webhook Details</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <div class="fw-semibold mb-1">Destination URL</div>
                    <div class="text-secondary small" id="wh-m-url">--</div>
                </div>
                <div class="mb-3">
                    <div class="fw-semibold mb-1 d-flex align-items-center justify-content-between">
                        <span>Payload</span>
                        <button type="button" class="btn btn-sm" id="wh-m-copy-payload">Copy</button>
                    </div>
                    <pre class="wh-payload" id="wh-m-payload">--</pre>
                </div>
                <div class="row g-2">
                    <div class="col-4">
                        <div class="fw-semibold mb-1">HTTP</div>
                        <div class="text-secondary small" id="wh-m-http">--</div>
                    </div>
                    <div class="col-8">
                        <div class="fw-semibold mb-1">Response</div>
                        <pre class="wh-payload" id="wh-m-response">--</pre>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script data-cfasync="false">
(function ($) {
    var WH_ROWS = <?= json_encode($whRows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var SELF_URL = <?= json_encode($site_url . $path_admin . '/system-logs/webhooks') ?>;
    var ENDPOINT = <?= json_encode($site_url . $path_admin . '/dashboard') ?>;
    var activeStatus = '';

    function getCsrf() {
        return $('input[name="csrf_token_default"]').val() || '';
    }

    function syncCsrf(token) {
        if (!token) return;
        $('input[name="csrf_token_default"]').val(token);
    }

    function toast(ok, title, message) {
        if (typeof createToast === 'function') {
            createToast({ title: title || (ok ? 'Success' : 'Error'), description: message || '', timeout: 6000, top: 70 });
        }
    }

    function applyFilters() {
        var q = ($('#wh-search-input').val() || '').trim().toLowerCase();
        var visible = 0;
        $('#wh-tbody .wh-row').each(function () {
            var st = this.getAttribute('data-status') || '';
            var txt = this.getAttribute('data-search') || '';
            var show = (!activeStatus || st === activeStatus) && (!q || txt.indexOf(q) !== -1);
            this.style.display = show ? '' : 'none';
            if (show) visible++;
        });
        $('#wh-visible-count').text('Showing ' + visible + ' delivery record' + (visible === 1 ? '' : 's') + '.');
    }

    $('#wh-status-filters, .card-actions').on('click', '.wh-status-filter', function () {
        $('.wh-status-filter').removeClass('active');
        $(this).addClass('active');
        activeStatus = String($(this).attr('data-status') || '');
        applyFilters();
    });

    $('#wh-search-input').on('input', applyFilters);

    $(document).off('click.whInspect').on('click.whInspect', '.wh-btn-inspect', function () {
        var idx = parseInt($(this).attr('data-idx'), 10);
        var row = WH_ROWS[idx];
        if (!row) return;
        $('#wh-m-url').text(row.url || '--');
        var prettyPayload = row.payload || '{}';
        try { prettyPayload = JSON.stringify(JSON.parse(prettyPayload), null, 2); } catch (e) {}
        $('#wh-m-payload').text(prettyPayload);
        $('#wh-m-http').text('HTTP ' + (row.http_code || '0'));
        $('#wh-m-response').text(row.response_body || '--');
        new bootstrap.Modal(document.getElementById('wh-inspect-modal')).show();
    });

    $('#wh-m-copy-payload').on('click', function () {
        var txt = $('#wh-m-payload').text();
        if (typeof copyContent === 'function') {
            copyContent(txt, 'Copied!', 'Webhook payload copied.');
        } else if (navigator.clipboard) {
            navigator.clipboard.writeText(txt);
        }
    });

    $(document).off('click.whResend').on('click.whResend', '.wh-btn-resend', function () {
        var $btn = $(this);
        var id = $btn.attr('data-id');
        if (!id || $btn.prop('disabled')) return;
        $btn.prop('disabled', true).text('Sending...');
        $.ajax({
            type: 'POST', url: ENDPOINT, dataType: 'json',
            data: { action: 'webhook-log-resend', id: id, csrf_token: getCsrf() },
            success: function (res) {
                syncCsrf(res && res.csrf_token);
                toast(res && res.status === 'true', (res && res.title) || 'Delivered', (res && res.message) || '');
                load_content('Webhook Logs', SELF_URL, 'nav-item-system-logs');
            },
            error: function () {
                $btn.prop('disabled', false).text('Resend');
                toast(false, 'Error', 'Could not send webhook request.');
            }
        });
    });

    $('#wh-retry-all-btn').on('click', function () {
        var $btn = $(this);
        if ($btn.prop('disabled')) return;
        $btn.prop('disabled', true).text('Retrying...');
        $.ajax({
            type: 'POST', url: ENDPOINT, dataType: 'json',
            data: { action: 'webhook-log-retry-pending', csrf_token: getCsrf() },
            success: function (res) {
                syncCsrf(res && res.csrf_token);
                toast(res && res.status === 'true', (res && res.title) || 'Done', (res && res.message) || '');
                load_content('Webhook Logs', SELF_URL, 'nav-item-system-logs');
            },
            error: function () {
                $btn.prop('disabled', false).text('Retry Pending');
                toast(false, 'Error', 'Retry request failed.');
            }
        });
    });

    $('#wh-clear-completed-btn').on('click', function () {
        var $btn = $(this);
        if ($btn.prop('disabled')) return;
        $btn.prop('disabled', true).text('Clearing...');
        $.ajax({
            type: 'POST', url: ENDPOINT, dataType: 'json',
            data: { action: 'webhook-log-clear', scope: 'completed', csrf_token: getCsrf() },
            success: function (res) {
                syncCsrf(res && res.csrf_token);
                toast(res && res.status === 'true', (res && res.title) || 'Done', (res && res.message) || '');
                load_content('Webhook Logs', SELF_URL, 'nav-item-system-logs');
            },
            error: function () {
                $btn.prop('disabled', false).text('Clear Delivered');
                toast(false, 'Error', 'Could not clear logs.');
            }
        });
    });
})(jQuery);
</script>
