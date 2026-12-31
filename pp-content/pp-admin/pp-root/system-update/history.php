<?php
    if (!defined('PipraPay_INIT')) {
        http_response_code(403);
        exit('Direct access not allowed');
    }

    // Update history is a system-settings surface; keep it owner-admin only.
    if (($global_user_response['response'][0]['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('Access denied. You need permission to perform this action. Please contact the admin.');
    }

    $updateLogs = [];
    $updateLogError = null;

    try {
        $pdo = connectDatabase();
        $stmt = $pdo->query("SELECT id, version, status, log, created_at FROM `{$db_prefix}update_logs` ORDER BY id DESC LIMIT 500");
        $updateLogs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $error) {
        $updateLogError = $error->getMessage();
    }

    $totalCount   = count($updateLogs);
    $successCount = 0;
    $failedCount  = 0;

    foreach ($updateLogs as $updateLog) {
        if (($updateLog['status'] ?? '') === 'Success') {
            $successCount++;
        } else {
            $failedCount++;
        }
    }
?>

<div class="page-header d-print-none" aria-label="Page header">
    <div class="container-xl">
        <div class="row g-2 align-items-center">
            <div class="col">
                <div class="page-pretitle">
                    <ol class="breadcrumb breadcrumb-arrow mb-0">
                        <li class="breadcrumb-item"><a href="javascript:void(0)" onclick="load_content('System Settings','<?php echo $site_url.$path_admin ?>/system-settings','nav-item-system-settings')">System Settings</a></li>
                        <li class="breadcrumb-item"><a href="javascript:void(0)" onclick="load_content('Update','<?php echo $site_url.$path_admin ?>/system-settings/update','nav-item-system-settings')">Update</a></li>
                        <li class="breadcrumb-item active"><a href="javascript:void(0)">Update History</a></li>
                    </ol>
                </div>
                <h2 class="page-title">Update History</h2>
            </div>
            <div class="col-auto ms-auto d-print-none">
                <div class="btn-list">
                    <span class="global-loaderSpinner"></span>
                    <button type="button" class="btn" onclick="window.location.reload()">
                        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-refresh"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M20 11a8.1 8.1 0 0 0 -15.5 -2m-.5 -4v4h4" /><path d="M4 13a8.1 8.1 0 0 0 15.5 2m.5 4v-4h-4" /></svg>
                        Refresh
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">

        <?php if ($updateLogError !== null): ?>
            <div class="alert alert-warning" role="alert">
                Update history is unavailable: <?= htmlspecialchars($updateLogError, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <div class="row row-deck row-cards mb-3">
            <div class="col-6 col-md-4">
                <div class="card">
                    <div class="card-body py-3">
                        <div class="fw-semibold"><?= (int) $totalCount ?></div>
                        <div class="text-secondary small">Total updates</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4">
                <div class="card">
                    <div class="card-body py-3">
                        <div class="fw-semibold text-success"><?= (int) $successCount ?></div>
                        <div class="text-secondary small">Successful</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4">
                <div class="card">
                    <div class="card-body py-3">
                        <div class="fw-semibold text-danger"><?= (int) $failedCount ?></div>
                        <div class="text-secondary small">Failed</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row row-deck row-cards">
            <div class="col-12">
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title">Installed updates</h3>
                    </div>

                    <div class="table-responsive">
                        <table class="table card-table table-vcenter text-nowrap">
                            <thead>
                                <tr>
                                    <th>When</th>
                                    <th>Version</th>
                                    <th>Status</th>
                                    <th>Log</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!$updateLogs): ?>
                                    <tr>
                                        <td colspan="4" class="text-center text-secondary py-4">
                                            No updates recorded yet. Update history will appear here once updates are installed.
                                        </td>
                                    </tr>
                                <?php endif; ?>

                                <?php foreach ($updateLogs as $updateLog): ?>
                                    <?php
                                        $isOk = (($updateLog['status'] ?? '') === 'Success');
                                        $statusClass = $isOk ? 'bg-green' : 'bg-red';
                                    ?>
                                    <tr>
                                        <td class="text-secondary"><?= htmlspecialchars((string) ($updateLog['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><span class="badge bg-blue-lt">v<?= htmlspecialchars((string) ($updateLog['version'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></td>
                                        <td><span class="badge <?= $statusClass ?>"><?= $isOk ? 'Success' : 'Failed' ?></span></td>
                                        <td class="text-secondary" style="white-space:normal;max-width:520px"><?= htmlspecialchars((string) ($updateLog['log'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($updateLogs): ?>
                        <div class="card-footer text-secondary">
                            Showing the <?= (int) $totalCount ?> most recent update log<?= $totalCount === 1 ? '' : 's' ?>.
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
