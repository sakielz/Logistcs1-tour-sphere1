<?php
declare(strict_types=1);

/**
 * api/unified-export.php
 * Unified role-aware CSV / JSON export across any ERP module from the global header.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

if (!isLoggedIn()) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
}

$role = strtolower(trim((string)($_SESSION['role'] ?? 'employer')));
$userId = (int)($_SESSION['user_id'] ?? 1);
$module = strtolower(trim((string)($_GET['module'] ?? 'products')));
$format = strtolower(trim((string)($_GET['format'] ?? 'csv')));

$driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
$isPg = in_array($driver, ['pgsql', 'postgres', 'postgresql'], true);
$notArchived = $isPg ? 'is_archived = FALSE' : 'is_archived = 0';

$catalog = [
    'products' => ['page' => 'inventory.php', 'label' => 'Inventory Products', 'sql' => "SELECT id, sku, product_name, brand, category, unit_cost, unit_price, current_stock, reorder_point, safety_stock, barcode, status FROM products WHERE {$notArchived} ORDER BY id DESC"],
    'stock_movements' => ['page' => 'stock-movements.php', 'label' => 'Stock Movements', 'sql' => "SELECT it.id, p.sku, p.product_name, it.transaction_type, it.quantity, it.previous_balance, it.new_balance, it.reference_document, it.notes, it.created_at FROM inventory_transactions it LEFT JOIN products p ON p.id = it.product_id ORDER BY it.created_at DESC LIMIT 1000"],
    'purchase_orders' => ['page' => 'purchase-orders.php', 'label' => 'Purchase Orders', 'sql' => "SELECT po.id, po.po_number, s.company_name AS supplier, po.order_date, po.expected_delivery, po.total_amount, po.currency, po.status, po.approval_status, po.three_way_matching_status FROM purchase_orders po LEFT JOIN suppliers s ON s.id = po.supplier_id WHERE po.{$notArchived} ORDER BY po.id DESC"],
    'requisitions' => ['page' => 'requisitions.php', 'label' => 'Purchase Requisitions', 'sql' => "SELECT id, pr_number, title, department, required_date, priority, estimated_total, status FROM purchase_requisitions WHERE {$notArchived} ORDER BY id DESC"],
    'suppliers' => ['page' => 'suppliers.php', 'label' => 'Suppliers', 'sql' => "SELECT id, supplier_code, company_name, contact_person, email, phone, supplier_type, rating, performance_score, compliance_status, status FROM suppliers WHERE {$notArchived} ORDER BY id DESC"],
    'shipments' => ['page' => 'shipments.php', 'label' => 'Shipments', 'sql' => "SELECT id, shipment_id, carrier, tracking_number, mode, origin, destination, departure_date, expected_arrival, status, freight_cost FROM shipments WHERE {$notArchived} ORDER BY id DESC"],
    'documents' => ['page' => 'documents.php', 'label' => 'Logistics Documents', 'sql' => "SELECT id, document_number, document_type, title, related_module, status, verification_status, created_at FROM documents WHERE {$notArchived} ORDER BY id DESC"],
    'warehouses' => ['page' => 'warehouses.php', 'label' => 'Warehouses', 'sql' => "SELECT id, warehouse_code, name, location, capacity, current_utilization, type, status FROM warehouses WHERE {$notArchived} ORDER BY id DESC"],
    'contracts' => ['page' => 'contracts.php', 'label' => 'Procurement Contracts', 'sql' => "SELECT c.id, c.contract_number, s.company_name AS supplier, c.title, c.start_date, c.end_date, c.total_value, c.status FROM procurement_contracts c LEFT JOIN suppliers s ON s.id = c.supplier_id WHERE c.{$notArchived} ORDER BY c.id DESC"],
    'audit_logs' => ['page' => 'logs.php', 'label' => 'Audit Logs', 'sql' => "SELECT al.id, u.username, al.action, al.module, al.description, al.ip_address, al.created_at FROM audit_logs al LEFT JOIN users u ON u.id = al.user_id ORDER BY al.created_at DESC LIMIT 1000"],
];

if (!isset($catalog[$module]) || !roleCanAccessPage($catalog[$module]['page'], $role)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Module unavailable or access denied']);
    exit();
}

$rows = $pdo->query($catalog[$module]['sql'])->fetchAll(PDO::FETCH_ASSOC);
if (function_exists('logAudit')) {
    logAudit($userId, 'unified_export', 'reporting', "Exported {$catalog[$module]['label']} (" . count($rows) . " rows, format: {$format})");
}

$filename = 'toursphere_' . $module . '_' . date('Ymd_His');

if ($format === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"{$filename}.json\"");
    echo json_encode(['module' => $module, 'exported_at' => date('c'), 'count' => count($rows), 'data' => $rows], JSON_PRETTY_PRINT);
    exit();
}

header('Content-Type: text/csv; charset=utf-8');
header("Content-Disposition: attachment; filename=\"{$filename}.csv\"");
$out = fopen('php://output', 'w');
// UTF-8 BOM for clean Excel compatibility
fwrite($out, "\xEF\xBB\xBF");
if (!empty($rows)) {
    fputcsv($out, array_keys($rows[0]));
    foreach ($rows as $row) {
        fputcsv($out, $row);
    }
} else {
    fputcsv($out, ['No records available']);
}
fclose($out);
exit();
