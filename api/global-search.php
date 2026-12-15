<?php
declare(strict_types=1);

/**
 * api/global-search.php
 * Role-aware global search across SKU/Products, Purchase Orders, Shipments,
 * Suppliers, Documents, Requisitions, Warehouses, and Bidding Tenders.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
}

$q = trim((string)($_GET['q'] ?? ''));
if (strlen($q) < 2) {
    echo json_encode(['success' => true, 'results' => []]);
    exit();
}

$role = strtolower(trim((string)($_SESSION['role'] ?? 'employer')));
$driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
$isPg = in_array($driver, ['pgsql', 'postgres', 'postgresql'], true);
$notArchived = $isPg ? 'is_archived = FALSE' : 'is_archived = 0';
$likeOp = $isPg ? 'ILIKE' : 'LIKE';
$term = '%' . $q . '%';
$results = [];

try {
    // 1. Products (SKU, Name, Barcode)
    if (roleCanAccessPage('inventory.php', $role)) {
        $st = $pdo->prepare("SELECT id, sku, product_name, barcode, current_stock, unit_price FROM products WHERE {$notArchived} AND (sku {$likeOp} ? OR product_name {$likeOp} ? OR barcode {$likeOp} ?) ORDER BY id DESC LIMIT 5");
        $st->execute([$term, $term, $term]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $results[] = [
                'type' => 'Product',
                'icon' => 'fa-box',
                'title' => $r['product_name'],
                'subtitle' => "{$r['sku']} • Stock: {$r['current_stock']} • ₱" . number_format((float)$r['unit_price'], 2),
                'url' => 'inventory.php?search=' . urlencode((string)$r['sku']),
            ];
        }
    }

    // 2. Purchase Orders
    if (roleCanAccessPage('purchase-orders.php', $role)) {
        $st = $pdo->prepare("SELECT id, po_number, status, total_amount FROM purchase_orders WHERE {$notArchived} AND (po_number {$likeOp} ? OR COALESCE(vendor_invoice_ref, '') {$likeOp} ? OR COALESCE(delivery_receipt_ref, '') {$likeOp} ?) ORDER BY id DESC LIMIT 5");
        $st->execute([$term, $term, $term]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $results[] = [
                'type' => 'Purchase Order',
                'icon' => 'fa-file-invoice',
                'title' => $r['po_number'],
                'subtitle' => ucfirst((string)$r['status']) . ' • ₱' . number_format((float)$r['total_amount'], 2),
                'url' => 'purchase-orders.php?action=view&id=' . (int)$r['id'],
            ];
        }
    }

    // 3. Shipments
    if (roleCanAccessPage('shipments.php', $role)) {
        $st = $pdo->prepare("SELECT id, shipment_id, tracking_number, carrier, status FROM shipments WHERE {$notArchived} AND (shipment_id {$likeOp} ? OR COALESCE(tracking_number, '') {$likeOp} ? OR COALESCE(carrier, '') {$likeOp} ?) ORDER BY id DESC LIMIT 5");
        $st->execute([$term, $term, $term]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $results[] = [
                'type' => 'Shipment',
                'icon' => 'fa-ship',
                'title' => $r['shipment_id'] . ($r['tracking_number'] ? " ({$r['tracking_number']})" : ''),
                'subtitle' => ($r['carrier'] ?: 'Carrier') . ' • ' . ucfirst(str_replace('_', ' ', (string)$r['status'])),
                'url' => 'shipments.php?action=view&id=' . (int)$r['id'],
            ];
        }
    }

    // 4. Suppliers
    if (roleCanAccessPage('suppliers.php', $role)) {
        $st = $pdo->prepare("SELECT id, supplier_code, company_name, contact_person, email FROM suppliers WHERE {$notArchived} AND (supplier_code {$likeOp} ? OR company_name {$likeOp} ? OR COALESCE(contact_person, '') {$likeOp} ?) ORDER BY id DESC LIMIT 5");
        $st->execute([$term, $term, $term]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $results[] = [
                'type' => 'Supplier',
                'icon' => 'fa-truck',
                'title' => $r['company_name'],
                'subtitle' => "{$r['supplier_code']}" . ($r['contact_person'] ? " • {$r['contact_person']}" : ''),
                'url' => 'suppliers.php?search=' . urlencode((string)$r['supplier_code']),
            ];
        }
    }

    // 5. Documents
    if (roleCanAccessPage('documents.php', $role)) {
        $st = $pdo->prepare("SELECT id, document_number, title, document_type, status FROM documents WHERE {$notArchived} AND (document_number {$likeOp} ? OR title {$likeOp} ?) ORDER BY id DESC LIMIT 5");
        $st->execute([$term, $term]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $results[] = [
                'type' => 'Document',
                'icon' => 'fa-file-alt',
                'title' => $r['document_number'] . ' — ' . $r['title'],
                'subtitle' => strtoupper((string)$r['document_type']) . ' • ' . ucfirst((string)$r['status']),
                'url' => 'documents.php?action=view&id=' . (int)$r['id'],
            ];
        }
    }

    // 6. Purchase Requisitions
    if (roleCanAccessPage('requisitions.php', $role)) {
        $st = $pdo->prepare("SELECT id, pr_number, title, status FROM purchase_requisitions WHERE {$notArchived} AND (pr_number {$likeOp} ? OR title {$likeOp} ?) ORDER BY id DESC LIMIT 5");
        $st->execute([$term, $term]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $results[] = [
                'type' => 'Requisition',
                'icon' => 'fa-clipboard-list',
                'title' => $r['pr_number'] . ' — ' . $r['title'],
                'subtitle' => ucfirst(str_replace('_', ' ', (string)$r['status'])),
                'url' => 'requisitions.php?action=view&id=' . (int)$r['id'],
            ];
        }
    }

    // 7. Warehouses
    if (roleCanAccessPage('warehouses.php', $role)) {
        $st = $pdo->prepare("SELECT id, warehouse_code, name, location FROM warehouses WHERE {$notArchived} AND (warehouse_code {$likeOp} ? OR name {$likeOp} ? OR COALESCE(location, '') {$likeOp} ?) ORDER BY id DESC LIMIT 4");
        $st->execute([$term, $term, $term]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $results[] = [
                'type' => 'Warehouse',
                'icon' => 'fa-warehouse',
                'title' => $r['name'],
                'subtitle' => "{$r['warehouse_code']}" . ($r['location'] ? " • {$r['location']}" : ''),
                'url' => 'warehouses.php?search=' . urlencode((string)$r['warehouse_code']),
            ];
        }
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    exit();
}

echo json_encode(['success' => true, 'query' => $q, 'results' => array_slice($results, 0, 15)]);
