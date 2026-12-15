<?php
declare(strict_types=1);

// admin/iot-monitor.php
// Live IoT Telemetry, Cold-Chain Sensor Monitoring, Fleet GPS Map & RFID Gate Dashboard

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/iot.php';

requireAuth(['admin', 'super_admin', 'warehouse_manager', 'procurement_officer']);

if (!defined('COLOR_PRIMARY')) define('COLOR_PRIMARY', '#2F80ED');
if (!defined('COLOR_SECONDARY')) define('COLOR_SECONDARY', '#56CCF2');
if (!defined('COLOR_ACCENT')) define('COLOR_ACCENT', '#27AE60');
if (!defined('COLOR_BG')) define('COLOR_BG', '#F8FAFC');
if (!defined('COLOR_CARD')) define('COLOR_CARD', '#FFFFFF');
if (!defined('COLOR_TEXT')) define('COLOR_TEXT', '#1F2937');
if (!defined('COLOR_SECONDARY_TEXT')) define('COLOR_SECONDARY_TEXT', '#6B7280');
if (!defined('COLOR_BORDER')) define('COLOR_BORDER', '#EEF2F7');

$theme = getTheme();
$isPg = iotIsPg($pdo);
$notArch = $isPg ? 'is_archived = FALSE' : 'is_archived = 0';
$error = '';
$success = '';

// Handle Device Registration / Manual Reading / Archive
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $iotAction = $_POST['iot_action'] ?? '';
    try {
        if ($iotAction === 'register_device') {
            $uid = strtoupper(trim((string)($_POST['device_uid'] ?? '')));
            $name = trim((string)($_POST['device_name'] ?? ''));
            $type = trim((string)($_POST['device_type'] ?? 'temperature_sensor'));
            $whId = !empty($_POST['warehouse_id']) ? (int)$_POST['warehouse_id'] : null;
            $zoneId = !empty($_POST['zone_id']) ? (int)$_POST['zone_id'] : null;
            $shipId = !empty($_POST['shipment_id']) ? (int)$_POST['shipment_id'] : null;
            $loc = trim((string)($_POST['location_label'] ?? ''));
            $minT = $_POST['min_threshold'] !== '' ? (float)$_POST['min_threshold'] : null;
            $maxT = $_POST['max_threshold'] !== '' ? (float)$_POST['max_threshold'] : null;
            $unit = trim((string)($_POST['reading_unit'] ?? ($type === 'gps_tracker' ? 'km/h' : ($type === 'hazmat_sensor' ? 'ppm' : ($type === 'smart_scale' ? 'kg' : '°C')))));
            $lat = $_POST['latitude'] !== '' ? (float)$_POST['latitude'] : 14.5995;
            $lng = $_POST['longitude'] !== '' ? (float)$_POST['longitude'] : 120.9842;

            if ($uid === '' || $name === '') {
                throw new RuntimeException('Device UID and Device Name are required.');
            }
            $falseSql = $isPg ? 'FALSE' : '0';
            $pdo->prepare("
                INSERT INTO iot_devices (
                    device_uid, device_name, device_type, warehouse_id, zone_id, shipment_id,
                    location_label, min_threshold, max_threshold, status, battery_pct,
                    last_reading_unit, last_latitude, last_longitude, is_archived
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'online', 100, ?, ?, ?, {$falseSql})
            ")->execute([$uid, $name, $type, $whId, $zoneId, $shipId, $loc, $minT, $maxT, $unit, $lat, $lng]);

            logAudit($_SESSION['user_id'] ?? 1, 'register_iot_device', 'iot', "Registered IoT device {$uid} ({$name})");
            $_SESSION['success'] = "IoT device <strong>" . htmlspecialchars($name) . "</strong> ({$uid}) registered successfully!";
            header('Location: iot-monitor.php');
            exit();
        } elseif ($iotAction === 'push_manual_reading') {
            $res = iotIngestReading($pdo, [
                'device_uid' => $_POST['device_uid'] ?? '',
                'reading_value' => $_POST['reading_value'] ?? '',
                'humidity_pct' => $_POST['humidity_pct'] ?? '',
                'battery_pct' => $_POST['battery_pct'] ?? '',
                'rfid_tag' => $_POST['rfid_tag'] ?? '',
            ]);
            $_SESSION['success'] = "Telemetry ingested for <strong>" . htmlspecialchars((string)$res['device_uid']) . "</strong>: " . ($res['reading_value'] ?? 'OK') . ($res['reading_unit'] ?? '') . ($res['is_alert'] ? ' — ALERT TRIGGERED!' : '');
            header('Location: iot-monitor.php');
            exit();
        } elseif ($iotAction === 'archive_device') {
            $did = (int)($_POST['device_id'] ?? 0);
            $trueSql = $isPg ? 'TRUE' : '1';
            $pdo->prepare("UPDATE iot_devices SET is_archived = {$trueSql} WHERE id = ?")->execute([$did]);
            $_SESSION['success'] = 'IoT device archived.';
            header('Location: iot-monitor.php');
            exit();
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$warehouses = $pdo->query("SELECT id, warehouse_code, name FROM warehouses WHERE {$notArch} ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$zones = $pdo->query("SELECT id, warehouse_id, zone_code, zone_name FROM warehouse_zones ORDER BY zone_name")->fetchAll(PDO::FETCH_ASSOC);
$shipments = $pdo->query("SELECT id, shipment_id, carrier FROM shipments WHERE {$notArch} ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
$iotApiKey = iotGetApiKey($pdo);

// Initial server-rendered devices count & snapshot
$devices = $pdo->query("
    SELECT d.*, w.name AS warehouse_name, wz.zone_name, s.shipment_id AS shipment_code
    FROM iot_devices d
    LEFT JOIN warehouses w ON w.id = d.warehouse_id
    LEFT JOIN warehouse_zones wz ON wz.id = d.zone_id
    LEFT JOIN shipments s ON s.id = d.shipment_id
    WHERE d.{$notArch}
    ORDER BY CASE WHEN d.status = 'warning' THEN 0 ELSE 1 END, d.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$recentLogs = $pdo->query("
    SELECT l.*, d.device_name, d.device_type, d.location_label
    FROM iot_telemetry_logs l
    LEFT JOIN iot_devices d ON d.id = l.device_id
    ORDER BY l.id DESC
    LIMIT 25
")->fetchAll(PDO::FETCH_ASSOC);

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$apiEndpointUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/api/iot-telemetry.php';
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?php echo htmlspecialchars($theme); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>IoT Sensor &amp; GPS Telemetry - Tour-Sphere</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <style>
        :root {
            --primary: <?php echo COLOR_PRIMARY; ?>;
            --secondary: <?php echo COLOR_SECONDARY; ?>;
            --accent: <?php echo COLOR_ACCENT; ?>;
            --bg: <?php echo COLOR_BG; ?>;
            --card: <?php echo COLOR_CARD; ?>;
            --text: <?php echo COLOR_TEXT; ?>;
            --secondary-text: <?php echo COLOR_SECONDARY_TEXT; ?>;
            --border: <?php echo COLOR_BORDER; ?>;
        }
        [data-theme="dark"] {
            --bg: #0F172A; --card: #1E293B; --text: #F8FAFC; --secondary-text: #94A3B8; --border: #334155;
        }
        .main-content { margin-left: 260px; flex: 1; padding: 24px 28px; min-width: 0; }
        @media (max-width: 960px) { .main-content { margin-left: 0; padding: 16px; } }
        .top-bar { display: flex; justify-content: space-between; align-items: center; gap: 14px; margin-bottom: 20px; flex-wrap: wrap; }
        .page-title h1 { margin: 0; font-size: 24px; font-weight: 700; display: flex; align-items: center; gap: 10px; }
        .page-title p { margin: 4px 0 0; font-size: 13px; color: var(--secondary-text); }
        .top-actions { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
        .btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 9px; font-size: 12.5px; font-weight: 600; cursor: pointer; text-decoration: none; border: 1px solid transparent; font-family: inherit; }
        .btn-primary { background: var(--primary); color: #fff; }
        .btn-success { background: #10B981; color: #fff; }
        .btn-danger { background: #EF4444; color: #fff; }
        .btn-outline { background: var(--card); border-color: var(--border); color: var(--text); }
        .btn-sm { padding: 5px 10px; font-size: 11.5px; }
        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px; margin-bottom: 20px; }
        .kpi-card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 16px; }
        .kpi-label { font-size: 11.5px; color: var(--secondary-text); text-transform: uppercase; letter-spacing: 0.4px; }
        .kpi-val { font-size: 24px; font-weight: 700; margin-top: 4px; }
        .viz-grid { display: grid; grid-template-columns: 1.15fr 1fr; gap: 18px; margin-bottom: 20px; }
        @media (max-width: 1100px) { .viz-grid { grid-template-columns: 1fr; } }
        .card { background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 18px; margin-bottom: 20px; }
        .card-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; flex-wrap: wrap; gap: 8px; }
        .card-head h2 { margin: 0; font-size: 15.5px; font-weight: 600; display: flex; align-items: center; gap: 8px; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
        th, td { padding: 10px 12px; border-bottom: 1px solid var(--border); text-align: left; vertical-align: middle; }
        th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; color: var(--secondary-text); }
        .pill { display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border-radius: 999px; font-size: 11px; font-weight: 600; }
        .pill-online { background: #D1FAE5; color: #065F46; }
        .pill-warning { background: #FEE2E2; color: #B91C1C; }
        .pill-type { background: rgba(47,128,237,0.12); color: var(--primary); }
        .pulse-dot { width: 8px; height: 8px; border-radius: 50%; background: #10B981; display: inline-block; animation: pulse 1.8s infinite; }
        @keyframes pulse { 0%,100% { opacity: 1; } 50% { opacity: 0.3; } }
        .modal-overlay { position: fixed; inset: 0; background: rgba(0,0,0,0.55); display: none; align-items: center; justify-content: center; z-index: 1200; padding: 16px; }
        .modal { background: var(--card); border-radius: 14px; padding: 22px; max-width: 560px; width: 100%; max-height: 90vh; overflow-y: auto; }
        .form-group { margin-bottom: 12px; }
        .form-group label { display: block; font-size: 12px; font-weight: 600; margin-bottom: 5px; }
        .form-group input, .form-group select { width: 100%; padding: 9px 11px; border: 1.5px solid var(--border); border-radius: 8px; background: var(--bg); color: var(--text); font-family: inherit; font-size: 13px; box-sizing: border-box; }
        .alert { padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-size: 13px; }
        .alert-success { background: #D1FAE5; color: #065F46; }
        .alert-error { background: #FEE2E2; color: #991B1B; }
        #iotGpsMap { width: 100%; height: 290px; border-radius: 10px; border: 1px solid var(--border); z-index: 1; }
    </style>
</head>
<body>
    <div class="admin-layout">
        <?php include __DIR__ . '/partials/sidebar.php'; ?>
        <main class="main-content">
            <div class="top-bar">
                <div class="page-title">
                    <h1><i class="fas fa-satellite-dish" style="color:var(--primary);"></i> IoT Telemetry &amp; Smart Monitoring</h1>
                    <p><span class="pulse-dot"></span> Live Cold-Chain Sensors, Fleet GPS Trackers, RFID Dock Gates &amp; Hazmat Alerts</p>
                </div>
                <div class="top-actions">
                    <button type="button" class="btn btn-success" onclick="simulateIotPush(false)" id="btnSimNormal">
                        <i class="fas fa-wave-square"></i> Simulate Live Telemetry
                    </button>
                    <button type="button" class="btn btn-danger" onclick="simulateIotPush(true)" id="btnSimBreach" title="Trigger a cold-chain temperature breach alert to test Notification Bell &amp; Email">
                        <i class="fas fa-temperature-high"></i> Test Breach Alert
                    </button>
                    <button type="button" class="btn btn-primary" onclick="document.getElementById('registerIotModal').style.display='flex'">
                        <i class="fas fa-plus"></i> Register Device
                    </button>
                    <button type="button" class="btn btn-outline" onclick="document.getElementById('apiGuideModal').style.display='flex'">
                        <i class="fas fa-microchip"></i> ESP32 / Hardware API
                    </button>
                </div>
            </div>

            <?php if (isset($_SESSION['success'])): ?>
                <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo $_SESSION['success']; unset($_SESSION['success']); ?></div>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>
            <div id="iotLiveToast" class="alert alert-success" style="display:none;"></div>

            <!-- KPI Summary -->
            <div class="kpi-grid">
                <div class="kpi-card">
                    <div class="kpi-label">Registered IoT Devices</div>
                    <div class="kpi-val" id="kpiTotalDev"><?php echo count($devices); ?></div>
                </div>
                <div class="kpi-card" style="border-color:#10B981;">
                    <div class="kpi-label">Online &amp; Reporting</div>
                    <div class="kpi-val" style="color:#10B981;" id="kpiOnlineDev"><?php echo count(array_filter($devices, fn($d) => in_array($d['status'], ['online', 'warning'], true))); ?></div>
                </div>
                <div class="kpi-card" style="border-color:#EF4444;">
                    <div class="kpi-label">Active Threshold Alerts</div>
                    <div class="kpi-val" style="color:#EF4444;" id="kpiAlertDev"><?php echo count(array_filter($devices, fn($d) => $d['status'] === 'warning')); ?></div>
                </div>
                <div class="kpi-card" style="border-color:#2F80ED;">
                    <div class="kpi-label">Live GPS Trackers</div>
                    <div class="kpi-val" style="color:#2F80ED;" id="kpiGpsDev"><?php echo count(array_filter($devices, fn($d) => $d['device_type'] === 'gps_tracker')); ?></div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Telemetry Packets Logged</div>
                    <div class="kpi-val" id="kpiTotalLogs"><?php echo count($recentLogs); ?>+</div>
                </div>
            </div>

            <!-- Visualizations: Cold-Chain Chart + Live GPS Map -->
            <div class="viz-grid">
                <div class="card" style="margin-bottom:0;">
                    <div class="card-head">
                        <h2><i class="fas fa-thermometer-half" style="color:#0EA5E9;"></i> Cold-Chain Temperature Stream (°C)</h2>
                        <small style="color:var(--secondary-text);" id="iotLastSync">Live auto-refresh: 10s</small>
                    </div>
                    <div style="height:290px;position:relative;">
                        <canvas id="iotTempChart"></canvas>
                    </div>
                </div>
                <div class="card" style="margin-bottom:0;">
                    <div class="card-head">
                        <h2><i class="fas fa-map-marked-alt" style="color:#10B981;"></i> Live GPS Fleet &amp; Sensor Map</h2>
                        <small style="color:var(--secondary-text);">Click markers for live telemetry</small>
                    </div>
                    <div id="iotGpsMap"></div>
                </div>
            </div>

            <!-- Registered IoT Devices Table -->
            <div class="card" style="margin-top:20px;">
                <div class="card-head">
                    <h2><i class="fas fa-network-wired" style="color:var(--primary);"></i> Registered IoT Devices &amp; Sensors</h2>
                    <button type="button" class="btn btn-outline btn-sm" onclick="refreshIotDashboard()"><i class="fas fa-sync-alt"></i> Refresh Now</button>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Device UID &amp; Name</th>
                                <th>Type</th>
                                <th>Location / Linked Asset</th>
                                <th>Latest Reading</th>
                                <th>Safe Threshold</th>
                                <th>Battery</th>
                                <th>Status</th>
                                <th>Quick Push</th>
                            </tr>
                        </thead>
                        <tbody id="iotDevicesBody">
                            <?php foreach ($devices as $d): ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars((string)$d['device_name']); ?></strong>
                                    <div style="font-family:monospace;font-size:11px;color:var(--primary);"><?php echo htmlspecialchars((string)$d['device_uid']); ?></div>
                                </td>
                                <td><span class="pill pill-type"><?php echo htmlspecialchars(ucwords(str_replace('_', ' ', (string)$d['device_type']))); ?></span></td>
                                <td style="font-size:12px;">
                                    <?php echo htmlspecialchars((string)($d['location_label'] ?: ($d['warehouse_name'] ?: 'Field Unit'))); ?>
                                    <?php if (!empty($d['zone_name'])): ?><div style="font-size:11px;color:var(--secondary-text);">Zone: <?php echo htmlspecialchars((string)$d['zone_name']); ?></div><?php endif; ?>
                                    <?php if (!empty($d['shipment_code'])): ?><div style="font-size:11px;color:#059669;">Shipment: <?php echo htmlspecialchars((string)$d['shipment_code']); ?></div><?php endif; ?>
                                </td>
                                <td>
                                    <strong><?php echo $d['last_reading_value'] !== null ? htmlspecialchars((string)$d['last_reading_value'] . ' ' . ($d['last_reading_unit'] ?? '')) : '—'; ?></strong>
                                    <?php if ($d['last_humidity'] !== null): ?><div style="font-size:11px;color:var(--secondary-text);">Humidity: <?php echo htmlspecialchars((string)$d['last_humidity']); ?>%</div><?php endif; ?>
                                </td>
                                <td style="font-size:12px;color:var(--secondary-text);">
                                    <?php echo ($d['min_threshold'] !== null || $d['max_threshold'] !== null) ? htmlspecialchars((string)($d['min_threshold'] ?? '—') . ' to ' . (string)($d['max_threshold'] ?? '—') . ' ' . ($d['last_reading_unit'] ?? '')) : '—'; ?>
                                </td>
                                <td>
                                    <span style="font-weight:600;color:<?php echo (int)$d['battery_pct'] <= 20 ? '#EF4444' : '#10B981'; ?>;">
                                        <i class="fas fa-battery-<?php echo (int)$d['battery_pct'] > 75 ? 'full' : ((int)$d['battery_pct'] > 30 ? 'half' : 'quarter'); ?>"></i>
                                        <?php echo (int)$d['battery_pct']; ?>%
                                    </span>
                                </td>
                                <td>
                                    <span class="pill <?php echo $d['status'] === 'warning' ? 'pill-warning' : 'pill-online'; ?>">
                                        <?php echo htmlspecialchars(strtoupper((string)$d['status'])); ?>
                                    </span>
                                </td>
                                <td>
                                    <button type="button" class="btn btn-outline btn-sm"
                                        onclick="openManualPushModal('<?php echo htmlspecialchars((string)$d['device_uid'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)$d['device_name'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($d['last_reading_value'] ?? ''), ENT_QUOTES); ?>')">
                                        <i class="fas fa-paper-plane"></i> Send Reading
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Live Telemetry Event Stream -->
            <div class="card">
                <div class="card-head">
                    <h2><i class="fas fa-stream" style="color:#7C3AED;"></i> Live Incoming Telemetry Stream</h2>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr><th>Recorded At</th><th>Device</th><th>Metric</th><th>Reading</th><th>GPS / RFID</th><th>Alert Status</th></tr>
                        </thead>
                        <tbody id="iotLogsBody">
                            <?php foreach ($recentLogs as $l): ?>
                            <tr>
                                <td style="white-space:nowrap;font-size:11.5px;color:var(--secondary-text);"><?php echo htmlspecialchars((string)$l['recorded_at']); ?></td>
                                <td><strong><?php echo htmlspecialchars((string)($l['device_name'] ?: $l['device_uid'])); ?></strong> <code style="font-size:11px;"><?php echo htmlspecialchars((string)$l['device_uid']); ?></code></td>
                                <td><?php echo htmlspecialchars(strtoupper((string)$l['metric_type'])); ?></td>
                                <td><strong><?php echo $l['reading_value'] !== null ? htmlspecialchars((string)$l['reading_value'] . ' ' . ($l['reading_unit'] ?? '')) : '—'; ?></strong><?php echo $l['humidity_pct'] !== null ? ' / ' . htmlspecialchars((string)$l['humidity_pct']) . '% RH' : ''; ?></td>
                                <td style="font-size:11.5px;font-family:monospace;">
                                    <?php if ($l['latitude'] !== null && $l['longitude'] !== null): ?>
                                        <?php echo number_format((float)$l['latitude'], 4); ?>, <?php echo number_format((float)$l['longitude'], 4); ?>
                                    <?php endif; ?>
                                    <?php if (!empty($l['rfid_tag'])): ?>
                                        <span class="pill pill-type"><?php echo htmlspecialchars((string)$l['rfid_tag']); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php $isAlertRow = ($l['is_alert'] === true || $l['is_alert'] === 't' || $l['is_alert'] === 1 || $l['is_alert'] === '1'); ?>
                                    <?php if ($isAlertRow): ?>
                                        <span class="pill pill-warning"><i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars((string)($l['alert_message'] ?: 'BREACH')); ?></span>
                                    <?php else: ?>
                                        <span class="pill pill-online">Normal</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>

    <!-- Register Device Modal -->
    <div id="registerIotModal" class="modal-overlay">
        <div class="modal">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
                <h3 style="margin:0;font-size:17px;"><i class="fas fa-microchip" style="color:var(--primary);"></i> Register New IoT Device</h3>
                <button type="button" onclick="document.getElementById('registerIotModal').style.display='none'" style="border:none;background:none;font-size:20px;cursor:pointer;">&times;</button>
            </div>
            <form method="POST">
                <input type="hidden" name="iot_action" value="register_device">
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div class="form-group"><label>Device UID *</label><input type="text" name="device_uid" required placeholder="e.g., ESP32-COLD-04"></div>
                    <div class="form-group"><label>Device Type *</label>
                        <select name="device_type">
                            <option value="temperature_sensor">Cold-Chain Temp Sensor</option>
                            <option value="gps_tracker">Fleet / Shipment GPS Tracker</option>
                            <option value="rfid_gate">Warehouse RFID Dock Gate</option>
                            <option value="hazmat_sensor">Hazmat Gas / VOC Sensor</option>
                            <option value="smart_scale">Smart Pallet Scale</option>
                        </select>
                    </div>
                </div>
                <div class="form-group"><label>Device Name *</label><input type="text" name="device_name" required placeholder="e.g., Cebu Cold Vault Sensor #2"></div>
                <div class="form-group"><label>Location Label</label><input type="text" name="location_label" placeholder="e.g., Cebu Pier Terminal Cold Room"></div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div class="form-group"><label>Linked Warehouse</label>
                        <select name="warehouse_id">
                            <option value="">— Optional —</option>
                            <?php foreach ($warehouses as $w): ?>
                            <option value="<?php echo (int)$w['id']; ?>"><?php echo htmlspecialchars($w['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group"><label>Linked Zone (auto-sync temp)</label>
                        <select name="zone_id">
                            <option value="">— Optional —</option>
                            <?php foreach ($zones as $z): ?>
                            <option value="<?php echo (int)$z['id']; ?>"><?php echo htmlspecialchars($z['zone_code'] . ' — ' . $z['zone_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px;">
                    <div class="form-group"><label>Min Threshold</label><input type="number" step="0.1" name="min_threshold" value="2.0"></div>
                    <div class="form-group"><label>Max Threshold</label><input type="number" step="0.1" name="max_threshold" value="8.0"></div>
                    <div class="form-group"><label>Unit</label><input type="text" name="reading_unit" value="°C"></div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div class="form-group"><label>Latitude</label><input type="number" step="0.000001" name="latitude" value="14.5995"></div>
                    <div class="form-group"><label>Longitude</label><input type="number" step="0.000001" name="longitude" value="120.9842"></div>
                </div>
                <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
                    <button type="button" class="btn btn-outline" onclick="document.getElementById('registerIotModal').style.display='none'">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Register Device</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Manual Reading Push Modal -->
    <div id="manualPushModal" class="modal-overlay">
        <div class="modal" style="max-width:440px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
                <h3 style="margin:0;font-size:16px;"><i class="fas fa-paper-plane" style="color:var(--primary);"></i> Send Sensor Reading</h3>
                <button type="button" onclick="document.getElementById('manualPushModal').style.display='none'" style="border:none;background:none;font-size:20px;cursor:pointer;">&times;</button>
            </div>
            <p style="font-size:12px;color:var(--secondary-text);margin:0 0 12px;">Device: <strong id="mpDevName"></strong></p>
            <form method="POST">
                <input type="hidden" name="iot_action" value="push_manual_reading">
                <input type="hidden" name="device_uid" id="mpDevUid">
                <div class="form-group"><label>Reading Value *</label><input type="number" step="0.1" name="reading_value" id="mpVal" required></div>
                <div class="form-group"><label>Humidity % (optional)</label><input type="number" step="0.1" name="humidity_pct" placeholder="e.g., 60.5"></div>
                <div class="form-group"><label>RFID Tag (optional for RFID gates)</label><input type="text" name="rfid_tag" placeholder="e.g., RFID-007"></div>
                <div class="form-group"><label>Battery %</label><input type="number" min="0" max="100" name="battery_pct" value="92"></div>
                <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
                    <button type="button" class="btn btn-outline" onclick="document.getElementById('manualPushModal').style.display='none'">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Ingest Packet</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Hardware ESP32 / cURL API Integration Guide Modal -->
    <div id="apiGuideModal" class="modal-overlay">
        <div class="modal" style="max-width:620px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
                <h3 style="margin:0;font-size:16px;"><i class="fas fa-microchip" style="color:var(--primary);"></i> Hardware IoT Integration (ESP32 / Arduino / GPS)</h3>
                <button type="button" onclick="document.getElementById('apiGuideModal').style.display='none'" style="border:none;background:none;font-size:20px;cursor:pointer;">&times;</button>
            </div>
            <p style="font-size:12.5px;color:var(--secondary-text);margin:0 0 10px;">
                Any Wi-Fi/LTE IoT device (ESP32 DHT22/DS18B20, GPS module, or RFID gate) can push JSON packets directly to your live endpoint using the header <code>X-API-Key</code>:
            </p>
            <div style="font-size:12px;margin-bottom:8px;"><strong>Endpoint:</strong> <code><?php echo htmlspecialchars($apiEndpointUrl); ?></code></div>
            <div style="font-size:12px;margin-bottom:12px;"><strong>API Key:</strong> <code><?php echo htmlspecialchars($iotApiKey); ?></code></div>
            <pre style="background:#0f172a;color:#e2e8f0;padding:14px;border-radius:10px;font-size:11.5px;overflow-x:auto;">curl -X POST "<?php echo htmlspecialchars($apiEndpointUrl); ?>" \
  -H "Content-Type: application/json" \
  -H "X-API-Key: <?php echo htmlspecialchars($iotApiKey); ?>" \
  -d '{
    "device_uid": "ESP32-COLD-01",
    "metric_type": "temperature",
    "reading_value": 4.6,
    "humidity_pct": 61.2,
    "battery_pct": 93
  }'</pre>
            <div style="display:flex;justify-content:flex-end;margin-top:12px;">
                <button type="button" class="btn btn-primary" onclick="document.getElementById('apiGuideModal').style.display='none'">Done</button>
            </div>
        </div>
    </div>

    <script>
        var iotMap = null;
        var iotMarkersLayer = null;
        var iotChart = null;

        function esc(s) {
            return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
        }

        function openManualPushModal(uid, name, val) {
            document.getElementById('mpDevUid').value = uid;
            document.getElementById('mpDevName').textContent = name + ' (' + uid + ')';
            document.getElementById('mpVal').value = val || '';
            document.getElementById('manualPushModal').style.display = 'flex';
        }

        function initMap() {
            if (iotMap || typeof L === 'undefined') return;
            iotMap = L.map('iotGpsMap').setView([12.8797, 121.7740], 5);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; OpenStreetMap'
            }).addTo(iotMap);
            iotMarkersLayer = L.layerGroup().addTo(iotMap);
        }

        function renderMap(devices) {
            initMap();
            if (!iotMarkersLayer) return;
            iotMarkersLayer.clearLayers();
            (devices || []).forEach(function(d) {
                if (d.last_latitude == null || d.last_longitude == null) return;
                var lat = parseFloat(d.last_latitude);
                var lng = parseFloat(d.last_longitude);
                if (isNaN(lat) || isNaN(lng)) return;
                var color = d.status === 'warning' ? '#EF4444' : (d.device_type === 'gps_tracker' ? '#2F80ED' : '#10B981');
                var marker = L.circleMarker([lat, lng], {
                    radius: 8, fillColor: color, color: '#ffffff', weight: 2, opacity: 1, fillOpacity: 0.9
                }).addTo(iotMarkersLayer);
                marker.bindPopup(
                    '<strong>' + esc(d.device_name) + '</strong><br>' +
                    '<code>' + esc(d.device_uid) + '</code><br>' +
                    'Reading: <strong>' + esc(d.last_reading_value) + ' ' + esc(d.last_reading_unit || '') + '</strong><br>' +
                    'Location: ' + esc(d.location_label || d.warehouse_name || '') + '<br>' +
                    'Status: <strong>' + esc((d.status || '').toUpperCase()) + '</strong>'
                );
            });
        }

        function renderChart(tempHistory) {
            var ctx = document.getElementById('iotTempChart');
            if (!ctx || typeof Chart === 'undefined') return;
            var grouped = {};
            var labels = [];
            (tempHistory || []).forEach(function(row) {
                var t = (row.recorded_at || '').slice(11, 19) || row.recorded_at;
                if (labels.indexOf(t) === -1) labels.push(t);
                if (!grouped[row.device_uid]) grouped[row.device_uid] = [];
                grouped[row.device_uid].push({ x: t, y: parseFloat(row.reading_value) });
            });
            var colors = ['#2F80ED', '#10B981', '#F59E0B', '#EF4444', '#8B5CF6'];
            var datasets = Object.keys(grouped).map(function(uid, idx) {
                return {
                    label: uid,
                    data: grouped[uid].map(function(pt) { return pt.y; }),
                    borderColor: colors[idx % colors.length],
                    backgroundColor: colors[idx % colors.length] + '22',
                    tension: 0.35,
                    fill: false,
                    pointRadius: 3
                };
            });
            var maxLen = datasets.reduce(function(m, ds) { return Math.max(m, ds.data.length); }, 0);
            var xLabels = Array.from({ length: maxLen }, function(_, i) { return '#' + (i + 1); });

            if (iotChart) iotChart.destroy();
            iotChart = new Chart(ctx, {
                type: 'line',
                data: { labels: xLabels, datasets: datasets },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: { y: { title: { display: true, text: 'Temperature (°C)' } } }
                }
            });
        }

        function refreshIotDashboard() {
            fetch('../api/iot-telemetry.php')
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (!data.success) return;
                    document.getElementById('kpiTotalDev').textContent = data.kpis.total_devices;
                    document.getElementById('kpiOnlineDev').textContent = data.kpis.online_devices;
                    document.getElementById('kpiAlertDev').textContent = data.kpis.alert_devices;
                    document.getElementById('kpiGpsDev').textContent = data.kpis.gps_trackers;
                    document.getElementById('kpiTotalLogs').textContent = data.kpis.total_readings;
                    document.getElementById('iotLastSync').textContent = 'Synced ' + new Date().toLocaleTimeString();

                    renderMap(data.devices);
                    renderChart(data.temp_history);

                    var devBody = document.getElementById('iotDevicesBody');
                    if (devBody && data.devices) {
                        devBody.innerHTML = data.devices.map(function(d) {
                            var batColor = Number(d.battery_pct) <= 20 ? '#EF4444' : '#10B981';
                            var pillCls = d.status === 'warning' ? 'pill-warning' : 'pill-online';
                            return '<tr>'
                                + '<td><strong>' + esc(d.device_name) + '</strong><div style="font-family:monospace;font-size:11px;color:var(--primary);">' + esc(d.device_uid) + '</div></td>'
                                + '<td><span class="pill pill-type">' + esc((d.device_type || '').replace(/_/g, ' ')) + '</span></td>'
                                + '<td style="font-size:12px;">' + esc(d.location_label || d.warehouse_name || 'Field Unit') + '</td>'
                                + '<td><strong>' + esc(d.last_reading_value != null ? d.last_reading_value + ' ' + (d.last_reading_unit || '') : '—') + '</strong>' + (d.last_humidity != null ? '<div style="font-size:11px;color:var(--secondary-text);">Humidity: ' + esc(d.last_humidity) + '%</div>' : '') + '</td>'
                                + '<td style="font-size:12px;color:var(--secondary-text);">' + esc(d.min_threshold != null ? d.min_threshold + ' to ' + d.max_threshold + ' ' + (d.last_reading_unit || '') : '—') + '</td>'
                                + '<td><span style="font-weight:600;color:' + batColor + ';">' + esc(d.battery_pct) + '%</span></td>'
                                + '<td><span class="pill ' + pillCls + '">' + esc((d.status || '').toUpperCase()) + '</span></td>'
                                + '<td><button type="button" class="btn btn-outline btn-sm" onclick="openManualPushModal(\'' + esc(d.device_uid) + '\',\'' + esc(d.device_name) + '\',\'' + esc(d.last_reading_value || '') + '\')"><i class="fas fa-paper-plane"></i> Send Reading</button></td>'
                                + '</tr>';
                        }).join('');
                    }

                    var logBody = document.getElementById('iotLogsBody');
                    if (logBody && data.recent_logs) {
                        logBody.innerHTML = data.recent_logs.map(function(l) {
                            var isAlert = (l.is_alert === true || l.is_alert === 't' || l.is_alert === 1 || l.is_alert === '1');
                            var geo = (l.latitude != null && l.longitude != null) ? (Number(l.latitude).toFixed(4) + ', ' + Number(l.longitude).toFixed(4)) : '';
                            var rfid = l.rfid_tag ? ' <span class="pill pill-type">' + esc(l.rfid_tag) + '</span>' : '';
                            return '<tr>'
                                + '<td style="white-space:nowrap;font-size:11.5px;color:var(--secondary-text);">' + esc(l.recorded_at) + '</td>'
                                + '<td><strong>' + esc(l.device_name || l.device_uid) + '</strong> <code style="font-size:11px;">' + esc(l.device_uid) + '</code></td>'
                                + '<td>' + esc((l.metric_type || '').toUpperCase()) + '</td>'
                                + '<td><strong>' + esc(l.reading_value != null ? l.reading_value + ' ' + (l.reading_unit || '') : '—') + '</strong>' + (l.humidity_pct != null ? ' / ' + esc(l.humidity_pct) + '% RH' : '') + '</td>'
                                + '<td style="font-size:11.5px;font-family:monospace;">' + geo + rfid + '</td>'
                                + '<td>' + (isAlert ? '<span class="pill pill-warning"><i class="fas fa-exclamation-triangle"></i> ' + esc(l.alert_message || 'BREACH') + '</span>' : '<span class="pill pill-online">Normal</span>') + '</td>'
                                + '</tr>';
                        }).join('');
                    }
                })
                .catch(function(){});
        }

        function simulateIotPush(breach) {
            var toast = document.getElementById('iotLiveToast');
            fetch('../api/iot-telemetry.php?action=' + (breach ? 'simulate_breach' : 'simulate'), { method: 'POST' })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (toast) {
                        toast.style.display = 'block';
                        toast.className = 'alert ' + (data.alerts_triggered > 0 ? 'alert-error' : 'alert-success');
                        toast.innerHTML = '<i class="fas fa-satellite-dish"></i> Ingested <strong>' + data.simulated_count + '</strong> live IoT packets'
                            + (data.alerts_triggered > 0 ? ' — <strong>' + data.alerts_triggered + ' threshold breach alert(s)</strong> sent to Notification Bell &amp; Email!' : ' — all sensors within safe thresholds.');
                    }
                    refreshIotDashboard();
                });
        }

        document.addEventListener('DOMContentLoaded', function() {
            refreshIotDashboard();
            setInterval(refreshIotDashboard, 10000);
        });
    </script>
</body>
</html>
