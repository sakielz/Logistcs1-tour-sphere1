<?php
declare(strict_types=1);

/**
 * tests/run_erp_tests.php
 * Automated Smoke & Regression Test Suite for Tour-Sphere / GlobalSCM ERP.
 * Run via CLI: php tests/run_erp_tests.php
 */

$root = dirname(__DIR__);
$passed = 0;
$failed = 0;

function tsAssert(bool $condition, string $label): void {
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

echo "==============================================================\n";
echo "Tour-Sphere ERP — Automated Smoke & Regression Test Suite\n";
echo "==============================================================\n\n";

// ---------------------------------------------------------------------------
// 1. PHP SYNTAX CHECK ON CORE & NEW ERP FILES
// ---------------------------------------------------------------------------
echo "[1/7] PHP Syntax & Lint Check\n";
$filesToLint = [
    'config/database.php',
    'database/migrate.php',
    'forgot-password.php',
    'includes/auth.php',
    'includes/function.php',
    'includes/barcode.php',
    'includes/mailer.php',
    'includes/notifications.php',
    'includes/approval_policy.php',
    'includes/qr_scanner_modal.php',
    'includes/iot.php',
    'api/notifications.php',
    'api/global-search.php',
    'api/unified-export.php',
    'api/qr-lookup.php',
    'api/iot-telemetry.php',
    'api/barcode.php',
    'admin/profile.php',
    'admin/iot-monitor.php',
    'admin/vendor-portal.php',
    'admin/inventory.php',
    'admin/stock-movements.php',
    'admin/purchase-orders.php',
    'admin/requisitions.php',
    'admin/documents.php',
    'admin/logs.php',
    'admin/reports.php',
    'admin/admin-sourcing.php',
    'admin/partials/sidebar.php',
    'admin/partials/global_topbar.php',
    'admin/partials/headbar_actions.php',
];

$lintFails = 0;
foreach ($filesToLint as $rel) {
    $full = $root . '/' . $rel;
    if (!is_file($full)) {
        tsAssert(false, "File exists: {$rel}");
        $lintFails++;
        continue;
    }
    $out = [];
    $code = 0;
    exec('php -l ' . escapeshellarg($full) . ' 2>&1', $out, $code);
    if ($code !== 0) {
        tsAssert(false, "Lint {$rel}: " . implode(' | ', $out));
        $lintFails++;
    }
}
tsAssert($lintFails === 0, 'All ' . count($filesToLint) . ' core & new ERP PHP files pass syntax check');

// Prevent session_start warnings in CLI tests
if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}

require_once $root . '/includes/auth.php';
require_once $root . '/includes/barcode.php';
require_once $root . '/includes/mailer.php';
require_once $root . '/includes/notifications.php';
require_once $root . '/includes/approval_policy.php';
require_once $root . '/includes/iot.php';

// ---------------------------------------------------------------------------
// 2. RBAC & PAGE ACCESS MATRIX TESTS
// ---------------------------------------------------------------------------
echo "\n[2/7] RBAC & Page Access Matrix\n";
tsAssert(roleCanAccessPage('users.php', 'admin') === true, 'admin can access users.php');
tsAssert(roleCanAccessPage('users.php', 'super_admin') === true, 'super_admin can access users.php');
tsAssert(roleCanAccessPage('users.php', 'inventory_clerk') === false, 'inventory_clerk blocked from users.php');
tsAssert(roleCanAccessPage('inventory.php', 'inventory_clerk') === true, 'inventory_clerk can access inventory.php');
tsAssert(roleCanAccessPage('purchase-orders.php', 'procurement_officer') === true, 'procurement_officer can access purchase-orders.php');
tsAssert(roleCanAccessPage('vendor-portal.php', 'supplier') === true, 'supplier can access vendor-portal.php');
tsAssert(roleCanAccessPage('warehouses.php', 'supplier') === false, 'supplier blocked from warehouses.php');
tsAssert(roleCanAccessPage('profile.php', 'supplier') === true, 'all roles (incl. supplier) can access profile.php');
tsAssert(roleCanAccessPage('profile.php', 'inventory_clerk') === true, 'inventory_clerk can access profile.php');
tsAssert(roleCanAccessPage('security.php', 'employer') === true, 'employer can access security.php');

// ---------------------------------------------------------------------------
// 3. BARCODE NORMALIZATION & CORRUPTION REPAIR TESTS
// ---------------------------------------------------------------------------
echo "\n[3/7] Barcode & QR Integrity\n";
$badHtml = 'PGRpdiBzdHlsZT0iZm9udC1mYW1pbHk6IG1vbm9zcGFjZSI+PC9kaXY+';
tsAssert(isCorruptedBarcodeCode($badHtml) === true, 'Detects base64 HTML blob as corrupted barcode');
tsAssert(isCorruptedBarcodeCode('iVBORw0KGgoAAAANSUhEUgAA') === true, 'Detects base64 PNG blob as corrupted barcode');
tsAssert(isCorruptedBarcodeCode('BAR-SKU-00002') === false, 'Recognizes clean BAR-SKU-00002 as valid');
tsAssert(normalizeProductBarcodeCode($badHtml, 'SKU-00002', 2) === 'BAR-SKU-00002', 'Repairs corrupted barcode to BAR-SKU-00002');
tsAssert(normalizeProductBarcodeCode('BARPRO - 001', 'PRO - 001', 1) === 'BARPRO - 001', 'Preserves existing valid barcode BARPRO - 001');

// ---------------------------------------------------------------------------
// 4. ISOLATED IN-MEMORY SQLITE FOR FIFO, APPROVALS, BUDGETS & NOTIFICATIONS
// ---------------------------------------------------------------------------
$memPdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$memPdo->exec("CREATE TABLE system_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)");
$memPdo->exec("INSERT INTO system_settings VALUES ('po_high_value_threshold', '100000')");

$memPdo->exec("CREATE TABLE corporate_interdepartmental_requests (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    request_code TEXT,
    target_module TEXT,
    title TEXT,
    amount_requested REAL,
    status TEXT,
    is_archived INTEGER DEFAULT 0
)");
$memPdo->exec("INSERT INTO corporate_interdepartmental_requests (request_code, target_module, title, amount_requested, status, is_archived)
    VALUES ('CRQ-FIN-TEST-01', 'finance', 'Q4 Fleet Budget', 200000.00, 'approved', 0)");

$memPdo->exec("CREATE TABLE purchase_orders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    po_number TEXT,
    total_amount REAL,
    status TEXT,
    budget_request_id INTEGER,
    is_archived INTEGER DEFAULT 0
)");
$memPdo->exec("INSERT INTO purchase_orders (po_number, total_amount, status, budget_request_id, is_archived)
    VALUES ('PO-TEST-1', 120000.00, 'approved', 1, 0)");

$memPdo->exec("CREATE TABLE warehouse_inventory (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    product_id INTEGER,
    warehouse_id INTEGER,
    quantity INTEGER
)");
$memPdo->exec("INSERT INTO warehouse_inventory (product_id, warehouse_id, quantity) VALUES (10, 1, 30)");

$memPdo->exec("CREATE TABLE inventory_batches (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    receipt_number TEXT,
    po_id INTEGER,
    po_item_id INTEGER,
    origin_batch_id INTEGER,
    product_id INTEGER,
    supplier_id INTEGER,
    warehouse_id INTEGER,
    batch_number TEXT,
    received_quantity INTEGER,
    available_quantity INTEGER,
    expiry_date TEXT,
    brand_snapshot TEXT,
    quality_status TEXT,
    quality_notes TEXT,
    received_by INTEGER,
    received_at TEXT
)");
$memPdo->exec("INSERT INTO inventory_batches (receipt_number, po_id, po_item_id, product_id, warehouse_id, batch_number, received_quantity, available_quantity, expiry_date, quality_status, received_at)
    VALUES
    ('RCP-1', 1, 1, 10, 1, 'B-OLD', 10, 10, '2026-12-20', 'accepted', '2026-11-01 10:00:00'),
    ('RCP-2', 1, 1, 10, 1, 'B-NEW', 20, 20, '2027-06-01', 'accepted', '2026-12-01 10:00:00'),
    ('RCP-3', 1, 1, 10, 1, 'B-EXP', 50, 50, '2020-01-01', 'accepted', '2020-01-01 10:00:00')");

// ---------------------------------------------------------------------------
// 5. FIFO BATCH CONSUMPTION & TRANSFER MATH
// ---------------------------------------------------------------------------
echo "\n[4/7] FIFO Inventory Batch Consumption & Transfer\n";
validateAndConsumeInventoryBatches($memPdo, 10, 1, 15);
$oldRem = (int)$memPdo->query("SELECT available_quantity FROM inventory_batches WHERE batch_number = 'B-OLD'")->fetchColumn();
$newRem = (int)$memPdo->query("SELECT available_quantity FROM inventory_batches WHERE batch_number = 'B-NEW'")->fetchColumn();
$expRem = (int)$memPdo->query("SELECT available_quantity FROM inventory_batches WHERE batch_number = 'B-EXP'")->fetchColumn();
tsAssert($oldRem === 0 && $newRem === 15, "FIFO consumes 15 units across oldest valid batches (B-OLD={$oldRem}, B-NEW={$newRem})");
tsAssert($expRem === 50, "FIFO skips expired batch B-EXP (remaining={$expRem})");

// ---------------------------------------------------------------------------
// 6. MULTI-STEP APPROVAL ROUTING & BUDGET ENFORCEMENT
// ---------------------------------------------------------------------------
echo "\n[5/7] Multi-Step Approval Routing & Finance Budget Enforcement\n";
$stdProc = evaluateApprovalAuthority($memPdo, 50000.00, 'procurement_officer');
tsAssert($stdProc['allowed'] === true && $stdProc['tier'] === 'standard', 'Procurement officer can approve standard PO (<= PHP 100,000)');

$hiProc = evaluateApprovalAuthority($memPdo, 150000.00, 'procurement_officer');
tsAssert($hiProc['allowed'] === false && $hiProc['requires_super_admin'] === true, 'Procurement officer blocked from approving high-value PO (> PHP 100,000)');

$hiAdmin = evaluateApprovalAuthority($memPdo, 150000.00, 'admin');
tsAssert($hiAdmin['allowed'] === false && $hiAdmin['requires_super_admin'] === true, 'Standard admin blocked from approving high-value PO (> PHP 100,000)');

$hiSuper = evaluateApprovalAuthority($memPdo, 150000.00, 'super_admin');
tsAssert($hiSuper['allowed'] === true && $hiSuper['tier'] === 'executive_super_admin', 'Super Admin clears executive high-value PO (> PHP 100,000)');

$okBudget = validateFinanceBudgetLimit($memPdo, 1, 75000.00);
tsAssert($okBudget['valid'] === true && $okBudget['remaining'] === 5000.00, 'Allows PO within remaining PHP 80,000 Finance budget');

$overBudget = validateFinanceBudgetLimit($memPdo, 1, 95000.00);
tsAssert($overBudget['valid'] === false, 'Blocks PO exceeding remaining PHP 80,000 Finance budget');

// ---------------------------------------------------------------------------
// 7. MAILER, NOTIFICATIONS & PAGINATION BAR
// ---------------------------------------------------------------------------
echo "\n[6/7] Mailer Fallback, Notifications Deduplication & Pagination UI\n";
putenv('MAIL_MAILER=log');
$mailRes = sendTransactionalEmail('qa-test@toursphere.com', 'ERP Regression Test', '<p>Test body</p>');
tsAssert(!empty($mailRes['sent']) && $mailRes['driver'] === 'log', 'Mailer logs cleanly when MAIL_MAILER=log');

$n1 = createNotification($memPdo, 'Low Stock Test', 'SKU-00006 low', 'stock_alert', 'danger', 'inventory.php', null, 'admin', 'dedupe-key-1', false);
$n2 = createNotification($memPdo, 'Low Stock Test', 'Duplicate', 'stock_alert', 'danger', 'inventory.php', null, 'admin', 'dedupe-key-1', false);
tsAssert($n1 === true && $n2 === false, 'Notification deduplication prevents duplicate alerts');
tsAssert(getUnreadNotificationsCount($memPdo, 1, 'admin') === 1, 'Unread notification count reports 1');

$pagHtml = renderPaginationBar(120, 2, 25);
tsAssert(str_contains($pagHtml, '26&ndash;50') && str_contains($pagHtml, 'Page 2 of 5'), 'renderPaginationBar renders accurate range and page count');

// ---------------------------------------------------------------------------
// 8. HTML / DEPLOYMENT SANITY CHECKS
// ---------------------------------------------------------------------------
echo "\n[7/7] HTML & Docker Hygiene Checks\n";
$sbContent = file_get_contents($root . '/admin/partials/sidebar.php');
tsAssert(preg_match('/archive\.php.*?<\/a>.*?settings\.php/s', $sbContent) === 1, 'sidebar.php properly closes archive.php <a> tag before settings.php');
tsAssert(str_contains($sbContent, 'profile.php') && str_contains($sbContent, 'global_topbar.php'), 'sidebar.php links profile.php and includes global_topbar.php');

$epContent = file_get_contents($root . '/docker-entrypoint.sh');
tsAssert(str_contains($epContent, 'database/migrate.php') && !str_contains($epContent, 'php artisan'), 'docker-entrypoint.sh runs database/migrate.php instead of unused Laravel artisan');

$diLines = array_map('trim', file($root . '/.dockerignore', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
tsAssert(!in_array('app', $diLines, true), '.dockerignore keeps app/ (required for app/Services/TotpService.php)');
tsAssert(is_file($root . '/app/Services/TotpService.php'), 'app/Services/TotpService.php exists for login.php and security.php');

// ---------------------------------------------------------------------------
// 9. IOT TELEMETRY INGESTION & THRESHOLD BREACH ALERT TESTS
// ---------------------------------------------------------------------------
echo "\n[8/8] IoT Telemetry Ingestion, Zone Sync & Breach Alerts\n";
tsAssert(roleCanAccessPage('iot-monitor.php', 'warehouse_manager') === true, 'warehouse_manager can access iot-monitor.php');
tsAssert(roleCanAccessPage('iot-monitor.php', 'supplier') === false, 'supplier blocked from iot-monitor.php');

$memPdo->exec("CREATE TABLE warehouse_zones (id INTEGER PRIMARY KEY, temperature REAL)");
$memPdo->exec("INSERT INTO warehouse_zones VALUES (1, 4.0)");
$memPdo->exec("CREATE TABLE iot_devices (
    id INTEGER PRIMARY KEY AUTOINCREMENT, device_uid TEXT UNIQUE, device_name TEXT,
    device_type TEXT, warehouse_id INTEGER, zone_id INTEGER, shipment_id INTEGER,
    location_label TEXT, min_threshold REAL, max_threshold REAL, status TEXT,
    battery_pct INTEGER, last_reading_value REAL, last_reading_unit TEXT,
    last_humidity REAL, last_latitude REAL, last_longitude REAL,
    last_seen_at TEXT, is_archived INTEGER DEFAULT 0
)");
$memPdo->exec("CREATE TABLE iot_telemetry_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT, device_id INTEGER, device_uid TEXT,
    metric_type TEXT, reading_value REAL, reading_unit TEXT, humidity_pct REAL,
    latitude REAL, longitude REAL, speed_kmh REAL, rfid_tag TEXT, battery_pct INTEGER,
    is_alert INTEGER DEFAULT 0, alert_message TEXT, raw_payload TEXT, recorded_at TEXT
)");
$memPdo->exec("INSERT INTO iot_devices (device_uid, device_name, device_type, zone_id, min_threshold, max_threshold, status, battery_pct, last_reading_unit, is_archived)
    VALUES ('ESP32-TEST-01', 'Test Cold Vault', 'temperature_sensor', 1, 2.0, 8.0, 'online', 95, '°C', 0)");

$okRead = iotIngestReading($memPdo, ['device_uid' => 'ESP32-TEST-01', 'temperature' => 5.2, 'humidity_pct' => 60.0, 'battery_pct' => 94]);
tsAssert($okRead['is_alert'] === false && $okRead['status'] === 'online', 'Normal cold-chain reading stays online without alert');
$syncedTemp = (float)$memPdo->query("SELECT temperature FROM warehouse_zones WHERE id = 1")->fetchColumn();
tsAssert(abs($syncedTemp - 5.2) < 0.01, "IoT reading auto-syncs warehouse_zones.temperature to 5.2 (got {$syncedTemp})");

$breachRead = iotIngestReading($memPdo, ['device_uid' => 'ESP32-TEST-01', 'temperature' => 11.8, 'humidity_pct' => 70.0, 'battery_pct' => 92]);
tsAssert($breachRead['is_alert'] === true && $breachRead['status'] === 'warning', 'Temp > 8.0°C triggers IoT breach alert and warning status');
tsAssert(getUnreadNotificationsCount($memPdo, 1, 'admin') >= 2, 'IoT breach creates in-app notification for admin');

echo "\n==============================================================\n";
echo "TEST SUMMARY: {$passed} passed, {$failed} failed\n";
echo "==============================================================\n";
exit($failed === 0 ? 0 : 1);
