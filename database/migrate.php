<?php
declare(strict_types=1);

/**
 * database/migrate.php
 * Centralized Versioned Database Migration Runner for Tour-Sphere / GlobalSCM.
 * Run once on container startup (docker-entrypoint.sh) or manually via CLI:
 *   php database/migrate.php
 *
 * Works across PostgreSQL (Supabase), MySQL/MariaDB, and SQLite.
 */

if (!defined('TOURSPHERE_RUNNING_MIGRATIONS')) {
    define('TOURSPHERE_RUNNING_MIGRATIONS', true);
}

require_once __DIR__ . '/../config/database.php';

if (!$pdo instanceof PDO) {
    fwrite(STDERR, "[MIGRATE] No active PDO connection.\n");
    exit(1);
}

$driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
$isPg = in_array($driver, ['pgsql', 'postgres', 'postgresql'], true);
$isSqlite = ($driver === 'sqlite');

// 1. Ensure base schema exists (explicitly invoke base initializer during migration)
if ($isPg && function_exists('initializePostgresDatabase')) {
    initializePostgresDatabase($pdo);
} elseif ($isSqlite && function_exists('initializeSqliteDatabase')) {
    initializeSqliteDatabase($pdo);
} elseif (function_exists('initializeMysqlDatabase')) {
    initializeMysqlDatabase($pdo);
}

// 2. Ensure schema_migrations tracker table exists
if ($isPg) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(120) PRIMARY KEY,
        description TEXT,
        applied_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
    )");
} elseif ($isSqlite) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        version TEXT PRIMARY KEY,
        description TEXT,
        applied_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
} else {
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(120) PRIMARY KEY,
        description TEXT,
        applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function migrationAddColumn(PDO $pdo, string $table, string $column, string $pgDef, string $otherDef, bool $isPg, bool $isSqlite): void {
    try {
        if ($isPg) {
            $pdo->exec("ALTER TABLE \"{$table}\" ADD COLUMN IF NOT EXISTS \"{$column}\" {$pgDef}");
            return;
        }
        if ($isSqlite) {
            $cols = $pdo->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_COLUMN, 1);
            if (!in_array($column, $cols, true)) {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$otherDef}");
            }
            return;
        }
        $st = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
        $st->execute([$column]);
        if (!$st->fetchColumn()) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$otherDef}");
        }
    } catch (Throwable $e) {
        // Non-fatal if column already exists or table absent
    }
}

$migrations = [
    '2026_12_15_001_notifications_table' => [
        'description' => 'Create notifications table and indexes for in-app alerts and email tracking',
        'up' => static function (PDO $pdo, bool $isPg, bool $isSqlite): void {
            if ($isPg) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
                    id BIGSERIAL PRIMARY KEY,
                    user_id BIGINT NULL,
                    role_target VARCHAR(50) NULL,
                    type VARCHAR(60) NOT NULL DEFAULT 'system',
                    severity VARCHAR(20) NOT NULL DEFAULT 'info',
                    title VARCHAR(255) NOT NULL,
                    message TEXT NOT NULL,
                    link VARCHAR(255) NULL,
                    dedupe_key VARCHAR(160) NULL,
                    is_read BOOLEAN NOT NULL DEFAULT FALSE,
                    email_sent BOOLEAN NOT NULL DEFAULT FALSE,
                    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
                )");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notifications_user_read ON notifications(user_id, is_read)");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notifications_role_read ON notifications(role_target, is_read)");
                $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_notifications_dedupe ON notifications(dedupe_key) WHERE dedupe_key IS NOT NULL");
            } elseif ($isSqlite) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NULL,
                    role_target TEXT NULL,
                    type TEXT NOT NULL DEFAULT 'system',
                    severity TEXT NOT NULL DEFAULT 'info',
                    title TEXT NOT NULL,
                    message TEXT NOT NULL,
                    link TEXT NULL,
                    dedupe_key TEXT UNIQUE NULL,
                    is_read INTEGER NOT NULL DEFAULT 0,
                    email_sent INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP
                )");
            } else {
                $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
                    id BIGINT AUTO_INCREMENT PRIMARY KEY,
                    user_id BIGINT NULL,
                    role_target VARCHAR(50) NULL,
                    type VARCHAR(60) NOT NULL DEFAULT 'system',
                    severity VARCHAR(20) NOT NULL DEFAULT 'info',
                    title VARCHAR(255) NOT NULL,
                    message TEXT NOT NULL,
                    link VARCHAR(255) NULL,
                    dedupe_key VARCHAR(160) UNIQUE NULL,
                    is_read TINYINT(1) NOT NULL DEFAULT 0,
                    email_sent TINYINT(1) NOT NULL DEFAULT 0,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
        },
    ],

    '2026_12_15_002_approval_budget_columns' => [
        'description' => 'Add multi-step approval tiers, super_admin sign-off, and Finance budget linkage columns to POs and PRs',
        'up' => static function (PDO $pdo, bool $isPg, bool $isSqlite): void {
            foreach (['purchase_orders', 'purchase_requisitions'] as $tbl) {
                migrationAddColumn($pdo, $tbl, 'approval_tier', "VARCHAR(40) DEFAULT 'standard'", "VARCHAR(40) DEFAULT 'standard'", $isPg, $isSqlite);
                migrationAddColumn($pdo, $tbl, 'requires_super_admin', $isPg ? 'BOOLEAN DEFAULT FALSE' : 'INTEGER DEFAULT 0', 'INTEGER DEFAULT 0', $isPg, $isSqlite);
                migrationAddColumn($pdo, $tbl, 'super_admin_approved_by', 'BIGINT NULL', 'INTEGER NULL', $isPg, $isSqlite);
                migrationAddColumn($pdo, $tbl, 'super_admin_approved_at', 'TIMESTAMPTZ NULL', 'TEXT NULL', $isPg, $isSqlite);
                migrationAddColumn($pdo, $tbl, 'budget_request_id', 'BIGINT NULL', 'INTEGER NULL', $isPg, $isSqlite);
            }

            // Seed default threshold and mailer settings
            $defaults = [
                ['po_high_value_threshold', '100000', 'procurement', 'PO/PR amount (PHP) requiring Super Admin second-tier sign-off'],
                ['mail_notifications_enabled', 'true', 'notifications', 'Enable automated transactional email alerts'],
            ];
            foreach ($defaults as [$k, $v, $g, $d]) {
                try {
                    $chk = $pdo->prepare("SELECT 1 FROM system_settings WHERE setting_key = ?");
                    $chk->execute([$k]);
                    if (!$chk->fetchColumn()) {
                        $ins = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value, setting_group, description) VALUES (?, ?, ?, ?)");
                        $ins->execute([$k, $v, $g, $d]);
                    }
                } catch (Throwable $e) {}
            }
        },
    ],

    '2026_12_15_003_supplier_portal_extensions' => [
        'description' => 'Add supplier 3-way match upload fields on POs and carrier tracking updates on shipments',
        'up' => static function (PDO $pdo, bool $isPg, bool $isSqlite): void {
            migrationAddColumn($pdo, 'purchase_orders', 'supplier_invoice_file', 'TEXT NULL', 'TEXT NULL', $isPg, $isSqlite);
            migrationAddColumn($pdo, 'purchase_orders', 'supplier_dr_file', 'TEXT NULL', 'TEXT NULL', $isPg, $isSqlite);
            migrationAddColumn($pdo, 'purchase_orders', 'supplier_submitted_at', 'TIMESTAMPTZ NULL', 'TEXT NULL', $isPg, $isSqlite);
            migrationAddColumn($pdo, 'shipments', 'last_supplier_update_at', 'TIMESTAMPTZ NULL', 'TEXT NULL', $isPg, $isSqlite);
            migrationAddColumn($pdo, 'shipments', 'updated_by_supplier_id', 'BIGINT NULL', 'INTEGER NULL', $isPg, $isSqlite);

            if ($isPg) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS vendor_supply_quotes (
                    id BIGSERIAL PRIMARY KEY,
                    product_id BIGINT NULL,
                    requisition_id BIGINT NULL,
                    supplier_id BIGINT NULL,
                    vendor_name VARCHAR(255) NOT NULL,
                    vendor_email VARCHAR(255) NULL,
                    vendor_phone VARCHAR(100) NULL,
                    category VARCHAR(100) NOT NULL,
                    item_name VARCHAR(255) NOT NULL,
                    quoted_price NUMERIC(15, 2) NOT NULL DEFAULT 0.00,
                    available_qty INTEGER NOT NULL DEFAULT 1,
                    lead_time_days INTEGER NOT NULL DEFAULT 3,
                    brand_or_specs VARCHAR(255) NULL,
                    payment_terms VARCHAR(255) NULL,
                    notes TEXT NULL,
                    status VARCHAR(50) DEFAULT 'submitted',
                    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
                )");
            }
        },
    ],

    '2026_12_15_004_sourcing_and_interdept_tables' => [
        'description' => 'Consolidate sourcing, operational supply requests, and corporate requisition schema columns',
        'up' => static function (PDO $pdo, bool $isPg, bool $isSqlite): void {
            migrationAddColumn($pdo, 'bidding_tenders', 'category', "VARCHAR(100) DEFAULT 'vehicle part'", "VARCHAR(100) DEFAULT 'vehicle part'", $isPg, $isSqlite);
            migrationAddColumn($pdo, 'bidding_tenders', 'quantity_needed', 'INTEGER DEFAULT 1', 'INTEGER DEFAULT 1', $isPg, $isSqlite);
            migrationAddColumn($pdo, 'bidding_tenders', 'unit_measure', "VARCHAR(50) DEFAULT 'units'", "VARCHAR(50) DEFAULT 'units'", $isPg, $isSqlite);
            migrationAddColumn($pdo, 'bidding_tenders', 'urgency', "VARCHAR(50) DEFAULT 'normal'", "VARCHAR(50) DEFAULT 'normal'", $isPg, $isSqlite);
            migrationAddColumn($pdo, 'bidding_tenders', 'destination_warehouse_id', 'BIGINT NULL', 'INTEGER NULL', $isPg, $isSqlite);

            if ($isPg) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS operational_supply_requests (
                    id BIGSERIAL PRIMARY KEY,
                    request_code VARCHAR(50) UNIQUE NOT NULL,
                    source_module VARCHAR(50) NOT NULL,
                    category VARCHAR(100) NOT NULL,
                    item_name VARCHAR(255) NOT NULL,
                    quantity_needed INTEGER NOT NULL DEFAULT 1,
                    unit_measure VARCHAR(50) NOT NULL DEFAULT 'units',
                    estimated_cost NUMERIC(15,2) DEFAULT 0.00,
                    destination VARCHAR(255) DEFAULT 'Main Logistics Hub',
                    urgency VARCHAR(50) DEFAULT 'normal',
                    justification TEXT NULL,
                    status VARCHAR(50) DEFAULT 'pending',
                    tender_id BIGINT NULL,
                    requested_by VARCHAR(150) DEFAULT 'Operations Team',
                    created_by BIGINT NULL,
                    is_archived INTEGER NOT NULL DEFAULT 0,
                    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
                )");
                $pdo->exec("CREATE TABLE IF NOT EXISTS corporate_interdepartmental_requests (
                    id BIGSERIAL PRIMARY KEY,
                    request_code VARCHAR(50) UNIQUE NOT NULL,
                    target_module VARCHAR(50) NOT NULL,
                    request_type VARCHAR(100) NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    amount_requested NUMERIC(15,2) DEFAULT 0.00,
                    headcount_requested INTEGER DEFAULT 0,
                    required_date DATE NULL,
                    urgency VARCHAR(50) DEFAULT 'normal',
                    department_unit VARCHAR(150) NOT NULL,
                    justification TEXT NULL,
                    status VARCHAR(50) DEFAULT 'pending',
                    approved_by VARCHAR(150) NULL,
                    approval_notes TEXT NULL,
                    created_by BIGINT NULL,
                    is_archived INTEGER NOT NULL DEFAULT 0,
                    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
                )");
            }
        },
    ],

    '2026_12_15_005_user_sessions_profile' => [
        'description' => 'Ensure user_sessions table exists for profile active session tracking',
        'up' => static function (PDO $pdo, bool $isPg, bool $isSqlite): void {
            if ($isPg) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS user_sessions (
                    id BIGSERIAL PRIMARY KEY,
                    user_id BIGINT NOT NULL,
                    session_id VARCHAR(128) NOT NULL,
                    ip_address VARCHAR(64) NULL,
                    user_agent TEXT NULL,
                    last_activity TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
                    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
                )");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_user_sessions_uid ON user_sessions(user_id)");
            } elseif ($isSqlite) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS user_sessions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    session_id TEXT NOT NULL,
                    ip_address TEXT NULL,
                    user_agent TEXT NULL,
                    last_activity TEXT DEFAULT CURRENT_TIMESTAMP,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP
                )");
            }
        },
    ],

    '2026_12_15_006_iot_telemetry_tables' => [
        'description' => 'Create IoT devices and live telemetry tables for cold-chain sensors, GPS trackers, and RFID gates',
        'up' => static function (PDO $pdo, bool $isPg, bool $isSqlite): void {
            if ($isPg) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS iot_devices (
                    id BIGSERIAL PRIMARY KEY,
                    device_uid VARCHAR(80) UNIQUE NOT NULL,
                    device_name VARCHAR(180) NOT NULL,
                    device_type VARCHAR(50) NOT NULL DEFAULT 'temperature_sensor',
                    warehouse_id BIGINT NULL,
                    zone_id BIGINT NULL,
                    shipment_id BIGINT NULL,
                    location_label VARCHAR(180) NULL,
                    min_threshold NUMERIC(10,2) NULL,
                    max_threshold NUMERIC(10,2) NULL,
                    status VARCHAR(30) NOT NULL DEFAULT 'online',
                    battery_pct INTEGER DEFAULT 100,
                    firmware_version VARCHAR(40) DEFAULT 'v2.1.0',
                    last_reading_value NUMERIC(12,2) NULL,
                    last_reading_unit VARCHAR(20) DEFAULT '°C',
                    last_humidity NUMERIC(6,2) NULL,
                    last_latitude NUMERIC(10,6) NULL,
                    last_longitude NUMERIC(10,6) NULL,
                    last_seen_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
                    is_archived BOOLEAN NOT NULL DEFAULT FALSE,
                    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
                )");
                $pdo->exec("CREATE TABLE IF NOT EXISTS iot_telemetry_logs (
                    id BIGSERIAL PRIMARY KEY,
                    device_id BIGINT NOT NULL,
                    device_uid VARCHAR(80) NOT NULL,
                    metric_type VARCHAR(40) NOT NULL DEFAULT 'temperature',
                    reading_value NUMERIC(12,2) NULL,
                    reading_unit VARCHAR(20) NULL,
                    humidity_pct NUMERIC(6,2) NULL,
                    latitude NUMERIC(10,6) NULL,
                    longitude NUMERIC(10,6) NULL,
                    speed_kmh NUMERIC(8,2) NULL,
                    rfid_tag VARCHAR(120) NULL,
                    battery_pct INTEGER NULL,
                    is_alert BOOLEAN NOT NULL DEFAULT FALSE,
                    alert_message TEXT NULL,
                    raw_payload TEXT NULL,
                    recorded_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
                )");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_iot_logs_device_time ON iot_telemetry_logs(device_id, recorded_at DESC)");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_iot_logs_alert ON iot_telemetry_logs(is_alert, recorded_at DESC)");
            } elseif ($isSqlite) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS iot_devices (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    device_uid TEXT UNIQUE NOT NULL,
                    device_name TEXT NOT NULL,
                    device_type TEXT NOT NULL DEFAULT 'temperature_sensor',
                    warehouse_id INTEGER NULL,
                    zone_id INTEGER NULL,
                    shipment_id INTEGER NULL,
                    location_label TEXT NULL,
                    min_threshold REAL NULL,
                    max_threshold REAL NULL,
                    status TEXT NOT NULL DEFAULT 'online',
                    battery_pct INTEGER DEFAULT 100,
                    firmware_version TEXT DEFAULT 'v2.1.0',
                    last_reading_value REAL NULL,
                    last_reading_unit TEXT DEFAULT '°C',
                    last_humidity REAL NULL,
                    last_latitude REAL NULL,
                    last_longitude REAL NULL,
                    last_seen_at TEXT DEFAULT CURRENT_TIMESTAMP,
                    is_archived INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP
                )");
                $pdo->exec("CREATE TABLE IF NOT EXISTS iot_telemetry_logs (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    device_id INTEGER NOT NULL,
                    device_uid TEXT NOT NULL,
                    metric_type TEXT NOT NULL DEFAULT 'temperature',
                    reading_value REAL NULL,
                    reading_unit TEXT NULL,
                    humidity_pct REAL NULL,
                    latitude REAL NULL,
                    longitude REAL NULL,
                    speed_kmh REAL NULL,
                    rfid_tag TEXT NULL,
                    battery_pct INTEGER NULL,
                    is_alert INTEGER NOT NULL DEFAULT 0,
                    alert_message TEXT NULL,
                    raw_payload TEXT NULL,
                    recorded_at TEXT DEFAULT CURRENT_TIMESTAMP
                )");
            } else {
                $pdo->exec("CREATE TABLE IF NOT EXISTS iot_devices (
                    id BIGINT AUTO_INCREMENT PRIMARY KEY,
                    device_uid VARCHAR(80) UNIQUE NOT NULL,
                    device_name VARCHAR(180) NOT NULL,
                    device_type VARCHAR(50) NOT NULL DEFAULT 'temperature_sensor',
                    warehouse_id BIGINT NULL,
                    zone_id BIGINT NULL,
                    shipment_id BIGINT NULL,
                    location_label VARCHAR(180) NULL,
                    min_threshold DECIMAL(10,2) NULL,
                    max_threshold DECIMAL(10,2) NULL,
                    status VARCHAR(30) NOT NULL DEFAULT 'online',
                    battery_pct INT DEFAULT 100,
                    firmware_version VARCHAR(40) DEFAULT 'v2.1.0',
                    last_reading_value DECIMAL(12,2) NULL,
                    last_reading_unit VARCHAR(20) DEFAULT '°C',
                    last_humidity DECIMAL(6,2) NULL,
                    last_latitude DECIMAL(10,6) NULL,
                    last_longitude DECIMAL(10,6) NULL,
                    last_seen_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    is_archived TINYINT(1) NOT NULL DEFAULT 0,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                $pdo->exec("CREATE TABLE IF NOT EXISTS iot_telemetry_logs (
                    id BIGINT AUTO_INCREMENT PRIMARY KEY,
                    device_id BIGINT NOT NULL,
                    device_uid VARCHAR(80) NOT NULL,
                    metric_type VARCHAR(40) NOT NULL DEFAULT 'temperature',
                    reading_value DECIMAL(12,2) NULL,
                    reading_unit VARCHAR(20) NULL,
                    humidity_pct DECIMAL(6,2) NULL,
                    latitude DECIMAL(10,6) NULL,
                    longitude DECIMAL(10,6) NULL,
                    speed_kmh DECIMAL(8,2) NULL,
                    rfid_tag VARCHAR(120) NULL,
                    battery_pct INT NULL,
                    is_alert TINYINT(1) NOT NULL DEFAULT 0,
                    alert_message TEXT NULL,
                    raw_payload TEXT NULL,
                    recorded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }

            try {
                $chk = $pdo->prepare("SELECT 1 FROM system_settings WHERE setting_key = 'iot_ingest_api_key'");
                $chk->execute();
                if (!$chk->fetchColumn()) {
                    $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value, setting_group, description) VALUES ('iot_ingest_api_key', 'ts-iot-live-2026-key', 'iot', 'X-API-Key header token for IoT hardware sensors (ESP32, GPS, RFID)')")->execute();
                }
            } catch (Throwable $e) {}
        },
    ],
];

$appliedCount = 0;
$skippedCount = 0;

foreach ($migrations as $version => $def) {
    $chk = $pdo->prepare("SELECT 1 FROM schema_migrations WHERE version = ?");
    $chk->execute([$version]);
    if ($chk->fetchColumn()) {
        $skippedCount++;
        continue;
    }

    try {
        $def['up']($pdo, $isPg, $isSqlite);
        $ins = $pdo->prepare("INSERT INTO schema_migrations (version, description) VALUES (?, ?)");
        $ins->execute([$version, $def['description']]);
        $appliedCount++;
        echo "[APPLIED] {$version}: {$def['description']}\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "[FAILED] {$version}: " . $e->getMessage() . "\n");
        exit(1);
    }
}

// Write a fast runtime marker so web requests skip per-request DDL round-trips
$markerDir = __DIR__ . '/../storage/framework';
if (!is_dir($markerDir)) {
    @mkdir($markerDir, 0775, true);
}
@file_put_contents($markerDir . '/migrations.applied', date('c') . " ({$driver})\n");

echo "[MIGRATE DONE] Applied: {$appliedCount}, Already up-to-date: {$skippedCount} (Driver: {$driver})\n";
