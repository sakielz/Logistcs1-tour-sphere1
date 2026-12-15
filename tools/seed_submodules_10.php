<?php
declare(strict_types=1);

/**
 * tools/seed_submodules_10.php
 * Idempotent seeder that ensures at least 10 realistic active records
 * across every Logistics / SCM sub-module in Supabase PostgreSQL,
 * WITHOUT modifying the users (accounts) table.
 */

require_once __DIR__ . '/../config/database.php';

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
$isPg = in_array($driver, ['pgsql', 'postgres', 'postgresql'], true);

echo "=== Tour-Sphere Sub-Module Seeder (Target: 10 active rows per sub-module, Accounts untouched) ===\n";
echo "Driver: {$driver} | Host: {$host} | DB: {$dbName}\n\n";

function syncSeq(PDO $pdo, string $table, bool $isPg): void {
    if (!$isPg) return;
    try {
        $pdo->exec("SELECT setval(pg_get_serial_sequence('{$table}', 'id'), COALESCE((SELECT MAX(id) FROM {$table}), 1))");
    } catch (Throwable $e) {}
}

function activeCount(PDO $pdo, string $table, ?string $archiveType = null): int {
    if ($archiveType === 'bool') {
        return (int)$pdo->query("SELECT COUNT(*) FROM \"{$table}\" WHERE is_archived = FALSE")->fetchColumn();
    }
    if ($archiveType === 'int') {
        return (int)$pdo->query("SELECT COUNT(*) FROM \"{$table}\" WHERE is_archived = 0")->fetchColumn();
    }
    return (int)$pdo->query("SELECT COUNT(*) FROM \"{$table}\"")->fetchColumn();
}

// Read-only lookup of existing admin user ID (never writes to users)
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);

// Repair corrupted base64 barcode on existing products (e.g., #2 SKU-00002)
try {
    $badProds = $pdo->query("SELECT id, sku, barcode FROM products")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($badProds as $bp) {
        $bc = trim((string)($bp['barcode'] ?? ''));
        if ($bc === '' || strlen($bc) > 64 || str_starts_with($bc, 'PGRpdi') || str_starts_with($bc, 'iVBORw0KGgo')) {
            $cleanSku = preg_replace('/[^A-Za-z0-9_-]/', '', strtoupper((string)$bp['sku']));
            $fixedBc = 'BAR-' . ($cleanSku !== '' ? $cleanSku : ('ITEM-' . $bp['id']));
            $pdo->prepare("UPDATE products SET barcode = ? WHERE id = ?")->execute([$fixedBc, (int)$bp['id']]);
            echo "[REPAIR] Product #{$bp['id']} ({$bp['sku']}) barcode -> {$fixedBc}\n";
        }
    }
} catch (Throwable $e) {
    echo "[WARN] Barcode repair skipped: " . $e->getMessage() . "\n";
}

// ============================================================================
// 1. INVENTORY GROUPS (target >= 10)
// ============================================================================
$groupNames = [
    'Electric Vehicles & Mobility',
    'Spare Parts & Batteries',
    'Safety & Protective Gear',
    'Warehouse Equipment & Packaging',
    'Fleet Telematics & Electronics',
    'Tour Guest Amenities',
    'Marine & Island Excursion Gear',
    'Office & Ticketing Supplies',
    'Uniforms & Tour Crew Apparel',
    'Cold-Chain & Refreshment Kits',
];
foreach ($groupNames as $gn) {
    $chk = $pdo->prepare("SELECT id FROM inventory_groups WHERE LOWER(group_name) = LOWER(?) LIMIT 1");
    $chk->execute([$gn]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("INSERT INTO inventory_groups (group_name) VALUES (?)")->execute([$gn]);
    }
}
syncSeq($pdo, 'inventory_groups', $isPg);
$groupIds = $pdo->query("SELECT id FROM inventory_groups ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
echo "[OK] inventory_groups: " . activeCount($pdo, 'inventory_groups') . "\n";

// ============================================================================
// 2. WAREHOUSES (target >= 10 active)
// Enum warehouse_type: standard, cold_chain, hazmat
// Enum warehouse_status: active, maintenance, inactive
// ============================================================================
$warehousesSeed = [
    ['WH-MNL-01', 'Metro Manila Central Hub', 'Parañaque City, Metro Manila', 'Parañaque Logistics Park', 50000, 31200, 'standard', 'active'],
    ['WH-CRK-02', 'Clark Freeport Aviation Depot', 'Clark Freeport Zone, Pampanga', 'Clark Cargo Gate 3', 35000, 19800, 'standard', 'active'],
    ['WH-CEB-03', 'Cebu Maritime Inter-Island Hub', 'North Reclamation Area, Cebu City', 'Cebu Port Terminal B', 28000, 16500, 'standard', 'active'],
    ['WH-DVO-04', 'Davao Southern Cross-Dock', 'Sasa Port Zone, Davao City', 'Davao East Wharf', 24000, 12400, 'standard', 'active'],
    ['WH-BTG-05', 'Batangas Ro-Ro Consolidation', 'Sta. Clara, Batangas City', 'Batangas Pier 2', 30000, 14900, 'standard', 'active'],
    ['WH-PPS-06', 'Palawan Island Tour Depot', 'Puerto Princesa, Palawan', 'PPS Airport Cargo Rd', 15000, 8200, 'cold_chain', 'active'],
    ['WH-MPH-07', 'Boracay Caticlan Staging Hub', 'Caticlan, Malay, Aklan', 'Caticlan Jetty Annex', 12000, 7400, 'cold_chain', 'active'],
    ['WH-BGO-08', 'Baguio Highland Fleet Store', 'Loakan Road, Baguio City', 'Baguio PEZA Complex', 16000, 9100, 'standard', 'active'],
    ['WH-ILO-09', 'Iloilo Western Visayas Depot', 'Lapuz, Iloilo City', 'Iloilo Commercial Port', 20000, 11300, 'hazmat', 'active'],
    ['WH-TAG-10', 'Bohol Panglao Excursion Hub', 'Panglao, Bohol', 'Panglao Airport Road', 14000, 6800, 'standard', 'active'],
];
foreach ($warehousesSeed as $idx => $w) {
    $chk = $pdo->prepare("SELECT id FROM warehouses WHERE warehouse_code = ? LIMIT 1");
    $chk->execute([$w[0]]);
    if (!$chk->fetchColumn()) {
        $gid = (int)$groupIds[$idx % count($groupIds)];
        $pdo->prepare("
            INSERT INTO warehouses (warehouse_code, name, location, location_name, capacity, current_utilization, group_id, type, status, is_archived)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, FALSE)
        ")->execute([$w[0], $w[1], $w[2], $w[3], $w[4], $w[5], $gid, $w[6], $w[7]]);
    }
}
syncSeq($pdo, 'warehouses', $isPg);
$warehouseRows = $pdo->query("SELECT id, warehouse_code, name, location FROM warehouses WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$warehouseIds = array_map(fn($r) => (int)$r['id'], $warehouseRows);
echo "[OK] warehouses (active): " . activeCount($pdo, 'warehouses', 'bool') . "\n";

// ============================================================================
// 3. WAREHOUSE ZONES & WAREHOUSE BINS (target >= 10 each)
// ============================================================================
$zonesSeed = [
    ['ZN-A01', 'Bulk Pallet Receiving Bay', 'receiving', 6000, false, false, 24.0, 'BIN-A01-01'],
    ['ZN-A02', 'Fleet Spare Parts High-Rack', 'storage', 5500, false, false, 23.0, 'BIN-A02-04'],
    ['ZN-B01', 'Tour Kit Assembly & Staging', 'picking', 4000, false, false, 22.0, 'BIN-B01-02'],
    ['ZN-B02', 'Apparel & Uniforms Clean Zone', 'storage', 3500, false, false, 21.5, 'BIN-B02-03'],
    ['ZN-C01', 'Cold-Chain Refreshments Vault', 'cold_storage', 3000, false, true, 4.0, 'BIN-C01-01'],
    ['ZN-C02', 'First-Aid & Medical Temp Vault', 'cold_storage', 2500, false, true, 8.0, 'BIN-C02-02'],
    ['ZN-D01', 'Battery & Lubricant Hazmat Cage', 'hazmat', 2800, true, false, 20.0, 'BIN-D01-01'],
    ['ZN-D02', 'Corrugated Packaging Bulk Deck', 'bulk', 7000, false, false, 25.0, 'BIN-D02-05'],
    ['ZN-E01', 'Cross-Dock Express Dispatch', 'shipping', 4500, false, false, 24.5, 'BIN-E01-01'],
    ['ZN-E02', 'QC Quarantine & RMA Hold Area', 'quarantine', 2000, false, false, 23.0, 'BIN-E02-01'],
];
foreach ($zonesSeed as $i => $z) {
    $whId = $warehouseIds[$i % count($warehouseIds)];
    $chk = $pdo->prepare("SELECT id FROM warehouse_zones WHERE zone_code = ? LIMIT 1");
    $chk->execute([$z[0]]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO warehouse_zones (warehouse_id, zone_code, zone_name, zone_type, capacity, is_hazmat, is_cold_chain, temperature, bin_number)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([$whId, $z[0], $z[1], $z[2], $z[3], $z[4] ? 'true' : 'false', $z[5] ? 'true' : 'false', $z[6], $z[7]]);
    }
}
syncSeq($pdo, 'warehouse_zones', $isPg);
$zoneRows = $pdo->query("SELECT id, warehouse_id, zone_code, zone_name, bin_number FROM warehouse_zones ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
echo "[OK] warehouse_zones: " . activeCount($pdo, 'warehouse_zones') . "\n";

foreach ($zoneRows as $i => $zr) {
    $binNum = $zr['bin_number'] ?: ('BIN-Z' . str_pad((string)($i + 1), 2, '0', STR_PAD_LEFT));
    $chk = $pdo->prepare("SELECT id FROM warehouse_bins WHERE bin_number = ? LIMIT 1");
    $chk->execute([$binNum]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO warehouse_bins (warehouse_id, zone_id, bin_number, location_name, storage_capacity, current_stock_levels, status)
            VALUES (?, ?, ?, ?, ?, ?, 'active')
        ")->execute([(int)$zr['warehouse_id'], (int)$zr['id'], $binNum, $zr['zone_name'] . ' Rack ' . ($i + 1), 1000 + ($i * 150), 250 + ($i * 40)]);
    }
}
syncSeq($pdo, 'warehouse_bins', $isPg);
echo "[OK] warehouse_bins: " . activeCount($pdo, 'warehouse_bins') . "\n";

// ============================================================================
// 4. SUPPLIERS, SUPPLIER PERFORMANCE & PRIVACY ACKNOWLEDGEMENTS (target >= 10)
// Enum supplier_status: active, inactive, suspended
// ============================================================================
$suppliersSeed = [
    ['SUP-TS-001', 'Pacific Fleet Parts Corp.', 'Miguel Dela Cruz', 'sales@pacificfleetparts.ph', '+63 917 201 4401', '142 EDSA, Mandaluyong City', 'TIN-201-445-890', 'BDO 0045-8912-0011', 'Net 30', 'parts', 4.80, 94.50, 'SEC-2021-88401', 'compliant', '2027-06-30'],
    ['SUP-TS-002', 'Manila Tour Uniforms & Apparel Co.', 'Clarissa Mendoza', 'orders@manilatourapparel.ph', '+63 917 302 5512', '88 Shaw Blvd, Pasig City', 'TIN-302-556-901', 'BPI 3011-4420-88', 'Net 30', 'apparel', 4.70, 92.00, 'DTI-2022-45102', 'compliant', '2027-08-15'],
    ['SUP-TS-003', 'Archipelago Box & Packaging Inc.', 'Rafael Tan', 'quotes@archipelagopack.ph', '+63 918 403 6623', '25 Calamba Industrial Park, Laguna', 'TIN-403-667-012', 'Metrobank 022-7-001928-4', 'Net 45', 'packaging', 4.65, 91.20, 'SEC-2020-19204', 'compliant', '2027-09-30'],
    ['SUP-TS-004', 'IslandSafe Marine & Rescue Gear', 'Teresita Villanueva', 'support@islandsafe.ph', '+63 919 504 7734', 'M.C. Briones St, Mandaue City, Cebu', 'TIN-504-778-123', 'UnionBank 1094-2281-5520', 'Net 30', 'safety', 4.90, 96.80, 'SEC-2019-77312', 'compliant', '2027-11-30'],
    ['SUP-TS-005', 'Metro Office & Ticketing Supply', 'Kenneth Lim', 'b2b@metroofficesupply.ph', '+63 920 605 8845', '310 Quezon Ave, Quezon City', 'TIN-605-889-234', 'BDO 0078-1120-9943', 'Net 15', 'office', 4.50, 88.40, 'DTI-2023-61029', 'compliant', '2027-05-31'],
    ['SUP-TS-006', 'VisMin Cold-Chain Logistics Corp.', 'Arturo Navarro', 'dispatch@vismincoldchain.ph', '+63 917 706 9956', 'Pier 4 Road, Cebu City', 'TIN-706-990-345', 'BPI 9120-3341-77', 'Net 30', 'carrier', 4.75, 93.10, 'SEC-2021-33098', 'compliant', '2027-10-15'],
    ['SUP-TS-007', 'SolarVolt Mobility & Battery Tech', 'Janine Bautista', 'enterprise@solarvolt.ph', '+63 918 807 1067', 'Carmona Ecozone, Cavite', 'TIN-807-001-456', 'RCBC 1-209-44120-8', 'Net 45', 'equipment', 4.60, 89.70, 'SEC-2022-90451', 'compliant', '2027-07-31'],
    ['SUP-TS-008', 'Philippine GPS & Telematics Systems', 'Dennis Ocampo', 'fleet@phgps.com.ph', '+63 917 908 2178', 'BGC High Street South, Taguig', 'TIN-908-112-567', 'BDO 0012-7745-3321', 'Net 30', 'electronics', 4.85, 95.30, 'SEC-2020-66510', 'compliant', '2028-01-31'],
    ['SUP-TS-009', 'Highland Express Freight & Cargo', 'Marisol Aquino', 'ops@highlandfreight.ph', '+63 922 109 3289', 'Naguilian Rd, Baguio City', 'TIN-109-223-678', 'LandBank 0551-2209-14', 'Net 30', 'carrier', 4.40, 86.50, 'DTI-2021-51203', 'pending_review', '2027-03-15'],
    ['SUP-TS-010', 'EcoTour Amenities & Welcome Kits', 'Patricia Gomez', 'hello@ecotourkits.ph', '+63 917 210 4390', 'Alabang-Zapote Rd, Muntinlupa', 'TIN-210-334-789', 'BPI 4421-8890-12', 'Net 30', 'general', 4.78, 93.90, 'SEC-2023-22187', 'compliant', '2027-12-31'],
];
foreach ($suppliersSeed as $s) {
    $chk = $pdo->prepare("SELECT id FROM suppliers WHERE supplier_code = ? LIMIT 1");
    $chk->execute([$s[0]]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO suppliers (
                supplier_code, company_name, contact_person, email, phone, address, tax_id, bank_details,
                payment_terms, status, rating, is_archived, created_by, supplier_type, performance_score,
                business_reg_number, compliance_status, compliance_expiry
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, FALSE, ?, ?, ?, ?, ?, ?)
        ")->execute([$s[0], $s[1], $s[2], $s[3], $s[4], $s[5], $s[6], $s[7], $s[8], $s[10], $adminId, $s[9], $s[11], $s[12], $s[13], $s[14]]);
    }
}
syncSeq($pdo, 'suppliers', $isPg);
$supplierRows = $pdo->query("SELECT id, supplier_code, company_name, contact_person, email FROM suppliers WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$supplierIds = array_map(fn($r) => (int)$r['id'], $supplierRows);
echo "[OK] suppliers (active): " . activeCount($pdo, 'suppliers', 'bool') . "\n";

// Supplier Performance (target >= 10)
foreach ($supplierRows as $i => $sr) {
    if ($i >= 10) break;
    $period = '2026-Q4';
    $chk = $pdo->prepare("SELECT id FROM supplier_performance WHERE supplier_id = ? AND period = ? LIMIT 1");
    $chk->execute([(int)$sr['id'], $period]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO supplier_performance (supplier_id, period, on_time_delivery, quality_rate, response_time)
            VALUES (?, ?, ?, ?, ?)
        ")->execute([(int)$sr['id'], $period, 89.5 + ($i % 10), 92.0 + ($i % 7), round(1.8 + ($i * 0.35), 2)]);
    }
}
syncSeq($pdo, 'supplier_performance', $isPg);
echo "[OK] supplier_performance: " . activeCount($pdo, 'supplier_performance') . "\n";

// Supplier Privacy Acknowledgements (target >= 10)
foreach ($supplierRows as $i => $sr) {
    if ($i >= 10) break;
    $chk = $pdo->prepare("SELECT id FROM supplier_privacy_acknowledgements WHERE supplier_id = ? LIMIT 1");
    $chk->execute([(int)$sr['id']]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO supplier_privacy_acknowledgements (supplier_id, acknowledged_by, acknowledgement_text, policy_version, recorded_by)
            VALUES (?, ?, ?, 'v2.4-DPA-2026', ?)
        ")->execute([
            (int)$sr['id'],
            $sr['contact_person'] ?: 'Authorized Representative',
            'Confirmed compliance with Tour-Sphere Data Privacy Policy & Philippine DPA (RA 10173) for vendor procurement records.',
            $adminId
        ]);
    }
}
syncSeq($pdo, 'supplier_privacy_acknowledgements', $isPg);
echo "[OK] supplier_privacy_acknowledgements: " . activeCount($pdo, 'supplier_privacy_acknowledgements') . "\n";

// ============================================================================
// 5. PRODUCTS, WAREHOUSE INVENTORY & SERIAL NUMBERS (target >= 10 active)
// ============================================================================
$productsSeed = [
    ['SKU-00003', 'Heavy-Duty Coach Brake Pad Set', 'Ceramic front/rear brake pad kit for 45-seater tourist buses', 'Brembo Pro', 'vehicle part', 'vehicle_part', 'set', 4850.00, 3900.00, 15, 25, 38, 10, 80, 'BAR-SKU-00003', 'BP'],
    ['SKU-00004', 'Tour Van Synthetic Engine Oil 10W-40', 'Full synthetic diesel motor oil 4L jug for commuter vans', 'Shell Rimula', 'vehicle part', 'vehicle_part', 'jug', 1650.00, 1320.00, 20, 40, 64, 15, 150, 'BAR-SKU-00004', 'OIL'],
    ['SKU-00005', 'Tour Guide Polo Uniform (Navy)', 'Breathable dry-fit embroidered Tour-Sphere crew polo shirt', 'ManilaApparel', 'uniforms', 'apparel', 'pcs', 780.00, 520.00, 25, 50, 95, 20, 200, 'BAR-SKU-00005', 'UNI'],
    ['SKU-00006', 'High-Visibility Marshal Safety Vest', 'Reflective neon safety vest for terminal & pier coordinators', 'SafeCrew PH', 'uniforms', 'safety_kit', 'pcs', 420.00, 290.00, 20, 30, 14, 15, 120, 'BAR-SKU-00006', 'VST'], // Below safety for alert!
    ['SKU-00007', 'Thermal Boarding Pass Paper Rolls', '80mm x 80mm thermal paper rolls for itinerary & voucher printers', 'PaperTech', 'office supply', 'office_supply', 'box', 1250.00, 940.00, 15, 30, 52, 10, 120, 'BAR-SKU-00007', 'THM'],
    ['SKU-00008', 'Laminated Guest ID Lanyard Pack (50s)', 'Waterproof guest pouch with Tour-Sphere branded breakaway lanyard', 'MetroPrint', 'office supply', 'office_supply', 'pack', 950.00, 680.00, 20, 40, 18, 12, 100, 'BAR-SKU-00008', 'LAN'], // Reorder alert!
    ['SKU-00009', 'Island Excursion Welcome Care Kit', 'Biodegradable sunscreen, dry bag, eco-bottle, and waterproof map', 'EcoTour', 'package', 'tour_equipment', 'kit', 680.00, 460.00, 40, 80, 140, 25, 300, 'BAR-SKU-00009', 'KIT'],
    ['SKU-00010', 'Marine First-Aid & Emergency Kit', 'SOLAS-compliant waterproof medical trauma kit for boats & coaches', 'IslandSafe', 'package', 'medical', 'kit', 3450.00, 2750.00, 12, 20, 28, 8, 60, 'BAR-SKU-00010', 'MED'],
    ['SKU-00011', 'Fleet GPS Telematics Tracker 4G', 'Real-time OBD-II & hardwired vehicle GPS telemetry unit', 'PH-GPS', 'vehicle part', 'tour_equipment', 'unit', 6200.00, 4800.00, 8, 15, 22, 5, 50, 'BAR-SKU-00011', 'GPS'],
    ['SKU-00012', 'Heavy-Duty Bubble Wrap & Stretch Film', 'Industrial protective wrap roll 50cm x 100m for luggage & freight', 'ArchipelagoPack', 'package', 'consumable', 'roll', 890.00, 640.00, 20, 40, 75, 15, 180, 'BAR-SKU-00012', 'WRP'],
];
foreach ($productsSeed as $p) {
    $chk = $pdo->prepare("SELECT id FROM products WHERE sku = ? LIMIT 1");
    $chk->execute([$p[0]]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO products (
                sku, product_name, description, brand, category, item_type, unit_measure,
                unit_price, unit_cost, reorder_point, reorder_level, reorder_quantity,
                current_stock, quantity_on_hand, min_stock, safety_stock, max_stock,
                barcode, serial_number_prefix, last_serial_number, status, is_archived, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 'active', FALSE, ?)
        ")->execute([
            $p[0], $p[1], $p[2], $p[3], $p[4], $p[5], $p[6],
            $p[7], $p[8], $p[9], $p[9], $p[10],
            $p[11], $p[11], $p[12], $p[12], $p[13],
            $p[14], $p[15], $adminId
        ]);
    }
}
syncSeq($pdo, 'products', $isPg);
$productRows = $pdo->query("SELECT id, sku, product_name, brand, unit_price, unit_cost, current_stock, serial_number_prefix FROM products WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$productIds = array_map(fn($r) => (int)$r['id'], $productRows);
echo "[OK] products (active): " . activeCount($pdo, 'products', 'bool') . "\n";

// Warehouse Inventory distribution for every active product
foreach ($productRows as $i => $pr) {
    $pid = (int)$pr['id'];
    $chk = $pdo->prepare("SELECT COUNT(*) FROM warehouse_inventory WHERE product_id = ?");
    $chk->execute([$pid]);
    if ((int)$chk->fetchColumn() === 0) {
        $whId = $warehouseIds[$i % count($warehouseIds)];
        $bin = $zoneRows[$i % count($zoneRows)]['bin_number'] ?? 'BIN-A01-01';
        $qty = max(1, (int)$pr['current_stock']);
        $pdo->prepare("INSERT INTO warehouse_inventory (product_id, warehouse_id, quantity, bin_number) VALUES (?, ?, ?, ?)")
            ->execute([$pid, $whId, $qty, $bin]);
    }
}
syncSeq($pdo, 'warehouse_inventory', $isPg);
echo "[OK] warehouse_inventory: " . activeCount($pdo, 'warehouse_inventory') . "\n";

// Product Serial Numbers (target >= 10)
foreach ($productRows as $i => $pr) {
    if ($i >= 10) break;
    $prefix = !empty($pr['serial_number_prefix']) ? $pr['serial_number_prefix'] : 'SN';
    $sn = $prefix . '-2026-' . str_pad((string)($i + 101), 5, '0', STR_PAD_LEFT);
    $chk = $pdo->prepare("SELECT id FROM product_serial_numbers WHERE serial_number = ? LIMIT 1");
    $chk->execute([$sn]);
    if (!$chk->fetchColumn()) {
        $wh = $warehouseRows[$i % count($warehouseRows)];
        $pdo->prepare("
            INSERT INTO product_serial_numbers (product_id, serial_number, lot_number, status, location, warehouse_id)
            VALUES (?, ?, ?, 'available', ?, ?)
        ")->execute([(int)$pr['id'], $sn, 'LOT-2026-' . str_pad((string)($i + 1), 3, '0', STR_PAD_LEFT), $wh['name'], (int)$wh['id']]);
    }
}
syncSeq($pdo, 'product_serial_numbers', $isPg);
echo "[OK] product_serial_numbers: " . activeCount($pdo, 'product_serial_numbers') . "\n";

// ============================================================================
// 6. PURCHASE REQUISITIONS, ITEMS & QUOTES (target >= 10 active)
// Enum priority_level: low, medium, high, urgent
// Enum pr_status: draft, pending_review, approved, rejected, revision_requested, converted_to_po
// ============================================================================
$prsSeed = [
    ['PR-2026-0101', 'Q4 Coach Brake & Preventive Maintenance Kit', 'Replenishment of brake pads and oil filters for Luzon tour fleet', 'Fleet Operations', '2026-12-22', 'high', 84500.00, 'pending_review', 'Bank Transfer'],
    ['PR-2026-0102', 'Peak Season Tour Guide Crew Uniforms', '120 embroidered dry-fit polo uniforms for new holiday tour guides', 'Tour Operations', '2026-12-20', 'urgent', 62400.00, 'pending_review', 'Bank Transfer'],
    ['PR-2026-0103', 'Palawan & Boracay Guest Welcome Care Kits', '200 eco-friendly island welcome kits for Christmas departures', 'Guest Experience', '2026-12-24', 'high', 92000.00, 'approved', 'Corporate Card'],
    ['PR-2026-0104', 'Terminal Thermal Ticketing Paper Supply', 'Thermal rolls and laminated guest lanyards for 5 booking hubs', 'Ticketing & Admin', '2026-12-28', 'medium', 37500.00, 'approved', 'Check'],
    ['PR-2026-0105', 'Marine SOLAS First-Aid Trauma Kits', 'Mandatory safety kit restock for Visayas ferry and island boats', 'Maritime Safety', '2026-12-21', 'urgent', 68750.00, 'pending_review', 'Bank Transfer'],
    ['PR-2026-0106', '4G Fleet GPS Telemetry Upgrade Batch 2', '15 real-time GPS units for newly acquired commuter tour vans', 'Fleet Telematics', '2027-01-05', 'medium', 72000.00, 'approved', 'Bank Transfer'],
    ['PR-2026-0107', 'Central Hub Corrugated Packaging Bulk Order', 'Corrugated boxes and stretch film rolls for inter-island freight', 'Warehouse Ops', '2026-12-26', 'medium', 48200.00, 'converted_to_po', 'Net 30'],
    ['PR-2026-0108', 'High-Visibility Pier Marshal Safety Vests', 'Emergency replenishment of reflective vests below safety stock', 'Terminal Ops', '2026-12-19', 'urgent', 17400.00, 'pending_review', 'Cash on Delivery'],
    ['PR-2026-0109', 'Synthetic Diesel Motor Oil 10W-40 Drums', 'Quarterly preventive lubrication supply for Baguio & Clark depots', 'Fleet Maintenance', '2027-01-08', 'low', 52800.00, 'draft', 'Bank Transfer'],
    ['PR-2026-0110', 'Bohol & Cebu Cross-Dock Pallet Racking Supplies', 'Bin labels, packaging wraps, and safety signage for Visayas hubs', 'Smart Warehousing', '2027-01-10', 'medium', 31600.00, 'revision_requested', 'Check'],
];
foreach ($prsSeed as $i => $pr) {
    $chk = $pdo->prepare("SELECT id FROM purchase_requisitions WHERE pr_number = ? LIMIT 1");
    $chk->execute([$pr[0]]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO purchase_requisitions (
                pr_number, title, description, requested_by, department, required_date,
                priority, estimated_total, estimated_cost, status, review_notes,
                payment_method, is_archived, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, FALSE, ?)
        ")->execute([
            $pr[0], $pr[1], $pr[2], $adminId, $pr[3], $pr[4],
            $pr[5], $pr[6], $pr[6], $pr[7],
            $pr[7] === 'approved' ? 'Budget verified and approved for PO issuance.' : ($pr[7] === 'revision_requested' ? 'Please attach updated vendor breakdown.' : 'Awaiting procurement review.'),
            $pr[8], $adminId
        ]);
    }
}
syncSeq($pdo, 'purchase_requisitions', $isPg);
$prRows = $pdo->query("SELECT id, pr_number, estimated_total FROM purchase_requisitions WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
echo "[OK] purchase_requisitions (active): " . activeCount($pdo, 'purchase_requisitions', 'bool') . "\n";

// Requisition Items & Quotes (at least 10 each)
foreach ($prRows as $i => $prRow) {
    $prId = (int)$prRow['id'];
    $prod = $productRows[$i % count($productRows)];
    $chkItem = $pdo->prepare("SELECT COUNT(*) FROM requisition_items WHERE requisition_id = ?");
    $chkItem->execute([$prId]);
    if ((int)$chkItem->fetchColumn() === 0) {
        $qty = 10 + ($i * 5);
        $pdo->prepare("INSERT INTO requisition_items (requisition_id, product_id, quantity, unit_price, notes) VALUES (?, ?, ?, ?, ?)")
            ->execute([$prId, (int)$prod['id'], $qty, (float)$prod['unit_price'], 'Standard operational requisition line item']);
    }
    $chkQuote = $pdo->prepare("SELECT COUNT(*) FROM requisition_quotes WHERE requisition_id = ?");
    $chkQuote->execute([$prId]);
    if ((int)$chkQuote->fetchColumn() === 0) {
        $supId = $supplierIds[$i % count($supplierIds)];
        $quoted = round(((float)$prRow['estimated_total'] > 0 ? (float)$prRow['estimated_total'] : 25000.0) * 0.96, 2);
        $pdo->prepare("
            INSERT INTO requisition_quotes (requisition_id, supplier_id, quoted_price, currency, lead_time_days, warranty_terms, quality_score, delivery_score, total_score, status, notes)
            VALUES (?, ?, ?, 'PHP', ?, '12 Months Warranty', ?, ?, ?, ?, 'Formal supplier quotation submitted')
        ")->execute([$prId, $supId, $quoted, 4 + ($i % 6), 92.5, 94.0, 93.25, $i % 3 === 0 ? 'awarded' : 'submitted']);
    }
}
syncSeq($pdo, 'requisition_items', $isPg);
syncSeq($pdo, 'requisition_quotes', $isPg);
echo "[OK] requisition_items: " . activeCount($pdo, 'requisition_items') . " | requisition_quotes: " . activeCount($pdo, 'requisition_quotes') . "\n";

// ============================================================================
// 7. PROCUREMENT CONTRACTS (target >= 10 active)
// Enum contract_status: draft, pending_approval, active, expired, terminated
// Enum contract_approval_status: pending_review, approved, rejected
// ============================================================================
$contractsSeed = [
    ['CTR-2026-001', 'Annual Fleet Spare Parts Master Supply Agreement', 'Preferred pricing & 24-hour dispatch for coach and van brake/engine parts', '2026-01-15', '2027-01-14', 1850000.00, 'active', 'approved'],
    ['CTR-2026-002', 'Tour Crew Uniforms & Seasonal Apparel SLA', 'Annual supply of embroidered polos, rain jackets, and safety vests', '2026-03-01', '2027-02-28', 640000.00, 'active', 'approved'],
    ['CTR-2026-003', 'Inter-Island Corrugated Packaging Framework', 'Volume-discounted corrugated boxes, pallet wrap, and labeling consumables', '2026-04-01', '2027-03-31', 520000.00, 'active', 'approved'],
    ['CTR-2026-004', 'Marine Safety & Emergency First-Aid Compliance Contract', 'Certified SOLAS first-aid kits, life vests, and annual recertification', '2026-02-01', '2027-01-05', 980000.00, 'active', 'approved'], // Expiring soon!
    ['CTR-2026-005', 'Nationwide Cold-Chain Charter & Reefer Freight SLA', 'Temperature-controlled island transfers for Cebu, Palawan, and Boracay', '2026-05-01', '2027-04-30', 2150000.00, 'active', 'approved'],
    ['CTR-2026-006', 'Office & Booking Terminal Consumables Contract', 'Thermal boarding rolls, guest lanyards, and ticketing supplies', '2026-06-01', '2027-05-31', 410000.00, 'active', 'approved'],
    ['CTR-2026-007', 'EV Mobility & Lithium Battery Maintenance Contract', 'Preventive replacement & warranty coverage for e-bike and shuttle batteries', '2026-07-01', '2027-06-30', 1420000.00, 'active', 'approved'],
    ['CTR-2026-008', 'Fleet GPS Telematics & Cloud Monitoring Subscription', 'Hardware maintenance and 4G live fleet tracking across 50 vehicles', '2026-08-01', '2027-07-31', 790000.00, 'pending_approval', 'pending_review'],
    ['CTR-2026-009', 'Highland & Northern Luzon Express Cargo SLA', 'Dedicated daily cargo run between Manila, Clark, and Baguio depots', '2026-09-01', '2027-08-31', 860000.00, 'active', 'approved'],
    ['CTR-2026-010', 'Eco-Friendly Guest Welcome Kits Blanket PO Agreement', 'Sustainable tour guest kits for peak holiday and summer itineraries', '2026-10-01', '2027-09-30', 590000.00, 'draft', 'pending_review'],
];
foreach ($contractsSeed as $i => $c) {
    $chk = $pdo->prepare("SELECT id FROM procurement_contracts WHERE contract_number = ? LIMIT 1");
    $chk->execute([$c[0]]);
    if (!$chk->fetchColumn()) {
        $supId = $supplierIds[$i % count($supplierIds)];
        $pdo->prepare("
            INSERT INTO procurement_contracts (
                contract_number, supplier_id, title, description, start_date, end_date,
                total_value, status, approval_status, is_archived, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, FALSE, ?)
        ")->execute([$c[0], $supId, $c[1], $c[2], $c[3], $c[4], $c[5], $c[6], $c[7], $adminId]);
    }
}
syncSeq($pdo, 'procurement_contracts', $isPg);
$contractIds = $pdo->query("SELECT id FROM procurement_contracts WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
echo "[OK] procurement_contracts (active): " . activeCount($pdo, 'procurement_contracts', 'bool') . "\n";

// ============================================================================
// 8. PURCHASE ORDERS & PO ITEMS (target >= 10 active)
// Enum po_status: draft, pending, approved, rejected, shipped, received, completed, cancelled
// Enum approval_status: pending_review, approved, rejected, revision_requested
// ============================================================================
$posSeed = [
    ['PO-2026-1001', '2026-11-28', '2026-12-06', '2026-12-05', 145500.00, 'completed', 'approved', 'Bank Transfer', 'matched', 'DR-2026-1001', 'INV-SUP-1001'],
    ['PO-2026-1002', '2026-12-01', '2026-12-09', '2026-12-08', 88400.00, 'received', 'approved', 'Bank Transfer', 'matched', 'DR-2026-1002', 'INV-SUP-1002'],
    ['PO-2026-1003', '2026-12-03', '2026-12-12', '2026-12-11', 64200.00, 'received', 'approved', 'Net 30', 'matched', 'DR-2026-1003', 'INV-SUP-1003'],
    ['PO-2026-1004', '2026-12-05', '2026-12-18', null, 112000.00, 'shipped', 'approved', 'Bank Transfer', 'pending', 'DR-2026-1004', 'INV-SUP-1004'],
    ['PO-2026-1005', '2026-12-07', '2026-12-20', null, 95600.00, 'shipped', 'approved', 'Corporate Card', 'pending', 'DR-2026-1005', 'INV-SUP-1005'],
    ['PO-2026-1006', '2026-12-09', '2026-12-22', null, 73800.00, 'approved', 'approved', 'Net 30', 'pending', null, null],
    ['PO-2026-1007', '2026-12-10', '2026-12-24', null, 58900.00, 'approved', 'approved', 'Check', 'pending', null, null],
    ['PO-2026-1008', '2026-12-12', '2026-12-27', null, 129000.00, 'pending', 'pending_review', 'Bank Transfer', 'pending', null, null],
    ['PO-2026-1009', '2026-12-13', '2026-12-29', null, 46500.00, 'pending', 'pending_review', 'Cash on Delivery', 'pending', null, null],
    ['PO-2026-1010', '2026-12-14', '2027-01-03', null, 82300.00, 'completed', 'approved', 'Bank Transfer', 'matched', 'DR-2026-1010', 'INV-SUP-1010'],
];
foreach ($posSeed as $i => $po) {
    $chk = $pdo->prepare("SELECT id FROM purchase_orders WHERE po_number = ? LIMIT 1");
    $chk->execute([$po[0]]);
    if (!$chk->fetchColumn()) {
        $supId = $supplierIds[$i % count($supplierIds)];
        $wh = $warehouseRows[$i % count($warehouseRows)];
        $subtotal = round($po[4] / 1.12, 2);
        $tax = round($po[4] - $subtotal, 2);
        $fulfillment = in_array($po[5], ['completed', 'received'], true) ? 'fulfilled' : ($po[5] === 'shipped' ? 'in_transit' : 'open');
        $pdo->prepare("
            INSERT INTO purchase_orders (
                po_number, supplier_id, warehouse_id, order_date, issue_date, expected_delivery, actual_delivery,
                subtotal, tax_amount, total_amount, currency, status, approval_status, payment_method,
                shipping_address, billing_address, terms, notes, fulfillment_status,
                delivery_receipt_ref, vendor_invoice_ref, three_way_matching_status,
                is_archived, created_by, approved_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PHP', ?, ?, ?, ?, 'Tour-Sphere HQ, Makati City', 'Net 30', 'Standard logistics procurement order', ?, ?, ?, ?, FALSE, ?, ?)
        ")->execute([
            $po[0], $supId, (int)$wh['id'], $po[1], $po[1], $po[2], $po[3],
            $subtotal, $tax, $po[4], $po[5], $po[6], $po[7],
            $wh['name'] . ', ' . $wh['location'], $fulfillment,
            $po[9], $po[10], $po[8],
            $adminId, $po[6] === 'approved' ? $adminId : null
        ]);
    }
}
syncSeq($pdo, 'purchase_orders', $isPg);
$poRows = $pdo->query("SELECT id, po_number, supplier_id, warehouse_id, status, expected_delivery FROM purchase_orders WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
echo "[OK] purchase_orders (active): " . activeCount($pdo, 'purchase_orders', 'bool') . "\n";

// PO Items & Inventory Batches (target >= 10 each)
foreach ($poRows as $i => $poRow) {
    $poId = (int)$poRow['id'];
    $prod = $productRows[$i % count($productRows)];
    $whId = (int)($poRow['warehouse_id'] ?: $warehouseIds[$i % count($warehouseIds)]);
    $supId = (int)($poRow['supplier_id'] ?: $supplierIds[$i % count($supplierIds)]);

    $chkPoi = $pdo->prepare("SELECT id FROM purchase_order_items WHERE po_id = ? LIMIT 1");
    $chkPoi->execute([$poId]);
    $poItemId = (int)($chkPoi->fetchColumn() ?: 0);
    if (!$poItemId) {
        $qty = 20 + ($i * 5);
        $recv = in_array($poRow['status'], ['received', 'completed'], true) ? $qty : 0;
        $up = (float)$prod['unit_price'] > 0 ? (float)$prod['unit_price'] : 850.00;
        $pdo->prepare("
            INSERT INTO purchase_order_items (po_id, product_id, quantity, received_quantity, unit_price, total_price, expected_date)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ")->execute([$poId, (int)$prod['id'], $qty, $recv, $up, round($qty * $up, 2), $poRow['expected_delivery']]);
        $poItemId = (int)$pdo->lastInsertId();
    }

    // Seed Inventory Batch for each PO (10+ batches)
    $batchNo = 'BCH-2026-' . str_pad((string)($i + 1), 3, '0', STR_PAD_LEFT);
    $chkB = $pdo->prepare("SELECT id FROM inventory_batches WHERE batch_number = ? LIMIT 1");
    $chkB->execute([$batchNo]);
    if (!$chkB->fetchColumn()) {
        $expiry = ($i < 2)
            ? date('Y-m-d', strtotime('+' . (12 + $i * 7) . ' days')) // Expiring within 30 days for alert!
            : date('Y-m-d', strtotime('+' . (120 + $i * 35) . ' days'));
        $recQty = 25 + ($i * 5);
        $availQty = max(5, $recQty - ($i * 2));
        $pdo->prepare("
            INSERT INTO inventory_batches (
                receipt_number, po_id, po_item_id, product_id, supplier_id, warehouse_id,
                batch_number, received_quantity, available_quantity, expiry_date,
                brand_snapshot, quality_status, quality_notes, received_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'accepted', 'Passed incoming warehouse QA inspection.', ?)
        ")->execute([
            'RCP-2026-' . str_pad((string)($i + 101), 4, '0', STR_PAD_LEFT),
            $poId, $poItemId, (int)$prod['id'], $supId, $whId,
            $batchNo, $recQty, $availQty, $expiry,
            $prod['brand'] ?: 'Tour-Sphere Approved', $adminId
        ]);
    }
}
syncSeq($pdo, 'purchase_order_items', $isPg);
syncSeq($pdo, 'inventory_batches', $isPg);
echo "[OK] purchase_order_items: " . activeCount($pdo, 'purchase_order_items') . " | inventory_batches: " . activeCount($pdo, 'inventory_batches') . "\n";

// ============================================================================
// 9. STOCK MOVEMENTS (inventory_transactions) & INCIDENTS (target >= 10 each)
// Enum inventory_transaction_type: receiving, issuance, adjustment, transfer, return
// ============================================================================
$txSeed = [
    ['receiving', 40, 10, 50, 'PO-2026-1001', 'Initial inbound receiving from Pacific Fleet Parts'],
    ['receiving', 60, 20, 80, 'PO-2026-1002', 'Seasonal crew uniform delivery checked into Zone B02'],
    ['issuance', 12, 50, 38, 'TOUR-MNL-401', 'Issued brake kits to Metro Manila fleet maintenance bay'],
    ['issuance', 25, 165, 140, 'TOUR-PPS-882', 'Dispatched welcome care kits for Palawan holiday tour group'],
    ['transfer', 15, 79, 64, 'TRF-CRK-014', 'Inter-warehouse transfer from Manila Hub to Clark Depot'],
    ['adjustment', 5, 47, 52, 'ADJ-CYC-2026-01', 'Cycle count reconciliation adjustment'],
    ['return', 4, 24, 28, 'RET-CEB-009', 'Returned unused marine first-aid kits from Bohol charter'],
    ['issuance', 18, 93, 75, 'DIS-BTG-112', 'Issued packaging wrap rolls to Batangas Ro-Ro staging'],
    ['receiving', 15, 7, 22, 'PO-2026-1003', 'Received 4G GPS telemetry trackers into Clark Depot'],
    ['transfer', 10, 105, 95, 'TRF-DVO-021', 'Transferred tour crew polo uniforms to Davao Cross-Dock'],
];
$curTx = activeCount($pdo, 'inventory_transactions');
if ($curTx < 10) {
    foreach ($txSeed as $i => $tx) {
        $chk = $pdo->prepare("SELECT id FROM inventory_transactions WHERE reference_document = ? LIMIT 1");
        $chk->execute([$tx[4]]);
        if (!$chk->fetchColumn()) {
            $prod = $productRows[$i % count($productRows)];
            $whId = $warehouseIds[$i % count($warehouseIds)];
            $pdo->prepare("
                INSERT INTO inventory_transactions (product_id, transaction_type, quantity, previous_balance, new_balance, reference_document, warehouse_id, notes, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([(int)$prod['id'], $tx[0], $tx[1], $tx[2], $tx[3], $tx[4], $whId, $tx[5], $adminId]);
        }
    }
}
syncSeq($pdo, 'inventory_transactions', $isPg);
echo "[OK] inventory_transactions: " . activeCount($pdo, 'inventory_transactions') . "\n";

$incidentsSeed = [
    ['INC-2026-001', 2, 'damaged_uniform', 'Torn crew polo shirts during pier rainstorm transfer', 'resolved', 'Written off & replaced'],
    ['INC-2026-002', 3, 'expired_emergency_kit', 'Expired antiseptic items identified during quarterly audit', 'resolved', 'Disposed per medical SOP'],
    ['INC-2026-003', 5, 'obsolete_marketing_kit', 'Outdated 2025 holiday brochure inserts', 'resolved', 'Recycled'],
    ['INC-2026-004', 1, 'broken_spare_part', 'Cracked brake pad ceramic lining found on unboxing', 'open', 'Pending vendor claim'],
    ['INC-2026-005', 4, 'tour_shrinkage', 'Unreturned lanyards from Boracay group departure', 'resolved', 'Logged to tour shrinkage'],
    ['INC-2026-006', 2, 'general_loss', 'Water-damaged corrugated boxes at Pier 2 bay', 'resolved', 'Scrapped'],
    ['INC-2026-007', 1, 'broken_spare_part', 'Defective GPS harness cable on bench test', 'open', 'RMA initiated'],
    ['INC-2026-008', 3, 'damaged_uniform', 'Stained safety vests from oil drum spill', 'resolved', 'Written off'],
    ['INC-2026-009', 2, 'expired_emergency_kit', 'Sunscreen sachets past shelf-life in Palawan depot', 'resolved', 'Disposed'],
    ['INC-2026-010', 6, 'general_loss', 'Crushed thermal paper rolls during courier transit', 'open', 'Carrier claim filed'],
];
foreach ($incidentsSeed as $i => $inc) {
    $chk = $pdo->prepare("SELECT id FROM inventory_incidents WHERE incident_number = ? LIMIT 1");
    $chk->execute([$inc[0]]);
    if (!$chk->fetchColumn()) {
        $prod = $productRows[$i % count($productRows)];
        $whId = $warehouseIds[$i % count($warehouseIds)];
        $pdo->prepare("
            INSERT INTO inventory_incidents (incident_number, product_id, warehouse_id, quantity, issue_type, description, status, resolution, created_by, resolved_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([$inc[0], (int)$prod['id'], $whId, $inc[1], $inc[2], $inc[3], $inc[4], $inc[5], $adminId, $inc[4] === 'resolved' ? $adminId : null]);
    }
}
syncSeq($pdo, 'inventory_incidents', $isPg);
echo "[OK] inventory_incidents: " . activeCount($pdo, 'inventory_incidents') . "\n";

// ============================================================================
// 10. BIDDING TENDERS & BIDDING BIDS (target >= 10 active tenders & >= 10 bids)
// ============================================================================
$tendersSeed = [
    ['TND-SUP-2026-001', '45-Seater Tourist Bus Brake & Suspension Parts', 'contract_tender', 'road', 'Certified Vendor Distribution Hub', 'Metro Manila Central Hub (WH-MNL-01)', 'vehicle part', '60 sets', 180000.00, 'open', 'vehicle part', 60, 'sets', 'urgent'],
    ['TND-SUP-2026-002', 'Peak Season Tour Crew Dry-Fit Uniforms', 'contract_tender', 'road', 'Certified Vendor Distribution Hub', 'Clark Freeport Aviation Depot (WH-CRK-02)', 'uniforms', '250 pcs', 135000.00, 'open', 'uniforms', 250, 'pcs', 'normal'],
    ['TND-SUP-2026-003', 'Corrugated Export & Luggage Packaging Boxes', 'spot_auction', 'road', 'Certified Vendor Distribution Hub', 'Cebu Maritime Inter-Island Hub (WH-CEB-03)', 'package', '1000 pcs', 55000.00, 'open', 'package', 1000, 'pcs', 'urgent'],
    ['TND-SUP-2026-004', 'Thermal Boarding Pass & Itinerary Paper Bulk', 'contract_tender', 'road', 'Certified Vendor Distribution Hub', 'Davao Southern Cross-Dock (WH-DVO-04)', 'office supply', '120 boxes', 110000.00, 'open', 'office supply', 120, 'boxes', 'normal'],
    ['TND-SUP-2026-005', 'Manila to Cebu Inter-Island Ro-Ro Freight Run', 'spot_auction', 'ocean', 'Manila North Harbor', 'Cebu Maritime Inter-Island Hub (WH-CEB-03)', 'General Tour Supplies', '2x 20ft FCL', 95000.00, 'open', 'package', 2, 'containers', 'urgent'],
    ['TND-SUP-2026-006', 'Palawan Cold-Chain Refreshment & Medical Air Cargo', 'spot_auction', 'air', 'NAIA Cargo Terminal 3', 'Palawan Island Tour Depot (WH-PPS-06)', 'Cold-Chain Amenities', '1,800 kg', 78000.00, 'open', 'package', 1800, 'kg', 'urgent'],
    ['TND-SUP-2026-007', 'High-Visibility Pier Marshal Safety Vests', 'contract_tender', 'road', 'Certified Vendor Distribution Hub', 'Batangas Ro-Ro Consolidation (WH-BTG-05)', 'uniforms', '150 pcs', 48000.00, 'open', 'uniforms', 150, 'pcs', 'normal'],
    ['TND-SUP-2026-008', 'Synthetic Diesel Motor Oil Quarterly Fleet Supply', 'contract_tender', 'road', 'Certified Vendor Distribution Hub', 'Baguio Highland Fleet Store (WH-BGO-08)', 'vehicle part', '180 jugs', 235000.00, 'open', 'vehicle part', 180, 'jugs', 'normal'],
    ['TND-SUP-2026-009', 'Boracay & Iloilo Express Island Charter Haulage', 'spot_auction', 'ocean', 'Batangas Port Pier 2', 'Boracay Caticlan Staging Hub (WH-MPH-07)', 'Tour Excursion Gear', '15 pallets', 64000.00, 'awarded', 'package', 15, 'pallets', 'normal'],
    ['TND-SUP-2026-010', '4G Fleet GPS Telematics & Installation Bundle', 'contract_tender', 'road', 'Certified Vendor Distribution Hub', 'Metro Manila Central Hub (WH-MNL-01)', 'vehicle part', '30 units', 150000.00, 'awarded', 'vehicle part', 30, 'units', 'normal'],
];
foreach ($tendersSeed as $i => $t) {
    $chk = $pdo->prepare("SELECT id FROM bidding_tenders WHERE tender_code = ? LIMIT 1");
    $chk->execute([$t[0]]);
    if (!$chk->fetchColumn()) {
        $whId = $warehouseIds[$i % count($warehouseIds)];
        $deadline = date('Y-m-d H:i:s', strtotime('+' . (7 + $i * 3) . ' days'));
        $awardedCarrier = $t[9] === 'awarded' ? $supplierRows[$i % count($supplierRows)]['company_name'] : null;
        $awardedCarrierId = $t[9] === 'awarded' ? (int)$supplierRows[$i % count($supplierRows)]['id'] : null;
        $awardedRate = $t[9] === 'awarded' ? round($t[8] * 0.91, 2) : null;
        $pdo->prepare("
            INSERT INTO bidding_tenders (
                tender_code, title, tender_type, transport_mode, origin, destination, cargo_type,
                estimated_volume, target_rate, currency, deadline, service_level_req, status,
                awarded_carrier_id, awarded_carrier_name, awarded_rate, notes,
                is_archived, created_by, category, quantity_needed, unit_measure, urgency, destination_warehouse_id
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'PHP', ?, 'ISO-certified delivery with 98% on-time SLA and full POD.', ?, ?, ?, ?, 'Posted via Tour-Sphere Strategic Sourcing Portal.', FALSE, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $t[0], $t[1], $t[2], $t[3], $t[4], $t[5], $t[6],
            $t[7], $t[8], $deadline, $t[9],
            $awardedCarrierId, $awardedCarrier, $awardedRate,
            $adminId, $t[10], $t[11], $t[12], $t[13], $whId
        ]);
    }
}
syncSeq($pdo, 'bidding_tenders', $isPg);
$tenderRows = $pdo->query("SELECT id, tender_code, target_rate, quantity_needed, status FROM bidding_tenders WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
echo "[OK] bidding_tenders (active): " . activeCount($pdo, 'bidding_tenders', 'bool') . "\n";

// Bidding Bids (at least 10 bids across active tenders)
foreach ($tenderRows as $i => $tr) {
    $tid = (int)$tr['id'];
    $chk = $pdo->prepare("SELECT COUNT(*) FROM bidding_bids WHERE tender_id = ?");
    $chk->execute([$tid]);
    if ((int)$chk->fetchColumn() === 0) {
        $sup = $supplierRows[$i % count($supplierRows)];
        $bidAmt = round(((float)$tr['target_rate'] > 0 ? (float)$tr['target_rate'] : 50000.0) * (0.89 + ($i % 5) * 0.02), 2);
        $bidStatus = $tr['status'] === 'awarded' ? 'awarded' : 'submitted';
        $pdo->prepare("
            INSERT INTO bidding_bids (
                tender_id, carrier_id, carrier_name, bid_amount, currency, transit_time_days,
                carrier_score, cost_score, composite_score, service_level, notes, status,
                quoted_qty, supplier_email, payment_terms
            ) VALUES (?, ?, ?, ?, 'PHP', ?, ?, ?, ?, 'Express Door-to-Hub SLA', 'Includes insurance & full tracking.', ?, ?, ?, 'Net 30')
        ")->execute([
            $tid, (int)$sup['id'], $sup['company_name'], $bidAmt, 2 + ($i % 5),
            91.0 + ($i % 7), 93.5, 92.25, $bidStatus,
            (int)($tr['quantity_needed'] ?: 10), $sup['email'] ?: 'bids@supplier.ph'
        ]);
    }
}
syncSeq($pdo, 'bidding_bids', $isPg);
echo "[OK] bidding_bids: " . activeCount($pdo, 'bidding_bids') . "\n";

// ============================================================================
// 11. OPERATIONAL SUPPLY REQUESTS (target >= 10 active, is_archived = 0)
// ============================================================================
$opReqsSeed = [
    ['REQ-FLT-202612-101', 'fleet_transportation', 'vehicle part', 'Coach Heavy-Duty Alternator Assembly', 6, 'units', 78000.00, 'Metro Manila Central Hub', 'urgent', 'Preventive replacement ahead of December peak tours', 'pending', 'Fleet Operations Lead'],
    ['REQ-OPS-202612-102', 'tour_operations', 'uniforms', 'Waterproof Tour Guide Windbreakers', 45, 'pcs', 40500.00, 'Baguio Highland Fleet Store', 'normal', 'Rainy highland season gear for tour guides', 'pending', 'Luzon Tour Coordinator'],
    ['REQ-FLT-202612-103', 'fleet_transportation', 'vehicle part', 'Commuter Van Radial Tires 195R15C', 24, 'pcs', 115200.00, 'Clark Freeport Aviation Depot', 'urgent', 'Scheduled tire tread replacement for 6 vans', 'sourcing', 'Clark Fleet Supervisor'],
    ['REQ-OPS-202612-104', 'tour_operations', 'package', 'Island Snorkeling & Dry-Bag Guest Bundles', 120, 'kits', 72000.00, 'Palawan Island Tour Depot', 'normal', 'El Nido & Coron holiday tour allocations', 'pending', 'Palawan Operations Mgr'],
    ['REQ-OPS-202612-105', 'tour_operations', 'office supply', 'RFID Boarding Vouchers & Lanyards', 500, 'sets', 27500.00, 'Cebu Maritime Inter-Island Hub', 'normal', 'Cebu-Bohol ferry departure check-in supplies', 'approved', 'Visayas Ticketing Lead'],
    ['REQ-FLT-202612-106', 'fleet_transportation', 'vehicle part', 'Diesel Fuel Filters & Air Cleaner Kits', 40, 'sets', 44000.00, 'Davao Southern Cross-Dock', 'normal', 'Quarterly PMS servicing for Mindanao coaches', 'pending', 'Mindanao Fleet Tech'],
    ['REQ-OPS-202612-107', 'tour_operations', 'package', 'Portable First-Aid Refill Pouches', 60, 'kits', 39000.00, 'Boracay Caticlan Staging Hub', 'urgent', 'Safety compliance refill before holiday surge', 'sourcing', 'Boracay Safety Officer'],
    ['REQ-OPS-202612-108', 'tour_operations', 'uniforms', 'Reflective Pier Coordinator Safety Vests', 35, 'pcs', 14700.00, 'Batangas Ro-Ro Consolidation', 'urgent', 'Nighttime Ro-Ro boarding visibility requirement', 'pending', 'Batangas Pier Lead'],
    ['REQ-FLT-202612-109', 'fleet_transportation', 'office supply', 'Vehicle Trip Logbooks & Dispatch Clipboards', 80, 'pcs', 12800.00, 'Iloilo Western Visayas Depot', 'normal', 'Standardized driver dispatch compliance logs', 'fulfilled', 'Iloilo Dispatch Officer'],
    ['REQ-OPS-202612-110', 'tour_operations', 'package', 'Biodegradable Insulated Beverage Coolers', 30, 'units', 54000.00, 'Bohol Panglao Excursion Hub', 'normal', 'Day-tour cold refreshment transport boxes', 'pending', 'Bohol Tour Supervisor'],
];
foreach ($opReqsSeed as $r) {
    $chk = $pdo->prepare("SELECT id FROM operational_supply_requests WHERE request_code = ? LIMIT 1");
    $chk->execute([$r[0]]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO operational_supply_requests (
                request_code, source_module, category, item_name, quantity_needed, unit_measure,
                estimated_cost, destination, urgency, justification, status, requested_by, created_by, is_archived
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
        ")->execute([$r[0], $r[1], $r[2], $r[3], $r[4], $r[5], $r[6], $r[7], $r[8], $r[9], $r[10], $r[11], $adminId]);
    }
}
syncSeq($pdo, 'operational_supply_requests', $isPg);
echo "[OK] operational_supply_requests (active): " . activeCount($pdo, 'operational_supply_requests', 'int') . "\n";

// ============================================================================
// 12. CORPORATE INTERDEPARTMENTAL REQUESTS (target >= 10 active, is_archived = 0)
// ============================================================================
$corpReqsSeed = [
    ['CRQ-FIN-202612-101', 'finance', 'Budget Allocation', 'Q4 Peak Season Freight & Fuel Contingency Fund', 450000.00, 0, '2026-12-20', 'urgent', 'Supply Chain & Inventory Employee', 'Cover express Ro-Ro charters and air cargo surcharges during Christmas surge', 'pending'],
    ['CRQ-FAC-202612-102', 'facilities_admin', 'Warehouse Personnel', 'Additional Night-Shift Receiving Clerks (Manila Hub)', 0.00, 4, '2026-12-19', 'urgent', 'Supply Chain & Inventory Employee', 'Handle 24/7 inbound holiday container deliveries at Parañaque hub', 'pending'],
    ['CRQ-FIN-202612-103', 'finance', 'Capital Expenditure', 'Barcode Handheld PDA Scanners (10 Units)', 185000.00, 0, '2026-12-28', 'normal', 'Supply Chain & Inventory Employee', 'Upgrade bin-to-bin QR scanning accuracy across Cebu and Clark depots', 'approved'],
    ['CRQ-FAC-202612-104', 'facilities_admin', 'Driver & Courier Staff', 'Seasonal Inter-Hub Delivery Van Drivers', 0.00, 3, '2026-12-22', 'high', 'Supply Chain & Inventory Employee', 'Support daily shuttle stock runs between Manila, Clark, and Batangas', 'pending'],
    ['CRQ-FIN-202612-105', 'finance', 'Vendor Settlement Advance', 'Marine Safety Gear Immediate PO Release', 120000.00, 0, '2026-12-21', 'urgent', 'Supply Chain & Inventory Employee', 'Expedite SOLAS first-aid kit procurement prior to coast guard audit', 'approved'],
    ['CRQ-FAC-202612-106', 'facilities_admin', 'QA & Audit Staff', 'Temporary Inventory Cycle-Count Auditors', 0.00, 2, '2026-12-29', 'normal', 'Supply Chain & Inventory Employee', 'Year-end physical stock reconciliation across all 10 warehouse sites', 'pending'],
    ['CRQ-FIN-202612-107', 'finance', 'Facility Maintenance Budget', 'Cold-Chain Vault Compressor Preventive Servicing', 95000.00, 0, '2026-12-26', 'high', 'Supply Chain & Inventory Employee', 'Maintain 4°C compliance in Palawan and Boracay staging cold rooms', 'pending'],
    ['CRQ-FAC-202612-108', 'facilities_admin', 'Forklift Operators', 'Certified Reach-Truck Operators for Clark Depot', 0.00, 2, '2027-01-04', 'normal', 'Supply Chain & Inventory Employee', 'Support high-rack spare parts picking operations', 'approved'],
    ['CRQ-FIN-202612-109', 'finance', 'Insurance & Compliance', 'Annual Cargo Transit & Warehouse All-Risk Insurance', 310000.00, 0, '2027-01-10', 'normal', 'Supply Chain & Inventory Employee', 'Renew inter-island marine and road freight insurance coverage for 2027', 'pending'],
    ['CRQ-FAC-202612-110', 'facilities_admin', 'Safety & Hazmat Coordinator', 'Dedicated Hazmat Storage Officer (Iloilo Depot)', 0.00, 1, '2027-01-08', 'normal', 'Supply Chain & Inventory Employee', 'Oversee lithium battery and lubricant storage compliance', 'pending'],
];
foreach ($corpReqsSeed as $cr) {
    $chk = $pdo->prepare("SELECT id FROM corporate_interdepartmental_requests WHERE request_code = ? LIMIT 1");
    $chk->execute([$cr[0]]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO corporate_interdepartmental_requests (
                request_code, target_module, request_type, title, amount_requested, headcount_requested,
                required_date, urgency, department_unit, justification, status, created_by, is_archived
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
        ")->execute([$cr[0], $cr[1], $cr[2], $cr[3], $cr[4], $cr[5], $cr[6], $cr[7], $cr[8], $cr[9], $cr[10], $adminId]);
    }
}
syncSeq($pdo, 'corporate_interdepartmental_requests', $isPg);
echo "[OK] corporate_interdepartmental_requests (active): " . activeCount($pdo, 'corporate_interdepartmental_requests', 'int') . "\n";

// ============================================================================
// 13. SHIPMENTS (target >= 10 active)
// Enum shipment_mode: air, ocean, rail, road
// Enum shipment_status: pending, in_transit, delayed, delivered, cancelled
// ============================================================================
$shipmentsSeed = [
    ['SHP-2026-001', 'FastCargo Logistics Express', 'FCG-PH-884101', 'road', 'Mandaluyong City, Metro Manila', 'Metro Manila Central Hub', '2026-12-03 08:00:00+08', '2026-12-05 15:00:00+08', '2026-12-05 14:15:00+08', 'delivered', 4200.00, 'Delivered intact with signed POD'],
    ['SHP-2026-002', 'TransLuzon Freight Haulers', 'TLZ-PH-884102', 'road', 'Pasig City, Metro Manila', 'Clark Freeport Aviation Depot', '2026-12-06 07:30:00+08', '2026-12-08 16:00:00+08', '2026-12-08 15:10:00+08', 'delivered', 6800.00, 'Uniform crates checked in at Clark Gate 3'],
    ['SHP-2026-003', 'Apex Maritime & Land Transport', 'APX-SEA-884103', 'ocean', 'Manila North Harbor', 'Cebu Maritime Inter-Island Hub', '2026-12-10 18:00:00+08', '2026-12-13 09:00:00+08', '2026-12-13 08:40:00+08', 'delivered', 28500.00, '20ft container cleared Cebu terminal'],
    ['SHP-2026-004', 'VisMin Cold-Chain Logistics Corp.', 'VMC-AIR-884104', 'air', 'NAIA Cargo Terminal 3', 'Palawan Island Tour Depot', '2026-12-14 06:00:00+08', '2026-12-16 12:00:00+08', null, 'in_transit', 19400.00, 'Temperature-monitored 4°C consignment'],
    ['SHP-2026-005', 'Apex Maritime & Land Transport', 'APX-RORO-884105', 'ocean', 'Batangas Port Pier 2', 'Boracay Caticlan Staging Hub', '2026-12-14 14:00:00+08', '2026-12-16 18:00:00+08', null, 'in_transit', 15200.00, 'Ro-Ro vessel MV Island Star'],
    ['SHP-2026-006', 'Highland Express Freight & Cargo', 'HLE-RD-884106', 'road', 'Clark Freeport Zone, Pampanga', 'Baguio Highland Fleet Store', '2026-12-13 09:00:00+08', '2026-12-15 17:00:00+08', null, 'delayed', 7900.00, 'Minor weather slowdown along Marcos Highway'],
    ['SHP-2026-007', 'FastCargo Logistics Express', 'FCG-SEA-884107', 'ocean', 'Cebu Port Terminal B', 'Davao Southern Cross-Dock', '2026-12-15 10:00:00+08', '2026-12-18 14:00:00+08', null, 'in_transit', 22600.00, 'Spare parts and safety gear replenishment'],
    ['SHP-2026-008', 'TransLuzon Freight Haulers', 'TLZ-RD-884108', 'road', 'Calamba Industrial Park, Laguna', 'Batangas Ro-Ro Consolidation', '2026-12-16 08:00:00+08', '2026-12-17 12:00:00+08', null, 'pending', 5100.00, 'Scheduled pickup for corrugated packaging'],
    ['SHP-2026-009', 'VisMin Cold-Chain Logistics Corp.', 'VMC-SEA-884109', 'ocean', 'Manila South Harbor', 'Iloilo Western Visayas Depot', '2026-12-16 20:00:00+08', '2026-12-19 10:00:00+08', null, 'pending', 24300.00, 'Hazmat-certified battery & oil cargo'],
    ['SHP-2026-010', 'FastCargo Logistics Express', 'FCG-AIR-884110', 'air', 'Mactan-Cebu Cargo Hub', 'Bohol Panglao Excursion Hub', '2026-12-15 07:00:00+08', '2026-12-16 11:00:00+08', null, 'in_transit', 11800.00, 'Urgent guest welcome kits & lanyards'],
];
foreach ($shipmentsSeed as $i => $sh) {
    $chk = $pdo->prepare("SELECT id FROM shipments WHERE shipment_id = ? LIMIT 1");
    $chk->execute([$sh[0]]);
    if (!$chk->fetchColumn()) {
        $poId = (int)$poRows[$i % count($poRows)]['id'];
        $pdo->prepare("
            INSERT INTO shipments (
                shipment_id, po_id, carrier, tracking_number, mode, origin, destination,
                departure_date, expected_arrival, actual_arrival, status, freight_cost, notes,
                is_archived, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, FALSE, ?)
        ")->execute([$sh[0], $poId, $sh[1], $sh[2], $sh[3], $sh[4], $sh[5], $sh[6], $sh[7], $sh[8], $sh[9], $sh[10], $sh[11], $adminId]);
    }
}
syncSeq($pdo, 'shipments', $isPg);
$shipmentIds = $pdo->query("SELECT id FROM shipments WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
echo "[OK] shipments (active): " . activeCount($pdo, 'shipments', 'bool') . "\n";

// ============================================================================
// 14. DOCUMENTS (target >= 10 active)
// Enum document_type: bol, packing_list, invoice, customs, certificate, contract, report
// Enum document_status: draft, pending, approved, rejected
// ============================================================================
$docsSeed = [
    ['DOC-2026-0101', 'bol', 'Bill of Lading — Manila to Cebu FCL Container', 'Signed marine bill of lading for inter-island freight SHP-2026-003', 'shipments', 'approved', 'verified'],
    ['DOC-2026-0102', 'packing_list', 'Packing List — PO-2026-1001 Fleet Brake Kits', 'Detailed carton count, gross weight, and SKU manifest', 'purchase_orders', 'approved', 'verified'],
    ['DOC-2026-0103', 'invoice', 'Commercial Invoice — Pacific Fleet Parts Corp.', 'VAT-inclusive commercial invoice matched against DR-2026-1001', 'purchase_orders', 'approved', 'verified'],
    ['DOC-2026-0104', 'certificate', 'SOLAS Marine First-Aid Compliance Certificate', 'Coast Guard & DOH safety certification for island boat medical kits', 'suppliers', 'approved', 'verified'],
    ['DOC-2026-0105', 'contract', 'Signed Master SLA — VisMin Cold-Chain Logistics', 'Executed 12-month cold-chain transport agreement CTR-2026-005', 'contracts', 'approved', 'verified'],
    ['DOC-2026-0106', 'bol', 'Air Waybill — NAIA to Puerto Princesa Cold-Chain', 'Express air cargo waybill for SHP-2026-004 Palawan transfer', 'shipments', 'pending', 'pending'],
    ['DOC-2026-0107', 'packing_list', 'Packing Manifest — Boracay Ro-Ro Staging Cargo', '15-pallet itemized loading list for MV Island Star', 'shipments', 'pending', 'pending'],
    ['DOC-2026-0108', 'customs', 'PEZA Freeport Gate Pass — Clark Aviation Depot', 'Authorized customs/freeport transfer clearance for WH-CRK-02', 'warehouses', 'pending', 'pending'],
    ['DOC-2026-0109', 'invoice', 'Supplier Invoice — Archipelago Box & Packaging', 'Pending 3-way match verification for PO-2026-1004', 'purchase_orders', 'pending', 'pending'],
    ['DOC-2026-0110', 'report', 'Q4 Warehouse Safety & Cycle Count Audit Report', 'Consolidated stock valuation and cold-chain compliance report', 'inventory', 'draft', 'pending'],
];
foreach ($docsSeed as $i => $d) {
    $chk = $pdo->prepare("SELECT id FROM documents WHERE document_number = ? LIMIT 1");
    $chk->execute([$d[0]]);
    if (!$chk->fetchColumn()) {
        $relId = match ($d[4]) {
            'shipments' => (int)$shipmentIds[$i % count($shipmentIds)],
            'purchase_orders' => (int)$poRows[$i % count($poRows)]['id'],
            'contracts' => (int)$contractIds[$i % count($contractIds)],
            'suppliers' => (int)$supplierIds[$i % count($supplierIds)],
            default => (int)$warehouseIds[$i % count($warehouseIds)],
        };
        $pdo->prepare("
            INSERT INTO documents (
                document_number, document_type, title, description, file_path, file_url,
                related_module, reference_type, related_id, status, verification_status,
                verified_by, verified_at, is_archived, created_by, uploaded_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, FALSE, ?, ?)
        ")->execute([
            $d[0], $d[1], $d[2], $d[3],
            'uploads/documents/' . strtolower($d[0]) . '.pdf',
            '/uploads/documents/' . strtolower($d[0]) . '.pdf',
            $d[4], $d[4], $relId, $d[5], $d[6],
            $d[6] === 'verified' ? $adminId : null,
            $d[6] === 'verified' ? date('Y-m-d H:i:s') : null,
            $adminId, $adminId
        ]);
    }
}
syncSeq($pdo, 'documents', $isPg);
echo "[OK] documents (active): " . activeCount($pdo, 'documents', 'bool') . "\n";

// ============================================================================
// 15. TOUR OPERATIONS SUB-MODULES (top up all to >= 10 active too!)
// ============================================================================
// Fleet Vehicles (5 -> 10)
$vehiclesSeed = [
    ['TS-BUS-006', 'coach', 'Higer', 'KLQ6129', 2024, 'NAA-6021', 42500, 'km', 'active'],
    ['TS-VAN-007', 'van', 'Toyota', 'HiAce Super Grandia', 2025, 'NBB-7032', 18900, 'km', 'active'],
    ['TS-VAN-008', 'van', 'Nissan', 'NV350 Urvan Premium', 2024, 'NCC-8043', 31200, 'km', 'active'],
    ['TS-BOAT-009', 'vessel', 'SeaCraft', 'Island Explorer 40', 2023, 'PCG-9054', 1420, 'hours', 'active'],
    ['TS-TRK-010', 'truck', 'Isuzu', 'NLR 77 Wing Van', 2025, 'NDD-1065', 22800, 'km', 'active'],
];
foreach ($vehiclesSeed as $v) {
    $chk = $pdo->prepare("SELECT id FROM fleet_vehicles WHERE unit_code = ? LIMIT 1");
    $chk->execute([$v[0]]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO fleet_vehicles (unit_code, unit_type, make, model, model_year, registration, meter_reading, meter_unit, status, notes, is_archived)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active Tour-Sphere fleet unit', 0)
        ")->execute($v);
    }
}
syncSeq($pdo, 'fleet_vehicles', $isPg);
$vehicleIds = $pdo->query("SELECT id FROM fleet_vehicles WHERE is_archived = 0 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);

// Fleet Parts (5 -> 10)
$fleetPartsSeed = [
    ['FP-ALT-106', '24V Heavy-Duty Bus Alternator', 'electrical', 'OEM-HG-2401', 'Higer KLQ6129, Yutong ZK6122', 'coach', 6, 3, 4, 14500.00, 'BIN-A02-01', 1, 2500.00],
    ['FP-FLT-107', 'Primary Diesel Fuel Water Separator', 'engine', 'OEM-TY-23390', 'Toyota HiAce, Isuzu NLR', 'van,truck', 28, 10, 20, 1150.00, 'BIN-A02-02', 0, 0.00],
    ['FP-TIR-108', 'All-Season Commercial Tire 195R15C', 'tires', 'OEM-BS-195R', 'Toyota HiAce, Nissan Urvan', 'van', 16, 8, 12, 4800.00, 'BIN-A02-03', 0, 0.00],
    ['FP-IMP-109', 'Marine Outboard Impeller Repair Kit', 'marine', 'OEM-YM-6CE', 'SeaCraft Island Explorer', 'vessel', 5, 4, 6, 3200.00, 'BIN-C01-04', 0, 0.00],
    ['FP-BAT-110', 'Deep-Cycle AGM Fleet Battery 12V 100Ah', 'electrical', 'OEM-MT-100AGM', 'All Tour Vans & Coaches', 'coach,van', 9, 5, 8, 8900.00, 'BIN-D01-02', 1, 1200.00],
];
foreach ($fleetPartsSeed as $i => $fp) {
    $chk = $pdo->prepare("SELECT id FROM fleet_parts WHERE part_number = ? LIMIT 1");
    $chk->execute([$fp[0]]);
    if (!$chk->fetchColumn()) {
        $supId = $supplierIds[$i % count($supplierIds)];
        $pdo->prepare("
            INSERT INTO fleet_parts (part_number, part_name, category, oem_number, compatible_models, unit_types, on_hand, min_critical, reorder_qty, unit_cost, supplier_id, bin_location, is_core_tracked, core_charge, is_archived)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
        ")->execute([$fp[0], $fp[1], $fp[2], $fp[3], $fp[4], $fp[5], $fp[6], $fp[7], $fp[8], $fp[9], $supId, $fp[10], $fp[11], $fp[12]]);
    }
}
syncSeq($pdo, 'fleet_parts', $isPg);
$fleetPartIds = $pdo->query("SELECT id FROM fleet_parts WHERE is_archived = 0 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);

// Fleet Service Schedules (4 -> 10)
$curFss = activeCount($pdo, 'fleet_service_schedules');
for ($i = $curFss; $i < 10; $i++) {
    $pdo->prepare("
        INSERT INTO fleet_service_schedules (vehicle_id, part_id, task_name, parts_per_service, interval_meter, interval_days, last_service_date, last_service_meter, next_due_date, next_due_meter, status, notes)
        VALUES (?, ?, ?, 2, 10000, 90, ?, ?, ?, ?, 'scheduled', 'Standard preventive maintenance schedule')
    ")->execute([
        (int)$vehicleIds[$i % count($vehicleIds)],
        (int)$fleetPartIds[$i % count($fleetPartIds)],
        'PMS Preventive Service #' . ($i + 1),
        date('Y-m-d', strtotime('-60 days')),
        15000 + ($i * 2500),
        date('Y-m-d', strtotime('+' . (10 + $i * 5) . ' days')),
        25000 + ($i * 2500)
    ]);
}
syncSeq($pdo, 'fleet_service_schedules', $isPg);

// Demand Forecasting (forecast_consumables 5 -> 10, forecast_booking_curve 5 -> 10)
$fcSeed = [
    ['Biodegradable Reef-Safe Sunscreen Sachet', 'sachet', 1.0, 'island_hopping', 7, 0.95, 420],
    ['Refillable Tour-Sphere Eco Water Bottle', 'pcs', 1.0, 'city_heritage', 10, 0.95, 310],
    ['Waterproof Phone Dry Pouch', 'pcs', 1.0, 'island_hopping', 7, 0.90, 260],
    ['Disposable Rain Poncho (Highland Tours)', 'pcs', 0.8, 'mountain_trek', 5, 0.95, 190],
    ['Motion Sickness & Electrolyte Relief Pack', 'pack', 0.5, 'island_hopping', 7, 0.98, 280],
];
foreach ($fcSeed as $i => $fc) {
    $chk = $pdo->prepare("SELECT id FROM forecast_consumables WHERE item_name = ? LIMIT 1");
    $chk->execute([$fc[0]]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO forecast_consumables (product_id, item_name, unit, usage_per_pax, tour_type, lead_time_days, service_level, manual_on_hand, is_archived)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)
        ")->execute([(int)$productIds[$i % count($productIds)], $fc[0], $fc[1], $fc[2], $fc[3], $fc[4], $fc[5], $fc[6]]);
    }
}
syncSeq($pdo, 'forecast_consumables', $isPg);

$curCurve = activeCount($pdo, 'forecast_booking_curve');
$tourTypes = ['island_hopping', 'city_heritage', 'mountain_trek', 'cultural_food', 'corporate_mice'];
for ($i = $curCurve; $i < 10; $i++) {
    $dep = date('Y-m-d', strtotime('+' . (5 + $i * 4) . ' days'));
    $pdo->prepare("
        INSERT INTO forecast_booking_curve (departure_date, tour_type, booked_pax, expected_pax, source, external_ref, snapshot_date)
        VALUES (?, ?, ?, ?, 'booking_engine', ?, ?)
    ")->execute([$dep, $tourTypes[$i % count($tourTypes)], 45 + ($i * 12), 65 + ($i * 14), 'BK-SYNC-' . (100 + $i), date('Y-m-d')]);
}
syncSeq($pdo, 'forecast_booking_curve', $isPg);

// Tour Kits (2 -> 10), Components (0 -> 10), Reservations (1 -> 10)
$kitsSeed = [
    ['TK-ISL-003', 'Palawan Lagoon Premium Kit', 'Dry bag, reef-safe sunscreen, towel, and snorkel mouthpiece', 'island_hopping', 1.0, 85, 25, 10],
    ['TK-CTY-004', 'Intramuros Heritage Walking Kit', 'Audio headset pouch, foldable fan, eco-bottle, and city map', 'city_heritage', 1.0, 110, 30, 15],
    ['TK-MTN-005', 'Cordillera Highland Trekking Kit', 'Thermal poncho, trail first-aid pouch, and reflector badge', 'mountain_trek', 1.0, 60, 18, 8],
    ['TK-VIP-006', 'Executive Corporate MICE Welcome Pack', 'Branded lanyard, power-bank pouch, notepad, and bottled water', 'corporate_mice', 1.0, 95, 40, 12],
    ['TK-BOR-007', 'Boracay Sunset Sailing Safety Pack', 'Dry sack, LED safety whistle, and guest voucher band', 'island_hopping', 1.0, 75, 20, 10],
    ['TK-CEB-008', 'Cebu Canyoneering Adventure Gear Kit', 'Helmet liner, waterproof phone pouch, and hydration pack', 'mountain_trek', 1.0, 50, 15, 5],
    ['TK-BOH-009', 'Bohol Countryside Family Tour Kit', 'Sun visor, cooling wipes, itinerary pass, and eco-bottle', 'city_heritage', 1.0, 90, 22, 14],
    ['TK-DVO-010', 'Davao Eco-Park Explorer Bundle', 'Insect repellent pack, field map, and reusable tumbler', 'cultural_food', 1.0, 70, 16, 6],
];
foreach ($kitsSeed as $i => $tk) {
    $chk = $pdo->prepare("SELECT id FROM tour_kits WHERE kit_code = ? LIMIT 1");
    $chk->execute([$tk[0]]);
    if (!$chk->fetchColumn()) {
        $whId = $warehouseIds[$i % count($warehouseIds)];
        $pdo->prepare("
            INSERT INTO tour_kits (kit_code, kit_name, description, tour_type, kits_per_pax, warehouse_id, assembled_qty, reserved_qty, issued_qty, status, is_archived, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', 0, ?)
        ")->execute([$tk[0], $tk[1], $tk[2], $tk[3], $tk[4], $whId, $tk[5], $tk[6], $tk[7], $adminId]);
    }
}
syncSeq($pdo, 'tour_kits', $isPg);
$kitIds = $pdo->query("SELECT id FROM tour_kits WHERE is_archived = 0 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);

foreach ($kitIds as $i => $kid) {
    $chkComp = $pdo->prepare("SELECT COUNT(*) FROM tour_kit_components WHERE kit_id = ?");
    $chkComp->execute([(int)$kid]);
    if ((int)$chkComp->fetchColumn() === 0) {
        $pdo->prepare("INSERT INTO tour_kit_components (kit_id, product_id, quantity, is_reusable) VALUES (?, ?, ?, ?)")
            ->execute([(int)$kid, (int)$productIds[$i % count($productIds)], 1 + ($i % 3), $i % 2]);
    }
}
syncSeq($pdo, 'tour_kit_components', $isPg);

$curRes = activeCount($pdo, 'tour_kit_reservations');
$guides = ['Marco Reyes', 'Liza Soberano-Cruz', 'Paolo Villanueva', 'Grace Bautista', 'Andres Navarro', 'Bianca Santos', 'Carlo Mendoza', 'Nina Lopez', 'Jerome Tan', 'Mae Lim'];
for ($i = $curRes; $i < 10; $i++) {
    $resCode = 'TKR-2026-' . str_pad((string)($i + 101), 4, '0', STR_PAD_LEFT);
    $chk = $pdo->prepare("SELECT id FROM tour_kit_reservations WHERE reservation_code = ? LIMIT 1");
    $chk->execute([$resCode]);
    if (!$chk->fetchColumn()) {
        $pax = 18 + ($i * 4);
        $pdo->prepare("
            INSERT INTO tour_kit_reservations (reservation_code, kit_id, tour_reference, departure_date, pax_count, kits_reserved, kits_returned, status, guide_name, notes, created_by)
            VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, 'Pre-allocated tour kit reservation', ?)
        ")->execute([$resCode, (int)$kitIds[$i % count($kitIds)], 'TOUR-2026-' . (500 + $i), date('Y-m-d', strtotime('+' . (3 + $i * 2) . ' days')), $pax, $pax, $i % 3 === 0 ? 'issued' : 'reserved', $guides[$i % count($guides)], $adminId]);
    }
}
syncSeq($pdo, 'tour_kit_reservations', $isPg);

// Assets Register (5 -> 10) & Asset Checkouts (2 -> 10)
$assetsSeed = [
    ['AST-SAT-006', 'Iridium 9575 Satellite Communicator #2', 'communications', 'SN-IR-957502', 'BAR-AST-006', 'RFID-006', 'Palawan Island Tour Depot', '2025-04-10', 85000.00, 12000.00, 60, 'available', 'excellent'],
    ['AST-OXY-007', 'Portable Emergency Oxygen Resuscitator #3', 'safety', 'SN-OX-441003', 'BAR-AST-007', 'RFID-007', 'Boracay Caticlan Staging Hub', '2025-06-15', 42000.00, 5000.00, 48, 'checked_out', 'good'],
    ['AST-DRN-008', 'DJI Mavic 3 Enterprise Survey Drone', 'media', 'SN-DJ-332008', 'BAR-AST-008', 'RFID-008', 'Metro Manila Central Hub', '2025-08-20', 215000.00, 35000.00, 36, 'available', 'excellent'],
    ['AST-GEN-009', 'Honda EU22i Silent Inverter Generator', 'power', 'SN-HD-220009', 'BAR-AST-009', 'RFID-009', 'Baguio Highland Fleet Store', '2025-02-12', 78000.00, 15000.00, 72, 'available', 'good'],
    ['AST-PDA-010', 'Zebra TC57 Rugged Barcode PDA Scanner #4', 'warehouse', 'SN-ZB-570010', 'BAR-AST-010', 'RFID-010', 'Cebu Maritime Inter-Island Hub', '2025-09-01', 64000.00, 8000.00, 48, 'checked_out', 'excellent'],
];
foreach ($assetsSeed as $a) {
    $chk = $pdo->prepare("SELECT id FROM assets_register WHERE asset_tag = ? LIMIT 1");
    $chk->execute([$a[0]]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO assets_register (
                asset_tag, asset_name, category, serial_number, barcode, rfid_tag, home_location,
                acquisition_date, acquisition_cost, salvage_value, useful_life_months,
                depreciation_method, gl_asset_account, gl_accum_account, gl_expense_account,
                status, condition_rating, maintenance_interval_days, next_maintenance_date, is_archived
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'straight_line', '1510-Equipment', '1590-AccumDepr', '6410-DeprExp', ?, ?, 90, ?, 0)
        ")->execute([$a[0], $a[1], $a[2], $a[3], $a[4], $a[5], $a[6], $a[7], $a[8], $a[9], $a[10], $a[11], $a[12], date('Y-m-d', strtotime('+45 days'))]);
    }
}
syncSeq($pdo, 'assets_register', $isPg);
$assetIds = $pdo->query("SELECT id FROM assets_register WHERE is_archived = 0 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);

$curCk = activeCount($pdo, 'asset_checkouts');
for ($i = $curCk; $i < 10; $i++) {
    $pdo->prepare("
        INSERT INTO asset_checkouts (asset_id, assignee_name, assignee_role, tour_reference, expected_return, condition_out, notes, checked_out_by)
        VALUES (?, ?, 'Tour Lead', ?, ?, 'good', 'Issued for field operations custody', ?)
    ")->execute([(int)$assetIds[$i % count($assetIds)], $guides[$i % count($guides)], 'TOUR-AST-' . (200 + $i), date('Y-m-d', strtotime('+' . (4 + $i) . ' days')), $adminId]);
}
syncSeq($pdo, 'asset_checkouts', $isPg);

// QC Inspections (2 -> 10), RMA Requests (2 -> 10), Vendor Disputes (1 -> 10)
$batchIds = $pdo->query("SELECT id FROM inventory_batches ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
$curQc = activeCount($pdo, 'qc_inspections');
for ($i = $curQc; $i < 10; $i++) {
    $qcNo = 'QC-2026-' . str_pad((string)($i + 101), 4, '0', STR_PAD_LEFT);
    $chk = $pdo->prepare("SELECT id FROM qc_inspections WHERE inspection_number = ? LIMIT 1");
    $chk->execute([$qcNo]);
    if (!$chk->fetchColumn()) {
        $defects = ($i % 4 === 0) ? 2 : 0;
        $res = $defects > 0 ? 'conditional' : 'passed';
        $pdo->prepare("
            INSERT INTO qc_inspections (inspection_number, po_id, batch_id, product_id, supplier_id, lot_quantity, sample_size, defects_found, acceptance_number, result, disposition, inspector_name, notes, inspected_by)
            VALUES (?, ?, ?, ?, ?, 100, 20, ?, 1, ?, ?, 'QA Officer Athena', 'Incoming AQL Level II inspection completed', ?)
        ")->execute([
            $qcNo,
            (int)$poRows[$i % count($poRows)]['id'],
            !empty($batchIds) ? (int)$batchIds[$i % count($batchIds)] : null,
            (int)$productIds[$i % count($productIds)],
            (int)$supplierIds[$i % count($supplierIds)],
            $defects, $res, $defects > 0 ? 'rework' : 'accept', $adminId
        ]);
    }
}
syncSeq($pdo, 'qc_inspections', $isPg);
$qcIds = $pdo->query("SELECT id FROM qc_inspections ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);

$curRma = activeCount($pdo, 'rma_requests');
$rmaStatuses = ['requested', 'received', 'under_review', 'approved', 'completed'];
for ($i = $curRma; $i < 10; $i++) {
    $rmaNo = 'RMA-2026-' . str_pad((string)($i + 101), 4, '0', STR_PAD_LEFT);
    $chk = $pdo->prepare("SELECT id FROM rma_requests WHERE rma_number = ? LIMIT 1");
    $chk->execute([$rmaNo]);
    if (!$chk->fetchColumn()) {
        $pdo->prepare("
            INSERT INTO rma_requests (rma_number, source, requester_name, contact, tour_reference, product_id, supplier_id, warehouse_id, quantity, reason, description, status, disposition, credit_expected, created_by)
            VALUES (?, 'warehouse_qc', ?, '+63 917 555 01' || ?, ?, ?, ?, ?, ?, 'damaged_in_transit', 'Minor packaging/item defect logged on receipt', ?, 'replace', ?, ?)
        ")->execute([
            $rmaNo, $guides[$i % count($guides)], str_pad((string)$i, 2, '0', STR_PAD_LEFT),
            'TOUR-RMA-' . (300 + $i),
            (int)$productIds[$i % count($productIds)],
            (int)$supplierIds[$i % count($supplierIds)],
            (int)$warehouseIds[$i % count($warehouseIds)],
            2 + ($i % 5), $rmaStatuses[$i % count($rmaStatuses)], 2500.00 + ($i * 750), $adminId
        ]);
    }
}
syncSeq($pdo, 'rma_requests', $isPg);
$rmaIds = $pdo->query("SELECT id FROM rma_requests ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);

$curDisp = activeCount($pdo, 'vendor_disputes');
for ($i = $curDisp; $i < 10; $i++) {
    $dispNo = 'DSP-2026-' . str_pad((string)($i + 101), 4, '0', STR_PAD_LEFT);
    $chk = $pdo->prepare("SELECT id FROM vendor_disputes WHERE dispute_number = ? LIMIT 1");
    $chk->execute([$dispNo]);
    if (!$chk->fetchColumn()) {
        $claimed = 4500.00 + ($i * 1200);
        $resolved = $i % 2 === 0;
        $pdo->prepare("
            INSERT INTO vendor_disputes (dispute_number, supplier_id, rma_id, inspection_id, po_id, dispute_type, amount_claimed, amount_settled, description, status, resolution_notes, opened_by, resolved_at)
            VALUES (?, ?, ?, ?, ?, 'quality_defect', ?, ?, 'Formal supplier quality claim linked to incoming QC/RMA', ?, ?, ?, ?)
        ")->execute([
            $dispNo,
            (int)$supplierIds[$i % count($supplierIds)],
            (int)$rmaIds[$i % count($rmaIds)],
            (int)$qcIds[$i % count($qcIds)],
            (int)$poRows[$i % count($poRows)]['id'],
            $claimed, $resolved ? $claimed : 0.00,
            $resolved ? 'settled' : 'open',
            $resolved ? 'Credit memo approved by supplier.' : 'Under supplier review.',
            $adminId, $resolved ? date('Y-m-d H:i:s') : null
        ]);
    }
}
syncSeq($pdo, 'vendor_disputes', $isPg);

// Service Allotments (4 -> 10)
$scIds = $pdo->query("SELECT id FROM service_contracts ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
$rtIds = $pdo->query("SELECT id FROM service_rate_tiers ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
if (!empty($scIds)) {
    $curAllot = activeCount($pdo, 'service_allotments');
    for ($i = $curAllot; $i < 10; $i++) {
        $sDate = date('Y-m-d', strtotime('+' . (8 + $i * 3) . ' days'));
        $rDate = date('Y-m-d', strtotime('+' . (3 + $i * 2) . ' days'));
        $pdo->prepare("
            INSERT INTO service_allotments (contract_id, service_date, units_allotted, units_sold, units_released, release_date, rate_tier_id, rate, status, notes)
            VALUES (?, ?, ?, ?, 0, ?, ?, ?, 'open', 'Peak holiday tour service allotment block')
        ")->execute([
            (int)$scIds[$i % count($scIds)],
            $sDate,
            20 + ($i * 5),
            8 + ($i * 2),
            $rDate,
            !empty($rtIds) ? (int)$rtIds[$i % count($rtIds)] : null,
            3200.00 + ($i * 450)
        ]);
    }
    syncSeq($pdo, 'service_allotments', $isPg);
}

echo "\n=== FINAL ACTIVE ROW COUNTS (Accounts untouched) ===\n";
$summary = [
    ['inventory_groups', null],
    ['warehouses', 'bool'],
    ['warehouse_zones', null],
    ['warehouse_bins', null],
    ['products', 'bool'],
    ['warehouse_inventory', null],
    ['inventory_batches', null],
    ['product_serial_numbers', null],
    ['inventory_transactions', null],
    ['inventory_incidents', null],
    ['suppliers', 'bool'],
    ['supplier_performance', null],
    ['supplier_privacy_acknowledgements', null],
    ['purchase_requisitions', 'bool'],
    ['requisition_items', null],
    ['requisition_quotes', null],
    ['bidding_tenders', 'bool'],
    ['bidding_bids', null],
    ['operational_supply_requests', 'int'],
    ['corporate_interdepartmental_requests', 'int'],
    ['procurement_contracts', 'bool'],
    ['purchase_orders', 'bool'],
    ['purchase_order_items', null],
    ['documents', 'bool'],
    ['shipments', 'bool'],
    ['fleet_vehicles', 'int'],
    ['fleet_parts', 'int'],
    ['fleet_service_schedules', null],
    ['forecast_consumables', 'int'],
    ['forecast_booking_curve', null],
    ['tour_kits', 'int'],
    ['tour_kit_components', null],
    ['tour_kit_reservations', null],
    ['assets_register', 'int'],
    ['asset_checkouts', null],
    ['qc_inspections', null],
    ['rma_requests', null],
    ['vendor_disputes', null],
    ['service_allotments', null],
    ['audit_logs', null],
    ['users (UNTOUCHED)', 'bool'],
];
foreach ($summary as [$tbl, $arch]) {
    $realTbl = str_replace(' (UNTOUCHED)', '', $tbl);
    echo sprintf("%-42s => %d\n", $tbl, activeCount($pdo, $realTbl, $arch));
}
