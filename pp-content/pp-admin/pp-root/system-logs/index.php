<?php
    if (!defined('PipraPay_INIT')) {
        http_response_code(403);
        exit('Direct access not allowed');
    }

    if (!canAccessPage(json_decode($global_response_permission['response'][0]['permission'], true), 'system_settings', $global_user_response['response'][0]['role'])) {
        echo '<div class="p-4 text-danger">Access denied.</div>';
        return;
    }

    // Logs can carry request URLs, IPs and stack traces, so this stays
    // owner-admin only rather than opening to every staff role.
    if (($global_user_response['response'][0]['role'] ?? '') !== 'admin') {
        echo '<div class="p-4 text-danger">Only the owner admin can view system logs.</div>';
        return;
    }

    if (!class_exists('PipraPayLogger') && file_exists(__DIR__ . '/../../../pp-include/pp-error-logger.php')) {
        require_once __DIR__ . '/../../../pp-include/pp-error-logger.php';
    }

    $logRows = [];
    $logError = null;

    try {
        $logDb = connectDatabase();

        $query = $logDb->query("SELECT id, error_level, message, file_name, line_number, url, ip_address, created_at
            FROM {$db_prefix}system_logs ORDER BY id DESC LIMIT 500");

        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $logRow) {
            $logRows[] = class_exists('PipraPayLogger') ? PipraPayLogger::details($logRow) : $logRow;
        }
    } catch (Throwable $error) {
        $logError = $error->getMessage();
    }

    $logLevels = [];

    foreach ($logRows as $logRow) {
        $level = (string) ($logRow['error_level'] ?? 'Unknown');
        $logLevels[$level] = ($logLevels[$level] ?? 0) + 1;
    }

    ksort($logLevels);

    $logLevelBadge = static function (string $level): string {
        $map = [
            'Fatal Error' => 'bg-red',
            'Fatal Shutdown Error' => 'bg-red',
            'Exception' => 'bg-orange',
            'Database Error' => 'bg-orange',
            'API Error' => 'bg-yellow',
            'Webhook Error' => 'bg-yellow',
            'Warning' => 'bg-blue',
            'Notice' => 'bg-azure',
            'Deprecation' => 'bg-ghost',
        ];

        return $map[$level] ?? 'bg-secondary';
    };
?>

<style>
    .sl-level-cell{white-space:nowrap}
    .sl-msg{max-width:520px;overflow-wrap:anywhere}
    .sl-detail{background:#f8f9fb}
    .sl-detail pre{margin:0;white-space:pre-wrap;overflow-wrap:anywhere;font-size:12.5px}
    .sl-trace{font-size:12.5px}
    .sl-trace td{padding:4px 8px!important}
</style>

<div class="page-header d-print-none" aria-label="Page header">
    <div class="container-xl">
        <div class="row g-2 align-items-center">
            <div class="col">
                <div class="page-pretitle">System Settings</div>
                <h2 class="page-title">System Logs</h2>
            </div>
            <div class="col-auto ms-auto">
                <button type="button" class="btn" onclick="window.location.reload()">
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-refresh"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M20 11a8.1 8.1 0 0 0 -15.5 -2m-.5 -4v4h4" /><path d="M4 13a8.1 8.1 0 0 0 15.5 2m.5 4v-4h-4" /></svg>
                    Refresh
                </button>
            </div>
        </div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">

        <?php if ($logError !== null): ?>
            <div class="alert alert-warning" role="alert">
                System logs are unavailable: <?= htmlspecialchars($logError, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <?php if ($logLevels): ?>
            <div class="row row-deck row-cards mb-3">
                <?php foreach ($logLevels as $level => $count): ?>
                    <div class="col-6 col-md-3 col-xl-2">
                        <div class="card">
                            <div class="card-body py-3">
                                <div class="d-flex align-items-center">
                                    <span class="badge <?= $logLevelBadge((string) $level) ?> me-2"></span>
                                    <div>
                                        <div class="fw-semibold"><?= (int) $count ?></div>
                                        <div class="text-secondary small"><?= htmlspecialchars((string) $level, ENT_QUOTES, 'UTF-8') ?></div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="row row-deck row-cards">
            <div class="col-12">
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title">Recent errors</h3>
                    </div>

                    <div class="table-responsive">
                        <table class="table card-table table-vcenter text-nowrap">
                            <thead>
                                <tr>
                                    <th>When</th>
                                    <th>Level</th>
                                    <th>Cause</th>
                                    <th>Message</th>
                                    <th>Location</th>
                                    <th>Request</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!$logRows): ?>
                                    <tr>
                                        <td colspan="6" class="text-center text-secondary py-4">
                                            No errors recorded. That is a good sign.
                                        </td>
                                    </tr>
                                <?php endif; ?>

                                <?php foreach ($logRows as $index => $logRow): ?>
                                    <?php $rowId = 'sl-row-' . (int) ($logRow['id'] ?? $index); ?>
                                    <tr class="sl-main-row" style="cursor:pointer" onclick="slToggle('<?= htmlspecialchars($rowId, ENT_QUOTES, 'UTF-8') ?>')">
                                        <td class="text-secondary"><?= htmlspecialchars((string) ($logRow['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="sl-level-cell">
                                            <span class="badge <?= $logLevelBadge((string) ($logRow['error_level'] ?? '')) ?>">
                                                <?= htmlspecialchars((string) ($logRow['error_level'] ?? 'Unknown'), ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </td>
                                        <td class="fw-medium"><?= htmlspecialchars((string) ($logRow['category'] ?? 'Unclassified'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="sl-msg"><?= htmlspecialchars((string) ($logRow['message'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="text-secondary small">
                                            <?= htmlspecialchars((string) ($logRow['file_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                            <?php if (!empty($logRow['line_number'])): ?>
                                                :<?= (int) $logRow['line_number'] ?>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-secondary small">
                                            <?= htmlspecialchars((string) ($logRow['method'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                            <?= htmlspecialchars((string) ($logRow['url'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                        </td>
                                    </tr>
                                    <tr class="sl-detail d-none" id="<?= htmlspecialchars($rowId, ENT_QUOTES, 'UTF-8') ?>">
                                        <td colspan="6">
                                            <div class="row g-3">
                                                <div class="col-12">
                                                    <div class="fw-semibold mb-1">What this means</div>
                                                    <div class="text-secondary"><?= htmlspecialchars((string) ($logRow['cause'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                                    <div class="mt-2"><span class="fw-semibold">What to check:</span> <?= htmlspecialchars((string) ($logRow['check'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                                </div>

                                                <?php if (!empty($logRow['error_type']) || !empty($logRow['request_id']) || !empty($logRow['ip_address'])): ?>
                                                    <div class="col-12 text-secondary small">
                                                        <?php if (!empty($logRow['error_type'])): ?>Type: <span class="fw-medium"><?= htmlspecialchars((string) $logRow['error_type'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                                                        <?php if (!empty($logRow['request_id'])): ?> &middot; Request: <span class="fw-medium"><?= htmlspecialchars((string) $logRow['request_id'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                                                        <?php if (!empty($logRow['ip_address'])): ?> &middot; IP: <span class="fw-medium"><?= htmlspecialchars((string) $logRow['ip_address'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                                                    </div>
                                                <?php endif; ?>

                                                <?php if (!empty($logRow['previous'])): ?>
                                                    <div class="col-12">
                                                        <div class="fw-semibold mb-1">Caused by</div>
                                                        <?php foreach ($logRow['previous'] as $previous): ?>
                                                            <div class="text-secondary small">
                                                                <?= htmlspecialchars((string) ($previous['type'] ?? ''), ENT_QUOTES, 'UTF-8') ?>:
                                                                <?= htmlspecialchars((string) ($previous['message'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                                                (<?= htmlspecialchars((string) ($previous['file'] ?? ''), ENT_QUOTES, 'UTF-8') ?>:<?= (int) ($previous['line'] ?? 0) ?>)
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php endif; ?>

                                                <?php if (!empty($logRow['trace'])): ?>
                                                    <div class="col-12">
                                                        <div class="fw-semibold mb-1">Trace</div>
                                                        <table class="table table-vcenter sl-trace">
                                                            <tbody>
                                                                <?php foreach ($logRow['trace'] as $frame): ?>
                                                                    <tr>
                                                                        <td class="text-secondary"><?= htmlspecialchars((string) ($frame['file'] ?? ''), ENT_QUOTES, 'UTF-8') ?>:<?= (int) ($frame['line'] ?? 0) ?></td>
                                                                        <td><?= htmlspecialchars((string) ($frame['call'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                                                    </tr>
                                                                <?php endforeach; ?>
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($logRows): ?>
                        <div class="card-footer">
                            Showing the <?= count($logRows) ?> most recent entries.
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script data-cfasync="false">
    function slToggle(id) {
        var row = document.getElementById(id);
        if (row) {
            row.classList.toggle('d-none');
        }
    }
</script>