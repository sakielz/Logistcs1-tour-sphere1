<?php
declare(strict_types=1);

/**
 * api/iot-telemetry.php
 * Hardware & Dashboard IoT Telemetry REST Endpoint.
 *
 * Auth:
 *  - X-API-Key: <iot_ingest_api_key> (or Authorization: Bearer <key>) for ESP32/Arduino/GPS/RFID hardware
 *  - Active logged-in session for browser UI / simulator
 *
 * Methods:
 *  - GET  : Returns live devices, KPIs, temperature history chart series, and recent telemetry logs
 *  - POST : Ingests a hardware JSON payload OR runs ?action=simulate / ?action=simulate_breach
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/iot.php';

header('Content-Type: application/json; charset=utf-8');

$authenticated = false;
if (isLoggedIn()) {
    $authenticated = true;
} else {
    $providedKey = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? '')));
    $providedKey = trim(str_ireplace('Bearer ', '', $providedKey));
    $expectedKey = iotGetApiKey($pdo);
    if ($providedKey !== '' && hash_equals($expectedKey, $providedKey)) {
        $authenticated = true;
    }
}

if (!$authenticated) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized. Provide valid X-API-Key header or active session.']);
    exit();
}

$isPg = iotIsPg($pdo);
$notArch = $isPg ? 'is_archived = FALSE' : 'is_archived = 0';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = trim((string)($_GET['action'] ?? ($_POST['action'] ?? '')));

try {
    if ($method === 'POST') {
        if ($action === 'simulate' || $action === 'simulate_breach') {
            $results = iotSimulateBurst($pdo, $action === 'simulate_breach');
            echo json_encode([
                'success' => true,
                'simulated_count' => count($results),
                'alerts_triggered' => count(array_filter($results, fn($r) => !empty($r['is_alert']))),
                'results' => $results,
            ]);
            exit();
        }

        $raw = file_get_contents('php://input');
        $json = json_decode((string)$raw, true);
        $payload = is_array($json) ? $json : $_POST;

        $res = iotIngestReading($pdo, $payload);
        echo json_encode(['success' => true, 'data' => $res]);
        exit();
    }

    // GET live dashboard telemetry snapshot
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
        LIMIT 30
    ")->fetchAll(PDO::FETCH_ASSOC);

    $tempHistory = $pdo->query("
        SELECT l.device_uid, d.device_name, l.reading_value, l.humidity_pct, l.recorded_at, l.is_alert
        FROM iot_telemetry_logs l
        JOIN iot_devices d ON d.id = l.device_id
        WHERE l.metric_type = 'temperature'
        ORDER BY l.id DESC
        LIMIT 36
    ")->fetchAll(PDO::FETCH_ASSOC);

    $totalDevices = count($devices);
    $onlineCount = count(array_filter($devices, fn($d) => in_array($d['status'], ['online', 'warning'], true)));
    $alertDevices = count(array_filter($devices, fn($d) => $d['status'] === 'warning'));
    $gpsCount = count(array_filter($devices, fn($d) => $d['device_type'] === 'gps_tracker'));
    $totalReadings = (int)$pdo->query("SELECT COUNT(*) FROM iot_telemetry_logs")->fetchColumn();

    echo json_encode([
        'success' => true,
        'kpis' => [
            'total_devices' => $totalDevices,
            'online_devices' => $onlineCount,
            'alert_devices' => $alertDevices,
            'gps_trackers' => $gpsCount,
            'total_readings' => $totalReadings,
        ],
        'devices' => $devices,
        'recent_logs' => $recentLogs,
        'temp_history' => array_reverse($tempHistory),
        'timestamp' => date('c'),
    ]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
