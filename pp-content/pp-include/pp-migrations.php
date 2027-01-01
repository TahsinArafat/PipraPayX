<?php
    declare(strict_types=1);

    if (!defined('PipraPay_INIT')) {
        http_response_code(403);
        exit('Direct access not allowed');
    }

    /**
     * Additive schema migrations.
     *
     * Every migration must satisfy three rules: it may only ADD structure (never
     * DROP a table or rewrite existing rows), it must be safe to run any number
     * of times, and it must be a no-op when the schema already matches. The
     * production install re-composes on every git push, so this runs on each
     * deploy against a database that already holds live data.
     *
     * Append new entries to ppMigrationList(). Never edit or reorder an entry
     * that has shipped: the recorded name is what decides whether it re-runs.
     */

    function ppMigrationApply(PDO $pdo, string $prefix): array
    {
        $report = ['applied' => [], 'skipped' => [], 'locked' => false, 'error' => null];

        if (!preg_match('/\A[A-Za-z0-9_]*\z/', $prefix)) {
            $report['error'] = 'Refusing to migrate: unexpected table prefix.';
            return $report;
        }

        // A Dokploy redeploy can start more than one container against the same
        // database. Only one of them may run DDL at a time.
        $lock = $pdo->query("SELECT GET_LOCK('pp_schema_migrations', 0)")->fetchColumn();

        if ((int) $lock !== 1) {
            $report['locked'] = true;
            return $report;
        }

        try {
            $journal = $prefix . 'migrations';

            if (!ppMigrationTableExists($pdo, $journal)) {
                $pdo->exec("CREATE TABLE `{$journal}` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `migration` varchar(255) NOT NULL,
                    `executed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `migration` (`migration`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }

            $statement = $pdo->prepare("SELECT `migration` FROM `{$journal}`");
            $statement->execute();
            $done = array_flip($statement->fetchAll(PDO::FETCH_COLUMN));

            foreach (ppMigrationList() as $migration) {
                $id = $migration['id'];

                if (isset($done[$id])) {
                    $report['skipped'][] = $id;
                    continue;
                }

                $migration['run']($pdo, $prefix);

                $record = $pdo->prepare("INSERT INTO `{$journal}` (`migration`) VALUES (:m)");
                $record->execute([':m' => $id]);

                $report['applied'][] = $id;
            }
        } catch (\Throwable $exception) {
            $report['error'] = $exception->getMessage();
        } finally {
            $pdo->exec("SELECT RELEASE_LOCK('pp_schema_migrations')");
        }

        return $report;
    }

    function ppMigrationTableExists(PDO $pdo, string $table): bool
    {
        $query = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t'
        );
        $query->execute([':t' => $table]);

        return (int) $query->fetchColumn() > 0;
    }

    function ppMigrationColumnExists(PDO $pdo, string $table, string $column): bool
    {
        $query = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
        );
        $query->execute([':t' => $table, ':c' => $column]);

        return (int) $query->fetchColumn() > 0;
    }

    function ppMigrationIndexExists(PDO $pdo, string $table, string $index): bool
    {
        $query = $pdo->prepare(
            'SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i'
        );
        $query->execute([':t' => $table, ':i' => $index]);

        return (int) $query->fetchColumn() > 0;
    }

    /**
     * Widen a column only when it is genuinely narrower, comparing declared
     * length so a re-run never issues a pointless ALTER.
     */
    function ppMigrationWidenColumn(PDO $pdo, string $table, string $column, int $length, string $definition): void
    {
        if (!ppMigrationColumnExists($pdo, $table, $column)) {
            return;
        }

        $query = $pdo->prepare(
            'SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
        );
        $query->execute([':t' => $table, ':c' => $column]);
        $current = $query->fetchColumn();

        if ($current !== false && $current !== null && (int) $current >= $length) {
            return;
        }

        $pdo->exec("ALTER TABLE `{$table}` MODIFY `{$column}` {$definition}");
    }

    function ppMigrationAddColumn(PDO $pdo, string $table, string $column, string $definition): void
    {
        if (ppMigrationColumnExists($pdo, $table, $column)) {
            return;
        }

        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    }

    function ppMigrationAddIndex(PDO $pdo, string $table, string $index, string $definition): void
    {
        if (ppMigrationIndexExists($pdo, $table, $index)) {
            return;
        }

        $pdo->exec("ALTER TABLE `{$table}` ADD {$definition}");
    }

    /**
     * Add a foreign key when the same column is not already constrained.
     * Checked against KEY_COLUMN_USAGE, which is where MySQL records the
     * constraint name; re-running the migration must not add a second one.
     */
    function ppMigrationAddForeignKey(PDO $pdo, string $table, string $column, string $refTable, string $refColumn, string $onDelete = ''): void
    {
        $query = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t
               AND COLUMN_NAME = :c AND REFERENCED_TABLE_NAME = :r'
        );
        $query->execute([':t' => $table, ':c' => $column, ':r' => $refTable]);

        if ((int) $query->fetchColumn() > 0) {
            return;
        }

        $suffix = $onDelete !== '' ? ' ' . $onDelete : '';
        $pdo->exec("ALTER TABLE `{$table}` ADD CONSTRAINT `fk_{$table}_{$column}` FOREIGN KEY (`{$column}`) REFERENCES `{$refTable}` (`{$refColumn}`){$suffix}");
    }

    function ppMigrationList(): array
    {
        return [
            [
                'id' => '2026_12_28_browser_log_widen',
                'run' => static function (PDO $pdo, string $prefix): void {
                    // getUserDeviceInfo() returns "Internet Explorer" (17 chars) and
                    // "Unknown Browser" (15 chars). varchar(10) made the login INSERT
                    // fail under STRICT_TRANS_TABLES; insertData() swallowed the error
                    // and login still reported success, leaving no session row.
                    // varchar(15) on ip could not hold an IPv6 address either.
                    ppMigrationWidenColumn($pdo, $prefix . 'browser_log', 'browser', 30, 'varchar(30) NOT NULL');
                    ppMigrationWidenColumn($pdo, $prefix . 'browser_log', 'ip', 45, 'varchar(45) NOT NULL');
                },
            ],
            [
                'id' => '2026_12_28_notifications',
                'run' => static function (PDO $pdo, string $prefix): void {
                    $table = $prefix . 'notifications';

                    if (!ppMigrationTableExists($pdo, $table)) {
                        $pdo->exec("CREATE TABLE `{$table}` (
                            `id` int(11) NOT NULL AUTO_INCREMENT,
                            `title` varchar(255) NOT NULL,
                            `message` text NOT NULL,
                            `type` enum('success','warning','error','info') NOT NULL DEFAULT 'info',
                            `is_read` tinyint(1) NOT NULL DEFAULT 0,
                            `created_at` datetime NOT NULL,
                            PRIMARY KEY (`id`),
                            KEY `unread` (`is_read`,`created_at`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
                    }
                },
            ],
            [
                'id' => '2026_12_28_system_logs',
                'run' => static function (PDO $pdo, string $prefix): void {
                    $table = $prefix . 'system_logs';

                    if (!ppMigrationTableExists($pdo, $table)) {
                        $pdo->exec("CREATE TABLE `{$table}` (
                            `id` int(11) NOT NULL AUTO_INCREMENT,
                            `error_level` varchar(50) DEFAULT NULL,
                            `message` text DEFAULT NULL,
                            `file_name` varchar(255) DEFAULT NULL,
                            `line_number` int(11) DEFAULT NULL,
                            `url` text DEFAULT NULL,
                            `ip_address` varchar(100) DEFAULT NULL,
                            `created_at` datetime DEFAULT NULL,
                            PRIMARY KEY (`id`),
                            KEY `level_time` (`error_level`,`created_at`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                    }
                },
            ],
            [
                'id' => '2026_12_28_admin_audit',
                'run' => static function (PDO $pdo, string $prefix): void {
                    $table = $prefix . 'admin_audit';

                    if (!ppMigrationTableExists($pdo, $table)) {
                        $pdo->exec("CREATE TABLE `{$table}` (
                            `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                            `actor_id` varchar(40) NOT NULL,
                            `actor_name` varchar(120) NOT NULL,
                            `actor_role` varchar(25) NOT NULL,
                            `brand_id` varchar(40) NOT NULL DEFAULT '',
                            `brand_name` varchar(120) NOT NULL DEFAULT '',
                            `category` varchar(30) NOT NULL,
                            `action_name` varchar(64) NOT NULL,
                            `outcome` varchar(12) NOT NULL,
                            `target` varchar(255) NOT NULL DEFAULT '',
                            `created_at` datetime NOT NULL,
                            PRIMARY KEY (`id`),
                            KEY `actor_activity` (`actor_id`,`id`),
                            KEY `category_activity` (`category`,`id`),
                            KEY `activity_time` (`created_at`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                    }
                },
            ],
            [
                'id' => '2026_12_28_update_logs',
                'run' => static function (PDO $pdo, string $prefix): void {
                    $table = $prefix . 'update_logs';

                    if (!ppMigrationTableExists($pdo, $table)) {
                        $pdo->exec("CREATE TABLE `{$table}` (
                            `id` int(11) NOT NULL AUTO_INCREMENT,
                            `version` varchar(50) NOT NULL,
                            `status` varchar(50) NOT NULL,
                            `log` text DEFAULT NULL,
                            `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                            PRIMARY KEY (`id`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                    }
                },
            ],
            [
                'id' => '2026_12_28_brand_and_scope_columns',
                'run' => static function (PDO $pdo, string $prefix): void {
                    ppMigrationAddColumn($pdo, $prefix . 'brands', 'redirect_url', 'varchar(255) DEFAULT NULL');
                    ppMigrationAddColumn($pdo, $prefix . 'brands', 'email_receipt', "enum('yes','no') NOT NULL DEFAULT 'no'");

                    // brand_id scoping lets non-admin staff see only their own
                    // brand's SMS records and paired devices.
                    ppMigrationAddColumn($pdo, $prefix . 'device', 'brand_id', "varchar(20) NOT NULL DEFAULT '--'");
                    ppMigrationAddIndex($pdo, $prefix . 'device', 'brand_id', 'KEY `brand_id` (`brand_id`)');

                    ppMigrationAddColumn($pdo, $prefix . 'payment_link', 'return_url', 'varchar(255) DEFAULT NULL');
                    ppMigrationAddColumn($pdo, $prefix . 'sms_data', 'brand_id', "varchar(20) NOT NULL DEFAULT '--'");
                    ppMigrationAddIndex($pdo, $prefix . 'sms_data', 'brand_id', 'KEY `brand_id` (`brand_id`)');
                },
            ],
            [
                'id' => '2026_12_28_webhook_log_ref_widen',
                'run' => static function (PDO $pdo, string $prefix): void {
                    // ref varchar(15) truncated longer gateway references.
                    ppMigrationWidenColumn($pdo, $prefix . 'webhook_log', 'ref', 64, 'varchar(64) NOT NULL');

                    ppMigrationAddIndex($pdo, $prefix . 'webhook_log', 'ref', 'KEY `ref` (`ref`)');
                    ppMigrationAddIndex($pdo, $prefix . 'webhook_log', 'brand_id', 'KEY `brand_id` (`brand_id`)');
                },
            ],
            [
                'id' => '2026_12_28_sms_data_bank_type',
                'run' => static function (PDO $pdo, string $prefix): void {
                    // The bank gateways added in Tier 1 declare sender_type 'Bank',
                    // and SMS matching compares the type column against it. The enum
                    // here stopped at Personal/Agent/Merchant, so a bank record
                    // either failed to insert under STRICT_TRANS_TABLES or could
                    // never match. Widen both tables that carry the enum.
                    foreach ([$prefix . 'sms_data', $prefix . 'balance_verification'] as $table) {
                        if (!ppMigrationColumnExists($pdo, $table, 'type')) {
                            continue;
                        }

                        $query = $pdo->prepare(
                            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
                        );
                        $query->execute([':t' => $table, ':c' => 'type']);
                        $current = (string) $query->fetchColumn();

                        if (stripos($current, "'Bank'") !== false) {
                            continue;
                        }

                        $pdo->exec("ALTER TABLE `{$table}` MODIFY `type` enum('Personal','Agent','Merchant','Bank') NOT NULL DEFAULT 'Personal'");
                    }
                },
            ],
            [
                'id' => '2026_12_28_bank_auto_checkout',
                'run' => static function (PDO $pdo, string $prefix): void {
                    // Holds the expected amount for a bank checkout while its SMS
                    // is awaited, so an arriving bank SMS can be matched back to
                    // the order that is still open.
                    $table = $prefix . 'bank_auto_checkout';

                    if (!ppMigrationTableExists($pdo, $table)) {
                        $pdo->exec("CREATE TABLE `{$table}` (
                            `transaction_id` bigint(20) unsigned NOT NULL,
                            `gateway_id` varchar(50) NOT NULL,
                            `expected_amount` decimal(20,8) NOT NULL,
                            `processing_fee` decimal(20,8) NOT NULL,
                            `discount_amount` decimal(20,8) NOT NULL,
                            `expires_at` datetime NOT NULL,
                            PRIMARY KEY (`transaction_id`,`gateway_id`),
                            KEY `gateway_expiry` (`gateway_id`,`expires_at`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                    }
                },
            ],
            [
                'id' => '2026_12_30_device_details',
                'run' => static function (PDO $pdo, string $prefix): void {
                    // Indexed by pp_device.id. Holds the richer hardware/OS details
                    // the companion app sends, kept separate from the basic
                    // model/android_level columns.
                    $table = $prefix . 'device_details';

                    if (!ppMigrationTableExists($pdo, $table)) {
                        $pdo->exec("CREATE TABLE `{$table}` (
                            `device_id` int(11) NOT NULL,
                            `details` text NOT NULL,
                            `updated_at` datetime NOT NULL,
                            PRIMARY KEY (`device_id`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                    }
                },
            ],
            [
                'id' => '2026_12_30_security_requests',
                'run' => static function (PDO $pdo, string $prefix): void {
                    // Idempotency ledger used by the settlement layer (one claim
                    // per provider reference) and by refund/device-token claims.
                    $table = $prefix . 'security_requests';

                    if (!ppMigrationTableExists($pdo, $table)) {
                        $pdo->exec("CREATE TABLE `{$table}` (
                            `scope` varchar(24) CHARACTER SET ascii NOT NULL,
                            `request_key` char(64) CHARACTER SET ascii NOT NULL,
                            `request_hash` char(64) CHARACTER SET ascii NOT NULL,
                            PRIMARY KEY (`scope`,`request_key`)
                        ) ENGINE=InnoDB");
                    }
                },
            ],
            [
                'id' => '2026_12_30_login_session_meta',
                'run' => static function (PDO $pdo, string $prefix): void {
                    // One row per browser_log session. Carries the device hash
                    // that decides whether a browser has been seen before, the
                    // richer OS/IP details, and the pending flag for a session
                    // that has not cleared 2FA yet.
                    $table = $prefix . 'login_session_meta';

                    if (!ppMigrationTableExists($pdo, $table)) {
                        $pdo->exec("CREATE TABLE `{$table}` (
                            `session_id` int(11) NOT NULL,
                            `pending` tinyint(1) NOT NULL DEFAULT 0,
                            `last_seen_at` datetime DEFAULT NULL,
                            `device_hash` char(64) DEFAULT NULL,
                            `os` varchar(20) NOT NULL DEFAULT '',
                            `ip_address` varchar(45) NOT NULL DEFAULT '',
                            PRIMARY KEY (`session_id`),
                            KEY `known_browser` (`device_hash`,`pending`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                    }

                    ppMigrationAddForeignKey(
                        $pdo,
                        $table,
                        'session_id',
                        $prefix . 'browser_log',
                        'id',
                        'ON DELETE CASCADE'
                    );
                },
            ],
            [
                'id' => '2026_12_30_companion_review_devices',
                'run' => static function (PDO $pdo, string $prefix): void {
                    // Links a paired companion device (device row id) to the
                    // brand it was paired for. The pairing code is issued from
                    // a brand context, and the companion API resolves the
                    // brand from here, so a device cannot review another
                    // brand's payments.
                    $table = $prefix . 'companion_review_devices';

                    if (!ppMigrationTableExists($pdo, $table)) {
                        $pdo->exec("CREATE TABLE `{$table}` (
                            `device_row` int(11) NOT NULL,
                            `brand_id` varchar(15) NOT NULL,
                            PRIMARY KEY (`device_row`),
                            KEY `brand_id` (`brand_id`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                    }
                },
            ],
            [
                'id' => '2026_12_30_auth_state',
                'run' => static function (PDO $pdo, string $prefix): void {
                    // Fixed-window attempt counter (and, later, single-use
                    // recovery codes, hence the nullable secret_hash column).
                    $table = $prefix . 'auth_state';

                    if (!ppMigrationTableExists($pdo, $table)) {
                        $pdo->exec("CREATE TABLE `{$table}` (
                            `state_key` char(64) CHARACTER SET ascii NOT NULL,
                            `expires_at` bigint(20) unsigned NOT NULL,
                            `attempts` int(10) unsigned NOT NULL DEFAULT 0,
                            `secret_hash` varchar(255) CHARACTER SET ascii DEFAULT NULL,
                            PRIMARY KEY (`state_key`),
                            KEY `expires_at` (`expires_at`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                    }
                },
            ],
            [
                'id' => '2026_12_30_payment_push_outbox',
                'run' => static function (PDO $pdo, string $prefix): void {
                    // Tables for the payment push outbox: queued alerts, the
                    // registered device tokens, and per-device delivery state.
                    // No triggers: creating one needs SUPER while binary
                    // logging is on, so the event is queued from the
                    // application (ppQueuePaymentPushEvent) instead.
                    require_once __DIR__ . '/pp-payment-push-outbox.php';

                    ppInstallPaymentPushOutbox($pdo, $prefix);
                },
            ],
            [
                'id' => '2026_12_30_collation_align',
                'run' => static function (PDO $pdo, string $prefix): void {
                    // Tables added by the earlier entries inherited the MySQL 8
                    // server default (utf8mb4_0900_ai_ci), while the existing
                    // tables and the connection itself use utf8mb4_general_ci.
                    // Comparing the two raises "Illegal mix of collations", so
                    // a join between a new table and pp_transaction (or a bound
                    // parameter) failed outright.
                    $names = ['admin_audit', 'bank_auto_checkout', 'companion_review_devices', 'device_details',
                        'login_session_meta', 'notification_meta', 'notification_state',
                        'payment_push_deliveries', 'payment_push_events', 'system_logs',
                        'auth_state', 'payment_push_devices', 'security_requests', 'update_logs'];

                    $probe = $pdo->prepare(
                        "SELECT COUNT(*) FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t
                           AND COLLATION_NAME LIKE 'utf8mb4\\_%'
                           AND COLLATION_NAME <> 'utf8mb4_general_ci'"
                    );
                    $defaults = $pdo->prepare(
                        "SELECT COUNT(*) FROM information_schema.TABLES
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t
                           AND TABLE_COLLATION LIKE 'utf8mb4\\_%'
                           AND TABLE_COLLATION <> 'utf8mb4_general_ci'"
                    );

                    foreach ($names as $name) {
                        $table = $prefix . $name;
                        if (!ppMigrationTableExists($pdo, $table)) {
                            continue;
                        }

                        $probe->execute([':t' => $table]);
                        if ((int) $probe->fetchColumn() > 0) {
                            $pdo->exec("ALTER TABLE `{$table}` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
                            continue;
                        }

                        // Only ascii columns left, which compare fine against
                        // utf8mb4. Align the table default so a column added
                        // later does not reintroduce the mismatch.
                        $defaults->execute([':t' => $table]);
                        if ((int) $defaults->fetchColumn() > 0) {
                            $pdo->exec("ALTER TABLE `{$table}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
                        }
                    }
                },
            ],
            [
                'id' => '2026_12_31_transaction_status_expired',
                'run' => static function (PDO $pdo, string $prefix): void {
                    // The settlement layer tests for 'expired' (ppCommitPayment,
                    // ppMarkPaymentPending), so the column must be able to hold it.
                    $table = $prefix . 'transaction';

                    if (!ppMigrationTableExists($pdo, $table)) {
                        return;
                    }

                    $column = $pdo->prepare(
                        'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
                    );
                    $column->execute([':t' => $table, ':c' => 'status']);
                    $type = (string) $column->fetchColumn();

                    if ($type !== '' && stripos($type, "'expired'") === false) {
                        $pdo->exec("ALTER TABLE `{$table}` MODIFY `status` ENUM('completed','pending','refunded','initiated','canceled','expired') NOT NULL DEFAULT 'initiated'");
                    }
                },
            ],
            [
                'id' => '2027_01_01_sms_data_brand_backfill',
                'run' => static function (PDO $pdo, string $prefix): void {
                    // brand_id was added with a '--' default and no backfill, and
                    // the approval evidence lookup is brand-scoped, so a receipt
                    // stamped '--' can never be consumed. Recover the brand from
                    // the device that uploaded it, then from its pairing link.
                    $sms = $prefix . 'sms_data';
                    $device = $prefix . 'device';
                    $link = $prefix . 'companion_review_devices';

                    if (!ppMigrationTableExists($pdo, $sms) || !ppMigrationColumnExists($pdo, $sms, 'brand_id')
                        || !ppMigrationTableExists($pdo, $device) || !ppMigrationColumnExists($pdo, $device, 'brand_id')) {
                        return;
                    }

                    $pdo->exec("UPDATE `{$sms}`
                        SET `brand_id` = (
                            SELECT d.brand_id FROM `{$device}` d
                            WHERE d.device_id = `{$sms}`.device_id AND d.brand_id <> '--' AND d.brand_id <> ''
                            ORDER BY d.id DESC LIMIT 1
                        )
                        WHERE (`brand_id` = '--' OR `brand_id` = '')
                          AND EXISTS (
                            SELECT 1 FROM `{$device}` d2
                            WHERE d2.device_id = `{$sms}`.device_id AND d2.brand_id <> '--' AND d2.brand_id <> ''
                        )");

                    if (!ppMigrationTableExists($pdo, $link)) {
                        return;
                    }

                    $pdo->exec("UPDATE `{$sms}`
                        SET `brand_id` = (
                            SELECT l.brand_id FROM `{$device}` d
                            JOIN `{$link}` l ON l.device_row = d.id
                            WHERE d.device_id = `{$sms}`.device_id AND l.brand_id <> '--' AND l.brand_id <> ''
                            ORDER BY d.id DESC LIMIT 1
                        )
                        WHERE (`brand_id` = '--' OR `brand_id` = '')
                          AND EXISTS (
                            SELECT 1 FROM `{$device}` d2
                            JOIN `{$link}` l2 ON l2.device_row = d2.id
                            WHERE d2.device_id = `{$sms}`.device_id AND l2.brand_id <> '--' AND l2.brand_id <> ''
                        )");
                },
            ],
        ];
    }