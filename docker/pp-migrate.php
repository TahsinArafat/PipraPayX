<?php
    /**
     * Standalone schema migration runner.
     *
     * Invoked by docker/entrypoint.sh before Apache starts, so a Dokploy
     * re-compose brings the schema current before any request can hit the new
     * code. Also runnable by hand over SSH:
     *
     *   docker compose exec app php /usr/local/bin/pp-migrate.php
     *
     * Deliberately avoids the application bootstrap: no session, no template,
     * no requirement checks. It only needs pp-config.php and the migration list.
     */

    declare(strict_types=1);

    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        exit('CLI only');
    }

    $appRoot = getenv('APP_ROOT') ?: '/var/www/html';
    $configPath = $appRoot . '/pp-config.php';

    if (!is_file($configPath)) {
        fwrite(STDERR, "[migrate] no pp-config.php at {$configPath}; nothing to do\n");
        exit(0);
    }

    define('PipraPay_INIT', true);
    require $appRoot . '/pp-content/pp-include/pp-migrations.php';

    $db_host = '';
    $db_user = '';
    $db_pass = '';
    $db_name = '';
    $db_prefix = 'pp_';
    require $configPath;

    // Environment overrides win, matching how piprapay-install.php resolves them.
    $db_host   = getenv('DB_HOST')     ?: $db_host;
    $db_user   = getenv('DB_USER')     ?: $db_user;
    $db_pass   = getenv('DB_PASSWORD') ?: $db_pass;
    $db_name   = getenv('DB_NAME')     ?: $db_name;
    $db_prefix = getenv('DB_PREFIX')   ?: $db_prefix;

    $dsn = "mysql:host={$db_host};port=3306;dbname={$db_name};charset=utf8mb4";

    // A redeploy can race the database restarting, so give it a moment rather
    // than failing the container on the first refused connection.
    $pdo = null;
    $lastError = null;

    for ($attempt = 1; $attempt <= 10; $attempt++) {
        try {
            $pdo = new PDO($dsn, $db_user, $db_pass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            break;
        } catch (\Throwable $exception) {
            $lastError = $exception->getMessage();
            sleep(2);
        }
    }

    if (!$pdo instanceof PDO) {
        fwrite(STDERR, "[migrate] could not reach database after 10 attempts: {$lastError}\n");
        exit(1);
    }

    $report = ppMigrationApply($pdo, $db_prefix);

    if ($report['locked']) {
        echo "[migrate] another process holds the schema lock; skipping\n";
        exit(0);
    }

    foreach ($report['applied'] as $id) {
        echo "[migrate] applied {$id}\n";
    }

    if ($report['error'] !== null) {
        fwrite(STDERR, "[migrate] FAILED: {$report['error']}\n");
        exit(1);
    }

    $pending = count(array_diff(array_column(ppMigrationList(), 'id'), $report['applied'], $report['skipped']));

    if ($pending === 0) {
        echo "[migrate] schema up to date (" . count($report['skipped']) . " migrations already applied)\n";
    }

    exit(0);