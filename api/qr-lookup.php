<?php
declare(strict_types=1);

/**
 * api/qr-lookup.php
 * Parses scanned QR / 1D Barcode payloads (including Tour-Sphere multi-line QR text,
 * legacy pipe-delimited codes, or raw SKU/barcode strings) and returns product + open PO matches.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/barcode.php';

header('Content-Type: application/json; charset=utf-8');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
}

$rawCode = trim((string)($_GET['code'] ?? ($_POST['code'] ?? '')));
if ($rawCode === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'No code provided']);
    exit();
}

// Extract candidate SKU / Barcode identifiers from structured QR text
$candidates = [$rawCode];
if (preg_match('/SKU:\s*([^\r\n|]+)/i', $rawCode, $m)) {
    $candidates[] = trim($m[1]);
}
if (preg_match('/Barcode:\s*([^\r\n|]+)/i', $rawCode, $m)) {
    $candidates[] = trim($m[1]);
}
if (preg_match('/BC:([^\r\n|]+)/i', $rawCode, $m)) {
    $candidates[] = trim($m[1]);
}
if (preg_match('/TOURSPHERE\|PROD\|([^|]+)/i', $rawCode, $m)) {
    $candidates[] = trim($m[1]);
}
if (preg_match('/Item ID:\s*#?(\d+)/i', $rawCode, $m)) {
    $candidateId = (int)$m[1];
} else {
    $candidateId = 0;
}
$candidates = array_values(array_unique(array_filter($candidates)));

$driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
$isPg = in_array($driver, ['pgsql', 'postgres', 'postgresql'], true);
$notArchived = $isPg ? 'is_archived = FALSE' : 'is_archived = 0';

$product = null;
try {
    foreach ($candidates as $cand) {
        $st = $pdo->prepare("SELECT * FROM products WHERE {$notArchived} AND (LOWER(sku) = LOWER(?) OR LOWER(COALESCE(barcode, '')) = LOWER(?)) LIMIT 1");
        $st->execute([$cand, $cand]);
        $product = $st->fetch(PDO::FETCH_ASSOC);
        if ($product) break;
    }

    if (!$product && $candidateId > 0) {
        $st = $pdo->prepare("SELECT * FROM products WHERE {$notArchived} AND id = ? LIMIT 1");
        $st->execute([$candidateId]);
        $product = $st->fetch(PDO::FETCH_ASSOC);
    }

    // Partial match fallback on first candidate
    if (!$product && !empty($candidates)) {
        $likeOp = $isPg ? 'ILIKE' : 'LIKE';
        $term = '%' . $candidates[0] . '%';
        $st = $pdo->prepare("SELECT * FROM products WHERE {$notArchived} AND (sku {$likeOp} ? OR COALESCE(barcode, '') {$likeOp} ? OR product_name {$likeOp} ?) LIMIT 1");
        $st->execute([$term, $term, $term]);
        $product = $st->fetch(PDO::FETCH_ASSOC);
    }

    if (!$product) {
        echo json_encode(['success' => false, 'error' => 'No active product matched scanned code: ' . substr($rawCode, 0, 80)]);
        exit();
    }

    $pid = (int)$product['id'];
    $product['barcode'] = normalizeProductBarcodeCode($product['barcode'] ?? null, (string)$product['sku'], $pid);

    // Warehouse breakdown
    $whStmt = $pdo->prepare("SELECT wi.warehouse_id, wi.quantity, w.name AS warehouse_name, w.warehouse_code FROM warehouse_inventory wi LEFT JOIN warehouses w ON w.id = wi.warehouse_id WHERE wi.product_id = ?");
    $whStmt->execute([$pid]);
    $warehouseStocks = $whStmt->fetchAll(PDO::FETCH_ASSOC);

    // Open POs containing this product (for Purchase Orders receiving scan)
    $poStmt = $pdo->prepare("
        SELECT po.id AS po_id, po.po_number, po.status, po.expected_delivery, poi.quantity, COALESCE(poi.received_quantity, 0) AS received_quantity, s.company_name AS supplier_name
        FROM purchase_order_items poi
        JOIN purchase_orders po ON po.id = poi.po_id
        LEFT JOIN suppliers s ON s.id = po.supplier_id
        WHERE poi.product_id = ? AND po.{$notArchived} AND po.status IN ('approved', 'shipped', 'pending')
        ORDER BY po.id DESC
        LIMIT 8
    ");
    $poStmt->execute([$pid]);
    $openPos = $poStmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'product' => [
            'id' => $pid,
            'sku' => $product['sku'],
            'product_name' => $product['product_name'],
            'brand' => $product['brand'] ?? '',
            'category' => $product['category'] ?? '',
            'barcode' => $product['barcode'],
            'current_stock' => (int)$product['current_stock'],
            'unit_measure' => $product['unit_measure'] ?: 'pcs',
            'unit_price' => number_format((float)$product['unit_price'], 2),
            'status' => $product['status'] ?? 'active',
        ],
        'warehouse_stocks' => $warehouseStocks,
        'open_pos' => $openPos,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
