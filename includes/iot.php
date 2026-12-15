<?php
declare(strict_types=1);

/**
 * includes/iot.php
 * Core IoT Telemetry Engine for Tour-Sphere / GlobalSCM:
 *  - Cold-Chain Temperature & Humidity Monitoring (auto-syncs warehouse_zones.temperature)
 *  - Fleet & Shipment Live GPS Coordinates
 *  - Warehouse Dock RFID Gate Scans
 *  - Hazmat Gas/VOC & Smart Pallet Weight Sensors
 *  - Automatic Threshold Breach Detection -> In-App Notification Bell + Email Alerts
 */

require_once __DIR__ . '/notifications.php';

if (!function_exists('iotIsPg')) {
    function iotIsPg(PDO $pdo): bool {
        return in_array(strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)), ['pgsql', 'postgres', 'postgresql'], true);
    }
}

if (!function_exists('iotGetApiKey')) {
    function iotGetApiKey(PDO $pdo): string {
        try {
            $st = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'iot_ingest_api_key' LIMIT 1");
            $st->execute();
            $k = $st->fetchColumn();
            if ($k && trim((string)$k) !== '') {
                return trim((string)$k);
            }
        } catch (Throwable $e) {}
        return 'ts-iot-live-2026-key';
    }
}

/**
 * Ingest a single IoT telemetry packet, evaluate thresholds, update device & zone,
 * and fire an alert notification on breach or low battery.
 */
if (!function_exists('iotIngestReading')) {
    function iotIngestReading(PDO $pdo, array $payload): array {
        $isPg = iotIsPg($pdo);
        $notArch = $isPg ? 'is_archived = FALSE' : 'is_archived = 0';

        $deviceUid = trim((string)($payload['device_uid'] ?? ''));
        if ($deviceUid === '') {
            throw new InvalidArgumentException('device_uid is required.');
        }

        $st = $pdo->prepare("SELECT * FROM iot_devices WHERE device_uid = ? AND {$notArch} LIMIT 1");
        $st->execute([$deviceUid]);
        $device = $st->fetch(PDO::FETCH_ASSOC);
        if (!$device) {
            throw new RuntimeException("IoT device '{$deviceUid}' is not registered.");
        }

        $deviceId = (int)$device['id'];
        $deviceType = (string)$device['device_type'];
        $metricType = trim((string)($payload['metric_type'] ?? match ($deviceType) {
            'gps_tracker' => 'gps',
            'rfid_gate' => 'rfid_scan',
            'hazmat_sensor' => 'gas_ppm',
            'smart_scale' => 'weight',
            default => 'temperature',
        }));

        $readingValue = isset($payload['reading_value']) && $payload['reading_value'] !== ''
            ? (float)$payload['reading_value']
            : (isset($payload['temperature']) && $payload['temperature'] !== '' ? (float)$payload['temperature'] : null);
        $readingUnit = trim((string)($payload['reading_unit'] ?? ($device['last_reading_unit'] ?: match ($metricType) {
            'temperature' => '°C',
            'gas_ppm' => 'ppm',
            'weight' => 'kg',
            'gps' => 'km/h',
            default => 'scans',
        })));
        $humidity = isset($payload['humidity_pct']) && $payload['humidity_pct'] !== '' ? (float)$payload['humidity_pct'] : null;
        $lat = isset($payload['latitude']) && $payload['latitude'] !== '' ? (float)$payload['latitude'] : null;
        $lng = isset($payload['longitude']) && $payload['longitude'] !== '' ? (float)$payload['longitude'] : null;
        $speed = isset($payload['speed_kmh']) && $payload['speed_kmh'] !== '' ? (float)$payload['speed_kmh'] : null;
        $rfidTag = isset($payload['rfid_tag']) && trim((string)$payload['rfid_tag']) !== '' ? trim((string)$payload['rfid_tag']) : null;
        $battery = isset($payload['battery_pct']) && $payload['battery_pct'] !== ''
            ? max(0, min(100, (int)$payload['battery_pct']))
            : (int)($device['battery_pct'] ?? 100);

        if ($metricType === 'gps' && $readingValue === null && $speed !== null) {
            $readingValue = $speed;
        }

        // Evaluate threshold breaches
        $alerts = [];
        $minT = $device['min_threshold'] !== null && $device['min_threshold'] !== '' ? (float)$device['min_threshold'] : null;
        $maxT = $device['max_threshold'] !== null && $device['max_threshold'] !== '' ? (float)$device['max_threshold'] : null;

        if ($readingValue !== null && $maxT !== null && $readingValue > $maxT) {
            $alerts[] = "{$device['device_name']} exceeded max threshold ({$readingValue}{$readingUnit} > {$maxT}{$readingUnit})";
        }
        if ($readingValue !== null && $minT !== null && $readingValue < $minT) {
            $alerts[] = "{$device['device_name']} dropped below min threshold ({$readingValue}{$readingUnit} < {$minT}{$readingUnit})";
        }
        if ($battery <= 15) {
            $alerts[] = "{$device['device_name']} battery critically low ({$battery}%)";
        }

        $isAlert = !empty($alerts);
        $alertMessage = $isAlert ? implode('; ', $alerts) : null;
        $newStatus = $isAlert ? 'warning' : 'online';

        // Insert telemetry log
        $alertSql = $isPg ? ($isAlert ? 'TRUE' : 'FALSE') : ($isAlert ? '1' : '0');
        $ins = $pdo->prepare("
            INSERT INTO iot_telemetry_logs (
                device_id, device_uid, metric_type, reading_value, reading_unit,
                humidity_pct, latitude, longitude, speed_kmh, rfid_tag,
                battery_pct, is_alert, alert_message, raw_payload
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, {$alertSql}, ?, ?)
        ");
        $ins->execute([
            $deviceId, $deviceUid, $metricType, $readingValue, $readingUnit,
            $humidity, $lat, $lng, $speed, $rfidTag,
            $battery, $alertMessage, json_encode($payload)
        ]);
        $logId = (int)$pdo->lastInsertId();

        // Update device latest state
        $upd = $pdo->prepare("
            UPDATE iot_devices
            SET status = ?,
                battery_pct = ?,
                last_reading_value = COALESCE(?, last_reading_value),
                last_reading_unit = COALESCE(NULLIF(?, ''), last_reading_unit),
                last_humidity = COALESCE(?, last_humidity),
                last_latitude = COALESCE(?, last_latitude),
                last_longitude = COALESCE(?, last_longitude),
                last_seen_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");
        $upd->execute([$newStatus, $battery, $readingValue, $readingUnit, $humidity, $lat, $lng, $deviceId]);

        // Live sync to warehouse_zones.temperature when temperature sensor is linked to a zone
        if ($metricType === 'temperature' && $readingValue !== null && !empty($device['zone_id'])) {
            try {
                $pdo->prepare("UPDATE warehouse_zones SET temperature = ? WHERE id = ?")
                    ->execute([$readingValue, (int)$device['zone_id']]);
            } catch (Throwable $e) {}
        }

        // Fire in-app & email alert on breach
        if ($isAlert && $alertMessage !== null) {
            createNotification(
                $pdo,
                "IoT Sensor Alert: {$device['device_name']}",
                $alertMessage . " (Device: {$deviceUid}).",
                'iot_alert',
                'danger',
                'iot-monitor.php',
                null,
                'admin',
                null,
                true
            );
        }

        return [
            'log_id' => $logId,
            'device_id' => $deviceId,
            'device_uid' => $deviceUid,
            'status' => $newStatus,
            'reading_value' => $readingValue,
            'reading_unit' => $readingUnit,
            'is_alert' => $isAlert,
            'alert_message' => $alertMessage,
        ];
    }
}

/**
 * Seed 10 realistic Tour-Sphere IoT devices & historical readings (idempotent).
 */
if (!function_exists('iotSeedDefaultDevices')) {
    function iotSeedDefaultDevices(PDO $pdo): int {
        $isPg = iotIsPg($pdo);
        $notArch = $isPg ? 'is_archived = FALSE' : 'is_archived = 0';

        $whIds = $pdo->query("SELECT id FROM warehouses WHERE {$notArch} ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        $zoneRows = $pdo->query("SELECT id, warehouse_id, is_cold_chain FROM warehouse_zones ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $shIds = $pdo->query("SELECT id FROM shipments WHERE {$notArch} ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);

        $coldZones = array_values(array_filter($zoneRows, fn($z) => !empty($z['is_cold_chain'])));
        $defaultWh = !empty($whIds) ? (int)$whIds[0] : null;

        $devices = [
            ['ESP32-COLD-01', 'Palawan Cold Vault Temp Sensor #1', 'temperature_sensor', $coldZones[0]['warehouse_id'] ?? $defaultWh, $coldZones[0]['id'] ?? null, null, 'Palawan Cold-Chain Vault', 2.0, 8.0, 'online', 94, 4.2, '°C', 61.5, 9.7392, 118.7353],
            ['ESP32-COLD-02', 'Boracay Medical & Ice Vault Sensor', 'temperature_sensor', $coldZones[1]['warehouse_id'] ?? $defaultWh, $coldZones[1]['id'] ?? null, null, 'Caticlan Cold Room B', 2.0, 8.0, 'online', 88, 5.1, '°C', 58.0, 11.9245, 121.9532],
            ['ESP32-COLD-03', 'Manila Hub Reefer Bay Sensor', 'temperature_sensor', $whIds[0] ?? $defaultWh, $zoneRows[0]['id'] ?? null, null, 'Parañaque Reefer Dock 1', 1.0, 7.0, 'online', 91, 3.8, '°C', 64.0, 14.4793, 121.0198],
            ['GPS-FLT-01', 'Reefer Truck Manila–Clark Tracker', 'gps_tracker', null, null, $shIds[0] ?? null, 'NLEX Northbound (Clark Bound)', 0.0, 95.0, 'online', 97, 62.5, 'km/h', null, 15.1450, 120.5887],
            ['GPS-FLT-02', 'MV Island Star Ro-Ro Cargo Tracker', 'gps_tracker', null, null, $shIds[1] ?? null, 'Batangas–Caticlan Sea Lane', 0.0, 60.0, 'online', 86, 28.4, 'km/h', null, 13.4125, 121.1803],
            ['GPS-FLT-03', 'Cebu–Davao Inter-Island Container GPS', 'gps_tracker', null, null, $shIds[2] ?? null, 'Bohol Sea Transit Corridor', 0.0, 65.0, 'online', 92, 31.0, 'km/h', null, 9.8500, 124.1435],
            ['GPS-FLT-04', 'Baguio Highland Coach Express GPS', 'gps_tracker', null, null, $shIds[3] ?? null, 'Marcos Highway, Benguet', 0.0, 80.0, 'online', 79, 44.2, 'km/h', null, 16.4023, 120.5960],
            ['RFID-GATE-01', 'Manila Hub Receiving Dock RFID Portal', 'rfid_gate', $whIds[0] ?? $defaultWh, $zoneRows[0]['id'] ?? null, null, 'Parañaque Bay Gate A', 0.0, 500.0, 'online', 100, 142.0, 'scans', null, 14.4810, 121.0215],
            ['ENV-HAZ-01', 'Iloilo Battery & Hazmat VOC Sensor', 'hazmat_sensor', $whIds[min(8, max(0, count($whIds) - 1))] ?? $defaultWh, $zoneRows[min(6, max(0, count($zoneRows) - 1))]['id'] ?? null, null, 'Iloilo Hazmat Cage D01', 0.0, 50.0, 'online', 95, 12.4, 'ppm', 52.0, 10.7202, 122.5621],
            ['SCALE-PLT-01', 'Clark Depot Smart Pallet Weighbridge', 'smart_scale', $whIds[min(1, max(0, count($whIds) - 1))] ?? $defaultWh, $zoneRows[min(1, max(0, count($zoneRows) - 1))]['id'] ?? null, null, 'Clark Cargo Gate 3 Scale', 0.0, 2500.0, 'online', 99, 680.5, 'kg', null, 15.1859, 120.5474],
        ];

        $created = 0;
        $falseSql = $isPg ? 'FALSE' : '0';
        foreach ($devices as $d) {
            $chk = $pdo->prepare("SELECT id FROM iot_devices WHERE device_uid = ? LIMIT 1");
            $chk->execute([$d[0]]);
            $devId = $chk->fetchColumn();
            if (!$devId) {
                $pdo->prepare("
                    INSERT INTO iot_devices (
                        device_uid, device_name, device_type, warehouse_id, zone_id, shipment_id,
                        location_label, min_threshold, max_threshold, status, battery_pct,
                        last_reading_value, last_reading_unit, last_humidity, last_latitude, last_longitude, is_archived
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, {$falseSql})
                ")->execute([
                    $d[0], $d[1], $d[2], $d[3], $d[4], $d[5],
                    $d[6], $d[7], $d[8], $d[9], $d[10],
                    $d[11], $d[12], $d[13], $d[14], $d[15]
                ]);
                $devId = (int)$pdo->lastInsertId();
                $created++;

                // Seed 2 initial baseline telemetry readings per device
                for ($h = 2; $h >= 1; $h--) {
                    $val = round((float)$d[11] + (mt_rand(-8, 8) / 10), 2);
                    $metric = match ($d[2]) {
                        'gps_tracker' => 'gps',
                        'rfid_gate' => 'rfid_scan',
                        'hazmat_sensor' => 'gas_ppm',
                        'smart_scale' => 'weight',
                        default => 'temperature',
                    };
                    $pdo->prepare("
                        INSERT INTO iot_telemetry_logs (
                            device_id, device_uid, metric_type, reading_value, reading_unit,
                            humidity_pct, latitude, longitude, speed_kmh, rfid_tag, battery_pct, is_alert
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, {$falseSql})
                    ")->execute([
                        $devId, $d[0], $metric, $val, $d[12],
                        $d[13], $d[14], $d[15],
                        $d[2] === 'gps_tracker' ? $val : null,
                        $d[2] === 'rfid_gate' ? ('RFID-00' . mt_rand(1, 9)) : null,
                        $d[10]
                    ]);
                }
            }
        }
        return $created;
    }
}

/**
 * Simulate a live telemetry burst across registered devices (for testing & demos).
 */
if (!function_exists('iotSimulateBurst')) {
    function iotSimulateBurst(PDO $pdo, bool $forceBreach = false): array {
        $isPg = iotIsPg($pdo);
        $notArch = $isPg ? 'is_archived = FALSE' : 'is_archived = 0';
        $devices = $pdo->query("SELECT * FROM iot_devices WHERE {$notArch} ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $results = [];
        $breachInjected = false;

        foreach ($devices as $dev) {
            $type = (string)$dev['device_type'];
            $base = (float)($dev['last_reading_value'] ?? 5.0);
            $battery = max(10, (int)($dev['battery_pct'] ?? 95) - mt_rand(0, 1));
            $payload = [
                'device_uid' => $dev['device_uid'],
                'battery_pct' => $battery,
            ];

            if ($type === 'temperature_sensor') {
                if ($forceBreach && !$breachInjected) {
                    $val = round(((float)($dev['max_threshold'] ?? 8.0)) + 3.4, 1);
                    $breachInjected = true;
                } else {
                    $min = (float)($dev['min_threshold'] ?? 2.0);
                    $max = (float)($dev['max_threshold'] ?? 8.0);
                    $val = round(max($min + 0.3, min($max - 0.3, $base + (mt_rand(-6, 6) / 10))), 1);
                }
                $payload['metric_type'] = 'temperature';
                $payload['reading_value'] = $val;
                $payload['reading_unit'] = '°C';
                $payload['humidity_pct'] = round(55 + mt_rand(0, 140) / 10, 1);
            } elseif ($type === 'gps_tracker') {
                $lat = (float)($dev['last_latitude'] ?? 14.5995) + (mt_rand(-15, 15) / 1000);
                $lng = (float)($dev['last_longitude'] ?? 120.9842) + (mt_rand(-15, 15) / 1000);
                $spd = round(max(12.0, min(78.0, $base + mt_rand(-8, 8))), 1);
                $payload['metric_type'] = 'gps';
                $payload['latitude'] = round($lat, 6);
                $payload['longitude'] = round($lng, 6);
                $payload['speed_kmh'] = $spd;
                $payload['reading_value'] = $spd;
                $payload['reading_unit'] = 'km/h';
            } elseif ($type === 'rfid_gate') {
                $payload['metric_type'] = 'rfid_scan';
                $payload['reading_value'] = $base + mt_rand(1, 5);
                $payload['reading_unit'] = 'scans';
                $payload['rfid_tag'] = 'RFID-00' . mt_rand(1, 9);
            } elseif ($type === 'hazmat_sensor') {
                $payload['metric_type'] = 'gas_ppm';
                $payload['reading_value'] = round(max(5.0, min(32.0, $base + (mt_rand(-20, 20) / 10))), 1);
                $payload['reading_unit'] = 'ppm';
                $payload['humidity_pct'] = round(48 + mt_rand(0, 120) / 10, 1);
            } else {
                $payload['metric_type'] = 'weight';
                $payload['reading_value'] = round(max(120.0, min(2100.0, $base + mt_rand(-45, 45))), 1);
                $payload['reading_unit'] = 'kg';
            }

            $results[] = iotIngestReading($pdo, $payload);
        }

        return $results;
    }
}
