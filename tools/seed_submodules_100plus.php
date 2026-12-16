<?php
declare(strict_types=1);

/**
 * tools/seed_submodules_100plus.php
 * Fast, idempotent, batched PostgreSQL seeder that populates AT LEAST 105 realistic
 * active records across EVERY sub-module in Tour-Sphere / GlobalSCM, while leaving
 * the `users` (accounts) table untouched.
 */

require_once __DIR__ . '/../config/database.php';

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
$isPg = in_array($driver, ['pgsql', 'postgres', 'postgresql'], true);
$TARGET = 105;

echo "=== Tour-Sphere 100+ Sub-Module Batched Seeder (Target: >= {$TARGET} active rows, Accounts untouched) ===\n";
echo "Driver: {$driver} | Host: {$host} | DB: {$dbName}\n\n";

function syncSeq(PDO $pdo, string $table, bool $isPg): void {
    if (!$isPg) return;
    try {
        $pdo->exec("SELECT setval(pg_get_serial_sequence('{$table}', 'id'), COALESCE((SELECT MAX(id) FROM {$table}), 1))");
    } catch (Throwable $e) {}
}

function activeCount(PDO $pdo, string $table, ?string $arch = null): int {
    if ($arch === 'bool') return (int)$pdo->query("SELECT COUNT(*) FROM \"{$table}\" WHERE is_archived = FALSE")->fetchColumn();
    if ($arch === 'int')  return (int)$pdo->query("SELECT COUNT(*) FROM \"{$table}\" WHERE is_archived = 0")->fetchColumn();
    return (int)$pdo->query("SELECT COUNT(*) FROM \"{$table}\"")->fetchColumn();
}

/**
 * Fast multi-row batch insert (chunks of 50 rows per query) with ON CONFLICT DO NOTHING on PostgreSQL.
 */
function batchInsert(PDO $pdo, string $table, array $columns, array $rows, bool $isPg): void {
    if (empty($rows)) return;
    $colSql = implode(', ', array_map(fn($c) => "\"{$c}\"", $columns));
    $colCount = count($columns);
    $rowPlaceholder = '(' . implode(', ', array_fill(0, $colCount, '?')) . ')';

    foreach (array_chunk($rows, 50) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), $rowPlaceholder));
        $sql = "INSERT INTO \"{$table}\" ({$colSql}) VALUES {$placeholders}" . ($isPg ? " ON CONFLICT DO NOTHING" : "");
        $flat = [];
        foreach ($chunk as $r) {
            foreach ($r as $v) {
                $flat[] = $v;
            }
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($flat);
    }
    syncSeq($pdo, $table, $isPg);
}

$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);

$cities = [
    ['Metro Manila', 'Parañaque City', 14.4793, 121.0198],
    ['Clark Freeport', 'Pampanga', 15.1859, 120.5474],
    ['Cebu City', 'Cebu', 10.3157, 123.8854],
    ['Davao City', 'Davao del Sur', 7.1907, 125.4553],
    ['Batangas City', 'Batangas', 13.7565, 121.0583],
    ['Puerto Princesa', 'Palawan', 9.7392, 118.7353],
    ['Caticlan / Boracay', 'Aklan', 11.9245, 121.9532],
    ['Baguio City', 'Benguet', 16.4023, 120.5960],
    ['Iloilo City', 'Iloilo', 10.7202, 122.5621],
    ['Panglao / Tagbilaran', 'Bohol', 9.5792, 123.7453],
    ['Cagayan de Oro', 'Misamis Oriental', 8.4542, 124.6319],
    ['Legazpi City', 'Albay', 13.1391, 123.7438],
    ['Subic Bay', 'Zambales', 14.8292, 120.2828],
    ['Bacoor', 'Cavite', 14.4624, 120.9645],
    ['Bacolod City', 'Negros Occidental', 10.6765, 122.9509],
];

$brands = ['Brembo Pro', 'Shell Rimula', 'ManilaApparel', 'SafeCrew PH', 'PaperTech', 'MetroPrint', 'EcoTour', 'IslandSafe', 'PH-GPS', 'ArchipelagoPack', 'Yutong OEM', 'Denso PH'];
$categories = ['vehicle part', 'office supply', 'uniforms', 'package', 'packaging materials'];
$itemTypes = ['vehicle_part', 'office_supply', 'apparel', 'tour_equipment', 'safety_kit', 'consumable', 'medical', 'general'];
$units = ['pcs', 'set', 'box', 'kit', 'pack', 'roll', 'jug', 'unit'];
$payTerms = ['Net 15', 'Net 30', 'Net 45', 'COD', '50% Advance'];
$payMethods = ['cash', 'digital_cash', 'credit'];
$supTypes = ['parts', 'apparel', 'packaging', 'safety', 'office', 'carrier', 'equipment', 'electronics', 'general'];
$guides = ['Marco Reyes', 'Liza Cruz', 'Paolo Villanueva', 'Grace Bautista', 'Andres Navarro', 'Bianca Santos', 'Carlo Mendoza', 'Nina Lopez', 'Jerome Tan', 'Mae Lim', 'Rafael Aquino', 'Sofia Morales'];

// ============================================================================
// 1. INVENTORY GROUPS (>= 105)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'inventory_groups'));
if ($need > 0) {
    $rows = [];
    $prefixes = ['Fleet', 'Island Tour', 'Cold-Chain', 'Safety & Marine', 'Terminal Ticketing', 'VIP Guest', 'Express Freight', 'Highland Ops', 'Warehouse Packaging', 'Telematics'];
    for ($i = 1; $i <= $need + 5; $i++) {
        $rows[] = [$prefixes[$i % count($prefixes)] . ' Logistics Group #' . str_pad((string)($i + 20), 3, '0', STR_PAD_LEFT)];
    }
    batchInsert($pdo, 'inventory_groups', ['group_name'], $rows, $isPg);
}
$groupIds = $pdo->query("SELECT id FROM inventory_groups ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
echo "[OK] inventory_groups: " . activeCount($pdo, 'inventory_groups') . "\n";

// ============================================================================
// 2. WAREHOUSES (>= 105 active)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'warehouses', 'bool'));
if ($need > 0) {
    $whTypes = ['standard', 'cold_chain', 'hazmat'];
    $whStatuses = ['active', 'active', 'active', 'active', 'maintenance'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $c = $cities[$i % count($cities)];
        $code = 'WH-PH-' . str_pad((string)($i + 100), 4, '0', STR_PAD_LEFT);
        $cap = 10000 + (($i % 15) * 3500);
        $util = (int)round($cap * (0.35 + (($i % 5) * 0.11)));
        $rows[] = [
            $code,
            "{$c[0]} Regional Logistics Depot #{$i}",
            "Logistics Ave, {$c[0]}, {$c[1]}",
            "{$c[0]} Cargo Bay " . (($i % 6) + 1),
            $cap,
            $util,
            (int)$groupIds[$i % count($groupIds)],
            $whTypes[$i % count($whTypes)],
            $whStatuses[$i % count($whStatuses)],
            $isPg ? 'false' : 0,
        ];
    }
    batchInsert($pdo, 'warehouses', ['warehouse_code', 'name', 'location', 'location_name', 'capacity', 'current_utilization', 'group_id', 'type', 'status', 'is_archived'], $rows, $isPg);
}
$warehouseRows = $pdo->query("SELECT id, warehouse_code, name, location FROM warehouses WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$warehouseIds = array_map(fn($r) => (int)$r['id'], $warehouseRows);
echo "[OK] warehouses: " . activeCount($pdo, 'warehouses', 'bool') . "\n";

// ============================================================================
// 3. WAREHOUSE ZONES & BINS (>= 105 each)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'warehouse_zones'));
if ($need > 0) {
    $zTypes = ['receiving', 'storage', 'picking', 'cold_storage', 'hazmat', 'bulk', 'shipping', 'quarantine'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $zt = $zTypes[$i % count($zTypes)];
        $isCold = ($zt === 'cold_storage');
        $isHaz = ($zt === 'hazmat');
        $temp = $isCold ? (2.5 + ($i % 5)) : (21.0 + ($i % 5));
        $rows[] = [
            $warehouseIds[$i % count($warehouseIds)],
            'ZN-PH-' . str_pad((string)($i + 100), 4, '0', STR_PAD_LEFT),
            ucwords(str_replace('_', ' ', $zt)) . " Zone #" . ($i + 10),
            $zt,
            1500 + (($i % 10) * 500),
            $isHaz ? 'true' : 'false',
            $isCold ? 'true' : 'false',
            $temp,
            'BIN-P' . str_pad((string)($i + 100), 4, '0', STR_PAD_LEFT),
        ];
    }
    batchInsert($pdo, 'warehouse_zones', ['warehouse_id', 'zone_code', 'zone_name', 'zone_type', 'capacity', 'is_hazmat', 'is_cold_chain', 'temperature', 'bin_number'], $rows, $isPg);
}
$zoneRows = $pdo->query("SELECT id, warehouse_id, zone_code, zone_name, bin_number FROM warehouse_zones ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
echo "[OK] warehouse_zones: " . activeCount($pdo, 'warehouse_zones') . "\n";

$need = max(0, $TARGET - activeCount($pdo, 'warehouse_bins'));
if ($need > 0) {
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $zr = $zoneRows[$i % count($zoneRows)];
        $rows[] = [
            (int)$zr['warehouse_id'],
            (int)$zr['id'],
            'RACK-B' . str_pad((string)($i + 200), 4, '0', STR_PAD_LEFT),
            $zr['zone_name'] . ' Slot ' . (($i % 20) + 1),
            800 + (($i % 8) * 150),
            120 + (($i % 10) * 55),
            'active',
        ];
    }
    batchInsert($pdo, 'warehouse_bins', ['warehouse_id', 'zone_id', 'bin_number', 'location_name', 'storage_capacity', 'current_stock_levels', 'status'], $rows, $isPg);
}
echo "[OK] warehouse_bins: " . activeCount($pdo, 'warehouse_bins') . "\n";

// ============================================================================
// 4. SUPPLIERS, PERFORMANCE & PRIVACY ACKNOWLEDGEMENTS (>= 105 each)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'suppliers', 'bool'));
if ($need > 0) {
    $rows = [];
    $coPrefixes = ['Archipelago', 'Pacific', 'Manila', 'Visayas', 'Mindanao', 'Luzon', 'Island', 'Metro', 'Highland', 'Philippine', 'Apex', 'Prime'];
    $coSuffixes = ['Fleet Parts Corp.', 'Tour Supplies Inc.', 'Logistics & Freight', 'Marine Gear Co.', 'Apparel & Uniforms', 'Packaging Solutions', 'Telematics Systems', 'Cold-Chain Carriers', 'Safety Equipment', 'Office & Ticketing'];
    for ($i = 1; $i <= $need + 5; $i++) {
        $c = $cities[$i % count($cities)];
        $code = 'SUP-PH-' . str_pad((string)($i + 100), 4, '0', STR_PAD_LEFT);
        $company = $coPrefixes[$i % count($coPrefixes)] . ' ' . $coSuffixes[($i * 3) % count($coSuffixes)] . " #{$i}";
        $contact = $guides[$i % count($guides)];
        $rows[] = [
            $code,
            $company,
            $contact,
            "vendor{$i}@toursphere-partner.ph",
            '+63 917 ' . str_pad((string)(2000000 + $i * 137), 7, '0', STR_PAD_LEFT),
            "Unit {$i} Commerce Bldg, {$c[0]}, {$c[1]}",
            'TIN-' . (300 + $i) . '-445-' . (100 + $i),
            'BDO 0045-' . str_pad((string)(100000 + $i), 6, '0', STR_PAD_LEFT),
            $payTerms[$i % count($payTerms)],
            'active',
            round(3.8 + (($i % 12) * 0.1), 2),
            $isPg ? 'false' : 0,
            $adminId,
            $supTypes[$i % count($supTypes)],
            round(82.0 + (($i % 17) * 1.0), 2),
            'SEC-2026-' . str_pad((string)(50000 + $i), 5, '0', STR_PAD_LEFT),
            ($i % 9 === 0) ? 'pending_review' : 'compliant',
            date('Y-m-d', strtotime('+' . (90 + ($i % 365)) . ' days')),
        ];
    }
    batchInsert($pdo, 'suppliers', [
        'supplier_code', 'company_name', 'contact_person', 'email', 'phone', 'address', 'tax_id', 'bank_details',
        'payment_terms', 'status', 'rating', 'is_archived', 'created_by', 'supplier_type', 'performance_score',
        'business_reg_number', 'compliance_status', 'compliance_expiry'
    ], $rows, $isPg);
}
$supplierRows = $pdo->query("SELECT id, supplier_code, company_name, contact_person, email FROM suppliers WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$supplierIds = array_map(fn($r) => (int)$r['id'], $supplierRows);
echo "[OK] suppliers: " . activeCount($pdo, 'suppliers', 'bool') . "\n";

$need = max(0, $TARGET - activeCount($pdo, 'supplier_performance'));
if ($need > 0) {
    $periods = ['2026-Q1', '2026-Q2', '2026-Q3', '2026-Q4'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $rows[] = [
            $supplierIds[$i % count($supplierIds)],
            $periods[$i % count($periods)],
            round(84.0 + ($i % 16), 2),
            round(86.0 + ($i % 14), 2),
            round(1.5 + (($i % 10) * 0.4), 2),
        ];
    }
    batchInsert($pdo, 'supplier_performance', ['supplier_id', 'period', 'on_time_delivery', 'quality_rate', 'response_time'], $rows, $isPg);
}
echo "[OK] supplier_performance: " . activeCount($pdo, 'supplier_performance') . "\n";

$need = max(0, $TARGET - activeCount($pdo, 'supplier_privacy_acknowledgements'));
if ($need > 0) {
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $sr = $supplierRows[$i % count($supplierRows)];
        $rows[] = [
            (int)$sr['id'],
            $sr['contact_person'] ?: 'Compliance Officer',
            'Confirmed compliance with Tour-Sphere Data Privacy Policy & Philippine DPA (RA 10173).',
            'v2.4-DPA-2026',
            $adminId,
        ];
    }
    batchInsert($pdo, 'supplier_privacy_acknowledgements', ['supplier_id', 'acknowledged_by', 'acknowledgement_text', 'policy_version', 'recorded_by'], $rows, $isPg);
}
echo "[OK] supplier_privacy_acknowledgements: " . activeCount($pdo, 'supplier_privacy_acknowledgements') . "\n";

// ============================================================================
// 5. PRODUCTS, WAREHOUSE INVENTORY & SERIAL NUMBERS (>= 105 each)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'products', 'bool'));
if ($need > 0) {
    $prodTemplates = [
        'Coach Ceramic Brake Pad Kit',
        'Tour Van Synthetic Diesel Oil 10W-40',
        'Embroidered Tour Guide Dry-Fit Polo',
        'High-Vis Pier Marshal Safety Vest',
        'Thermal Boarding Pass Paper Rolls (80mm)',
        'Waterproof Guest Lanyard & ID Pouch Set',
        'Island Excursion Eco Welcome Care Kit',
        'SOLAS Marine First-Aid Trauma Kit',
        '4G OBD-II Fleet GPS Telematics Unit',
        'Industrial Corrugated Freight Box (XL)',
        'Heavy-Duty Pallet Stretch Film Roll',
        'Bus 24V Alternator & Belt Assembly',
        'Reef-Safe Biodegradable Sunscreen Pack',
        'Waterproof Snorkel & Dry-Bag Bundle',
        'Portable Tour PA Megaphone Headset',
    ];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $sku = 'SKU-' . str_pad((string)($i + 100), 5, '0', STR_PAD_LEFT);
        $cat = $categories[$i % count($categories)];
        $it = $itemTypes[$i % count($itemTypes)];
        $brand = $brands[$i % count($brands)];
        $cost = round(180 + (($i * 73) % 8500), 2);
        $price = round($cost * 1.28, 2);
        $reorder = 15 + ($i % 25);
        $safety = max(5, (int)floor($reorder * 0.6));
        $stock = ($i % 12 === 0) ? max(2, $safety - 2) : ($reorder + 10 + ($i % 120));
        $rows[] = [
            $sku,
            $prodTemplates[$i % count($prodTemplates)] . " — Series " . (($i % 9) + 1) . " (#{$i})",
            "Standardized Tour-Sphere {$cat} inventory item ({$brand}) stocked for multi-hub operations.",
            $brand,
            $cat,
            $it,
            $units[$i % count($units)],
            $price,
            $cost,
            $reorder,
            $reorder,
            $reorder * 2,
            $stock,
            $stock,
            $safety,
            $safety,
            $stock + 150,
            'BAR-' . $sku,
            'TSN',
            1,
            'active',
            $isPg ? 'false' : 0,
            $adminId,
        ];
    }
    batchInsert($pdo, 'products', [
        'sku', 'product_name', 'description', 'brand', 'category', 'item_type', 'unit_measure',
        'unit_price', 'unit_cost', 'reorder_point', 'reorder_level', 'reorder_quantity',
        'current_stock', 'quantity_on_hand', 'min_stock', 'safety_stock', 'max_stock',
        'barcode', 'serial_number_prefix', 'last_serial_number', 'status', 'is_archived', 'created_by'
    ], $rows, $isPg);
}
$productRows = $pdo->query("SELECT id, sku, product_name, brand, unit_price, unit_cost, current_stock FROM products WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$productIds = array_map(fn($r) => (int)$r['id'], $productRows);
echo "[OK] products: " . activeCount($pdo, 'products', 'bool') . "\n";

$need = max(0, $TARGET - activeCount($pdo, 'warehouse_inventory'));
if ($need > 0) {
    $existingProdWh = $pdo->query("SELECT product_id FROM warehouse_inventory")->fetchAll(PDO::FETCH_COLUMN);
    $existingSet = array_flip($existingProdWh);
    $rows = [];
    foreach ($productRows as $i => $pr) {
        if (!isset($existingSet[$pr['id']])) {
            $zr = $zoneRows[$i % count($zoneRows)];
            $rows[] = [(int)$pr['id'], (int)$zr['warehouse_id'], max(1, (int)$pr['current_stock']), $zr['bin_number'] ?? 'BIN-A01-01'];
        }
    }
    batchInsert($pdo, 'warehouse_inventory', ['product_id', 'warehouse_id', 'quantity', 'bin_number'], $rows, $isPg);
}
echo "[OK] warehouse_inventory: " . activeCount($pdo, 'warehouse_inventory') . "\n";

$need = max(0, $TARGET - activeCount($pdo, 'product_serial_numbers'));
if ($need > 0) {
    $snStatuses = ['available', 'available', 'available', 'reserved', 'sold'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $wh = $warehouseRows[$i % count($warehouseRows)];
        $rows[] = [
            $productIds[$i % count($productIds)],
            'SN-TS-2026-' . str_pad((string)($i + 1000), 6, '0', STR_PAD_LEFT),
            'LOT-2026-' . str_pad((string)(($i % 40) + 1), 3, '0', STR_PAD_LEFT),
            $snStatuses[$i % count($snStatuses)],
            $wh['name'],
            (int)$wh['id'],
        ];
    }
    batchInsert($pdo, 'product_serial_numbers', ['product_id', 'serial_number', 'lot_number', 'status', 'location', 'warehouse_id'], $rows, $isPg);
}
echo "[OK] product_serial_numbers: " . activeCount($pdo, 'product_serial_numbers') . "\n";

// ============================================================================
// 6. PURCHASE REQUISITIONS, ITEMS & QUOTES (>= 105 each)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'purchase_requisitions', 'bool'));
if ($need > 0) {
    $depts = ['Fleet Operations', 'Tour Operations', 'Guest Experience', 'Ticketing & Admin', 'Maritime Safety', 'Warehouse Ops', 'Smart Warehousing', 'Terminal Ops'];
    $prios = ['low', 'medium', 'high', 'urgent'];
    $prStatuses = ['pending_review', 'approved', 'draft', 'revision_requested', 'converted_to_po'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $amt = round(18000 + (($i * 4125) % 165000), 2);
        $st = $prStatuses[$i % count($prStatuses)];
        $rows[] = [
            'PR-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            $depts[$i % count($depts)] . " Restock Request #{$i}",
            "Scheduled operational replenishment for " . $cities[$i % count($cities)][0] . " hub operations.",
            $adminId,
            $depts[$i % count($depts)],
            date('Y-m-d', strtotime('+' . (5 + ($i % 45)) . ' days')),
            $prios[$i % count($prios)],
            $amt,
            $amt,
            $st,
            $st === 'approved' ? 'Verified and approved for procurement.' : 'Standard requisition queue.',
            $payMethods[$i % count($payMethods)],
            $isPg ? 'false' : 0,
            $adminId,
        ];
    }
    batchInsert($pdo, 'purchase_requisitions', [
        'pr_number', 'title', 'description', 'requested_by', 'department', 'required_date',
        'priority', 'estimated_total', 'estimated_cost', 'status', 'review_notes', 'payment_method', 'is_archived', 'created_by'
    ], $rows, $isPg);
}
$prRows = $pdo->query("SELECT id, pr_number, estimated_total FROM purchase_requisitions WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
echo "[OK] purchase_requisitions: " . activeCount($pdo, 'purchase_requisitions', 'bool') . "\n";

$need = max(0, $TARGET - activeCount($pdo, 'requisition_items'));
if ($need > 0) {
    $rows = [];
    for ($i = 0; $i < $need + 5; $i++) {
        $pr = $prRows[$i % count($prRows)];
        $prod = $productRows[$i % count($productRows)];
        $rows[] = [(int)$pr['id'], (int)$prod['id'], 5 + ($i % 40), (float)$prod['unit_price'], 'Line item for ' . $pr['pr_number']];
    }
    batchInsert($pdo, 'requisition_items', ['requisition_id', 'product_id', 'quantity', 'unit_price', 'notes'], $rows, $isPg);
}
echo "[OK] requisition_items: " . activeCount($pdo, 'requisition_items') . "\n";

$need = max(0, $TARGET - activeCount($pdo, 'requisition_quotes'));
if ($need > 0) {
    $rows = [];
    for ($i = 0; $i < $need + 5; $i++) {
        $pr = $prRows[$i % count($prRows)];
        $qAmt = round(max(10000, (float)$pr['estimated_total']) * (0.91 + (($i % 8) * 0.015)), 2);
        $rows[] = [
            (int)$pr['id'],
            $supplierIds[$i % count($supplierIds)],
            $qAmt,
            'PHP',
            3 + ($i % 10),
            '12 Months Standard Warranty',
            round(86.0 + ($i % 14), 2),
            round(88.0 + ($i % 12), 2),
            round(87.0 + ($i % 13), 2),
            ($i % 4 === 0) ? 'awarded' : 'submitted',
            'Competitive quotation submitted via PSM.',
        ];
    }
    batchInsert($pdo, 'requisition_quotes', ['requisition_id', 'supplier_id', 'quoted_price', 'currency', 'lead_time_days', 'warranty_terms', 'quality_score', 'delivery_score', 'total_score', 'status', 'notes'], $rows, $isPg);
}
echo "[OK] requisition_quotes: " . activeCount($pdo, 'requisition_quotes') . "\n";

// ============================================================================
// 7. PROCUREMENT CONTRACTS (>= 105 active)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'procurement_contracts', 'bool'));
if ($need > 0) {
    $cStatuses = ['active', 'active', 'active', 'pending_approval', 'draft'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $st = $cStatuses[$i % count($cStatuses)];
        $appSt = $st === 'active' ? 'approved' : 'pending_review';
        $endDays = ($i % 15 === 0) ? (10 + ($i % 18)) : (120 + ($i * 3));
        $rows[] = [
            'CTR-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            $supplierIds[$i % count($supplierIds)],
            "Master Supply & Logistics SLA #{$i} — " . $cities[$i % count($cities)][0],
            'Annual framework agreement covering scheduled deliveries, SLA penalties, and volume rebates.',
            date('Y-m-d', strtotime('-' . (30 + ($i % 120)) . ' days')),
            date('Y-m-d', strtotime("+{$endDays} days")),
            round(250000 + (($i * 37500) % 2400000), 2),
            $st,
            $appSt,
            $isPg ? 'false' : 0,
            $adminId,
        ];
    }
    batchInsert($pdo, 'procurement_contracts', ['contract_number', 'supplier_id', 'title', 'description', 'start_date', 'end_date', 'total_value', 'status', 'approval_status', 'is_archived', 'created_by'], $rows, $isPg);
}
$contractIds = $pdo->query("SELECT id FROM procurement_contracts WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
echo "[OK] procurement_contracts: " . activeCount($pdo, 'procurement_contracts', 'bool') . "\n";

// ============================================================================
// 8. PURCHASE ORDERS, PO ITEMS & INVENTORY BATCHES (>= 105 each)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'purchase_orders', 'bool'));
if ($need > 0) {
    $poStatuses = ['pending', 'approved', 'shipped', 'received', 'completed'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $st = $poStatuses[$i % count($poStatuses)];
        $appSt = in_array($st, ['approved', 'shipped', 'received', 'completed'], true) ? 'approved' : 'pending_review';
        $wh = $warehouseRows[$i % count($warehouseRows)];
        $total = round(15000 + (($i * 6350) % 185000), 2);
        $sub = round($total / 1.12, 2);
        $tax = round($total - $sub, 2);
        $matched = in_array($st, ['received', 'completed'], true) ? 'matched' : 'pending';
        $fulf = in_array($st, ['received', 'completed'], true) ? 'fulfilled' : ($st === 'shipped' ? 'in_transit' : 'issued');
        $ordDate = date('Y-m-d', strtotime('-' . ($i % 45) . ' days'));
        $expDate = date('Y-m-d', strtotime($ordDate . ' +10 days'));
        $actDate = in_array($st, ['received', 'completed'], true) ? date('Y-m-d', strtotime($ordDate . ' +8 days')) : null;
        $needsExec = ($total > 100000);
        $rows[] = [
            'PO-2026-' . str_pad((string)($i + 2000), 5, '0', STR_PAD_LEFT),
            $supplierIds[$i % count($supplierIds)],
            (int)$wh['id'],
            $ordDate,
            $ordDate,
            $expDate,
            $actDate,
            $sub,
            $tax,
            $total,
            'PHP',
            $st,
            $appSt,
            $payMethods[$i % count($payMethods)],
            $wh['name'] . ', ' . $wh['location'],
            'Tour-Sphere HQ, Makati City',
            $payTerms[$i % count($payTerms)],
            'Automated replenishment PO #' . $i,
            $fulf,
            $matched === 'matched' ? ('DR-2026-' . (2000 + $i)) : null,
            $matched === 'matched' ? ('INV-2026-' . (2000 + $i)) : null,
            $matched,
            $needsExec ? 'executive_super_admin' : 'standard',
            $isPg ? ($needsExec ? 'true' : 'false') : ($needsExec ? 1 : 0),
            $isPg ? 'false' : 0,
            $adminId,
            $appSt === 'approved' ? $adminId : null,
        ];
    }
    batchInsert($pdo, 'purchase_orders', [
        'po_number', 'supplier_id', 'warehouse_id', 'order_date', 'issue_date', 'expected_delivery', 'actual_delivery',
        'subtotal', 'tax_amount', 'total_amount', 'currency', 'status', 'approval_status', 'payment_method',
        'shipping_address', 'billing_address', 'terms', 'notes', 'fulfillment_status',
        'delivery_receipt_ref', 'vendor_invoice_ref', 'three_way_matching_status', 'approval_tier', 'requires_super_admin',
        'is_archived', 'created_by', 'approved_by'
    ], $rows, $isPg);
}
$poRows = $pdo->query("SELECT id, po_number, supplier_id, warehouse_id, status, expected_delivery FROM purchase_orders WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
echo "[OK] purchase_orders: " . activeCount($pdo, 'purchase_orders', 'bool') . "\n";

$need = max(0, $TARGET - activeCount($pdo, 'purchase_order_items'));
if ($need > 0) {
    $rows = [];
    for ($i = 0; $i < $need + 5; $i++) {
        $po = $poRows[$i % count($poRows)];
        $prod = $productRows[$i % count($productRows)];
        $qty = 10 + ($i % 45);
        $recv = in_array($po['status'], ['received', 'completed'], true) ? $qty : 0;
        $up = max(100.0, (float)$prod['unit_price']);
        $rows[] = [(int)$po['id'], (int)$prod['id'], $qty, $recv, $up, round($qty * $up, 2), $po['expected_delivery']];
    }
    batchInsert($pdo, 'purchase_order_items', ['po_id', 'product_id', 'quantity', 'received_quantity', 'unit_price', 'total_price', 'expected_date'], $rows, $isPg);
}
$poItemRows = $pdo->query("SELECT id, po_id, product_id FROM purchase_order_items ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
echo "[OK] purchase_order_items: " . activeCount($pdo, 'purchase_order_items') . "\n";

$need = max(0, $TARGET - activeCount($pdo, 'inventory_batches'));
if ($need > 0) {
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $po = $poRows[$i % count($poRows)];
        $poi = $poItemRows[$i % count($poItemRows)];
        $prod = $productRows[$i % count($productRows)];
        $expDays = ($i % 14 === 0) ? (8 + ($i % 18)) : (90 + ($i * 2));
        $recQty = 20 + ($i % 60);
        $rows[] = [
            'RCP-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            (int)$po['id'],
            (int)$poi['id'],
            (int)$prod['id'],
            (int)($po['supplier_id'] ?: $supplierIds[$i % count($supplierIds)]),
            (int)($po['warehouse_id'] ?: $warehouseIds[$i % count($warehouseIds)]),
            'BCH-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            $recQty,
            max(4, $recQty - ($i % 10)),
            date('Y-m-d', strtotime("+{$expDays} days")),
            $prod['brand'] ?: 'Tour-Sphere',
            'accepted',
            'Incoming QA verified.',
            $adminId,
        ];
    }
    batchInsert($pdo, 'inventory_batches', [
        'receipt_number', 'po_id', 'po_item_id', 'product_id', 'supplier_id', 'warehouse_id',
        'batch_number', 'received_quantity', 'available_quantity', 'expiry_date',
        'brand_snapshot', 'quality_status', 'quality_notes', 'received_by'
    ], $rows, $isPg);
}
$batchIds = $pdo->query("SELECT id FROM inventory_batches ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
echo "[OK] inventory_batches: " . activeCount($pdo, 'inventory_batches') . "\n";

// ============================================================================
// 9. STOCK MOVEMENTS & INCIDENTS (>= 110 / >= 105)
// ============================================================================
$need = max(0, ($TARGET + 15) - activeCount($pdo, 'inventory_transactions'));
if ($need > 0) {
    $txTypes = ['receiving', 'issuance', 'transfer', 'adjustment', 'return'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $tt = $txTypes[$i % count($txTypes)];
        $qty = 3 + ($i % 35);
        $prev = 25 + ($i % 80);
        $next = in_array($tt, ['receiving', 'return'], true) ? ($prev + $qty) : max(0, $prev - $qty);
        $rows[] = [
            $productIds[$i % count($productIds)],
            $tt,
            $qty,
            $prev,
            $next,
            strtoupper(substr($tt, 0, 3)) . '-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            $warehouseIds[$i % count($warehouseIds)],
            ucfirst($tt) . ' stock movement logged for ' . $cities[$i % count($cities)][0],
            $adminId,
        ];
    }
    batchInsert($pdo, 'inventory_transactions', ['product_id', 'transaction_type', 'quantity', 'previous_balance', 'new_balance', 'reference_document', 'warehouse_id', 'notes', 'created_by'], $rows, $isPg);
}
echo "[OK] inventory_transactions: " . activeCount($pdo, 'inventory_transactions') . "\n";

$need = max(0, $TARGET - activeCount($pdo, 'inventory_incidents'));
if ($need > 0) {
    $issues = ['damaged_uniform', 'expired_emergency_kit', 'obsolete_marketing_kit', 'broken_spare_part', 'tour_shrinkage', 'general_loss'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $resolved = ($i % 3 !== 0);
        $rows[] = [
            'INC-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            $productIds[$i % count($productIds)],
            $warehouseIds[$i % count($warehouseIds)],
            1 + ($i % 8),
            $issues[$i % count($issues)],
            'Logged warehouse discrepancy / write-off #' . $i,
            $resolved ? 'resolved' : 'open',
            $resolved ? 'Audited and reconciled' : 'Under QA review',
            $adminId,
            $resolved ? $adminId : null,
        ];
    }
    batchInsert($pdo, 'inventory_incidents', ['incident_number', 'product_id', 'warehouse_id', 'quantity', 'issue_type', 'description', 'status', 'resolution', 'created_by', 'resolved_by'], $rows, $isPg);
}
echo "[OK] inventory_incidents: " . activeCount($pdo, 'inventory_incidents') . "\n";

// ============================================================================
// 10. BIDDING TENDERS, BIDDING BIDS & VENDOR QUOTES (>= 105 each)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'bidding_tenders', 'bool'));
if ($need > 0) {
    $tTypes = ['contract_tender', 'spot_auction'];
    $modes = ['road', 'ocean', 'air', 'road'];
    $tStatuses = ['open', 'open', 'open', 'awarded', 'closed'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $cat = $categories[$i % 4];
        $wh = $warehouseRows[$i % count($warehouseRows)];
        $st = $tStatuses[$i % count($tStatuses)];
        $rate = round(25000 + (($i * 4800) % 210000), 2);
        $sup = $supplierRows[$i % count($supplierRows)];
        $qty = 20 + ($i % 200);
        $unit = $units[$i % count($units)];
        $rows[] = [
            'TND-SUP-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            ucwords($cat) . " Bulk Sourcing — " . $wh['name'] . " #{$i}",
            $tTypes[$i % count($tTypes)],
            $modes[$i % count($modes)],
            'Certified Vendor Distribution Hub',
            $wh['name'] . ' (' . $wh['warehouse_code'] . ')',
            $cat,
            "{$qty} {$unit}",
            $rate,
            'PHP',
            date('Y-m-d H:i:s', strtotime('+' . (5 + ($i % 35)) . ' days')),
            '98% On-Time SLA with POD & QC inspection.',
            $st,
            $st === 'awarded' ? (int)$sup['id'] : null,
            $st === 'awarded' ? $sup['company_name'] : null,
            $st === 'awarded' ? round($rate * 0.92, 2) : null,
            'Strategic sourcing solicitation #' . $i,
            $isPg ? 'false' : 0,
            $adminId,
            $cat,
            $qty,
            $unit,
            ($i % 3 === 0) ? 'urgent' : 'normal',
            (int)$wh['id'],
        ];
    }
    batchInsert($pdo, 'bidding_tenders', [
        'tender_code', 'title', 'tender_type', 'transport_mode', 'origin', 'destination', 'cargo_type',
        'estimated_volume', 'target_rate', 'currency', 'deadline', 'service_level_req', 'status',
        'awarded_carrier_id', 'awarded_carrier_name', 'awarded_rate', 'notes', 'is_archived',
        'created_by', 'category', 'quantity_needed', 'unit_measure', 'urgency', 'destination_warehouse_id'
    ], $rows, $isPg);
}
$tenderRows = $pdo->query("SELECT id, tender_code, target_rate, quantity_needed, status, title, category FROM bidding_tenders WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
echo "[OK] bidding_tenders: " . activeCount($pdo, 'bidding_tenders', 'bool') . "\n";

$need = max(0, ($TARGET + 15) - activeCount($pdo, 'bidding_bids'));
if ($need > 0) {
    $rows = [];
    for ($i = 0; $i < $need + 5; $i++) {
        $tr = $tenderRows[$i % count($tenderRows)];
        $sup = $supplierRows[$i % count($supplierRows)];
        $amt = round(max(15000, (float)$tr['target_rate']) * (0.87 + (($i % 8) * 0.02)), 2);
        $rows[] = [
            (int)$tr['id'],
            (int)$sup['id'],
            $sup['company_name'],
            $amt,
            'PHP',
            2 + ($i % 7),
            round(86.0 + ($i % 13), 2),
            round(88.0 + ($i % 11), 2),
            round(87.0 + ($i % 12), 2),
            'Door-to-Hub Express SLA',
            'Submitted via Vendor Portal.',
            ($tr['status'] === 'awarded' && $i % 2 === 0) ? 'awarded' : 'submitted',
            (int)($tr['quantity_needed'] ?: 25),
            $sup['email'] ?: 'bids@toursphere-partner.ph',
            $payTerms[$i % count($payTerms)],
        ];
    }
    batchInsert($pdo, 'bidding_bids', [
        'tender_id', 'carrier_id', 'carrier_name', 'bid_amount', 'currency', 'transit_time_days',
        'carrier_score', 'cost_score', 'composite_score', 'service_level', 'notes', 'status',
        'quoted_qty', 'supplier_email', 'payment_terms'
    ], $rows, $isPg);
}
echo "[OK] bidding_bids: " . activeCount($pdo, 'bidding_bids') . "\n";

$need = max(0, $TARGET - activeCount($pdo, 'vendor_supply_quotes'));
if ($need > 0) {
    $rows = [];
    for ($i = 0; $i < $need + 5; $i++) {
        $sup = $supplierRows[$i % count($supplierRows)];
        $prod = $productRows[$i % count($productRows)];
        $rows[] = [
            (int)$prod['id'],
            (int)$prRows[$i % count($prRows)]['id'],
            (int)$sup['id'],
            $sup['company_name'],
            $sup['email'] ?: 'quotes@toursphere-partner.ph',
            '+63 917 555 ' . str_pad((string)(1000 + $i), 4, '0', STR_PAD_LEFT),
            $categories[$i % 4],
            $prod['product_name'],
            round(max(200, (float)$prod['unit_price']) * 0.94, 2),
            15 + ($i % 80),
            2 + ($i % 10),
            'OEM Certified / ISO 9001',
            $payTerms[$i % count($payTerms)],
            'Vendor portal supply quotation #' . ($i + 1),
            ($i % 4 === 0) ? 'awarded' : 'submitted',
        ];
    }
    batchInsert($pdo, 'vendor_supply_quotes', [
        'product_id', 'requisition_id', 'supplier_id', 'vendor_name', 'vendor_email', 'vendor_phone',
        'category', 'item_name', 'quoted_price', 'available_qty', 'lead_time_days',
        'brand_or_specs', 'payment_terms', 'notes', 'status'
    ], $rows, $isPg);
}
echo "[OK] vendor_supply_quotes: " . activeCount($pdo, 'vendor_supply_quotes') . "\n";

// ============================================================================
// 11. OPERATIONAL SUPPLY REQUESTS & CORPORATE REQUISITIONS (>= 105 each)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'operational_supply_requests', 'int'));
if ($need > 0) {
    $mods = ['fleet_transportation', 'tour_operations'];
    $opSts = ['pending', 'pending', 'sourcing', 'approved', 'fulfilled'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $mod = $mods[$i % 2];
        $cat = $categories[$i % 4];
        $wh = $warehouseRows[$i % count($warehouseRows)];
        $rows[] = [
            ($mod === 'fleet_transportation' ? 'REQ-FLT-' : 'REQ-OPS-') . '2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            $mod,
            $cat,
            ucwords($cat) . " Operational Supply Batch #{$i}",
            10 + ($i % 90),
            $units[$i % count($units)],
            round(12000 + (($i * 2900) % 130000), 2),
            $wh['name'],
            ($i % 3 === 0) ? 'urgent' : 'normal',
            'Requested by field ops for peak itinerary schedule.',
            $opSts[$i % count($opSts)],
            $guides[$i % count($guides)],
            $adminId,
            0,
        ];
    }
    batchInsert($pdo, 'operational_supply_requests', [
        'request_code', 'source_module', 'category', 'item_name', 'quantity_needed', 'unit_measure',
        'estimated_cost', 'destination', 'urgency', 'justification', 'status', 'requested_by', 'created_by', 'is_archived'
    ], $rows, $isPg);
}
echo "[OK] operational_supply_requests: " . activeCount($pdo, 'operational_supply_requests', 'int') . "\n";

$need = max(0, $TARGET - activeCount($pdo, 'corporate_interdepartmental_requests', 'int'));
if ($need > 0) {
    $cSts = ['pending', 'approved', 'approved', 'completed'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $isFin = ($i % 2 === 0);
        $rows[] = [
            ($isFin ? 'CRQ-FIN-' : 'CRQ-FAC-') . '2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            $isFin ? 'finance' : 'facilities_admin',
            $isFin ? 'Budget Allocation' : 'Warehouse Personnel',
            ($isFin ? 'Logistics Procurement Budget Tranche #' : 'Regional Hub Operations Staffing #') . $i,
            $isFin ? round(150000 + (($i * 25000) % 850000), 2) : 0.00,
            $isFin ? 0 : (1 + ($i % 6)),
            date('Y-m-d', strtotime('+' . (4 + ($i % 40)) . ' days')),
            ($i % 3 === 0) ? 'urgent' : 'normal',
            'Supply Chain & Inventory Employee',
            'Inter-departmental allocation supporting multi-hub tour logistics.',
            $cSts[$i % count($cSts)],
            $adminId,
            0,
        ];
    }
    batchInsert($pdo, 'corporate_interdepartmental_requests', [
        'request_code', 'target_module', 'request_type', 'title', 'amount_requested', 'headcount_requested',
        'required_date', 'urgency', 'department_unit', 'justification', 'status', 'created_by', 'is_archived'
    ], $rows, $isPg);
}
echo "[OK] corporate_interdepartmental_requests: " . activeCount($pdo, 'corporate_interdepartmental_requests', 'int') . "\n";

// ============================================================================
// 12. SHIPMENTS & DOCUMENTS (>= 105 active each)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'shipments', 'bool'));
if ($need > 0) {
    $modes = ['road', 'ocean', 'air', 'rail'];
    $shSts = ['pending', 'in_transit', 'in_transit', 'delayed', 'delivered'];
    $carriers = ['FastCargo Logistics Express', 'TransLuzon Freight Haulers', 'Apex Maritime & Land Transport', 'VisMin Cold-Chain Logistics Corp.', 'Highland Express Freight & Cargo'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $st = $shSts[$i % count($shSts)];
        $orig = $cities[$i % count($cities)][0];
        $dest = $cities[($i + 3) % count($cities)][0];
        $dep = date('Y-m-d H:i:s+08', strtotime('-' . ($i % 20) . ' days'));
        $eta = date('Y-m-d H:i:s+08', strtotime($dep . ' +3 days'));
        $act = $st === 'delivered' ? date('Y-m-d H:i:s+08', strtotime($dep . ' +2 days')) : null;
        $rows[] = [
            'SHP-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            (int)$poRows[$i % count($poRows)]['id'],
            $carriers[$i % count($carriers)],
            'TRK-PH-' . str_pad((string)(880000 + $i), 6, '0', STR_PAD_LEFT),
            $modes[$i % count($modes)],
            $orig . ' Terminal',
            $dest . ' Hub',
            $dep,
            $eta,
            $act,
            $st,
            round(3500 + (($i * 1250) % 34000), 2),
            'Scheduled logistics dispatch #' . $i,
            $isPg ? 'false' : 0,
            $adminId,
        ];
    }
    batchInsert($pdo, 'shipments', [
        'shipment_id', 'po_id', 'carrier', 'tracking_number', 'mode', 'origin', 'destination',
        'departure_date', 'expected_arrival', 'actual_arrival', 'status', 'freight_cost', 'notes', 'is_archived', 'created_by'
    ], $rows, $isPg);
}
$shipmentIds = $pdo->query("SELECT id FROM shipments WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
echo "[OK] shipments: " . activeCount($pdo, 'shipments', 'bool') . "\n";

$need = max(0, $TARGET - activeCount($pdo, 'documents', 'bool'));
if ($need > 0) {
    $dTypes = ['bol', 'packing_list', 'invoice', 'customs', 'certificate', 'contract', 'report'];
    $dMods = ['shipments', 'purchase_orders', 'purchase_orders', 'warehouses', 'suppliers', 'contracts', 'inventory'];
    $dSts = ['approved', 'approved', 'pending', 'draft'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $dt = $dTypes[$i % count($dTypes)];
        $dm = $dMods[$i % count($dMods)];
        $st = $dSts[$i % count($dSts)];
        $docNo = 'DOC-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT);
        $relId = match ($dm) {
            'shipments' => (int)$shipmentIds[$i % count($shipmentIds)],
            'purchase_orders' => (int)$poRows[$i % count($poRows)]['id'],
            'contracts' => (int)$contractIds[$i % count($contractIds)],
            'suppliers' => (int)$supplierIds[$i % count($supplierIds)],
            default => (int)$warehouseIds[$i % count($warehouseIds)],
        };
        $rows[] = [
            $docNo,
            $dt,
            strtoupper(str_replace('_', ' ', $dt)) . " Record #{$i} — " . $cities[$i % count($cities)][0],
            'Verified DTRS supply chain document archived for compliance.',
            'uploads/documents/' . strtolower($docNo) . '.pdf',
            '/uploads/documents/' . strtolower($docNo) . '.pdf',
            $dm,
            $dm,
            $relId,
            $st,
            $st === 'approved' ? 'verified' : 'pending',
            $st === 'approved' ? $adminId : null,
            $st === 'approved' ? date('Y-m-d H:i:s') : null,
            $isPg ? 'false' : 0,
            $adminId,
            $adminId,
        ];
    }
    batchInsert($pdo, 'documents', [
        'document_number', 'document_type', 'title', 'description', 'file_path', 'file_url',
        'related_module', 'reference_type', 'related_id', 'status', 'verification_status',
        'verified_by', 'verified_at', 'is_archived', 'created_by', 'uploaded_by'
    ], $rows, $isPg);
}
echo "[OK] documents: " . activeCount($pdo, 'documents', 'bool') . "\n";

// ============================================================================
// 13. IOT DEVICES & TELEMETRY LOGS (>= 105 / >= 120)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'iot_devices', 'bool'));
if ($need > 0) {
    $devTypes = ['temperature_sensor', 'gps_tracker', 'rfid_gate', 'hazmat_sensor', 'smart_scale'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $dt = $devTypes[$i % count($devTypes)];
        $c = $cities[$i % count($cities)];
        $uid = match ($dt) {
            'gps_tracker' => 'GPS-PH-' . str_pad((string)($i + 100), 4, '0', STR_PAD_LEFT),
            'rfid_gate' => 'RFID-PH-' . str_pad((string)($i + 100), 4, '0', STR_PAD_LEFT),
            'hazmat_sensor' => 'HAZ-PH-' . str_pad((string)($i + 100), 4, '0', STR_PAD_LEFT),
            'smart_scale' => 'SCL-PH-' . str_pad((string)($i + 100), 4, '0', STR_PAD_LEFT),
            default => 'ESP32-PH-' . str_pad((string)($i + 100), 4, '0', STR_PAD_LEFT),
        };
        $unit = match ($dt) { 'gps_tracker' => 'km/h', 'rfid_gate' => 'scans', 'hazmat_sensor' => 'ppm', 'smart_scale' => 'kg', default => '°C' };
        $minT = $dt === 'temperature_sensor' ? 2.0 : 0.0;
        $maxT = match ($dt) { 'temperature_sensor' => 8.0, 'gps_tracker' => 90.0, 'hazmat_sensor' => 50.0, 'smart_scale' => 2500.0, default => 500.0 };
        $val = match ($dt) {
            'temperature_sensor' => round(3.0 + (($i % 45) * 0.1), 1),
            'gps_tracker' => round(25.0 + ($i % 55), 1),
            'hazmat_sensor' => round(8.0 + ($i % 25), 1),
            'smart_scale' => round(250.0 + (($i * 37) % 1800), 1),
            default => (float)(50 + ($i % 250)),
        };
        $zr = $zoneRows[$i % count($zoneRows)];
        $rows[] = [
            $uid,
            "{$c[0]} " . ucwords(str_replace('_', ' ', $dt)) . " #{$i}",
            $dt,
            $dt !== 'gps_tracker' ? (int)$zr['warehouse_id'] : null,
            $dt === 'temperature_sensor' ? (int)$zr['id'] : null,
            $dt === 'gps_tracker' ? (int)$shipmentIds[$i % count($shipmentIds)] : null,
            "{$c[0]} Hub Sensor Node {$i}",
            $minT,
            $maxT,
            ($i % 18 === 0) ? 'warning' : 'online',
            max(18, 100 - ($i % 75)),
            $val,
            $unit,
            $dt === 'temperature_sensor' ? round(54.0 + ($i % 18), 1) : null,
            round($c[2] + (($i % 9 - 4) * 0.03), 6),
            round($c[3] + (($i % 9 - 4) * 0.03), 6),
            $isPg ? 'false' : 0,
        ];
    }
    batchInsert($pdo, 'iot_devices', [
        'device_uid', 'device_name', 'device_type', 'warehouse_id', 'zone_id', 'shipment_id',
        'location_label', 'min_threshold', 'max_threshold', 'status', 'battery_pct',
        'last_reading_value', 'last_reading_unit', 'last_humidity', 'last_latitude', 'last_longitude', 'is_archived'
    ], $rows, $isPg);
}
$iotRows = $pdo->query("SELECT id, device_uid, device_type, last_reading_value, last_reading_unit, last_humidity, last_latitude, last_longitude, battery_pct FROM iot_devices WHERE is_archived = FALSE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
echo "[OK] iot_devices: " . activeCount($pdo, 'iot_devices', 'bool') . "\n";

$need = max(0, ($TARGET + 25) - activeCount($pdo, 'iot_telemetry_logs'));
if ($need > 0) {
    $rows = [];
    for ($i = 0; $i < $need + 5; $i++) {
        $d = $iotRows[$i % count($iotRows)];
        $metric = match ($d['device_type']) { 'gps_tracker' => 'gps', 'rfid_gate' => 'rfid_scan', 'hazmat_sensor' => 'gas_ppm', 'smart_scale' => 'weight', default => 'temperature' };
        $isAlert = ($i % 19 === 0);
        $rows[] = [
            (int)$d['id'],
            $d['device_uid'],
            $metric,
            $d['last_reading_value'],
            $d['last_reading_unit'],
            $d['last_humidity'],
            $d['last_latitude'],
            $d['last_longitude'],
            $metric === 'gps' ? $d['last_reading_value'] : null,
            $metric === 'rfid_scan' ? ('RFID-TAG-' . str_pad((string)(100 + $i), 4, '0', STR_PAD_LEFT)) : null,
            (int)$d['battery_pct'],
            $isPg ? ($isAlert ? 'true' : 'false') : ($isAlert ? 1 : 0),
            $isAlert ? "Threshold excursion logged on {$d['device_uid']}" : null,
        ];
    }
    batchInsert($pdo, 'iot_telemetry_logs', [
        'device_id', 'device_uid', 'metric_type', 'reading_value', 'reading_unit', 'humidity_pct',
        'latitude', 'longitude', 'speed_kmh', 'rfid_tag', 'battery_pct', 'is_alert', 'alert_message'
    ], $rows, $isPg);
}
echo "[OK] iot_telemetry_logs: " . activeCount($pdo, 'iot_telemetry_logs') . "\n";

// ============================================================================
// 14. TOUR OPERATIONS SCM SUB-MODULES (all >= 105)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'fleet_vehicles', 'int'));
if ($need > 0) {
    $vTypes = ['coach', 'van', 'vessel', 'truck'];
    $makes = ['Higer', 'Toyota', 'Nissan', 'Isuzu', 'Yutong', 'SeaCraft'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $vt = $vTypes[$i % count($vTypes)];
        $rows[] = [
            'TS-FLT-' . str_pad((string)($i + 100), 4, '0', STR_PAD_LEFT),
            $vt,
            $makes[$i % count($makes)],
            'TourSeries ' . (2022 + ($i % 5)),
            2022 + ($i % 5),
            'N' . chr(65 + ($i % 20)) . chr(66 + ($i % 20)) . '-' . (1000 + $i),
            12000 + ($i * 950),
            $vt === 'vessel' ? 'hours' : 'km',
            'active',
            'Active regional tour vehicle',
            0,
        ];
    }
    batchInsert($pdo, 'fleet_vehicles', ['unit_code', 'unit_type', 'make', 'model', 'model_year', 'registration', 'meter_reading', 'meter_unit', 'status', 'notes', 'is_archived'], $rows, $isPg);
}
$vehicleIds = $pdo->query("SELECT id FROM fleet_vehicles WHERE is_archived = 0 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);

$need = max(0, $TARGET - activeCount($pdo, 'fleet_parts', 'int'));
if ($need > 0) {
    $fpCats = ['electrical', 'engine', 'brakes', 'tires', 'marine', 'suspension'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $rows[] = [
            'FP-PH-' . str_pad((string)($i + 200), 4, '0', STR_PAD_LEFT),
            ucfirst($fpCats[$i % count($fpCats)]) . " OEM Spare Assembly #{$i}",
            $fpCats[$i % count($fpCats)],
            'OEM-TS-' . (4000 + $i),
            'Higer, Toyota HiAce, Isuzu NLR',
            'coach,van',
            8 + ($i % 35),
            6,
            12,
            round(950 + (($i * 420) % 16000), 2),
            $supplierIds[$i % count($supplierIds)],
            'BIN-FP-' . str_pad((string)(($i % 30) + 1), 2, '0', STR_PAD_LEFT),
            ($i % 5 === 0) ? 1 : 0,
            ($i % 5 === 0) ? 1500.00 : 0.00,
            0,
        ];
    }
    batchInsert($pdo, 'fleet_parts', ['part_number', 'part_name', 'category', 'oem_number', 'compatible_models', 'unit_types', 'on_hand', 'min_critical', 'reorder_qty', 'unit_cost', 'supplier_id', 'bin_location', 'is_core_tracked', 'core_charge', 'is_archived'], $rows, $isPg);
}
$fleetPartIds = $pdo->query("SELECT id FROM fleet_parts WHERE is_archived = 0 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);

$need = max(0, $TARGET - activeCount($pdo, 'fleet_service_schedules'));
if ($need > 0) {
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $rows[] = [
            (int)$vehicleIds[$i % count($vehicleIds)],
            (int)$fleetPartIds[$i % count($fleetPartIds)],
            'Scheduled PMS Check #' . ($i + 20),
            1 + ($i % 4),
            10000,
            90,
            date('Y-m-d', strtotime('-' . (30 + ($i % 50)) . ' days')),
            20000 + ($i * 500),
            date('Y-m-d', strtotime('+' . (5 + ($i % 60)) . ' days')),
            30000 + ($i * 500),
            'scheduled',
            'Automated preventive fleet maintenance',
        ];
    }
    batchInsert($pdo, 'fleet_service_schedules', ['vehicle_id', 'part_id', 'task_name', 'parts_per_service', 'interval_meter', 'interval_days', 'last_service_date', 'last_service_meter', 'next_due_date', 'next_due_meter', 'status', 'notes'], $rows, $isPg);
}

$need = max(0, $TARGET - activeCount($pdo, 'forecast_consumables', 'int'));
if ($need > 0) {
    $tTypes = ['island_hopping', 'city_heritage', 'mountain_trek', 'cultural_food', 'corporate_mice'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $rows[] = [
            $productIds[$i % count($productIds)],
            "Tour Consumable Item #{$i} (" . $tTypes[$i % count($tTypes)] . ")",
            $units[$i % count($units)],
            round(0.5 + (($i % 4) * 0.25), 2),
            $tTypes[$i % count($tTypes)],
            5 + ($i % 10),
            0.95,
            100 + ($i * 5),
            0,
        ];
    }
    batchInsert($pdo, 'forecast_consumables', ['product_id', 'item_name', 'unit', 'usage_per_pax', 'tour_type', 'lead_time_days', 'service_level', 'manual_on_hand', 'is_archived'], $rows, $isPg);
}

$need = max(0, $TARGET - activeCount($pdo, 'forecast_booking_curve'));
if ($need > 0) {
    $tTypes = ['island_hopping', 'city_heritage', 'mountain_trek', 'cultural_food', 'corporate_mice'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $booked = 30 + (($i * 7) % 180);
        $rows[] = [
            date('Y-m-d', strtotime('+' . ($i % 90) . ' days')),
            $tTypes[$i % count($tTypes)],
            $booked,
            $booked + 20 + ($i % 30),
            'booking_engine',
            'BK-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            date('Y-m-d'),
        ];
    }
    batchInsert($pdo, 'forecast_booking_curve', ['departure_date', 'tour_type', 'booked_pax', 'expected_pax', 'source', 'external_ref', 'snapshot_date'], $rows, $isPg);
}

$need = max(0, $TARGET - activeCount($pdo, 'tour_kits', 'int'));
if ($need > 0) {
    $tTypes = ['island_hopping', 'city_heritage', 'mountain_trek', 'cultural_food', 'corporate_mice'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $c = $cities[$i % count($cities)];
        $rows[] = [
            'TK-PH-' . str_pad((string)($i + 100), 4, '0', STR_PAD_LEFT),
            "{$c[0]} Excursion Bundle #{$i}",
            "Standardized guest tour kit for {$c[0]} departures.",
            $tTypes[$i % count($tTypes)],
            1.0,
            $warehouseIds[$i % count($warehouseIds)],
            40 + ($i % 80),
            10 + ($i % 25),
            5 + ($i % 15),
            'active',
            0,
            $adminId,
        ];
    }
    batchInsert($pdo, 'tour_kits', ['kit_code', 'kit_name', 'description', 'tour_type', 'kits_per_pax', 'warehouse_id', 'assembled_qty', 'reserved_qty', 'issued_qty', 'status', 'is_archived', 'created_by'], $rows, $isPg);
}
$kitIds = $pdo->query("SELECT id FROM tour_kits WHERE is_archived = 0 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);

$need = max(0, $TARGET - activeCount($pdo, 'tour_kit_components'));
if ($need > 0) {
    $rows = [];
    for ($i = 0; $i < $need + 5; $i++) {
        $rows[] = [(int)$kitIds[$i % count($kitIds)], $productIds[$i % count($productIds)], 1 + ($i % 4), $i % 2];
    }
    batchInsert($pdo, 'tour_kit_components', ['kit_id', 'product_id', 'quantity', 'is_reusable'], $rows, $isPg);
}

$need = max(0, $TARGET - activeCount($pdo, 'tour_kit_reservations'));
if ($need > 0) {
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $pax = 15 + ($i % 45);
        $rows[] = [
            'TKR-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            (int)$kitIds[$i % count($kitIds)],
            'TOUR-RES-' . (2000 + $i),
            date('Y-m-d', strtotime('+' . (2 + ($i % 50)) . ' days')),
            $pax,
            $pax,
            ($i % 4 === 0) ? $pax : 0,
            ($i % 4 === 0) ? 'returned' : (($i % 3 === 0) ? 'issued' : 'reserved'),
            $guides[$i % count($guides)],
            'Scheduled tour departure kit reservation',
            $adminId,
        ];
    }
    batchInsert($pdo, 'tour_kit_reservations', ['reservation_code', 'kit_id', 'tour_reference', 'departure_date', 'pax_count', 'kits_reserved', 'kits_returned', 'status', 'guide_name', 'notes', 'created_by'], $rows, $isPg);
}

$need = max(0, $TARGET - activeCount($pdo, 'assets_register', 'int'));
if ($need > 0) {
    $aCats = ['communications', 'safety', 'media', 'power', 'warehouse', 'marine'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $c = $cities[$i % count($cities)];
        $tag = 'AST-PH-' . str_pad((string)($i + 100), 4, '0', STR_PAD_LEFT);
        $cost = round(25000 + (($i * 3500) % 190000), 2);
        $rows[] = [
            $tag,
            "{$c[0]} Field Equipment Asset #{$i}",
            $aCats[$i % count($aCats)],
            'SN-AST-' . (50000 + $i),
            'BAR-' . $tag,
            'RFID-AST-' . str_pad((string)($i + 100), 4, '0', STR_PAD_LEFT),
            "{$c[0]} Depot",
            date('Y-m-d', strtotime('-' . (60 + ($i % 300)) . ' days')),
            $cost,
            round($cost * 0.15, 2),
            48,
            'straight_line',
            '1510-Equipment',
            '1590-AccumDepr',
            '6410-DeprExp',
            ($i % 3 === 0) ? 'checked_out' : 'available',
            ($i % 5 === 0) ? 'fair' : 'good',
            90,
            date('Y-m-d', strtotime('+' . (15 + ($i % 75)) . ' days')),
            0,
        ];
    }
    batchInsert($pdo, 'assets_register', [
        'asset_tag', 'asset_name', 'category', 'serial_number', 'barcode', 'rfid_tag', 'home_location',
        'acquisition_date', 'acquisition_cost', 'salvage_value', 'useful_life_months',
        'depreciation_method', 'gl_asset_account', 'gl_accum_account', 'gl_expense_account',
        'status', 'condition_rating', 'maintenance_interval_days', 'next_maintenance_date', 'is_archived'
    ], $rows, $isPg);
}
$assetIds = $pdo->query("SELECT id FROM assets_register WHERE is_archived = 0 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);

$need = max(0, $TARGET - activeCount($pdo, 'asset_checkouts'));
if ($need > 0) {
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $rows[] = [
            (int)$assetIds[$i % count($assetIds)],
            $guides[$i % count($guides)],
            'Tour Operations Lead',
            'TOUR-AST-' . (1000 + $i),
            date('Y-m-d', strtotime('+' . (2 + ($i % 20)) . ' days')),
            'good',
            'Custody logged via ALTM',
            $adminId,
        ];
    }
    batchInsert($pdo, 'asset_checkouts', ['asset_id', 'assignee_name', 'assignee_role', 'tour_reference', 'expected_return', 'condition_out', 'notes', 'checked_out_by'], $rows, $isPg);
}

$need = max(0, $TARGET - activeCount($pdo, 'qc_inspections'));
if ($need > 0) {
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $def = ($i % 6 === 0) ? 2 : 0;
        $rows[] = [
            'QC-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            (int)$poRows[$i % count($poRows)]['id'],
            (int)$batchIds[$i % count($batchIds)],
            $productIds[$i % count($productIds)],
            $supplierIds[$i % count($supplierIds)],
            100,
            20,
            $def,
            1,
            $def > 0 ? 'conditional' : 'passed',
            $def > 0 ? 'rework' : 'accept',
            'QA Inspector Athena',
            'AQL Level II goods receipt inspection #' . $i,
            $adminId,
        ];
    }
    batchInsert($pdo, 'qc_inspections', ['inspection_number', 'po_id', 'batch_id', 'product_id', 'supplier_id', 'lot_quantity', 'sample_size', 'defects_found', 'acceptance_number', 'result', 'disposition', 'inspector_name', 'notes', 'inspected_by'], $rows, $isPg);
}
$qcIds = $pdo->query("SELECT id FROM qc_inspections ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);

$need = max(0, $TARGET - activeCount($pdo, 'rma_requests'));
if ($need > 0) {
    $rSts = ['requested', 'received', 'under_review', 'approved', 'completed'];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $rows[] = [
            'RMA-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            'warehouse_qc',
            $guides[$i % count($guides)],
            '+63 917 555 ' . str_pad((string)(2000 + $i), 4, '0', STR_PAD_LEFT),
            'TOUR-RMA-' . (1000 + $i),
            $productIds[$i % count($productIds)],
            $supplierIds[$i % count($supplierIds)],
            $warehouseIds[$i % count($warehouseIds)],
            1 + ($i % 6),
            'damaged_in_transit',
            'Returned unit logged during receiving QA #' . $i,
            $rSts[$i % count($rSts)],
            'replace',
            round(1500 + (($i * 650) % 24000), 2),
            $adminId,
        ];
    }
    batchInsert($pdo, 'rma_requests', ['rma_number', 'source', 'requester_name', 'contact', 'tour_reference', 'product_id', 'supplier_id', 'warehouse_id', 'quantity', 'reason', 'description', 'status', 'disposition', 'credit_expected', 'created_by'], $rows, $isPg);
}
$rmaIds = $pdo->query("SELECT id FROM rma_requests ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);

$need = max(0, $TARGET - activeCount($pdo, 'vendor_disputes'));
if ($need > 0) {
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $amt = round(2500 + (($i * 850) % 32000), 2);
        $settled = ($i % 2 === 0);
        $rows[] = [
            'DSP-2026-' . str_pad((string)($i + 1000), 5, '0', STR_PAD_LEFT),
            $supplierIds[$i % count($supplierIds)],
            (int)$rmaIds[$i % count($rmaIds)],
            (int)$qcIds[$i % count($qcIds)],
            (int)$poRows[$i % count($poRows)]['id'],
            'quality_defect',
            $amt,
            $settled ? $amt : 0.00,
            'Vendor quality claim #' . $i,
            $settled ? 'settled' : 'open',
            $settled ? 'Credit memo issued' : 'Pending vendor acknowledgement',
            $adminId,
            $settled ? date('Y-m-d H:i:s') : null,
        ];
    }
    batchInsert($pdo, 'vendor_disputes', ['dispute_number', 'supplier_id', 'rma_id', 'inspection_id', 'po_id', 'dispute_type', 'amount_claimed', 'amount_settled', 'description', 'status', 'resolution_notes', 'opened_by', 'resolved_at'], $rows, $isPg);
}

$scIds = $pdo->query("SELECT id FROM service_contracts ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
$rtIds = $pdo->query("SELECT id FROM service_rate_tiers ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
if (!empty($scIds)) {
    $need = max(0, $TARGET - activeCount($pdo, 'service_allotments'));
    if ($need > 0) {
        $rows = [];
        for ($i = 1; $i <= $need + 5; $i++) {
            $allot = 20 + ($i % 40);
            $sold = min($allot, 5 + ($i % 25));
            $rows[] = [
                (int)$scIds[$i % count($scIds)],
                date('Y-m-d', strtotime('+' . (4 + ($i % 75)) . ' days')),
                $allot,
                $sold,
                0,
                date('Y-m-d', strtotime('+' . (1 + ($i % 30)) . ' days')),
                !empty($rtIds) ? (int)$rtIds[$i % count($rtIds)] : null,
                round(2400 + (($i * 225) % 8500), 2),
                'open',
                'Peak season service capacity allotment #' . $i,
            ];
        }
        batchInsert($pdo, 'service_allotments', ['contract_id', 'service_date', 'units_allotted', 'units_sold', 'units_released', 'release_date', 'rate_tier_id', 'rate', 'status', 'notes'], $rows, $isPg);
    }
}

// ============================================================================
// 15. IN-APP NOTIFICATIONS (>= 105)
// ============================================================================
$need = max(0, $TARGET - activeCount($pdo, 'notifications'));
if ($need > 0) {
    $nTypes = [
        ['stock_alert', 'warning', 'Low Stock Alert', 'inventory.php?filter=low_stock', 'admin'],
        ['batch_expiry', 'warning', 'Batch Expiring Within 30 Days', 'inventory.php?filter=expiring', 'warehouse_manager'],
        ['approval_request', 'info', 'Purchase Order Pending Approval', 'purchase-orders.php', 'admin'],
        ['supplier_bid', 'success', 'New Supplier Bid Submitted', 'bidding.php', 'procurement_officer'],
        ['iot_alert', 'danger', 'Cold-Chain Sensor Check Alert', 'iot-monitor.php', 'admin'],
    ];
    $rows = [];
    for ($i = 1; $i <= $need + 5; $i++) {
        $nt = $nTypes[$i % count($nTypes)];
        $isRead = ($i > 12); // Keep top 12 unread so badge looks crisp & realistic
        $rows[] = [
            null,
            $nt[4],
            $nt[0],
            $nt[1],
            "{$nt[2]} #{$i}",
            "Automated operational alert #{$i} generated for " . $cities[$i % count($cities)][0] . " operations.",
            $nt[3],
            "seed-notif-100-{$i}",
            $isPg ? ($isRead ? 'true' : 'false') : ($isRead ? 1 : 0),
            $isPg ? 'false' : 0,
        ];
    }
    batchInsert($pdo, 'notifications', ['user_id', 'role_target', 'type', 'severity', 'title', 'message', 'link', 'dedupe_key', 'is_read', 'email_sent'], $rows, $isPg);
}
echo "[OK] notifications: " . activeCount($pdo, 'notifications') . "\n";

// ============================================================================
// FINAL VERIFICATION SUMMARY
// ============================================================================
echo "\n=== FINAL VERIFIED ACTIVE ROW COUNTS (Target >= 100+, Accounts untouched) ===\n";
$checkList = [
    ['inventory_groups', null],
    ['warehouses', 'bool'],
    ['warehouse_zones', null],
    ['warehouse_bins', null],
    ['iot_devices', 'bool'],
    ['iot_telemetry_logs', null],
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
    ['vendor_supply_quotes', null],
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
    ['notifications', null],
    ['audit_logs', null],
    ['users (UNTOUCHED)', 'bool'],
];

$below100 = 0;
foreach ($checkList as [$tbl, $arch]) {
    $realTbl = str_replace(' (UNTOUCHED)', '', $tbl);
    $cnt = activeCount($pdo, $realTbl, $arch);
    if ($realTbl !== 'users' && $cnt < 100) $below100++;
    echo sprintf("%-42s => %d\n", $tbl, $cnt);
}
echo "\nSub-modules below 100: {$below100}\n";
exit($below100 === 0 ? 0 : 1);
