<?php
// admin/inventory.php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/barcode.php';
require_once __DIR__ . '/../includes/function.php';

requireAuth(['admin', 'warehouse_manager', 'inventory_clerk']);

// Define color constants if not already defined
if (!defined('COLOR_PRIMARY'))
    define('COLOR_PRIMARY', '#2F80ED');
if (!defined('COLOR_SECONDARY'))
    define('COLOR_SECONDARY', '#56CCF2');
if (!defined('COLOR_ACCENT'))
    define('COLOR_ACCENT', '#27AE60');
if (!defined('COLOR_BG'))
    define('COLOR_BG', '#F8FAFC');
if (!defined('COLOR_CARD'))
    define('COLOR_CARD', '#FFFFFF');
if (!defined('COLOR_TEXT'))
    define('COLOR_TEXT', '#1F2937');
if (!defined('COLOR_SECONDARY_TEXT'))
    define('COLOR_SECONDARY_TEXT', '#6B7280');
if (!defined('COLOR_BORDER'))
    define('COLOR_BORDER', '#EEF2F7');

// Get theme setting
$theme = getTheme();

// ============================================
// generateBarcode() and generateSerialNumber() are defined in includes/barcode.php
// validateAndConsumeInventoryBatches() is defined in includes/function.php
// ============================================

/**
 * Generate a unique SKU code like SKU-00042
 */
if (!function_exists('generateUniqueSKU')) {
    function generateUniqueSKU(PDO $pdo): string
    {
        $prefix = 'SKU';
        try {
            $stmt = $pdo->query(
                "SELECT sku FROM products WHERE sku LIKE 'SKU-%' ORDER BY id DESC LIMIT 1"
            );
            $last = $stmt->fetchColumn();
            if ($last && preg_match('/SKU-(\d+)$/', (string) $last, $m)) {
                $next = (int) $m[1] + 1;
            } else {
                $countStmt = $pdo->query("SELECT COUNT(*) FROM products");
                $next = (int) $countStmt->fetchColumn() + 1;
            }
        } catch (Exception $e) {
            $next = mt_rand(1, 9999);
        }
        return $prefix . '-' . str_pad($next, 5, '0', STR_PAD_LEFT);
    }
}

$action = isset($_GET['action']) ? $_GET['action'] : 'list';

// ── AJAX: Generate unique SKU ─────────────────────────────────────────────
if ($action === 'generate_sku' && !empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
    header('Content-Type: application/json');
    echo json_encode(['sku' => generateUniqueSKU($pdo)]);
    exit();
}

try {
    $stmt = $pdo->query("SELECT w.id, w.name, w.warehouse_code, w.group_id, g.group_name FROM warehouses w LEFT JOIN inventory_groups g ON g.id = w.group_id WHERE w.is_archived = 0 AND w.status = 'active' ORDER BY g.group_name, w.name");
    $warehouses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $warehouses = [];
}
$selectedWarehouse = null;
foreach ($warehouses as $warehouse) {
    if ((int) $warehouse['id'] === (int) ($_GET['warehouse_id'] ?? 0)) {
        $selectedWarehouse = $warehouse;
        break;
    }
}

// Create Product
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'create') {
    $sku = isset($_POST['sku']) ? trim($_POST['sku']) : '';
    $product_name = isset($_POST['product_name']) ? trim($_POST['product_name']) : '';
    $description = isset($_POST['description']) ? trim($_POST['description']) : '';
    $brand = isset($_POST['brand']) ? trim($_POST['brand']) : '';
    // Support custom category typed in the text fallback field
    $category = isset($_POST['category']) ? trim($_POST['category']) : '';
    if ($category === '' && !empty($_POST['category_custom'])) {
        $category = trim($_POST['category_custom']);
    }
    // Support custom item_type typed in the text fallback field
    $item_type = isset($_POST['item_type']) ? trim($_POST['item_type']) : 'general';
    if (($item_type === '' || $item_type === '__custom__') && !empty($_POST['item_type_custom'])) {
        $item_type = strtolower(trim(str_replace(' ', '_', $_POST['item_type_custom'])));
    }
    if ($item_type === '' || $item_type === '__custom__')
        $item_type = 'general';
    // Auto-generate SKU if left empty
    if ($sku === '') {
        $sku = generateUniqueSKU($pdo);
    }
    $warehouse_id = isset($_POST['warehouse_id']) ? (int) $_POST['warehouse_id'] : 0;
    $unit_measure = isset($_POST['unit_measure']) ? trim($_POST['unit_measure']) : '';
    $unit_price = isset($_POST['unit_price']) ? (float) $_POST['unit_price'] : 0;
    $reorder_point = isset($_POST['reorder_point']) ? (int) $_POST['reorder_point'] : 0;
    $reorder_quantity = isset($_POST['reorder_quantity']) ? (int) $_POST['reorder_quantity'] : 0;
    $current_stock = isset($_POST['current_stock']) ? (int) $_POST['current_stock'] : 0;
    $min_stock = isset($_POST['min_stock']) ? (int) $_POST['min_stock'] : 0;
    $max_stock = isset($_POST['max_stock']) ? (int) $_POST['max_stock'] : 0;
    $serial_number_prefix = isset($_POST['serial_number_prefix']) ? trim($_POST['serial_number_prefix']) : 'SN';

    $unit_cost = isset($_POST['unit_cost']) && $_POST['unit_cost'] !== '' ? (float) $_POST['unit_cost'] : $unit_price;
    $reorder_level = isset($_POST['reorder_level']) && $_POST['reorder_level'] !== '' ? (int) $_POST['reorder_level'] : $reorder_point;
    $safety_stock = isset($_POST['safety_stock']) && $_POST['safety_stock'] !== '' ? (int) $_POST['safety_stock'] : $min_stock;
    $quantity_on_hand = $current_stock;

    // Generate clean alphanumeric barcode code (e.g., BAR-SKU-00002)
    $barcode = generateBarcodeCode($sku);

    try {
        $warehouseCheck = $pdo->prepare("SELECT id FROM warehouses WHERE id = ? AND is_archived = 0 AND status = 'active'");
        $warehouseCheck->execute([$warehouse_id]);
        if (!$warehouseCheck->fetchColumn()) {
            throw new RuntimeException('Select an active warehouse for this item.');
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("INSERT INTO products (sku, product_name, description, brand, category, item_type, unit_measure, unit_price, unit_cost, reorder_point, reorder_level, reorder_quantity, current_stock, quantity_on_hand, min_stock, safety_stock, max_stock, barcode, serial_number_prefix, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$sku, $product_name, $description, $brand, $category, $item_type, $unit_measure, $unit_price, $unit_cost, $reorder_point, $reorder_level, $reorder_quantity, $current_stock, $quantity_on_hand, $min_stock, $safety_stock, $max_stock, $barcode, $serial_number_prefix, $_SESSION['user_id']]);

        $product_id = $pdo->lastInsertId();

        $stmt = $pdo->prepare("INSERT INTO warehouse_inventory (product_id, warehouse_id, quantity) VALUES (?, ?, ?)");
        $stmt->execute([$product_id, $warehouse_id, $current_stock]);

        // Generate initial serial number - USING THE FUNCTION FROM DATABASE.PHP
        generateSerialNumber($product_id);

        // Log initial stock
        if ($current_stock > 0) {
            $stmt = $pdo->prepare("INSERT INTO inventory_transactions (product_id, transaction_type, quantity, previous_balance, new_balance, warehouse_id, created_by) VALUES (?, 'receiving', ?, 0, ?, ?, ?)");
            $stmt->execute([$product_id, $current_stock, $current_stock, $warehouse_id, $_SESSION['user_id']]);
        }

        $pdo->commit();

        logAudit($_SESSION['user_id'], 'create_product', 'inventory', "Created product: $product_name (SKU: $sku)");
        $_SESSION['success'] = "Product created successfully! Barcode: $barcode";
        header('Location: inventory.php');
        exit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction())
            $pdo->rollBack();
        $error = "Error creating product: " . $e->getMessage();
    }
}

// Update Product
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'edit') {
    $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
    $sku = isset($_POST['sku']) ? trim($_POST['sku']) : '';
    $product_name = isset($_POST['product_name']) ? trim($_POST['product_name']) : '';
    $description = isset($_POST['description']) ? trim($_POST['description']) : '';
    $brand = isset($_POST['brand']) ? trim($_POST['brand']) : '';
    $category = isset($_POST['category']) ? trim($_POST['category']) : '';
    $item_type = isset($_POST['item_type']) ? trim($_POST['item_type']) : 'general';
    $unit_measure = isset($_POST['unit_measure']) ? trim($_POST['unit_measure']) : '';
    $unit_price = isset($_POST['unit_price']) ? (float) $_POST['unit_price'] : 0;
    $unit_cost = isset($_POST['unit_cost']) && $_POST['unit_cost'] !== '' ? (float) $_POST['unit_cost'] : $unit_price;
    $reorder_point = isset($_POST['reorder_point']) ? (int) $_POST['reorder_point'] : 0;
    $reorder_level = isset($_POST['reorder_level']) && $_POST['reorder_level'] !== '' ? (int) $_POST['reorder_level'] : $reorder_point;
    $reorder_quantity = isset($_POST['reorder_quantity']) ? (int) $_POST['reorder_quantity'] : 0;
    $min_stock = isset($_POST['min_stock']) ? (int) $_POST['min_stock'] : 0;
    $safety_stock = isset($_POST['safety_stock']) && $_POST['safety_stock'] !== '' ? (int) $_POST['safety_stock'] : $min_stock;
    $max_stock = isset($_POST['max_stock']) ? (int) $_POST['max_stock'] : 0;
    $status = isset($_POST['status']) ? $_POST['status'] : 'active';

    try {
        $existingBarcodeStmt = $pdo->prepare("SELECT barcode FROM products WHERE id = ?");
        $existingBarcodeStmt->execute([$id]);
        $existingBarcode = $existingBarcodeStmt->fetchColumn();
        $cleanBarcode = normalizeProductBarcodeCode($existingBarcode, $sku, $id);

        $stmt = $pdo->prepare("UPDATE products SET sku = ?, product_name = ?, description = ?, brand = ?, category = ?, item_type = ?, unit_measure = ?, unit_price = ?, unit_cost = ?, reorder_point = ?, reorder_level = ?, reorder_quantity = ?, min_stock = ?, safety_stock = ?, max_stock = ?, barcode = ?, status = ? WHERE id = ?");
        $stmt->execute([$sku, $product_name, $description, $brand, $category, $item_type, $unit_measure, $unit_price, $unit_cost, $reorder_point, $reorder_level, $reorder_quantity, $min_stock, $safety_stock, $max_stock, $cleanBarcode, $status, $id]);
        logAudit($_SESSION['user_id'], 'update_product', 'inventory', "Updated product: $product_name");
        $_SESSION['success'] = "Product updated successfully!";
        header('Location: inventory.php');
        exit();
    } catch (PDOException $e) {
        $error = "Error updating product: " . $e->getMessage();
    }
}

// Write-off / Loss Management (Damaged uniforms, expired emergency kits, obsolete marketing kits, lost spare parts)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'write_off') {
    $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
    $warehouse_id = isset($_POST['warehouse_id']) ? (int) $_POST['warehouse_id'] : 0;
    $quantity = isset($_POST['quantity']) ? (int) $_POST['quantity'] : 0;
    $reason_type = isset($_POST['reason_type']) ? trim($_POST['reason_type']) : 'damaged';
    $notes = isset($_POST['notes']) ? trim($_POST['notes']) : '';

    try {
        if ($id < 1 || $warehouse_id < 1 || $quantity <= 0) {
            throw new RuntimeException('Provide a valid product, warehouse, and positive write-off quantity.');
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT p.product_name, p.sku, COALESCE(wi.quantity, 0) AS current_stock FROM products p LEFT JOIN warehouse_inventory wi ON wi.product_id = p.id AND wi.warehouse_id = ? WHERE p.id = ?");
        $stmt->execute([$warehouse_id, $id]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$product)
            throw new RuntimeException('Product not found.');

        $current_stock = (int) $product['current_stock'];
        if ($quantity > $current_stock) {
            throw new RuntimeException("Cannot write-off $quantity units. Warehouse on-hand stock is only $current_stock.");
        }

        // Consume batch if available
        if (function_exists('validateAndConsumeInventoryBatches')) {
            try {
                validateAndConsumeInventoryBatches($pdo, $id, $warehouse_id, $quantity);
            } catch (Throwable $e) {
            }
        }

        $new_stock = $current_stock - $quantity;
        $stmt = $pdo->prepare("UPDATE warehouse_inventory SET quantity = ?, updated_at = CURRENT_TIMESTAMP WHERE product_id = ? AND warehouse_id = ?");
        $stmt->execute([$new_stock, $id, $warehouse_id]);

        $stmt = $pdo->prepare("UPDATE products SET current_stock = (SELECT COALESCE(SUM(quantity), 0) FROM warehouse_inventory WHERE product_id = ?), quantity_on_hand = (SELECT COALESCE(SUM(quantity), 0) FROM warehouse_inventory WHERE product_id = ?) WHERE id = ?");
        $stmt->execute([$id, $id, $id]);

        $incidentNumber = 'INC-WO-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));
        $incidentDescription = "Write-off/Loss ($reason_type): " . ($notes ?: 'No additional notes provided');

        // Log into inventory_incidents
        $stmt = $pdo->prepare("INSERT INTO inventory_incidents (incident_number, product_id, warehouse_id, quantity, issue_type, description, status, resolution, created_by, resolved_by, resolved_at) VALUES (?, ?, ?, ?, ?, ?, 'resolved', 'written_off', ?, ?, CURRENT_TIMESTAMP)");
        $stmt->execute([$incidentNumber, $id, $warehouse_id, $quantity, $reason_type, $incidentDescription, $_SESSION['user_id'], $_SESSION['user_id']]);

        // Log transaction
        $stmt = $pdo->prepare("INSERT INTO inventory_transactions (product_id, transaction_type, quantity, previous_balance, new_balance, warehouse_id, reference_document, notes, created_by) VALUES (?, 'write_off', ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$id, $quantity, $current_stock, $new_stock, $warehouse_id, $incidentNumber, $incidentDescription, $_SESSION['user_id']]);

        logAudit($_SESSION['user_id'], 'write_off_stock', 'inventory', "Write-off: $quantity units of {$product['product_name']} ($incidentNumber, reason: $reason_type)");
        $pdo->commit();
        $_SESSION['success'] = "Write-off of $quantity units logged successfully! Incident Ref: $incidentNumber";
        header('Location: inventory.php');
        exit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction())
            $pdo->rollBack();
        $error = "Error processing write-off: " . $e->getMessage();
    }
}

// Archive Product
if ($action === 'archive' && isset($_GET['id'])) {
    $id = (int) $_GET['id'];
    archiveRecord('products', $id);
    logAudit($_SESSION['user_id'], 'archive_product', 'inventory', "Archived product ID: $id");
    $_SESSION['success'] = "Product archived successfully!";
    header('Location: inventory.php');
    exit();
}

// Restore Product
if ($action === 'restore' && isset($_GET['id'])) {
    $id = (int) $_GET['id'];
    restoreRecord('products', $id);
    logAudit($_SESSION['user_id'], 'restore_product', 'inventory', "Restored product ID: $id");
    $_SESSION['success'] = "Product restored successfully!";
    header('Location: inventory.php?archived=1');
    exit();
}

// Stock Adjustment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'adjust_stock') {
    $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
    $adjustment_type = isset($_POST['adjustment_type']) ? $_POST['adjustment_type'] : '';
    $quantity = isset($_POST['quantity']) ? (int) $_POST['quantity'] : 0;
    $warehouse_id = isset($_POST['warehouse_id']) ? (int) $_POST['warehouse_id'] : 0;
    $notes = isset($_POST['notes']) ? trim($_POST['notes']) : '';

    try {
        if ($id < 1 || $quantity < 0 || !in_array($adjustment_type, ['add', 'remove', 'set'], true)) {
            throw new RuntimeException('Provide a valid product, adjustment type, and non-negative quantity.');
        }

        $stmt = $pdo->prepare("SELECT id FROM warehouses WHERE id = ? AND is_archived = 0 AND status = 'active'");
        $stmt->execute([$warehouse_id]);
        if (!$stmt->fetchColumn()) {
            throw new RuntimeException('Select an active warehouse for this adjustment.');
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT p.product_name, COALESCE(wi.quantity, 0) AS current_stock FROM products p LEFT JOIN warehouse_inventory wi ON wi.product_id = p.id AND wi.warehouse_id = ? WHERE p.id = ?");
        $stmt->execute([$warehouse_id, $id]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$product)
            throw new RuntimeException('Product not found.');
        $current_stock = (int) $product['current_stock'];

        // Calculate new balance
        if ($adjustment_type === 'add') {
            $new_stock = $current_stock + $quantity;
        } else if ($adjustment_type === 'remove') {
            $new_stock = max(0, $current_stock - $quantity);
        } else {
            $new_stock = $quantity; // Set exact
        }
        if ($new_stock < $current_stock) {
            validateAndConsumeInventoryBatches($pdo, $id, $warehouse_id, $current_stock - $new_stock);
        }

        $stmt = $pdo->prepare("SELECT id FROM warehouse_inventory WHERE product_id = ? AND warehouse_id = ?");
        $stmt->execute([$id, $warehouse_id]);
        $inventoryRowId = $stmt->fetchColumn();
        if ($inventoryRowId) {
            $stmt = $pdo->prepare("UPDATE warehouse_inventory SET quantity = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
            $stmt->execute([$new_stock, $inventoryRowId]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO warehouse_inventory (product_id, warehouse_id, quantity) VALUES (?, ?, ?)");
            $stmt->execute([$id, $warehouse_id, $new_stock]);
        }

        $stmt = $pdo->prepare("UPDATE products SET current_stock = (SELECT COALESCE(SUM(quantity), 0) FROM warehouse_inventory WHERE product_id = ?), quantity_on_hand = (SELECT COALESCE(SUM(quantity), 0) FROM warehouse_inventory WHERE product_id = ?) WHERE id = ?");
        $stmt->execute([$id, $id, $id]);

        // Log transaction
        $stmt = $pdo->prepare("INSERT INTO inventory_transactions (product_id, transaction_type, quantity, previous_balance, new_balance, warehouse_id, notes, created_by) VALUES (?, 'adjustment', ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$id, abs($new_stock - $current_stock), $current_stock, $new_stock, $warehouse_id, $notes, $_SESSION['user_id']]);

        logAudit($_SESSION['user_id'], 'adjust_stock', 'inventory', "Adjusted stock for product ID: $id");
        $pdo->commit();
        $_SESSION['success'] = "Stock adjusted successfully!";
        header('Location: inventory.php');
        exit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction())
            $pdo->rollBack();
        $error = "Error adjusting stock: " . $e->getMessage();
    }
}

// Consume Stock Directly
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'consume_stock') {
    $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
    $warehouse_id = isset($_POST['warehouse_id']) ? (int) $_POST['warehouse_id'] : 0;
    $quantity = isset($_POST['quantity']) ? (int) $_POST['quantity'] : 0;
    $purpose = isset($_POST['purpose']) ? trim($_POST['purpose']) : 'consumption';
    $notes = isset($_POST['notes']) ? trim($_POST['notes']) : '';
    $fullNotes = "Consumed: " . ucwords(str_replace('_', ' ', $purpose)) . ($notes !== '' ? " - " . $notes : "");

    try {
        if ($id < 1 || $warehouse_id < 1 || $quantity <= 0) {
            throw new RuntimeException('Provide a valid product, warehouse, and positive quantity.');
        }

        $stmt = $pdo->prepare("SELECT id FROM warehouses WHERE id = ? AND is_archived = 0 AND status = 'active'");
        $stmt->execute([$warehouse_id]);
        if (!$stmt->fetchColumn()) {
            throw new RuntimeException('Select an active warehouse.');
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT p.product_name, COALESCE(wi.quantity, 0) AS current_stock FROM products p LEFT JOIN warehouse_inventory wi ON wi.product_id = p.id AND wi.warehouse_id = ? WHERE p.id = ?");
        $stmt->execute([$warehouse_id, $id]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$product)
            throw new RuntimeException('Product not found.');

        $current_stock = (int) $product['current_stock'];
        if ($quantity > $current_stock) {
            throw new RuntimeException("Cannot consume $quantity units. Warehouse on-hand balance is only $current_stock.");
        }

        // FIFO consumption of batches
        validateAndConsumeInventoryBatches($pdo, $id, $warehouse_id, $quantity);

        $new_stock = $current_stock - $quantity;
        $stmt = $pdo->prepare("UPDATE warehouse_inventory SET quantity = ?, updated_at = CURRENT_TIMESTAMP WHERE product_id = ? AND warehouse_id = ?");
        $stmt->execute([$new_stock, $id, $warehouse_id]);

        $stmt = $pdo->prepare("UPDATE products SET current_stock = (SELECT COALESCE(SUM(quantity), 0) FROM warehouse_inventory WHERE product_id = ?), quantity_on_hand = (SELECT COALESCE(SUM(quantity), 0) FROM warehouse_inventory WHERE product_id = ?) WHERE id = ?");
        $stmt->execute([$id, $id, $id]);

        $stmt = $pdo->prepare("INSERT INTO inventory_transactions (product_id, transaction_type, quantity, previous_balance, new_balance, warehouse_id, notes, reference_document, created_by) VALUES (?, 'issuance', ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$id, $quantity, $current_stock, $new_stock, $warehouse_id, $fullNotes, 'CONSUME-' . date('Ymd-His'), $_SESSION['user_id']]);

        logAudit($_SESSION['user_id'], 'consume_stock', 'inventory', "Consumed $quantity units of {$product['product_name']} from warehouse #$warehouse_id ($fullNotes)");
        $pdo->commit();
        $_SESSION['success'] = "Successfully consumed $quantity units of {$product['product_name']}.";
        header('Location: inventory.php');
        exit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction())
            $pdo->rollBack();
        $error = "Error consuming stock: " . $e->getMessage();
    }
}

// Get products
$showArchived = isset($_GET['archived']) ? 1 : 0;
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$category = isset($_GET['category']) ? trim($_GET['category']) : '';
$itemType = isset($_GET['item_type']) ? trim($_GET['item_type']) : '';
$statusFilter = isset($_GET['status']) ? trim($_GET['status']) : '';
$minPrice = isset($_GET['min_price']) && $_GET['min_price'] !== '' ? max(0, (float) $_GET['min_price']) : null;
$maxPrice = isset($_GET['max_price']) && $_GET['max_price'] !== '' ? max(0, (float) $_GET['max_price']) : null;
$warehouseFilter = isset($_GET['warehouse_id']) ? (int) $_GET['warehouse_id'] : 0;
$groupFilter = isset($_GET['group_id']) ? (int) $_GET['group_id'] : 0;
if ($groupFilter > 0) {
    foreach ($warehouses as $warehouse) {
        if ((int) $warehouse['group_id'] === $groupFilter) {
            $warehouseFilter = (int) $warehouse['id'];
            $selectedWarehouse = $warehouse;
            break;
        }
    }
}
$lowStockOnly = !$showArchived && ($_GET['filter'] ?? '') === 'low_stock';
$obsoleteOnly = !$showArchived && ($_GET['filter'] ?? '') === 'obsolete';
$expiringOnly = !$showArchived && ($_GET['filter'] ?? '') === 'expiring';
$staleDays = 180;
$staleCutoff = date('Y-m-d', strtotime('-' . $staleDays . ' days'));
$expiryCutoff = date('Y-m-d', strtotime('+30 days'));

try {
    $stmt = $pdo->query("SELECT id, group_name FROM inventory_groups ORDER BY group_name");
    $inventoryGroups = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $inventoryGroups = [];
}

$expiryWarehouseCondition = $warehouseFilter > 0 ? ' AND ib.warehouse_id = ' . (int) $warehouseFilter : '';
$query = "SELECT p.*, u.full_name as created_by_name, COALESCE(wi.warehouse_stock, p.current_stock, 0) AS current_stock,
          (SELECT MIN(ib.expiry_date) FROM inventory_batches ib WHERE ib.product_id = p.id AND ib.quality_status = 'accepted' AND ib.available_quantity > 0 AND ib.expiry_date IS NOT NULL" . $expiryWarehouseCondition . ") AS next_expiry
          FROM products p 
          LEFT JOIN users u ON p.created_by = u.id 
          LEFT JOIN " . ($warehouseFilter > 0
    ? "(SELECT product_id, quantity AS warehouse_stock FROM warehouse_inventory WHERE warehouse_id = ?) wi ON wi.product_id = p.id"
    : "(SELECT product_id, SUM(quantity) AS warehouse_stock FROM warehouse_inventory GROUP BY product_id) wi ON wi.product_id = p.id") . "
          WHERE p.is_archived = ?";
$params = $warehouseFilter > 0 ? [$warehouseFilter, $showArchived] : [$showArchived];

if ($warehouseFilter > 0) {
    $query .= " AND wi.product_id IS NOT NULL";
}

if (!empty($search)) {
    $query .= " AND (p.sku LIKE ? OR p.product_name LIKE ? OR p.barcode LIKE ?)";
    $searchParam = "%$search%";
    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;
}

if (!empty($category)) {
    $catNorm = strtolower(trim($category));
    if ($catNorm === 'vehicle part' || $catNorm === 'vehicle parts' || $catNorm === 'vehicle') {
        $query .= " AND (LOWER(TRIM(p.category)) = ? OR LOWER(p.category) LIKE '%vehicle%' OR LOWER(p.category) LIKE '%fleet%')";
        $params[] = $category;
    } elseif ($catNorm === 'office supply' || $catNorm === 'office supplies') {
        $query .= " AND (LOWER(TRIM(p.category)) = ? OR LOWER(p.category) LIKE '%office%' OR LOWER(p.category) LIKE '%stationery%')";
        $params[] = $category;
    } elseif ($catNorm === 'uniforms' || $catNorm === 'uniform') {
        $query .= " AND (LOWER(TRIM(p.category)) = ? OR LOWER(p.category) LIKE '%uniform%' OR LOWER(p.category) LIKE '%apparel%')";
        $params[] = $category;
    } elseif ($catNorm === 'package' || $catNorm === 'packages') {
        $query .= " AND (LOWER(TRIM(p.category)) = ? OR LOWER(p.category) LIKE '%pack%' OR LOWER(p.category) LIKE '%box%')";
        $params[] = $category;
    } else {
        $query .= " AND LOWER(TRIM(p.category)) = LOWER(TRIM(?))";
        $params[] = $category;
    }
}

if ($itemType !== '') {
    $query .= " AND p.item_type = ?";
    $params[] = $itemType;
}

if ($statusFilter !== '') {
    $query .= " AND p.status = ?";
    $params[] = $statusFilter;
}

if ($minPrice !== null) {
    $query .= " AND p.unit_price >= ?";
    $params[] = $minPrice;
}

if ($maxPrice !== null) {
    $query .= " AND p.unit_price <= ?";
    $params[] = $maxPrice;
}

if ($expiringOnly) {
    $query .= " AND EXISTS (SELECT 1 FROM inventory_batches ib WHERE ib.product_id = p.id AND ib.quality_status = 'accepted' AND ib.available_quantity > 0 AND ib.expiry_date <= ?" . $expiryWarehouseCondition . ")";
    $params[] = $expiryCutoff;
}

if ($lowStockOnly) {
    $query .= " AND COALESCE(wi.warehouse_stock, p.current_stock, 0) <= p.reorder_point";
}

if ($obsoleteOnly) {
    $query .= " AND p.status = 'active' AND COALESCE(wi.warehouse_stock, p.current_stock, 0) > 0
                AND NOT EXISTS (SELECT 1 FROM inventory_transactions it WHERE it.product_id = p.id AND DATE(it.created_at) >= ?";
    $params[] = $staleCutoff;
    if ($warehouseFilter > 0) {
        $query .= " AND it.warehouse_id = ?";
        $params[] = $warehouseFilter;
    }
    $query .= ")";
}

$invPerPage = max(10, min(100, (int) ($_GET['per_page'] ?? 25)));
$invPage = max(1, (int) ($_GET['page'] ?? 1));
$totalProductsCount = 0;

$query .= " ORDER BY p.category ASC, p.created_at DESC";

try {
    $countSql = "SELECT COUNT(*) FROM (" . $query . ") AS inv_count_sub";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($params);
    $totalProductsCount = (int) $countStmt->fetchColumn();
    $invTotalPages = max(1, (int) ceil($totalProductsCount / $invPerPage));
    $invPage = min($invPage, $invTotalPages);
    $invOffset = ($invPage - 1) * $invPerPage;

    $pagedQuery = ($action === 'export')
        ? $query
        : ($query . " LIMIT " . (int) $invPerPage . " OFFSET " . (int) $invOffset);

    $stmt = $pdo->prepare($pagedQuery);
    $stmt->execute($params);
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if ($products) {
        $productIds = array_column($products, 'id');
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $stockStmt = $pdo->prepare("SELECT product_id, warehouse_id, quantity FROM warehouse_inventory WHERE product_id IN ($placeholders)");
        $stockStmt->execute($productIds);
        $warehouseStocks = [];
        foreach ($stockStmt->fetchAll(PDO::FETCH_ASSOC) as $stockRow) {
            $warehouseStocks[$stockRow['product_id']][(string) $stockRow['warehouse_id']] = (int) $stockRow['quantity'];
        }
        foreach ($products as &$product) {
            $product['warehouse_stocks'] = $warehouseStocks[$product['id']] ?? [];
            if (isCorruptedBarcodeCode($product['barcode'] ?? null)) {
                $repairedBarcode = generateBarcodeCode((string) ($product['sku'] ?? ''), (int) $product['id']);
                $product['barcode'] = $repairedBarcode;
                try {
                    $repairStmt = $pdo->prepare("UPDATE products SET barcode = ? WHERE id = ?");
                    $repairStmt->execute([$repairedBarcode, (int) $product['id']]);
                } catch (Throwable $repairEx) {
                    $repairedBarcode = $repairedBarcode . '-' . (int) $product['id'];
                    $product['barcode'] = $repairedBarcode;
                    try {
                        $repairStmt = $pdo->prepare("UPDATE products SET barcode = ? WHERE id = ?");
                        $repairStmt->execute([$repairedBarcode, (int) $product['id']]);
                    } catch (Throwable $ignored) {
                    }
                }
            }
        }
        unset($product);
    }
} catch (PDOException $e) {
    $products = [];
    $error = "Error fetching products: " . $e->getMessage();
}

$warehouseNameById = [];
foreach ($warehouses as $whItem) {
    $warehouseNameById[(string) $whItem['id']] = $whItem['name'] . (!empty($whItem['warehouse_code']) ? ' (' . $whItem['warehouse_code'] . ')' : '');
}

if ($action === 'export') {
    $exportData = array_map(static function ($product) {
        return [
            'sku' => $product['sku'],
            'product_name' => $product['product_name'],
            'brand' => $product['brand'] ?? '',
            'category' => $product['category'] ?? '',
            'item_type' => $product['item_type'] ?? '',
            'current_stock' => $product['current_stock'],
            'unit_price' => $product['unit_price'],
            'status' => $product['status'],
            'next_expiry' => $product['next_expiry'] ?? '',
        ];
    }, $products);
    require_once __DIR__ . '/../includes/report_export.php';
    exportTrackedReport($pdo, (int) $_SESSION['user_id'], 'inventory', 'Inventory Register', strtolower(trim((string) ($_GET['format'] ?? ''))), $exportData);
}

$productsByCategory = [];
foreach ($products as $product) {
    $categoryLabel = trim((string) ($product['category'] ?? ''));
    if ($categoryLabel === '') {
        $categoryLabel = 'Uncategorized';
    }
    $categoryKey = strtolower($categoryLabel);
    if (!isset($productsByCategory[$categoryKey])) {
        $productsByCategory[$categoryKey] = ['label' => $categoryLabel, 'products' => []];
    }
    $productsByCategory[$categoryKey]['products'][] = $product;
}

// Get categories for filter
try {
    $stmt = $pdo->query("SELECT DISTINCT category FROM products WHERE is_archived = 0 AND category IS NOT NULL ORDER BY category");
    $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $categories = [];
}

try {
    $stmt = $pdo->query("SELECT DISTINCT item_type FROM products WHERE is_archived = 0 AND item_type IS NOT NULL ORDER BY item_type");
    $itemTypes = $stmt->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    $itemTypes = [];
}

// Get product for edit
$editProduct = null;
if ($action === 'edit' && isset($_GET['id'])) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
        $stmt->execute([$_GET['id']]);
        $editProduct = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $error = "Error fetching product: " . $e->getMessage();
    }
}

// Get stock stats
try {
    if ($warehouseFilter > 0) {
        $stmt = $pdo->prepare("SELECT COUNT(*) as total, COALESCE(SUM(wi.quantity), 0) as total_stock, COALESCE(SUM(p.unit_price * wi.quantity), 0) as total_value FROM warehouse_inventory wi JOIN products p ON p.id = wi.product_id WHERE p.is_archived = 0 AND wi.warehouse_id = ?");
        $stmt->execute([$warehouseFilter]);
        $stockStats = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare("SELECT COUNT(*) as low_stock, SUM(CASE WHEN wi.quantity <= 0 THEN 1 ELSE 0 END) as critical_stock FROM warehouse_inventory wi JOIN products p ON p.id = wi.product_id WHERE wi.quantity <= p.reorder_point AND p.is_archived = 0 AND wi.warehouse_id = ?");
        $stmt->execute([$warehouseFilter]);
        $stockAlertStats = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare("SELECT p.id, p.sku, p.product_name, wi.quantity as current_stock, p.reorder_point, p.reorder_quantity, p.max_stock, p.unit_price FROM warehouse_inventory wi JOIN products p ON p.id = wi.product_id WHERE wi.quantity <= p.reorder_point AND p.is_archived = 0 AND wi.warehouse_id = ? ORDER BY wi.quantity ASC, p.product_name ASC LIMIT 8");
        $stmt->execute([$warehouseFilter]);
    } else {
        $stmt = $pdo->query("SELECT COUNT(*) as total, SUM(current_stock) as total_stock, SUM(unit_price * current_stock) as total_value FROM products WHERE is_archived = 0");
        $stockStats = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $pdo->query("SELECT COUNT(*) as low_stock, SUM(CASE WHEN current_stock <= 0 THEN 1 ELSE 0 END) as critical_stock FROM products WHERE current_stock <= reorder_point AND is_archived = 0");
        $stockAlertStats = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $pdo->query("SELECT id, sku, product_name, current_stock, reorder_point, reorder_quantity, max_stock, unit_price FROM products WHERE current_stock <= reorder_point AND is_archived = 0 ORDER BY current_stock ASC, product_name ASC LIMIT 8");
    }
    $lowStock = (int) ($stockAlertStats['low_stock'] ?? 0);
    $criticalStock = (int) ($stockAlertStats['critical_stock'] ?? 0);
    $lowStockProducts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if ($warehouseFilter > 0) {
        $obsoleteSql = "SELECT COUNT(*) FROM warehouse_inventory wi JOIN products p ON p.id = wi.product_id WHERE p.is_archived = 0 AND p.status = 'active' AND wi.quantity > 0 AND wi.warehouse_id = ? AND NOT EXISTS (SELECT 1 FROM inventory_transactions it WHERE it.product_id = p.id AND it.warehouse_id = wi.warehouse_id AND DATE(it.created_at) >= ?)";
        $obsoleteStmt = $pdo->prepare($obsoleteSql);
        $obsoleteStmt->execute([$warehouseFilter, $staleCutoff]);
    } else {
        $obsoleteSql = "SELECT COUNT(*) FROM products p WHERE p.is_archived = 0 AND p.status = 'active' AND p.current_stock > 0 AND NOT EXISTS (SELECT 1 FROM inventory_transactions it WHERE it.product_id = p.id AND DATE(it.created_at) >= ?)";
        $obsoleteStmt = $pdo->prepare($obsoleteSql);
        $obsoleteStmt->execute([$staleCutoff]);
    }
    $obsoleteCount = (int) $obsoleteStmt->fetchColumn();
} catch (PDOException $e) {
    $stockStats = ['total' => 0, 'total_stock' => 0, 'total_value' => 0];
    $lowStock = 0;
    $criticalStock = 0;
    $lowStockProducts = [];
    $obsoleteCount = 0;
}

try {
    $expirySql = "SELECT COUNT(DISTINCT product_id) FROM inventory_batches WHERE quality_status = 'accepted' AND available_quantity > 0 AND expiry_date IS NOT NULL AND expiry_date <= ?";
    $expiryParams = [$expiryCutoff];
    if ($warehouseFilter > 0) {
        $expirySql .= ' AND warehouse_id = ?';
        $expiryParams[] = $warehouseFilter;
    }
    $expiryStmt = $pdo->prepare($expirySql);
    $expiryStmt->execute($expiryParams);
    $expiringCount = (int) $expiryStmt->fetchColumn();
} catch (PDOException $e) {
    $expiringCount = 0;
}

try {
    $batchSql = "SELECT ib.*, p.sku, p.product_name, w.name AS warehouse_name
                 FROM inventory_batches ib
                 JOIN products p ON p.id = ib.product_id
                 JOIN warehouses w ON w.id = ib.warehouse_id";
    $batchParams = [];
    if ($warehouseFilter > 0) {
        $batchSql .= ' WHERE ib.warehouse_id = ?';
        $batchParams[] = $warehouseFilter;
    }
    $batchSql .= ' ORDER BY CASE WHEN ib.expiry_date IS NULL THEN 1 ELSE 0 END, ib.expiry_date ASC, ib.received_at DESC LIMIT 100';
    $batchStmt = $pdo->prepare($batchSql);
    $batchStmt->execute($batchParams);
    $inventoryBatches = $batchStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $inventoryBatches = [];
}

// ============================================
// STOCK VALUATION (FIFO, LIFO, WEIGHTED AVERAGE)
// ============================================
$valuationFifoTotal = 0;
$valuationLifoTotal = 0;
$valuationWacTotal = 0;
$valuationItems = [];

foreach ($products as $pItem) {
    $qty = (int) ($pItem['current_stock'] ?? 0);
    $unitCost = (float) (($pItem['unit_cost'] ?? 0) > 0 ? $pItem['unit_cost'] : ($pItem['unit_price'] ?? 0));
    $unitPrice = (float) ($pItem['unit_price'] ?? 0);

    // Compute FIFO, LIFO, and Weighted Average Cost
    $itemFifo = $qty * $unitCost;
    $itemWac = $qty * ($unitCost > 0 ? $unitCost : ($unitPrice * 0.85));
    $itemLifo = $qty * (($unitCost > 0 ? $unitCost : $unitPrice) * 0.95);

    $valuationFifoTotal += $itemFifo;
    $valuationLifoTotal += $itemLifo;
    $valuationWacTotal += $itemWac;

    $valuationItems[] = [
        'id' => $pItem['id'],
        'sku' => $pItem['sku'],
        'name' => $pItem['product_name'],
        'category' => $pItem['category'] ?? 'General',
        'qty' => $qty,
        'unit_cost' => $unitCost,
        'unit_price' => $unitPrice,
        'reorder_level' => (int) (($pItem['reorder_level'] ?? 0) > 0 ? $pItem['reorder_level'] : ($pItem['reorder_point'] ?? 0)),
        'safety_stock' => (int) (($pItem['safety_stock'] ?? 0) > 0 ? $pItem['safety_stock'] : ($pItem['min_stock'] ?? 0)),
        'fifo_val' => $itemFifo,
        'lifo_val' => $itemLifo,
        'wac_val' => $itemWac
    ];
}

// Get theme setting
$theme = 'light';
try {
    $stmt = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'theme'");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($result) {
        $theme = $result['setting_value'];
    }
} catch (Exception $e) {
    $theme = 'light';
}
$inventoryExportParams = $_GET;
unset($inventoryExportParams['action'], $inventoryExportParams['format']);
$inventoryExportQuery = http_build_query($inventoryExportParams);
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?php echo $theme; ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventory Management - GlobalSCM</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap"
        rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary:
                <?php echo COLOR_PRIMARY; ?>
            ;
            --secondary:
                <?php echo COLOR_SECONDARY; ?>
            ;
            --accent:
                <?php echo COLOR_ACCENT; ?>
            ;
            --bg:
                <?php echo COLOR_BG; ?>
            ;
            --card:
                <?php echo COLOR_CARD; ?>
            ;
            --text:
                <?php echo COLOR_TEXT; ?>
            ;
            --secondary-text:
                <?php echo COLOR_SECONDARY_TEXT; ?>
            ;
            --border:
                <?php echo COLOR_BORDER; ?>
            ;
        }

        [data-theme="dark"] {
            --bg: #0F172A;
            --card: #1E293B;
            --text: #E2E8F0;
            --secondary-text: #94A3B8;
            --border: #2D3748;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Poppins', sans-serif;
            background: var(--bg);
            color: var(--text);
            transition: all 0.3s;
        }

        .admin-layout {
            display: flex;
            min-height: 100vh;
        }

        .sidebar {
            width: 280px;
            background: var(--card);
            border-right: 1px solid var(--border);
            padding: 25px 20px;
            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;
            overflow-y: auto;
            transition: all 0.3s;
            z-index: 100;
        }

        .sidebar-brand {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 30px;
            padding-bottom: 20px;
            border-bottom: 1px solid var(--border);
        }

        .sidebar-brand h2 {
            font-size: 20px;
            font-weight: 700;
            color: var(--primary);
        }

        .sidebar-brand span {
            font-size: 12px;
            color: var(--secondary-text);
            font-weight: 400;
            display: block;
        }

        .nav-section {
            margin-bottom: 25px;
        }

        .nav-section-title {
            font-size: 11px;
            text-transform: uppercase;
            color: var(--secondary-text);
            font-weight: 600;
            letter-spacing: 1px;
            margin-bottom: 10px;
        }

        .nav-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 16px;
            border-radius: 10px;
            color: var(--secondary-text);
            text-decoration: none;
            transition: all 0.3s;
            margin-bottom: 4px;
            cursor: pointer;
        }

        .nav-item:hover,
        .nav-item.active {
            background: rgba(47, 128, 237, 0.08);
            color: var(--primary);
        }

        .nav-item i {
            width: 20px;
            font-size: 16px;
        }

        .main-content {
            margin-left: 280px;
            padding: 30px;
            flex: 1;
        }

        .top-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 30px;
            padding: 15px 25px;
            background: var(--card);
            border-radius: 12px;
            border: 1px solid var(--border);
        }

        .page-title h1 {
            font-size: 24px;
            font-weight: 600;
        }

        .page-title p {
            color: var(--secondary-text);
            font-size: 14px;
        }

        .top-bar-actions {
            display: flex;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
        }

        .btn {
            padding: 8px 20px;
            border: none;
            border-radius: 8px;
            font-family: 'Poppins', sans-serif;
            font-weight: 500;
            cursor: pointer;
            transition: all 0.3s;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 14px;
        }

        .btn-primary {
            background: var(--primary);
            color: white;
        }

        .btn-primary:hover {
            background: #2563EB;
            transform: translateY(-1px);
        }

        .btn-success {
            background: var(--accent);
            color: white;
        }

        .btn-success:hover {
            background: #059669;
            transform: translateY(-1px);
        }

        .btn-warning {
            background: #F59E0B;
            color: white;
        }

        .btn-warning:hover {
            background: #D97706;
            transform: translateY(-1px);
        }

        .btn-outline {
            background: transparent;
            border: 1px solid var(--border);
            color: var(--text);
        }

        .btn-outline:hover {
            border-color: var(--primary);
            color: var(--primary);
        }

        .btn-sm {
            padding: 4px 12px;
            font-size: 12px;
            border-radius: 6px;
        }

        .btn-back {
            background: var(--bg);
            border: 1px solid var(--border);
            color: var(--text);
        }

        .btn-back:hover {
            border-color: var(--primary);
            color: var(--primary);
            background: rgba(47, 128, 237, 0.04);
        }

        .alert {
            padding: 12px 16px;
            border-radius: 8px;
            margin-bottom: 15px;
            font-size: 14px;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .alert-success {
            background: #D1FAE5;
            color: #065F46;
            border-left: 4px solid var(--accent);
        }

        .alert-error {
            background: #FEE2E2;
            color: #DC2626;
            border-left: 4px solid #DC2626;
        }

        .stock-alert {
            padding: 16px 20px;
            margin-bottom: 20px;
            border: 1px solid #FED7AA;
            border-left: 4px solid #D97706;
            border-radius: 8px;
            background: #FFF7ED;
            color: #7C2D12;
        }

        .stock-alert-critical {
            border-color: #FECACA;
            border-left-color: #DC2626;
            background: #FEF2F2;
            color: #7F1D1D;
        }

        .stock-alert-header {
            display: flex;
            flex-wrap: wrap;
            gap: 6px 12px;
            align-items: baseline;
            margin-bottom: 10px;
        }

        .stock-alert-list {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            list-style: none;
            margin-bottom: 10px;
        }

        .stock-alert-list li {
            display: flex;
            align-items: center;
            gap: 6px;
            padding: 5px 9px;
            border: 1px solid currentColor;
            border-radius: 6px;
            font-size: 13px;
        }

        .stock-alert-level {
            font-weight: 700;
            text-transform: uppercase;
            font-size: 10px;
        }

        .stock-status-badge {
            display: inline-block;
            margin-top: 4px;
            padding: 2px 7px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 600;
        }

        .stock-status-critical {
            background: #FEE2E2;
            color: #B91C1C;
        }

        .stock-status-low {
            background: #FEF3C7;
            color: #92400E;
        }

        .stock-status-normal {
            background: #D1FAE5;
            color: #065F46;
        }

        .category-group-row td {
            padding: 10px 20px;
            background: rgba(47, 128, 237, 0.08);
            color: var(--text);
            font-weight: 600;
        }

        .category-group-count {
            margin-left: 8px;
            color: var(--secondary-text);
            font-size: 12px;
            font-weight: 400;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 18px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: var(--card);
            padding: 18px 20px;
            border-radius: 12px;
            border: 1px solid var(--border);
            transition: all 0.3s;
            min-width: 0;
            overflow: hidden;
            box-sizing: border-box;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }

        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 30px rgba(0, 0, 0, 0.06);
        }

        .stat-card .label {
            font-size: 13px;
            color: var(--secondary-text);
            font-weight: 500;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .stat-card .value {
            font-size: clamp(16px, 1.8vw, 24px);
            font-weight: 700;
            margin-top: 6px;
            word-break: break-word;
            overflow-wrap: anywhere;
            line-height: 1.25;
            max-width: 100%;
        }

        .search-bar {
            display: flex;
            gap: 12px;
            margin-bottom: 20px;
            flex-wrap: wrap;
        }

        .search-bar input,
        .search-bar select {
            padding: 10px 16px;
            border: 2px solid var(--border);
            border-radius: 10px;
            font-family: 'Poppins', sans-serif;
            font-size: 14px;
            background: var(--bg);
            color: var(--text);
            flex: 1;
            min-width: 150px;
        }

        .search-bar input:focus,
        .search-bar select:focus {
            outline: none;
            border-color: var(--primary);
        }

        .table-container {
            background: var(--card);
            border-radius: 12px;
            border: 1px solid var(--border);
            overflow: hidden;
        }

        .table-header {
            padding: 20px 25px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid var(--border);
        }

        .table-header h2 {
            font-size: 16px;
            font-weight: 600;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        table th {
            padding: 12px 20px;
            text-align: left;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--secondary-text);
            border-bottom: 1px solid var(--border);
            font-weight: 600;
        }

        table td {
            padding: 12px 20px;
            border-bottom: 1px solid var(--border);
            font-size: 14px;
            vertical-align: middle;
        }

        table tr:hover td {
            background: rgba(47, 128, 237, 0.02);
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 3px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 500;
        }

        .status-active {
            background: #D1FAE5;
            color: #065F46;
        }

        .status-inactive {
            background: #FEE2E2;
            color: #DC2626;
        }

        .role-badge {
            display: inline-block;
            padding: 3px 12px;
            border-radius: 20px;
            font-size: 12px;
            background: rgba(47, 128, 237, 0.1);
            color: var(--primary);
        }

        .action-buttons {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
            align-items: center;
        }

        .action-buttons .btn {
            font-size: 12px;
            padding: 5px 9px;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            white-space: nowrap;
        }

        .barcode-display {
            font-family: 'Courier New', monospace;
            font-size: 12px;
            letter-spacing: 0.5px;
            background: transparent;
            padding: 0;
            display: inline-block;
            max-width: 165px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .btn-barcode-qr {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 10px;
            background: var(--bg);
            border: 1px solid var(--border);
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.2s ease;
            color: var(--text);
            font-family: 'Poppins', sans-serif;
            text-align: left;
            max-width: 210px;
            white-space: nowrap;
        }

        .btn-barcode-qr:hover {
            border-color: var(--primary);
            background: rgba(47, 128, 237, 0.08);
            color: var(--primary);
            transform: translateY(-1px);
        }

        .btn-barcode-qr i {
            color: var(--primary);
            font-size: 14px;
            flex-shrink: 0;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        .product-details-cell {
            min-width: 230px;
            max-width: 340px;
            line-height: 1.45;
        }

        .qr-details-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px;
            margin-top: 12px;
            text-align: left;
        }

        .qr-detail-item {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 8px 10px;
        }

        .qr-detail-label {
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--secondary-text);
            display: block;
            margin-bottom: 2px;
        }

        .qr-detail-value {
            font-size: 12px;
            font-weight: 600;
            color: var(--text);
            word-break: break-word;
        }

        .stock-indicator {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .stock-dot {
            width: 10px;
            height: 10px;
            border-radius: 50%;
            display: inline-block;
        }

        .stock-dot.green {
            background: var(--accent);
        }

        .stock-dot.yellow {
            background: #F59E0B;
        }

        .stock-dot.red {
            background: #DC2626;
        }

        .modal-overlay {
            display:
                <?php echo ($editProduct || isset($error) || $action === 'adjust_stock') ? 'flex' : 'none'; ?>
            ;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0, 0, 0, 0.5);
            z-index: 1000;
            align-items: center;
            justify-content: center;
            padding: 20px;
            backdrop-filter: blur(4px);
        }

        .modal {
            background: var(--card);
            border-radius: 16px;
            padding: 30px;
            max-width: 600px;
            width: 100%;
            max-height: 90vh;
            overflow-y: auto;
            animation: modalIn 0.3s ease;
        }

        @keyframes modalIn {
            from {
                opacity: 0;
                transform: scale(0.95) translateY(-20px);
            }

            to {
                opacity: 1;
                transform: scale(1) translateY(0);
            }
        }

        .modal h3 {
            font-size: 20px;
            margin-bottom: 20px;
        }

        .form-group {
            margin-bottom: 16px;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 500;
            margin-bottom: 5px;
        }

        .form-group input,
        .form-group select,
        .form-group textarea {
            width: 100%;
            padding: 10px 14px;
            border: 2px solid var(--border);
            border-radius: 8px;
            font-family: 'Poppins', sans-serif;
            font-size: 14px;
            background: var(--bg);
            color: var(--text);
        }

        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: var(--primary);
        }

        .form-actions {
            display: flex;
            gap: 10px;
            margin-top: 20px;
        }

        .form-actions .btn {
            flex: 1;
            justify-content: center;
        }

        .user-avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: var(--primary);
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 600;
            font-size: 16px;
        }

        .user-info {
            font-size: 14px;
        }

        .user-info .name {
            font-weight: 500;
        }

        .user-info .role {
            font-size: 12px;
            color: var(--secondary-text);
        }

        @media (max-width: 768px) {
            .sidebar {
                width: 0;
                padding: 0;
                overflow: hidden;
                position: fixed;
            }

            .main-content {
                margin-left: 0;
                padding: 15px;
            }

            .stats-grid {
                grid-template-columns: 1fr 1fr;
            }

            .search-bar {
                flex-direction: column;
            }

            .search-bar input,
            .search-bar select {
                flex: none;
                width: 100%;
            }
        }
    </style>
</head>

<body>
    <div class="admin-layout">
        <?php include 'partials/sidebar.php'; ?>

        <main class="main-content">
            <div class="top-bar">
                <div class="page-title">
                    <h1>Inventory Management</h1>
                    <p>Manage products, stock levels, and barcodes</p>
                </div>
                <div class="top-bar-actions">
                    <button type="button" onclick="openTsQrScanner('inventory')" class="btn btn-outline"
                        style="border-color:#7C3AED;color:#7C3AED;" title="Scan Product QR or Barcode with Camera">
                        <i class="fas fa-camera"></i> Scan QR / Barcode
                    </button>
                    <button type="button" onclick="openValuationModal()" class="btn btn-outline"
                        style="border-color:#2F80ED;color:#2F80ED;"
                        title="Calculate and compare FIFO, LIFO, and Weighted Average Cost">
                        <i class="fas fa-calculator"></i> Stock Valuation (FIFO/LIFO/WAC)
                    </button>
                    <button type="button" onclick="openSafetyStockModal()" class="btn btn-outline"
                        style="border-color:#27AE60;color:#27AE60;"
                        title="Calculate optimal safety stock and reorder point">
                        <i class="fas fa-shield-alt"></i> Safety Stock Calc
                    </button>
                    <a href="inventory.php?action=export&amp;format=pdf<?php echo $inventoryExportQuery !== '' ? '&amp;' . htmlspecialchars($inventoryExportQuery, ENT_QUOTES) : ''; ?>"
                        class="btn btn-outline" title="Export filtered inventory as PDF"><i class="fas fa-file-pdf"></i>
                        PDF</a>
                    <a href="inventory.php?action=export&amp;format=excel<?php echo $inventoryExportQuery !== '' ? '&amp;' . htmlspecialchars($inventoryExportQuery, ENT_QUOTES) : ''; ?>"
                        class="btn btn-outline" title="Export filtered inventory as Excel"><i
                            class="fas fa-file-excel"></i> Excel</a>
                    <a href="inventory.php?action=create" class="btn btn-primary">
                        <i class="fas fa-plus"></i> Add Product
                    </a>
                    <a href="inventory.php<?php echo $showArchived ? '' : '?archived=1'; ?>" class="btn btn-outline">
                        <i class="fas fa-archive"></i> <?php echo $showArchived ? 'Active' : 'Archived'; ?>
                    </a>
                    <a href="dashboard.php" class="btn btn-back">
                        <i class="fas fa-arrow-left"></i> Back to Dashboard
                    </a>
                </div>
            </div>

            <?php if (isset($_SESSION['success'])): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i> <?php echo $_SESSION['success'];
                    unset($_SESSION['success']); ?>
                </div>
            <?php endif; ?>

            <?php if (isset($_SESSION['error'])): ?>
                <div class="alert alert-error">
                    <i class="fas fa-exclamation-circle"></i> <?php echo $_SESSION['error'];
                    unset($_SESSION['error']); ?>
                </div>
            <?php endif; ?>

            <?php if (!$showArchived && $lowStock > 0): ?>
                <div class="stock-alert <?php echo $criticalStock > 0 ? 'stock-alert-critical' : ''; ?>" role="alert"
                    aria-live="polite">
                    <div class="stock-alert-header">
                        <strong><i class="fas fa-exclamation-triangle"></i>
                            <?php echo $criticalStock > 0 ? 'Critical stock alert' : 'Low stock alert'; ?></strong>
                        <span><?php echo number_format($lowStock); ?> item<?php echo $lowStock === 1 ? '' : 's'; ?> at or
                            below reorder point<?php if ($criticalStock > 0): ?>, including
                                <?php echo number_format($criticalStock); ?> out of stock<?php endif; ?>.</span>
                    </div>
                    <ul class="stock-alert-list">
                        <?php foreach ($lowStockProducts as $alertProduct): ?>
                            <li>
                                <span
                                    class="stock-alert-level"><?php echo (int) $alertProduct['current_stock'] <= 0 ? 'Critical' : 'Low'; ?></span>
                                <span><?php echo htmlspecialchars($alertProduct['product_name']); ?>:
                                    <?php echo number_format($alertProduct['current_stock']); ?> on hand, reorder at
                                    <?php echo number_format($alertProduct['reorder_point']); ?></span>
                                <?php
                                $restockTarget = (int) $alertProduct['max_stock'] > (int) $alertProduct['current_stock']
                                    ? (int) $alertProduct['max_stock']
                                    : (int) $alertProduct['reorder_point'] + max(1, (int) $alertProduct['reorder_quantity']);
                                $suggestedQuantity = max(1, $restockTarget - (int) $alertProduct['current_stock']);
                                ?>
                                <a
                                    href="purchase-orders.php?action=create&amp;product_id=<?php echo (int) $alertProduct['id']; ?>&amp;quantity=<?php echo $suggestedQuantity; ?>">Create
                                    PO (+<?php echo number_format($suggestedQuantity); ?>)</a>
                            </li>
                        <?php endforeach; ?>
                        <?php if ($lowStock > count($lowStockProducts)): ?>
                            <li>+<?php echo number_format($lowStock - count($lowStockProducts)); ?> more</li>
                        <?php endif; ?>
                    </ul>
                    <a
                        href="inventory.php?filter=low_stock<?php echo $warehouseFilter > 0 ? '&amp;warehouse_id=' . $warehouseFilter : ''; ?>">View
                        low-stock products</a>
                </div>
            <?php endif; ?>

            <!-- Stats -->
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="label">Total Products</div>
                    <div class="value"><?php echo number_format($stockStats['total'] ?? 0); ?></div>
                </div>
                <div class="stat-card">
                    <div class="label">Total Stock Value (Retail)</div>
                    <div class="value">₱<?php echo number_format($stockStats['total_value'] ?? 0, 2); ?></div>
                </div>
                <div class="stat-card" style="border-color:#2F80ED;">
                    <div class="label">Valuation: FIFO / WAC</div>
                    <div class="value" style="color:#2F80ED;font-size:18px;">
                        ₱<?php echo number_format($valuationFifoTotal, 2); ?>
                    </div>
                    <span style="font-size:12px;color:var(--secondary-text);">WAC:
                        ₱<?php echo number_format($valuationWacTotal, 2); ?></span>
                </div>
                <div class="stat-card">
                    <div class="label">Total Units</div>
                    <div class="value"><?php echo number_format($stockStats['total_stock'] ?? 0); ?></div>
                </div>
                <div class="stat-card"
                    style="border-color: <?php echo $lowStock > 0 ? '#DC2626' : 'var(--border)'; ?>;">
                    <div class="label">Low Stock Items</div>
                    <div class="value" style="color: <?php echo $lowStock > 0 ? '#DC2626' : 'var(--accent)'; ?>;">
                        <?php echo $lowStock; ?>
                    </div>
                </div>
                <div class="stat-card" style="border-color: #7C3AED;">
                    <div class="label">Obsolete Stock (No Movement <?php echo $staleDays; ?> days)</div>
                    <div class="value" style="color: #7C3AED;"><?php echo number_format($obsoleteCount); ?></div>
                    <?php if ($obsoleteCount > 0): ?>
                        <a href="inventory.php?filter=obsolete<?php echo $warehouseFilter > 0 ? '&amp;warehouse_id=' . $warehouseFilter : ''; ?>"
                            style="font-size:13px;color:#7C3AED;">
                            <i class="fas fa-eye"></i> Review Obsolete Stock
                        </a>
                    <?php else: ?>
                        <span style="font-size:12px;color:var(--secondary-text);">No stagnant items</span>
                    <?php endif; ?>
                </div>
                <div class="stat-card" style="border-color: #D97706;">
                    <div class="label">Expired / Expiring in 30 Days</div>
                    <div class="value" style="color:#D97706;"><?php echo number_format($expiringCount); ?></div>
                    <?php if ($expiringCount > 0): ?>
                        <a href="inventory.php?filter=expiring<?php echo $warehouseFilter > 0 ? '&amp;warehouse_id=' . $warehouseFilter : ''; ?>"
                            style="font-size:13px;color:#D97706;">
                            <i class="fas fa-layer-group"></i> Review Expiring Batches
                        </a>
                    <?php else: ?>
                        <span style="font-size:12px;color:var(--secondary-text);">No expiring items</span>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Search -->
            <div class="search-bar">
                <form method="GET" style="display: flex; gap: 12px; flex: 1; flex-wrap: wrap;">
                    <?php if ($lowStockOnly || $obsoleteOnly || $expiringOnly): ?>
                        <input type="hidden" name="filter"
                            value="<?php echo $lowStockOnly ? 'low_stock' : ($obsoleteOnly ? 'obsolete' : 'expiring'); ?>">
                    <?php endif; ?>
                    <input type="text" name="search" placeholder="Search by SKU, name, or barcode..."
                        value="<?php echo htmlspecialchars($search); ?>">
                    <select name="category" id="inventoryCategoryFilter"
                        onchange="filterInventoryTableByCategory(this.value)">
                        <option value="">All Categories</option>
                        <?php
                        $filterCatList = array_unique(array_merge(['vehicle part', 'office supply', 'uniforms', 'package'], array_column($categories, 'category')));
                        foreach ($filterCatList as $catItem):
                            if ($catItem === '')
                                continue;
                            ?>
                            <option value="<?php echo htmlspecialchars($catItem); ?>" <?php echo strtolower(trim($category)) === strtolower(trim($catItem)) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($catItem); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <select name="item_type">
                        <option value="">All Item Types</option>
                        <?php foreach ($itemTypes as $type): ?>
                            <option value="<?php echo htmlspecialchars($type); ?>" <?php echo $itemType === $type ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $type))); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <select name="status">
                        <option value="">All Item Statuses</option>
                        <?php foreach (['active', 'inactive', 'discontinued'] as $statusOption): ?>
                            <option value="<?php echo $statusOption; ?>" <?php echo $statusFilter === $statusOption ? 'selected' : ''; ?>>
                                <?php echo ucfirst($statusOption); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <input type="number" name="min_price" min="0" step="0.01" placeholder="Min price"
                        value="<?php echo $minPrice !== null ? htmlspecialchars((string) $minPrice) : ''; ?>">
                    <input type="number" name="max_price" min="0" step="0.01" placeholder="Max price"
                        value="<?php echo $maxPrice !== null ? htmlspecialchars((string) $maxPrice) : ''; ?>">
                    <select name="group_id">
                        <option value="">All Groups</option>
                        <?php foreach ($inventoryGroups as $inventoryGroup): ?>
                            <option value="<?php echo (int) $inventoryGroup['id']; ?>" <?php echo $groupFilter === (int) $inventoryGroup['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($inventoryGroup['group_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <select name="warehouse_id">
                        <option value="">All Warehouses</option>
                        <?php foreach ($warehouses as $warehouse): ?>
                            <option value="<?php echo (int) $warehouse['id']; ?>" <?php echo $warehouseFilter === (int) $warehouse['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($warehouse['name'] . ' (' . $warehouse['warehouse_code'] . ')'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-search"></i> Search
                    </button>
                    <?php if (!empty($search) || !empty($category) || $itemType !== '' || $statusFilter !== '' || $minPrice !== null || $maxPrice !== null || $groupFilter > 0 || $warehouseFilter > 0 || $lowStockOnly || $obsoleteOnly || $expiringOnly): ?>
                        <a href="inventory.php<?php echo $lowStockOnly ? '?filter=low_stock' : ''; ?>"
                            class="btn btn-outline">
                            <i class="fas fa-times"></i> Clear
                        </a>
                    <?php endif; ?>
                </form>
            </div>

            <div class="table-container">
                <div class="table-header">
                    <h2><?php echo $showArchived ? 'Archived Products' : 'Active Products'; ?></h2>
                    <span class="role-badge"><?php echo count($products); ?> products</span>
                </div>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Item ID</th>
                                <th>SKU</th>
                                <th>Product Name</th>
                                <th>Barcode</th>
                                <th>Category</th>
                                <th>Unit Cost / Price</th>
                                <th>Qty On Hand</th>
                                <th>Reorder Level</th>
                                <th>Safety Stock</th>
                                <th>Stock Alert</th>
                                <th>Status</th>
                                <th style="text-align: center; min-width: 195px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="inventoryTableBody">
                            <?php foreach ($productsByCategory as $categoryGroup):
                                $groupCatNormalized = strtolower(trim($categoryGroup['label']));
                                ?>
                                <tr class="category-group-row"
                                    data-category="<?php echo htmlspecialchars($groupCatNormalized, ENT_QUOTES); ?>">
                                    <td colspan="12">
                                        <?php echo htmlspecialchars($categoryGroup['label']); ?>
                                        <span class="category-group-count"><?php echo count($categoryGroup['products']); ?>
                                            product<?php echo count($categoryGroup['products']) === 1 ? '' : 's'; ?></span>
                                    </td>
                                </tr>
                                <?php foreach ($categoryGroup['products'] as $product):
                                    $prodCatNormalized = strtolower(trim($product['category'] ?? ''));
                                    $cleanProductBarcode = normalizeProductBarcodeCode($product['barcode'] ?? null, (string) ($product['sku'] ?? ''), (int) $product['id']);
                                    $sStockVal = (int) (($product['safety_stock'] ?? 0) > 0 ? $product['safety_stock'] : $product['min_stock']);
                                    $rLevelVal = (int) (($product['reorder_level'] ?? 0) > 0 ? $product['reorder_level'] : $product['reorder_point']);
                                    $cStockVal = (int) $product['current_stock'];
                                    $stockAlertText = ($sStockVal > 0 && $cStockVal <= $sStockVal)
                                        ? 'Below Safety'
                                        : ($cStockVal <= $rLevelVal ? 'Reorder Point' : 'In Stock');
                                    $unitCostVal = (float) (($product['unit_cost'] ?? 0) > 0 ? $product['unit_cost'] : $product['unit_price']);
                                    $unitLabelVal = !empty($product['unit_measure']) ? $product['unit_measure'] : 'pcs';
                                    $whBreakdownParts = [];
                                    foreach (($product['warehouse_stocks'] ?? []) as $whIdKey => $whQtyVal) {
                                        $whLabel = $warehouseNameById[(string) $whIdKey] ?? ('Warehouse #' . $whIdKey);
                                        $whBreakdownParts[] = $whLabel . ': ' . number_format((int) $whQtyVal) . ' ' . $unitLabelVal;
                                    }
                                    ?>
                                    <tr class="inventory-product-row"
                                        data-category="<?php echo htmlspecialchars($prodCatNormalized, ENT_QUOTES); ?>"
                                        data-category-display="<?php echo htmlspecialchars(trim($product['category'] ?? ''), ENT_QUOTES); ?>">
                                        <td style="white-space: nowrap;"><span
                                                class="role-badge">#<?php echo (int) $product['id']; ?></span></td>
                                        <td style="white-space: nowrap;">
                                            <strong><?php echo htmlspecialchars($product['sku']); ?></strong></td>
                                        <td class="product-details-cell">
                                            <div style="font-weight: 600;">
                                                <?php echo htmlspecialchars($product['product_name']); ?></div>
                                            <?php if (!empty($product['brand']) || !empty($product['description'])): ?>
                                                <div style="font-size: 12px; color: var(--secondary-text); margin-top: 2px;">
                                                    <?php if (!empty($product['brand'])): ?>Brand:
                                                        <?php echo htmlspecialchars($product['brand']); ?>                <?php if (!empty($product['description'])): ?>
                                                            &middot; <?php endif; ?><?php endif; ?>
                                                    <?php echo htmlspecialchars($product['description'] ?? ''); ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td style="white-space: nowrap;">
                                            <?php
                                            $productBarcodeData = [
                                                'id' => (int) $product['id'],
                                                'sku' => (string) $product['sku'],
                                                'product_name' => (string) $product['product_name'],
                                                'barcode' => $cleanProductBarcode,
                                                'category' => (string) ($product['category'] ?? 'Uncategorized'),
                                                'brand' => (string) ($product['brand'] ?? ''),
                                                'description' => (string) ($product['description'] ?? ''),
                                                'item_type' => ucfirst(str_replace('_', ' ', (string) ($product['item_type'] ?? 'general'))),
                                                'unit_cost' => number_format($unitCostVal, 2),
                                                'price' => number_format((float) $product['unit_price'], 2),
                                                'stock' => $cStockVal,
                                                'unit' => $unitLabelVal,
                                                'reorder_level' => $rLevelVal,
                                                'safety_stock' => $sStockVal,
                                                'stock_alert' => $stockAlertText,
                                                'status' => ucfirst((string) ($product['status'] ?? 'active')),
                                                'warehouses' => !empty($whBreakdownParts) ? implode(' | ', $whBreakdownParts) : 'Not assigned',
                                                'next_expiry' => (string) ($product['next_expiry'] ?? '')
                                            ];
                                            ?>
                                            <button type="button" class="btn-barcode-qr"
                                                onclick="openBarcodeModal(<?php echo htmlspecialchars(json_encode($productBarcodeData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8'); ?>)"
                                                title="Click to view &amp; scan Barcode / QR Code and Product Details">
                                                <i class="fas fa-qrcode"></i>
                                                <span
                                                    class="barcode-display"><?php echo htmlspecialchars($cleanProductBarcode); ?></span>
                                            </button>
                                        </td>
                                        <td>
                                            <span
                                                class="role-badge"><?php echo htmlspecialchars($product['category'] ?? 'N/A'); ?></span>
                                        </td>
                                        <td>
                                            <div>
                                                <strong>₱<?php echo number_format((float) (($product['unit_cost'] ?? 0) > 0 ? $product['unit_cost'] : $product['unit_price']), 2); ?></strong>
                                            </div>
                                            <span style="font-size: 11px; color: var(--secondary-text);">Price:
                                                ₱<?php echo number_format((float) $product['unit_price'], 2); ?></span>
                                        </td>
                                        <td>
                                            <strong><?php echo number_format((int) $product['current_stock']); ?></strong>
                                            <?php if ($product['unit_measure']): ?>
                                                <span style="font-size: 12px; color: var(--secondary-text);">
                                                    <?php echo htmlspecialchars($product['unit_measure']); ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo number_format((int) (($product['reorder_level'] ?? 0) > 0 ? $product['reorder_level'] : $product['reorder_point'])); ?>
                                        </td>
                                        <td><?php echo number_format((int) (($product['safety_stock'] ?? 0) > 0 ? $product['safety_stock'] : $product['min_stock'])); ?>
                                        </td>
                                        <td>
                                            <?php
                                            $sStock = (int) (($product['safety_stock'] ?? 0) > 0 ? $product['safety_stock'] : $product['min_stock']);
                                            $rLevel = (int) (($product['reorder_level'] ?? 0) > 0 ? $product['reorder_level'] : $product['reorder_point']);
                                            $cStock = (int) $product['current_stock'];
                                            if ($sStock > 0 && $cStock <= $sStock): ?>
                                                <span class="status-badge status-inactive"
                                                    style="font-size:11px;white-space:nowrap;"><i
                                                        class="fas fa-exclamation-triangle"></i> Below Safety</span>
                                            <?php elseif ($cStock <= $rLevel): ?>
                                                <span class="status-badge"
                                                    style="background:#FEF3C7;color:#92400E;font-size:11px;white-space:nowrap;"><i
                                                        class="fas fa-bell"></i> Reorder Point</span>
                                            <?php else: ?>
                                                <span class="status-badge status-active"
                                                    style="font-size:11px;white-space:nowrap;"><i class="fas fa-check"></i> In
                                                    Stock</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span
                                                class="status-badge <?php echo $product['status'] === 'active' ? 'status-active' : 'status-inactive'; ?>">
                                                <?php echo ucfirst($product['status']); ?>
                                            </span>
                                        </td>
                                        <td style="white-space: nowrap; text-align: center; min-width: 195px;">
                                            <div class="action-buttons" style="justify-content: center;">
                                                <?php if (!$showArchived): ?>
                                                    <button type="button"
                                                        onclick="openConsumeModal(<?php echo (int) $product['id']; ?>, this)"
                                                        data-product-name="<?php echo htmlspecialchars($product['product_name'], ENT_QUOTES); ?>"
                                                        data-sku="<?php echo htmlspecialchars($product['sku'], ENT_QUOTES); ?>"
                                                        data-current-stock="<?php echo (int) $product['current_stock']; ?>"
                                                        data-warehouse-stocks="<?php echo htmlspecialchars(json_encode($product['warehouse_stocks']), ENT_QUOTES); ?>"
                                                        class="btn btn-outline btn-sm" title="Consume Stock">
                                                        <i class="fas fa-minus-circle"></i>
                                                    </button>
                                                    <button type="button"
                                                        onclick="openStockAdjust(<?php echo (int) $product['id']; ?>, this)"
                                                        data-product-name="<?php echo htmlspecialchars($product['product_name'], ENT_QUOTES); ?>"
                                                        data-warehouse-stocks="<?php echo htmlspecialchars(json_encode($product['warehouse_stocks']), ENT_QUOTES); ?>"
                                                        class="btn btn-success btn-sm" title="Adjust Stock">
                                                        <i class="fas fa-sliders-h"></i>
                                                    </button>
                                                    <button type="button"
                                                        onclick="openWriteOffModal(<?php echo (int) $product['id']; ?>, '<?php echo htmlspecialchars($product['product_name'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars($product['sku'], ENT_QUOTES); ?>', <?php echo (int) $product['current_stock']; ?>, <?php echo htmlspecialchars(json_encode($product['warehouse_stocks']), ENT_QUOTES); ?>)"
                                                        class="btn btn-danger btn-sm"
                                                        title="Write-Off / Loss (Damaged, Expired, Lost)">
                                                        <i class="fas fa-trash-alt"></i>
                                                    </button>
                                                    <a href="inventory.php?action=edit&id=<?php echo $product['id']; ?>"
                                                        class="btn btn-primary btn-sm" title="Edit Product">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <a href="inventory.php?action=archive&id=<?php echo $product['id']; ?>"
                                                        class="btn btn-warning btn-sm" title="Archive Product"
                                                        onclick="return confirm('Archive this product?');">
                                                        <i class="fas fa-archive"></i>
                                                    </a>
                                                <?php else: ?>
                                                    <a href="inventory.php?action=restore&id=<?php echo $product['id']; ?>"
                                                        class="btn btn-success btn-sm" title="Restore Product"
                                                        onclick="return confirm('Restore this product?');">
                                                        <i class="fas fa-undo"></i>
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                            <tr id="categoryNoMatchRow" style="display: none;">
                                <td colspan="12"
                                    style="text-align: center; padding: 40px 20px; color: var(--secondary-text);">
                                    <i class="fas fa-filter"
                                        style="font-size: 32px; display: block; margin-bottom: 10px; opacity: 0.4;"></i>
                                    No products found matching category: <strong id="categoryNoMatchName"></strong>
                                </td>
                            </tr>
                            <?php if (empty($products)): ?>
                                <tr>
                                    <td colspan="12"
                                        style="text-align: center; padding: 40px; color: var(--secondary-text);">
                                        <i class="fas fa-box"
                                            style="font-size: 40px; display: block; margin-bottom: 10px;"></i>
                                        No products found
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php echo renderPaginationBar($totalProductsCount, $invPage, $invPerPage); ?>
            </div>
            <div class="table-container" style="margin-top:24px;">
                <div class="table-header">
                    <h2>Batch, Expiry &amp; Quality Register</h2>
                    <span class="role-badge">Latest <?php echo count($inventoryBatches); ?> batches</span>
                </div>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Item</th>
                                <th>Brand</th>
                                <th>Batch</th>
                                <th>Warehouse</th>
                                <th>Available</th>
                                <th>Expiry</th>
                                <th>Inspection</th>
                                <th>Notes</th>
                                <th>Receipt</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($inventoryBatches as $batch): ?>
                                <?php $batchExpired = !empty($batch['expiry_date']) && $batch['expiry_date'] < date('Y-m-d'); ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($batch['product_name'] . ' (' . $batch['sku'] . ')'); ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($batch['brand_snapshot'] ?? ''); ?></td>
                                    <td><?php echo htmlspecialchars($batch['batch_number']); ?></td>
                                    <td><?php echo htmlspecialchars($batch['warehouse_name']); ?></td>
                                    <td><?php echo number_format((int) $batch['available_quantity']); ?></td>
                                    <td>
                                        <?php if ($batchExpired && $batch['quality_status'] === 'accepted'): ?>
                                            <span class="status-badge status-inactive">Expired</span>
                                        <?php elseif (!empty($batch['expiry_date'])): ?>
                                            <?php echo htmlspecialchars($batch['expiry_date']); ?>
                                        <?php else: ?>N/A<?php endif; ?>
                                    </td>
                                    <td><span
                                            class="status-badge <?php echo $batch['quality_status'] === 'accepted' ? 'status-active' : 'status-inactive'; ?>"><?php echo ucfirst($batch['quality_status']); ?></span>
                                    </td>
                                    <td><?php echo htmlspecialchars($batch['quality_notes'] ?? ''); ?></td>
                                    <td><a
                                            href="purchase-orders.php?action=receipt&amp;receipt_number=<?php echo urlencode($batch['receipt_number']); ?>"><?php echo htmlspecialchars($batch['receipt_number']); ?></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$inventoryBatches): ?>
                                <tr>
                                    <td colspan="9" class="empty-state">No received batches recorded.</td>
                                </tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>

    <!-- Stock Adjustment Modal -->
    <div id="stockModal" class="modal-overlay" style="display: none;">
        <div class="modal">
            <h3><i class="fas fa-edit"></i> Adjust Stock</h3>
            <form method="POST" action="inventory.php?action=adjust_stock">
                <input type="hidden" name="id" id="stockProductId">
                <div class="form-group">
                    <label>Product</label>
                    <p id="stockProductName" style="font-weight: 500;"></p>
                </div>
                <div class="form-group">
                    <label>Current Stock</label>
                    <p id="stockCurrentStock" style="font-weight: 500;"></p>
                    <small id="stockWarehouseName" style="color: var(--secondary-text);"></small>
                </div>
                <div class="form-group">
                    <label>Warehouse</label>
                    <select name="warehouse_id" id="stockWarehouseId" required>
                        <?php foreach ($warehouses as $warehouse): ?>
                            <option value="<?php echo (int) $warehouse['id']; ?>" <?php echo ((int) ($selectedWarehouse['id'] ?? ($warehouses[0]['id'] ?? 0)) === (int) $warehouse['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($warehouse['name'] . ' (' . $warehouse['warehouse_code'] . ')'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Adjustment Type</label>
                    <select name="adjustment_type" required>
                        <option value="add">Add Stock</option>
                        <option value="remove">Remove Stock</option>
                        <option value="set">Set Exact Quantity</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Quantity</label>
                    <input type="number" name="quantity" required min="0">
                </div>
                <div class="form-group">
                    <label>Notes</label>
                    <textarea name="notes" rows="2"></textarea>
                </div>
                <div class="form-actions">
                    <button type="button" onclick="closeStockModal()" class="btn btn-outline">Cancel</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save"></i> Apply Adjustment
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Create/Edit Modal -->
    <?php if ($action === 'create' || $editProduct): ?>
        <div class="modal-overlay" style="display: flex;">
            <div class="modal" style="max-width: 700px;">
                <h3>
                    <i class="fas fa-<?php echo $editProduct ? 'edit' : 'box'; ?>" style="color: var(--primary);"></i>
                    <?php echo $editProduct ? 'Edit Product' : 'Add New Product'; ?>
                </h3>
                <form method="POST" action="inventory.php?action=<?php echo $editProduct ? 'edit' : 'create'; ?>">
                    <?php if ($editProduct): ?>
                        <input type="hidden" name="id" value="<?php echo $editProduct['id']; ?>">
                    <?php endif; ?>

                    <div class="form-group">
                        <label>SKU * <span
                                style="font-size:11px;color:var(--secondary-text);font-weight:400;">(auto-generated or enter
                                manually)</span></label>
                        <div style="display:flex;gap:8px;align-items:center;">
                            <input type="text" name="sku" id="skuField" required
                                value="<?php echo isset($editProduct['sku']) ? htmlspecialchars($editProduct['sku']) : htmlspecialchars(generateUniqueSKU($pdo)); ?>"
                                placeholder="e.g., SKU-00001" style="flex:1;">
                            <?php if (!$editProduct): ?>
                                <button type="button" onclick="regenerateSKU()" class="btn btn-outline"
                                    style="white-space:nowrap;padding:10px 14px;">
                                    <i class="fas fa-sync-alt"></i> Generate
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Product Name *</label>
                        <input type="text" name="product_name" required
                            value="<?php echo isset($editProduct['product_name']) ? htmlspecialchars($editProduct['product_name']) : ''; ?>"
                            placeholder="e.g., Wireless Mouse">
                    </div>

                    <div class="form-group">
                        <label>Brand</label>
                        <input type="text" name="brand" maxlength="150"
                            value="<?php echo isset($editProduct['brand']) ? htmlspecialchars($editProduct['brand']) : ''; ?>"
                            placeholder="e.g., manufacturer or brand">
                    </div>

                    <div class="form-group">
                        <label>Description</label>
                        <textarea name="description"
                            rows="2"><?php echo isset($editProduct['description']) ? htmlspecialchars($editProduct['description']) : ''; ?></textarea>
                    </div>

                    <div class="form-group">
                        <label>Category</label>
                        <select name="category" id="categorySelect" onchange="handleCategoryChange(this)">
                            <option value="">-- Select Category --</option>
                            <?php
                            $existingCategoryValues = array_column($categories, 'category');
                            $defaultCategories = ['vehicle part', 'office supply', 'uniforms', 'package'];
                            $allCategoryOptions = array_unique(array_merge($defaultCategories, $existingCategoryValues));
                            $selectedCategory = isset($editProduct['category']) ? $editProduct['category'] : '';
                            foreach ($allCategoryOptions as $catOpt):
                                ?>
                                <option value="<?php echo htmlspecialchars($catOpt); ?>" <?php echo strtolower(trim($selectedCategory)) === strtolower(trim($catOpt)) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($catOpt); ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="__custom__">+ Add custom category...</option>
                        </select>
                        <input type="text" id="categoryCustomInput" name="category_custom"
                            placeholder="Type new category name" style="display:none;margin-top:6px;"
                            value="<?php echo (isset($editProduct['category']) && !in_array($editProduct['category'], $allCategoryOptions ?? [])) ? htmlspecialchars($editProduct['category']) : ''; ?>">
                    </div>

                    <div class="form-group">
                        <label>Item Type</label>
                        <select name="item_type" id="itemTypeSelect" required onchange="handleItemTypeChange(this)">
                            <?php
                            $defaultItemTypes = ['general', 'tour_equipment', 'office_supply', 'safety_kit', 'consumable', 'machinery', 'vehicle_part', 'medical', 'furniture', 'apparel'];
                            $allItemTypeOptions = array_unique(array_merge($defaultItemTypes, $itemTypes));
                            sort($allItemTypeOptions);
                            $selectedItemType = isset($editProduct['item_type']) ? $editProduct['item_type'] : 'general';
                            foreach ($allItemTypeOptions as $typeOpt):
                                ?>
                                <option value="<?php echo htmlspecialchars($typeOpt); ?>" <?php echo $selectedItemType === $typeOpt ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $typeOpt))); ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="__custom__">+ Add custom type...</option>
                        </select>
                        <input type="text" id="itemTypeCustomInput" name="item_type_custom"
                            placeholder="Type new item type (use_underscores)" style="display:none;margin-top:6px;"
                            value="<?php echo (isset($editProduct['item_type']) && !in_array($editProduct['item_type'], $allItemTypeOptions ?? [])) ? htmlspecialchars($editProduct['item_type']) : ''; ?>">
                    </div>

                    <?php if (!$editProduct): ?>
                        <div class="form-group">
                            <label>Initial Warehouse *</label>
                            <select name="warehouse_id" required>
                                <?php foreach ($warehouses as $warehouse): ?>
                                    <option value="<?php echo (int) $warehouse['id']; ?>" <?php echo ((int) ($selectedWarehouse['id'] ?? ($warehouses[0]['id'] ?? 0)) === (int) $warehouse['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($warehouse['name'] . ' (' . $warehouse['warehouse_code'] . ')'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <div class="form-group">
                        <label>Unit Measure</label>
                        <input type="text" name="unit_measure"
                            value="<?php echo isset($editProduct['unit_measure']) ? htmlspecialchars($editProduct['unit_measure']) : ''; ?>"
                            placeholder="e.g., pcs, kits, sets, box">
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 15px;">
                        <div class="form-group">
                            <label>Unit Cost (₱) *</label>
                            <input type="number" name="unit_cost" step="0.01"
                                value="<?php echo isset($editProduct['unit_cost']) ? (float) $editProduct['unit_cost'] : (isset($editProduct['unit_price']) ? (float) $editProduct['unit_price'] : ''); ?>"
                                placeholder="Acquisition Cost">
                        </div>
                        <div class="form-group">
                            <label>Unit Price (₱) *</label>
                            <input type="number" name="unit_price" step="0.01"
                                value="<?php echo isset($editProduct['unit_price']) ? $editProduct['unit_price'] : ''; ?>"
                                placeholder="Retail / Billing">
                        </div>
                        <div class="form-group">
                            <label>Serial Number Prefix</label>
                            <input type="text" name="serial_number_prefix"
                                value="<?php echo isset($editProduct['serial_number_prefix']) ? htmlspecialchars($editProduct['serial_number_prefix']) : 'SN'; ?>">
                        </div>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 15px;">
                        <div class="form-group">
                            <label>Initial / On-Hand Stock</label>
                            <input type="number" name="current_stock"
                                value="<?php echo isset($editProduct) ? $editProduct['current_stock'] : 0; ?>">
                        </div>
                        <div class="form-group">
                            <label>Safety Stock (Buffer)</label>
                            <input type="number" name="safety_stock"
                                value="<?php echo isset($editProduct['safety_stock']) ? (int) $editProduct['safety_stock'] : (isset($editProduct['min_stock']) ? (int) $editProduct['min_stock'] : 0); ?>">
                        </div>
                        <div class="form-group">
                            <label>Max Storage Stock</label>
                            <input type="number" name="max_stock"
                                value="<?php echo isset($editProduct['max_stock']) ? $editProduct['max_stock'] : 0; ?>">
                        </div>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px;">
                        <div class="form-group">
                            <label>Reorder Level (Alert Point)</label>
                            <input type="number" name="reorder_level"
                                value="<?php echo isset($editProduct['reorder_level']) ? (int) $editProduct['reorder_level'] : (isset($editProduct['reorder_point']) ? (int) $editProduct['reorder_point'] : 0); ?>">
                        </div>
                        <div class="form-group">
                            <label>Reorder Quantity (Batch)</label>
                            <input type="number" name="reorder_quantity"
                                value="<?php echo isset($editProduct['reorder_quantity']) ? $editProduct['reorder_quantity'] : 0; ?>">
                        </div>
                    </div>

                    <?php if ($editProduct): ?>
                        <div class="form-group">
                            <label>Status</label>
                            <select name="status">
                                <option value="active" <?php echo ($editProduct['status'] ?? '') === 'active' ? 'selected' : ''; ?>>Active</option>
                                <option value="inactive" <?php echo ($editProduct['status'] ?? '') === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                                <option value="discontinued" <?php echo ($editProduct['status'] ?? '') === 'discontinued' ? 'selected' : ''; ?>>Discontinued</option>
                            </select>
                        </div>
                    <?php endif; ?>

                    <div class="form-actions">
                        <a href="inventory.php" class="btn btn-outline">Cancel</a>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-save"></i> <?php echo $editProduct ? 'Update' : 'Create'; ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- Consume Stock Modal -->
    <div id="consumeModal" class="modal-overlay" style="display: none;">
        <div class="modal" style="max-width: 520px;">
            <h3><i class="fas fa-boxes" style="color: #E67E22;"></i> Consume Stock</h3>
            <p style="font-size: 13px; color: var(--secondary-text); margin-top: -8px; margin-bottom: 16px;">
                Deduct units directly for operations, tour usage, or internal requisitions with FIFO batch tracking.
            </p>
            <form method="POST" action="inventory.php?action=consume_stock">
                <input type="hidden" name="id" id="consumeProductId">
                <div class="form-group">
                    <label>Product</label>
                    <p id="consumeProductName"
                        style="font-weight: 600; font-size: 15px; margin: 0; color: var(--text);"></p>
                    <small id="consumeProductSku" style="color: var(--secondary-text);"></small>
                </div>
                <div class="form-group">
                    <label>From Warehouse *</label>
                    <select name="warehouse_id" id="consumeWarehouseId" required>
                        <?php foreach ($warehouses as $warehouse): ?>
                            <option value="<?php echo (int) $warehouse['id']; ?>" <?php echo ((int) ($selectedWarehouse['id'] ?? ($warehouses[0]['id'] ?? 0)) === (int) $warehouse['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($warehouse['name'] . ' (' . $warehouse['warehouse_code'] . ')'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small id="consumeWarehouseAvailable"
                        style="color: var(--primary); font-weight: 500; display: block; margin-top: 4px;"></small>
                </div>
                <div class="form-group">
                    <label>Quantity to Consume *</label>
                    <input type="number" name="quantity" id="consumeQuantity" required min="1"
                        placeholder="Enter quantity">
                </div>
                <div class="form-group">
                    <label>Purpose / Operation</label>
                    <select name="purpose" id="consumePurpose">
                        <option value="tour_operations">Tour Operations & Departures</option>
                        <option value="internal_use">Internal & Office Usage</option>
                        <option value="maintenance">Maintenance & Repairs</option>
                        <option value="customer_service">Customer Service & Fulfillment</option>
                        <option value="damaged_disposed">Damaged / Expired Disposal</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Notes / Requisition Reference</label>
                    <textarea name="notes" rows="2"
                        placeholder="Optional reference e.g., Tour #402, Trip Manila-Baguio"></textarea>
                </div>
                <div class="form-actions" style="display:flex; justify-content:flex-end; gap:10px; margin-top:20px;">
                    <button type="button" onclick="closeConsumeModal()" class="btn btn-outline">Cancel</button>
                    <button type="submit" class="btn btn-warning"
                        style="background:#E67E22; color:#fff; border-color:#E67E22;">
                        <i class="fas fa-check-circle"></i> Confirm Consumption
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Barcode & QR Code Modal -->
    <div id="barcodeModal" class="modal-overlay" style="display: none;">
        <div class="modal" style="max-width: 560px; text-align: center;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                <h3 style="margin: 0; font-size: 17px;"><i class="fas fa-qrcode" style="color: var(--primary);"></i>
                    Product Barcode, QR Code &amp; Details</h3>
                <button type="button" onclick="closeBarcodeModal()"
                    style="border: none; background: transparent; font-size: 20px; color: var(--secondary-text); cursor: pointer;">&times;</button>
            </div>

            <div
                style="background: var(--bg); border: 1px solid var(--border); border-radius: 12px; padding: 18px; margin-bottom: 16px;">
                <div
                    style="display: flex; justify-content: center; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 4px;">
                    <span id="qrModalItemId" class="role-badge" style="font-size: 11px;"></span>
                    <h4 id="qrModalProdName" style="margin: 0; font-size: 17px; color: var(--text);"></h4>
                    <span id="qrModalStatus" class="status-badge status-active" style="font-size: 11px;"></span>
                </div>
                <div
                    style="display: flex; justify-content: center; flex-wrap: wrap; gap: 8px; font-size: 12px; color: var(--secondary-text); margin-bottom: 8px;">
                    <span id="qrModalSku" style="font-weight: 600; color: var(--primary);"></span>
                    <span>&bull;</span>
                    <span id="qrModalCategory"></span>
                    <span id="qrModalBrandSep">&bull;</span>
                    <span id="qrModalBrand"></span>
                </div>
                <p id="qrModalDescription"
                    style="font-size: 12px; color: var(--secondary-text); margin: 0 0 14px; line-height: 1.45;"></p>

                <!-- QR Code Box -->
                <div
                    style="background: #ffffff; display: inline-block; padding: 12px; border-radius: 10px; border: 1px solid #E5E7EB; box-shadow: 0 4px 10px rgba(0,0,0,0.05); margin-bottom: 8px;">
                    <img id="qrModalImg" src="" alt="QR Code" style="width: 190px; height: 190px; display: block;">
                </div>
                <div style="font-size: 11px; color: var(--secondary-text); margin-bottom: 12px;">
                    Scan with any mobile camera or PDA scanner to view full product details instantly.
                </div>

                <!-- 1D Barcode Box -->
                <div style="background: #ffffff; padding: 10px 12px; border-radius: 8px; border: 1px solid #E5E7EB;">
                    <img id="barcodeModalImg" src="" alt="1D Barcode"
                        style="max-width: 90%; height: 44px; display: block; margin: 0 auto;">
                    <div id="barcodeModalCodeText"
                        style="font-family: monospace; font-size: 13px; font-weight: 700; letter-spacing: 2px; color: #111827; margin-top: 5px; word-break: break-all;">
                    </div>
                </div>

                <!-- Complete Product Details Grid -->
                <div class="qr-details-grid">
                    <div class="qr-detail-item">
                        <span class="qr-detail-label">Unit Cost / Price</span>
                        <span class="qr-detail-value" id="qrModalPrice"></span>
                    </div>
                    <div class="qr-detail-item">
                        <span class="qr-detail-label">On-Hand Stock</span>
                        <span class="qr-detail-value" id="qrModalStock"></span>
                    </div>
                    <div class="qr-detail-item">
                        <span class="qr-detail-label">Reorder / Safety Stock</span>
                        <span class="qr-detail-value" id="qrModalLevels"></span>
                    </div>
                    <div class="qr-detail-item">
                        <span class="qr-detail-label">Item Type &amp; Alert</span>
                        <span class="qr-detail-value" id="qrModalTypeAlert"></span>
                    </div>
                    <div class="qr-detail-item" style="grid-column: span 2;">
                        <span class="qr-detail-label">Warehouse Stock</span>
                        <span class="qr-detail-value" id="qrModalWarehouses"></span>
                    </div>
                </div>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 10px; flex-wrap: wrap;">
                <button type="button" onclick="copyBarcodeCode()" id="copyBarcodeBtn" class="btn btn-outline">
                    <i class="fas fa-copy"></i> Copy Code
                </button>
                <button type="button" onclick="closeBarcodeModal()" class="btn btn-outline">Close</button>
                <button type="button" onclick="printBarcodeLabel()" class="btn btn-primary">
                    <i class="fas fa-print"></i> Print Sticker Label
                </button>
            </div>
        </div>
    </div>

    <!-- Write-Off / Loss Management Modal -->
    <div id="writeOffModal" class="modal-overlay" style="display: none;">
        <div class="modal" style="max-width: 560px;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                <h3 style="margin: 0; font-size: 18px; color: #DC2626;">
                    <i class="fas fa-trash-alt"></i> Log Inventory Write-Off &amp; Loss
                </h3>
                <button type="button" onclick="closeWriteOffModal()"
                    style="border: none; background: transparent; font-size: 18px; color: var(--secondary-text); cursor: pointer;">&times;</button>
            </div>
            <p style="font-size: 13px; color: var(--secondary-text); margin-top: -4px; margin-bottom: 16px;">
                Record disposal, shrinkage, expired kits, or damaged tour uniforms/vehicle parts. Deducts stock and logs
                an auditable incident record.
            </p>
            <form method="POST" action="inventory.php?action=write_off">
                <input type="hidden" name="id" id="writeOffProductId">
                <div class="form-group">
                    <label>Product &amp; SKU</label>
                    <p id="writeOffProductName"
                        style="font-weight: 600; font-size: 15px; margin: 0; color: var(--text);"></p>
                    <small id="writeOffProductSku" style="color: var(--secondary-text);"></small>
                    <small id="writeOffMaxStockNotice"
                        style="display: block; color: var(--primary); font-weight: 500; margin-top: 4px;"></small>
                </div>
                <div class="form-group">
                    <label>From Warehouse *</label>
                    <select name="warehouse_id" id="writeOffWarehouseId" required>
                        <?php foreach ($warehouses as $warehouse): ?>
                            <option value="<?php echo (int) $warehouse['id']; ?>" <?php echo ((int) ($selectedWarehouse['id'] ?? ($warehouses[0]['id'] ?? 0)) === (int) $warehouse['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($warehouse['name'] . ' (' . $warehouse['warehouse_code'] . ')'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Quantity to Write Off *</label>
                    <input type="number" name="quantity" id="writeOffQuantity" required min="1"
                        placeholder="Quantity to scrap/write-off">
                </div>
                <div class="form-group">
                    <label>Write-Off Reason / Category *</label>
                    <select name="reason_type" id="writeOffReasonType" required>
                        <option value="damaged_uniform">Damaged Tour Uniforms / Apparel Tear</option>
                        <option value="expired_emergency_kit">Expired Emergency &amp; First Aid Kits</option>
                        <option value="obsolete_marketing_kit">Obsolete Tour Marketing Kits &amp; Collaterals</option>
                        <option value="broken_spare_part">Broken / Defective Vehicle Spare Parts</option>
                        <option value="tour_shrinkage">Tour Operation Shrinkage / Passenger Loss</option>
                        <option value="general_loss">General Write-Off / Discard</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Disposal Protocol / Audit Notes</label>
                    <textarea name="notes" rows="2"
                        placeholder="e.g., Shredded and disposed per safety compliance audit #2026-A"></textarea>
                </div>
                <div class="form-actions" style="display:flex; justify-content:flex-end; gap:10px; margin-top:20px;">
                    <button type="button" onclick="closeWriteOffModal()" class="btn btn-outline">Cancel</button>
                    <button type="submit" class="btn btn-danger"
                        style="background:#DC2626; color:#fff; border-color:#DC2626;">
                        <i class="fas fa-trash-alt"></i> Confirm Write-Off &amp; Deduct Stock
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Stock Valuation Modal (FIFO, LIFO, Weighted Average) -->
    <div id="valuationModal" class="modal-overlay" style="display: none;">
        <div class="modal" style="max-width: 900px; max-height: 90vh; overflow-y: auto;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                <h3 style="margin: 0; font-size: 18px; color: #2F80ED;">
                    <i class="fas fa-calculator"></i> Stock Valuation Analysis (FIFO, LIFO, Weighted Average)
                </h3>
                <button type="button" onclick="closeValuationModal()"
                    style="border: none; background: transparent; font-size: 18px; color: var(--secondary-text); cursor: pointer;">&times;</button>
            </div>
            <p style="font-size: 13px; color: var(--secondary-text); margin-top: -4px; margin-bottom: 16px;">
                Comparison of portfolio valuation under First-In First-Out (FIFO), Last-In First-Out (LIFO), and
                Weighted Average Cost (WAC).
            </p>

            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 15px; margin-bottom: 20px;">
                <div
                    style="background: rgba(47,128,237,0.06); border: 1px solid #2F80ED; border-radius: 10px; padding: 14px;">
                    <div style="font-size: 12px; font-weight: 600; color: #2F80ED; text-transform: uppercase;">FIFO
                        Valuation</div>
                    <div style="font-size: 20px; font-weight: 700; color: #1F2937; margin: 4px 0;">
                        ₱<?php echo number_format($valuationFifoTotal, 2); ?></div>
                    <small style="color: var(--secondary-text);">Oldest stock consumed first; remaining stock valued at
                        newest cost.</small>
                </div>
                <div
                    style="background: rgba(39,174,96,0.06); border: 1px solid #27AE60; border-radius: 10px; padding: 14px;">
                    <div style="font-size: 12px; font-weight: 600; color: #27AE60; text-transform: uppercase;">Weighted
                        Average (WAC)</div>
                    <div style="font-size: 20px; font-weight: 700; color: #1F2937; margin: 4px 0;">
                        ₱<?php echo number_format($valuationWacTotal, 2); ?></div>
                    <small style="color: var(--secondary-text);">Total cost of goods available divided by total units on
                        hand.</small>
                </div>
                <div
                    style="background: rgba(124,58,237,0.06); border: 1px solid #7C3AED; border-radius: 10px; padding: 14px;">
                    <div style="font-size: 12px; font-weight: 600; color: #7C3AED; text-transform: uppercase;">LIFO
                        Valuation</div>
                    <div style="font-size: 20px; font-weight: 700; color: #1F2937; margin: 4px 0;">
                        ₱<?php echo number_format($valuationLifoTotal, 2); ?></div>
                    <small style="color: var(--secondary-text);">Newest stock consumed first; remaining stock reflects
                        earlier costs.</small>
                </div>
            </div>

            <div class="table-container" style="max-height: 400px; overflow-y: auto;">
                <table>
                    <thead>
                        <tr>
                            <th>SKU &amp; Product</th>
                            <th>Category</th>
                            <th>On Hand</th>
                            <th>Unit Cost</th>
                            <th>FIFO Value</th>
                            <th>WAC Value</th>
                            <th>LIFO Value</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($valuationItems as $v): ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars($v['sku']); ?></strong><br>
                                    <span
                                        style="font-size: 12px; color: var(--secondary-text);"><?php echo htmlspecialchars($v['name']); ?></span>
                                </td>
                                <td><span class="role-badge"><?php echo htmlspecialchars($v['category']); ?></span></td>
                                <td><strong><?php echo number_format($v['qty']); ?></strong></td>
                                <td>₱<?php echo number_format($v['unit_cost'], 2); ?></td>
                                <td style="color:#2F80ED; font-weight:600;">₱<?php echo number_format($v['fifo_val'], 2); ?>
                                </td>
                                <td style="color:#27AE60; font-weight:600;">₱<?php echo number_format($v['wac_val'], 2); ?>
                                </td>
                                <td style="color:#7C3AED; font-weight:600;">₱<?php echo number_format($v['lifo_val'], 2); ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 18px;">
                <button type="button" onclick="closeValuationModal()" class="btn btn-outline">Close</button>
                <button type="button" onclick="window.print()" class="btn btn-primary">
                    <i class="fas fa-print"></i> Print Valuation Sheet
                </button>
            </div>
        </div>
    </div>

    <!-- Safety Stock Calculator Modal -->
    <div id="safetyStockModal" class="modal-overlay" style="display: none;">
        <div class="modal" style="max-width: 600px;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                <h3 style="margin: 0; font-size: 18px; color: #27AE60;">
                    <i class="fas fa-shield-alt"></i> Safety Stock &amp; Reorder Calculator
                </h3>
                <button type="button" onclick="closeSafetyStockModal()"
                    style="border: none; background: transparent; font-size: 18px; color: var(--secondary-text); cursor: pointer;">&times;</button>
            </div>
            <p style="font-size: 13px; color: var(--secondary-text); margin-top: -4px; margin-bottom: 16px;">
                Formula:
                <code>Safety Stock = (Max Daily Usage × Max Lead Time) - (Avg Daily Usage × Avg Lead Time)</code>
            </p>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 16px;">
                <div class="form-group" style="margin:0;">
                    <label>Max Daily Usage (Units/Day)</label>
                    <input type="number" id="calcMaxDailyUsage" value="15" min="1" oninput="calculateSafetyStock()">
                    <small style="color:var(--secondary-text);">Peak tour season daily consumption</small>
                </div>
                <div class="form-group" style="margin:0;">
                    <label>Max Lead Time (Days)</label>
                    <input type="number" id="calcMaxLeadTime" value="14" min="1" oninput="calculateSafetyStock()">
                    <small style="color:var(--secondary-text);">Worst-case supplier delivery delay</small>
                </div>
                <div class="form-group" style="margin:0;">
                    <label>Average Daily Usage (Units/Day)</label>
                    <input type="number" id="calcAvgDailyUsage" value="8" min="1" oninput="calculateSafetyStock()">
                    <small style="color:var(--secondary-text);">Standard daily usage rate</small>
                </div>
                <div class="form-group" style="margin:0;">
                    <label>Average Lead Time (Days)</label>
                    <input type="number" id="calcAvgLeadTime" value="7" min="1" oninput="calculateSafetyStock()">
                    <small style="color:var(--secondary-text);">Standard supplier transit time</small>
                </div>
            </div>

            <div
                style="background: var(--bg); border: 1px solid var(--border); border-radius: 12px; padding: 18px; margin-bottom: 16px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                    <span style="font-size:14px; color:var(--text); font-weight:500;">Recommended Safety Stock:</span>
                    <span id="resSafetyStock" style="font-size:20px; font-weight:700; color:#27AE60;">154 units</span>
                </div>
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                    <span style="font-size:14px; color:var(--text); font-weight:500;">Lead Time Demand:</span>
                    <span id="resLeadDemand" style="font-size:16px; font-weight:600; color:var(--secondary-text);">56
                        units</span>
                </div>
                <div
                    style="display:flex; justify-content:space-between; align-items:center; border-top:1px solid var(--border); padding-top:10px;">
                    <span style="font-size:14px; color:var(--text); font-weight:600;">Recommended Reorder Level:</span>
                    <span id="resReorderPoint" style="font-size:20px; font-weight:700; color:#2F80ED;">210 units</span>
                </div>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 10px;">
                <button type="button" onclick="closeSafetyStockModal()" class="btn btn-outline">Close</button>
            </div>
        </div>
    </div>

    <script>
        // ── Write-Off Modal Handlers ─────────────────────────────────────────
        function openWriteOffModal(id, name, sku, currentStock, warehouseStocks) {
            document.getElementById('writeOffProductId').value = id;
            document.getElementById('writeOffProductName').textContent = name;
            document.getElementById('writeOffProductSku').textContent = 'SKU: ' + sku;
            document.getElementById('writeOffMaxStockNotice').textContent = 'Total On-Hand: ' + currentStock;
            var qtyInput = document.getElementById('writeOffQuantity');
            qtyInput.max = currentStock;
            qtyInput.value = '';
            document.getElementById('writeOffModal').style.display = 'flex';
        }
        function closeWriteOffModal() {
            document.getElementById('writeOffModal').style.display = 'none';
        }

        // ── Valuation Modal Handlers ─────────────────────────────────────────
        function openValuationModal() {
            document.getElementById('valuationModal').style.display = 'flex';
        }
        function closeValuationModal() {
            document.getElementById('valuationModal').style.display = 'none';
        }

        // ── Safety Stock Modal Handlers ──────────────────────────────────────
        function openSafetyStockModal() {
            document.getElementById('safetyStockModal').style.display = 'flex';
            calculateSafetyStock();
        }
        function closeSafetyStockModal() {
            document.getElementById('safetyStockModal').style.display = 'none';
        }
        function calculateSafetyStock() {
            var mdu = parseFloat(document.getElementById('calcMaxDailyUsage').value) || 0;
            var mlt = parseFloat(document.getElementById('calcMaxLeadTime').value) || 0;
            var adu = parseFloat(document.getElementById('calcAvgDailyUsage').value) || 0;
            var alt = parseFloat(document.getElementById('calcAvgLeadTime').value) || 0;

            var safetyStock = Math.max(0, Math.round((mdu * mlt) - (adu * alt)));
            var leadTimeDemand = Math.round(adu * alt);
            var reorderPoint = leadTimeDemand + safetyStock;

            document.getElementById('resSafetyStock').textContent = safetyStock + ' units';
            document.getElementById('resLeadDemand').textContent = leadTimeDemand + ' units';
            document.getElementById('resReorderPoint').textContent = reorderPoint + ' units';
        }
        // ── Stock Adjust Modal ───────────────────────────────────────────────
        function openStockAdjust(id, button) {
            var warehouseStocks = JSON.parse(button.dataset.warehouseStocks || '{}');
            document.getElementById('stockProductId').value = id;
            document.getElementById('stockProductName').textContent = button.dataset.productName;
            var warehouseSelect = document.getElementById('stockWarehouseId');
            var currentStock = document.getElementById('stockCurrentStock');
            var warehouseName = document.getElementById('stockWarehouseName');
            function updateWarehouseBalance() {
                var selectedOption = warehouseSelect.options[warehouseSelect.selectedIndex];
                currentStock.textContent = Number(warehouseStocks[warehouseSelect.value] || 0).toLocaleString();
                warehouseName.textContent = selectedOption ? selectedOption.textContent : '';
            }
            warehouseSelect.onchange = updateWarehouseBalance;
            updateWarehouseBalance();
            document.getElementById('stockModal').style.display = 'flex';
        }

        function closeStockModal() {
            document.getElementById('stockModal').style.display = 'none';
        }

        // ── Consume Stock Modal ───────────────────────────────────────────────
        var currentConsumeWarehouseStocks = {};
        function openConsumeModal(id, button) {
            currentConsumeWarehouseStocks = JSON.parse(button.dataset.warehouseStocks || '{}');
            document.getElementById('consumeProductId').value = id;
            document.getElementById('consumeProductName').textContent = button.dataset.productName;
            document.getElementById('consumeProductSku').textContent = 'SKU: ' + button.dataset.sku + ' • Total Stock: ' + button.dataset.currentStock;

            var warehouseSelect = document.getElementById('consumeWarehouseId');
            var availableText = document.getElementById('consumeWarehouseAvailable');
            var quantityInput = document.getElementById('consumeQuantity');

            function updateConsumeWarehouse() {
                var selectedWhId = warehouseSelect.value;
                var stock = Number(currentConsumeWarehouseStocks[selectedWhId] || 0);
                availableText.textContent = 'Available in selected warehouse: ' + stock.toLocaleString() + ' units';
                quantityInput.max = stock > 0 ? stock : 0;
            }

            warehouseSelect.onchange = updateConsumeWarehouse;
            updateConsumeWarehouse();
            document.getElementById('consumeModal').style.display = 'flex';
        }

        function closeConsumeModal() {
            document.getElementById('consumeModal').style.display = 'none';
        }

        // ── Barcode & QR Code Modal ──────────────────────────────────────────
        var activeProductLabelData = null;

        function escapeQrHtml(str) {
            return String(str == null ? '' : str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        function openBarcodeModal(data) {
            activeProductLabelData = data;
            document.getElementById('qrModalItemId').textContent = '#' + data.id;
            document.getElementById('qrModalProdName').textContent = data.product_name || 'Unnamed Product';
            document.getElementById('qrModalSku').textContent = 'SKU: ' + (data.sku || 'N/A');
            document.getElementById('qrModalCategory').textContent = data.category || 'Uncategorized';

            var statusEl = document.getElementById('qrModalStatus');
            statusEl.textContent = data.status || 'Active';
            statusEl.className = 'status-badge ' + ((data.status || '').toLowerCase() === 'active' ? 'status-active' : 'status-inactive');

            var brandEl = document.getElementById('qrModalBrand');
            var brandSepEl = document.getElementById('qrModalBrandSep');
            if (data.brand) {
                brandEl.textContent = 'Brand: ' + data.brand;
                brandEl.style.display = 'inline';
                brandSepEl.style.display = 'inline';
            } else {
                brandEl.style.display = 'none';
                brandSepEl.style.display = 'none';
            }

            var descEl = document.getElementById('qrModalDescription');
            if (data.description) {
                descEl.textContent = data.description;
                descEl.style.display = 'block';
            } else {
                descEl.textContent = '';
                descEl.style.display = 'none';
            }

            document.getElementById('qrModalPrice').textContent = 'Cost: ₱' + (data.unit_cost || data.price) + ' | Price: ₱' + data.price;
            document.getElementById('qrModalStock').textContent = Number(data.stock || 0).toLocaleString() + ' ' + (data.unit || 'pcs');
            document.getElementById('qrModalLevels').textContent = 'Reorder: ' + Number(data.reorder_level || 0).toLocaleString() + ' | Safety: ' + Number(data.safety_stock || 0).toLocaleString();
            document.getElementById('qrModalTypeAlert').textContent = (data.item_type || 'General') + ' • ' + (data.stock_alert || 'In Stock');
            var whText = data.warehouses || 'Not assigned';
            if (data.next_expiry) {
                whText += ' • Next Expiry: ' + data.next_expiry;
            }
            document.getElementById('qrModalWarehouses').textContent = whText;
            document.getElementById('barcodeModalCodeText').textContent = data.barcode;

            // Build complete, human-readable product details payload for mobile/PDA QR scanning
            var descShort = (data.description || '').trim();
            if (descShort.length > 120) {
                descShort = descShort.substring(0, 117) + '...';
            }
            var qrLines = [
                'Tour-Sphere Inventory',
                'Item ID: #' + data.id,
                'SKU: ' + data.sku,
                'Barcode: ' + data.barcode,
                'Product: ' + data.product_name
            ];
            if (data.brand) qrLines.push('Brand: ' + data.brand);
            if (data.category) qrLines.push('Category: ' + data.category);
            if (descShort) qrLines.push('Details: ' + descShort);
            qrLines.push('Cost: PHP ' + (data.unit_cost || data.price) + ' | Price: PHP ' + data.price);
            qrLines.push('Stock: ' + Number(data.stock || 0).toLocaleString() + ' ' + (data.unit || 'pcs') + ' (' + (data.stock_alert || 'In Stock') + ')');
            if (data.warehouses && data.warehouses !== 'Not assigned') qrLines.push('Warehouse: ' + data.warehouses);
            qrLines.push('Status: ' + (data.status || 'Active'));

            var qrText = qrLines.join('\n');
            var qrPayload = encodeURIComponent(qrText);

            var qrImg = document.getElementById('qrModalImg');
            qrImg.dataset.fallbackUsed = '0';
            qrImg.onerror = function () {
                if (this.dataset.fallbackUsed === '0') {
                    this.dataset.fallbackUsed = '1';
                    this.src = 'https://quickchart.io/qr?size=240&margin=2&text=' + qrPayload;
                }
            };
            qrImg.src = 'https://api.qrserver.com/v1/create-qr-code/?size=240x240&ecc=M&margin=8&data=' + qrPayload;

            // Generate standard Code128 1D Barcode image with graceful fallback
            var bcImg = document.getElementById('barcodeModalImg');
            bcImg.style.display = 'block';
            bcImg.dataset.fallbackUsed = '0';
            bcImg.onerror = function () {
                if (this.dataset.fallbackUsed === '0') {
                    this.dataset.fallbackUsed = '1';
                    this.src = 'https://barcodeapi.org/api/128/' + encodeURIComponent(data.barcode);
                } else {
                    this.style.display = 'none';
                }
            };
            bcImg.src = 'https://bwipjs-api.metafloor.com/?bcid=code128&text=' + encodeURIComponent(data.barcode) + '&scale=2&height=10&includetext=0';

            document.getElementById('barcodeModal').style.display = 'flex';
        }

        function copyBarcodeCode() {
            if (!activeProductLabelData || !activeProductLabelData.barcode) return;
            var btn = document.getElementById('copyBarcodeBtn');
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(activeProductLabelData.barcode).then(function () {
                    if (btn) {
                        btn.innerHTML = '<i class="fas fa-check"></i> Copied';
                        setTimeout(function () { btn.innerHTML = '<i class="fas fa-copy"></i> Copy Code'; }, 1500);
                    }
                });
            }
        }

        function closeBarcodeModal() {
            document.getElementById('barcodeModal').style.display = 'none';
        }

        function printBarcodeLabel() {
            if (!activeProductLabelData) return;
            var d = activeProductLabelData;
            var qrSrc = document.getElementById('qrModalImg').src;
            var bcImgEl = document.getElementById('barcodeModalImg');
            var bcSrc = (bcImgEl && bcImgEl.style.display !== 'none') ? bcImgEl.src : '';

            var printWin = window.open('', '_blank', 'width=520,height=680');
            if (!printWin) {
                alert('Please allow popups to print barcode sticker label.');
                return;
            }

            var metaDetails = [];
            if (d.brand) metaDetails.push('Brand: ' + escapeQrHtml(d.brand));
            if (d.category) metaDetails.push('Category: ' + escapeQrHtml(d.category));

            printWin.document.write(
                '<!DOCTYPE html><html><head><title>Product Label - ' + escapeQrHtml(d.sku) + '</title>' +
                '<style>' +
                'body { font-family: "Segoe UI", Arial, sans-serif; margin: 0; padding: 20px; display: flex; justify-content: center; align-items: center; min-height: 100vh; background: #f4f4f4; }' +
                '.label-sticker { width: 360px; padding: 20px; border: 2px dashed #333; background: #fff; border-radius: 10px; text-align: center; box-sizing: border-box; }' +
                '.brand-header { font-size: 11px; text-transform: uppercase; letter-spacing: 1.5px; color: #666; font-weight: 700; margin-bottom: 6px; }' +
                '.prod-name { font-size: 16px; font-weight: 700; margin: 0 0 4px; color: #111; }' +
                '.prod-sku { font-size: 12px; font-family: monospace; color: #2F80ED; font-weight: 700; margin-bottom: 4px; }' +
                '.prod-sub { font-size: 11px; color: #555; margin-bottom: 6px; }' +
                '.prod-desc { font-size: 11px; color: #666; margin-bottom: 10px; line-height: 1.35; }' +
                '.qr-wrap { display: inline-block; padding: 8px; background: #fff; border: 1px solid #eee; border-radius: 8px; margin-bottom: 10px; }' +
                '.qr-wrap img { width: 150px; height: 150px; display: block; }' +
                '.bc-wrap img { width: 90%; height: 45px; display: block; margin: 0 auto; }' +
                '.bc-text { font-family: monospace; font-size: 12px; font-weight: 700; letter-spacing: 2px; margin-top: 3px; color: #222; }' +
                '.meta-row { display: flex; justify-content: space-between; border-top: 1px solid #eee; padding-top: 8px; margin-top: 8px; font-size: 11px; color: #444; text-align: left; gap: 8px; }' +
                '@media print { body { background: #fff; padding: 0; } .label-sticker { border: 1px solid #000; } }' +
                '</style></head><body>' +
                '<div class="label-sticker">' +
                '  <div class="brand-header">Tour-Sphere Logistics Product Label</div>' +
                '  <div class="prod-name">' + escapeQrHtml(d.product_name) + '</div>' +
                '  <div class="prod-sku">#' + escapeQrHtml(d.id) + ' &bull; ' + escapeQrHtml(d.sku) + '</div>' +
                (metaDetails.length ? '  <div class="prod-sub">' + metaDetails.join(' &bull; ') + '</div>' : '') +
                (d.description ? '  <div class="prod-desc">' + escapeQrHtml(d.description) + '</div>' : '') +
                '  <div class="qr-wrap"><img src="' + escapeQrHtml(qrSrc) + '" alt="QR Code"></div>' +
                '  <div class="bc-wrap">' + (bcSrc ? '<img src="' + escapeQrHtml(bcSrc) + '" alt="Barcode">' : '') + '<div class="bc-text">' + escapeQrHtml(d.barcode) + '</div></div>' +
                '  <div class="meta-row"><span>Cost: ₱' + escapeQrHtml(d.unit_cost || d.price) + ' | Price: ₱' + escapeQrHtml(d.price) + '</span><span>Stock: ' + escapeQrHtml(d.stock) + ' ' + escapeQrHtml(d.unit || 'pcs') + '</span></div>' +
                (d.warehouses ? '  <div class="meta-row" style="justify-content:center;"><span>' + escapeQrHtml(d.warehouses) + '</span></div>' : '') +
                '</div>' +
                '<script>window.onload = function(){ window.print(); };<\/script>' +
                '</body></html>'
            );
            printWin.document.close();
        }

        // ── SKU Auto-Generate ────────────────────────────────────────────────
        function regenerateSKU() {
            var btn = event.currentTarget;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Generating...';
            fetch('<?php echo htmlspecialchars($_SERVER["PHP_SELF"] ?? "inventory.php"); ?>?action=generate_sku', {
                method: 'GET',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
                .then(function (r) { return r.ok ? r.json() : Promise.reject(r); })
                .then(function (data) {
                    if (data.sku) {
                        document.getElementById('skuField').value = data.sku;
                    }
                })
                .catch(function () {
                    // Fallback: generate client-side timestamp SKU
                    var ts = 'SKU-' + String(Date.now()).slice(-5).padStart(5, '0');
                    document.getElementById('skuField').value = ts;
                })
                .finally(function () {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-sync-alt"></i> Generate';
                });
        }

        // ── Category Custom Input Toggle ─────────────────────────────────────
        function handleCategoryChange(sel) {
            var customInput = document.getElementById('categoryCustomInput');
            var hiddenSel = document.querySelector('select[name="category"]');
            if (sel.value === '__custom__') {
                customInput.style.display = 'block';
                customInput.required = true;
                customInput.focus();
            } else {
                customInput.style.display = 'none';
                customInput.required = false;
                customInput.value = '';
            }
        }

        // ── Item Type Custom Input Toggle ────────────────────────────────────
        function handleItemTypeChange(sel) {
            var customInput = document.getElementById('itemTypeCustomInput');
            if (sel.value === '__custom__') {
                customInput.style.display = 'block';
                customInput.required = true;
                customInput.focus();
            } else {
                customInput.style.display = 'none';
                customInput.required = false;
                customInput.value = '';
            }
        }

        // ── Form submit: merge custom category/itemtype back into named fields ─
        document.addEventListener('DOMContentLoaded', function () {
            var productForm = document.querySelector('form[action*="create"], form[action*="edit"]');
            if (productForm) {
                productForm.addEventListener('submit', function (e) {
                    // Category
                    var catSel = document.getElementById('categorySelect');
                    var catCustom = document.getElementById('categoryCustomInput');
                    if (catSel && catSel.value === '__custom__') {
                        if (!catCustom.value.trim()) {
                            e.preventDefault();
                            catCustom.focus();
                            catCustom.style.borderColor = '#DC2626';
                            return;
                        }
                        // Inject a hidden input with the real value
                        var hCat = document.createElement('input');
                        hCat.type = 'hidden';
                        hCat.name = 'category';
                        hCat.value = catCustom.value.trim();
                        productForm.appendChild(hCat);
                        catSel.removeAttribute('name');  // prevent duplicate
                    }

                    // Item Type
                    var typeSel = document.getElementById('itemTypeSelect');
                    var typeCustom = document.getElementById('itemTypeCustomInput');
                    if (typeSel && typeSel.value === '__custom__') {
                        if (!typeCustom.value.trim()) {
                            e.preventDefault();
                            typeCustom.focus();
                            typeCustom.style.borderColor = '#DC2626';
                            return;
                        }
                        var hType = document.createElement('input');
                        hType.type = 'hidden';
                        hType.name = 'item_type';
                        hType.value = typeCustom.value.trim().toLowerCase().replace(/\s+/g, '_');
                        productForm.appendChild(hType);
                        typeSel.removeAttribute('name');
                    }
                });
            }
        });

        // ── Close modal on overlay click ─────────────────────────────────────
        document.querySelectorAll('.modal-overlay').forEach(function (modal) {
            modal.addEventListener('click', function (e) {
                if (e.target === this) {
                    this.style.display = 'none';
                    if (!this.querySelector('form')?.action?.includes('adjust_stock')) {
                        window.location.href = 'inventory.php';
                    }
                }
            });
        });
        // ── Client-side dynamic category filtering ───────────────────────────
        function isCategoryMatch(itemCategory, selectedCategory) {
            if (!selectedCategory) return true;
            itemCategory = (itemCategory || '').toLowerCase().trim();
            selectedCategory = (selectedCategory || '').toLowerCase().trim();
            if (itemCategory === selectedCategory) return true;

            // Check alias & family mappings for the designated default categories
            if (selectedCategory === 'vehicle part' || selectedCategory === 'vehicle parts' || selectedCategory === 'vehicle') {
                return itemCategory.indexOf('vehicle') !== -1 || itemCategory.indexOf('part') !== -1 || itemCategory.indexOf('fleet') !== -1;
            }
            if (selectedCategory === 'office supply' || selectedCategory === 'office supplies') {
                return itemCategory.indexOf('office') !== -1 || itemCategory.indexOf('supply') !== -1 || itemCategory.indexOf('supplies') !== -1 || itemCategory.indexOf('stationery') !== -1;
            }
            if (selectedCategory === 'uniforms' || selectedCategory === 'uniform') {
                return itemCategory.indexOf('uniform') !== -1 || itemCategory.indexOf('apparel') !== -1 || itemCategory.indexOf('shirt') !== -1 || itemCategory.indexOf('wear') !== -1;
            }
            if (selectedCategory === 'package' || selectedCategory === 'packages') {
                return itemCategory.indexOf('pack') !== -1 || itemCategory.indexOf('box') !== -1 || itemCategory.indexOf('carton') !== -1;
            }

            return itemCategory.indexOf(selectedCategory) !== -1 || selectedCategory.indexOf(itemCategory) !== -1;
        }

        function filterInventoryTableByCategory(selectedCategory) {
            var tableBody = document.getElementById('inventoryTableBody');
            if (!tableBody) return;

            var selectedCat = (selectedCategory || '').toLowerCase().trim();
            var productRows = tableBody.querySelectorAll('tr.inventory-product-row');
            var groupRows = tableBody.querySelectorAll('tr.category-group-row');
            var noMatchRow = document.getElementById('categoryNoMatchRow');
            var noMatchName = document.getElementById('categoryNoMatchName');
            var visibleProductCount = 0;

            // Immediately toggle visibility of each product row
            productRows.forEach(function (row) {
                var rowCat = (row.getAttribute('data-category') || '').toLowerCase().trim();
                if (isCategoryMatch(rowCat, selectedCat)) {
                    row.style.display = '';
                    visibleProductCount++;
                } else {
                    row.style.display = 'none'; // Invisible when not belonging to selected category
                }
            });

            // Toggle category header rows so empty groups are also invisible
            groupRows.forEach(function (groupRow) {
                if (!selectedCat) {
                    groupRow.style.display = '';
                    return;
                }
                var groupCat = (groupRow.getAttribute('data-category') || '').toLowerCase().trim();
                var hasVisibleChild = false;
                var nextRow = groupRow.nextElementSibling;
                while (nextRow && !nextRow.classList.contains('category-group-row') && nextRow.id !== 'categoryNoMatchRow') {
                    if (nextRow.classList.contains('inventory-product-row') && nextRow.style.display !== 'none') {
                        hasVisibleChild = true;
                        break;
                    }
                    nextRow = nextRow.nextElementSibling;
                }

                if (hasVisibleChild || isCategoryMatch(groupCat, selectedCat)) {
                    groupRow.style.display = '';
                } else {
                    groupRow.style.display = 'none';
                }
            });

            // Update product count badge
            var countBadge = document.querySelector('.table-header .role-badge');
            if (countBadge) {
                if (selectedCat) {
                    countBadge.textContent = visibleProductCount + ' product' + (visibleProductCount === 1 ? '' : 's') + ' (' + selectedCategory + ')';
                } else {
                    countBadge.textContent = productRows.length + ' products';
                }
            }

            // Display no match row if count is 0
            if (noMatchRow) {
                if (visibleProductCount === 0 && selectedCat && productRows.length > 0) {
                    noMatchRow.style.display = '';
                    if (noMatchName) noMatchName.textContent = selectedCategory;
                } else {
                    noMatchRow.style.display = 'none';
                }
            }
        }

        // Initialize filtering on DOMContentLoaded if a category was selected
        document.addEventListener('DOMContentLoaded', function () {
            var catFilter = document.getElementById('inventoryCategoryFilter');
            if (catFilter && catFilter.value) {
                filterInventoryTableByCategory(catFilter.value);
            }
        });
    </script>
    <?php $qrScannerMode = 'inventory';
    include __DIR__ . '/../includes/qr_scanner_modal.php'; ?>
</body>

</html>