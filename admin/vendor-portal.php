<?php
// admin/vendor-portal.php
// Dedicated Portal for Vendor / Supplier Users to view company supply needs organized by category and submit competitive quotes.

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';

requireAuth(['supplier']);

$currentUserId = (int)($_SESSION['user_id'] ?? 1);
$currentUserRole = strtolower(trim($_SESSION['role'] ?? ''));
$currentUserName = $_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Vendor User');
$theme = getTheme();

// If accessed directly via URL, redirect supplier to their unified dashboard
if (basename($_SERVER['PHP_SELF'] ?? '') === 'vendor-portal.php') {
    $qs = !empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';
    header('Location: dashboard.php' . $qs);
    exit();
}

// ── Ensure schema for vendor supply quotes ──────────────────────────────────
try {
    $driverName = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $isPg = ($driverName === 'pgsql');
    
    if ($isPg) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS vendor_supply_quotes (
            id BIGSERIAL PRIMARY KEY,
            product_id BIGINT NULL,
            requisition_id BIGINT NULL,
            supplier_id BIGINT NULL,
            vendor_name VARCHAR(255) NOT NULL,
            vendor_email VARCHAR(255) NULL,
            vendor_phone VARCHAR(100) NULL,
            category VARCHAR(100) NOT NULL,
            item_name VARCHAR(255) NOT NULL,
            quoted_price NUMERIC(15, 2) NOT NULL DEFAULT 0.00,
            available_qty INTEGER NOT NULL DEFAULT 1,
            lead_time_days INTEGER NOT NULL DEFAULT 3,
            brand_or_specs VARCHAR(255) NULL,
            payment_terms VARCHAR(255) NULL,
            notes TEXT NULL,
            status VARCHAR(50) DEFAULT 'submitted',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS vendor_supply_quotes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NULL,
            requisition_id INT NULL,
            supplier_id INT NULL,
            vendor_name VARCHAR(255) NOT NULL,
            vendor_email VARCHAR(255) NULL,
            vendor_phone VARCHAR(100) NULL,
            category VARCHAR(100) NOT NULL,
            item_name VARCHAR(255) NOT NULL,
            quoted_price NUMERIC(15, 2) NOT NULL DEFAULT 0.00,
            available_qty INTEGER NOT NULL DEFAULT 1,
            lead_time_days INTEGER NOT NULL DEFAULT 3,
            brand_or_specs VARCHAR(255) NULL,
            payment_terms VARCHAR(255) NULL,
            notes TEXT NULL,
            status VARCHAR(50) DEFAULT 'submitted',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )");
    }
} catch (Throwable $t) {
    // Schema creation non-fatal
}

// ── Detect Supplier details for this user if role is supplier ───────────────
$currentSupplier = null;
try {
    if (!empty($_SESSION['email'])) {
        $supStmt = $pdo->prepare("SELECT * FROM suppliers WHERE email = ? LIMIT 1");
        $supStmt->execute([$_SESSION['email']]);
        $currentSupplier = $supStmt->fetch(PDO::FETCH_ASSOC);
    }
    if (!$currentSupplier && $currentUserRole === 'supplier') {
        $supStmt = $pdo->prepare("SELECT * FROM suppliers WHERE created_by = ? OR LOWER(company_name) LIKE ? LIMIT 1");
        $supStmt->execute([$currentUserId, '%' . strtolower($currentUserName) . '%']);
        $currentSupplier = $supStmt->fetch(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {}

// Fetch active suppliers list for vendor switcher / dropdown
$suppliersList = [];
try {
    $driverPg = in_array(strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)), ['pgsql', 'postgres', 'postgresql'], true);
    $notArchSql = $driverPg ? 'is_archived = FALSE' : 'is_archived = 0';
    $sStmt = $pdo->query("SELECT id, supplier_code, company_name, email, phone, rating FROM suppliers WHERE {$notArchSql} AND status = 'active' ORDER BY company_name ASC");
    $suppliersList = $sStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

// ── Handle Action: Submit Vendor Quote ───────────────────────────────────────
$action = $_GET['action'] ?? '';
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'submit_quote') {
    $itemName = trim($_POST['item_name'] ?? '');
    $category = strtolower(trim($_POST['category'] ?? 'vehicle part'));
    $tenderId = !empty($_POST['tender_id']) ? (int)$_POST['tender_id'] : null;
    $productId = !empty($_POST['product_id']) ? (int)$_POST['product_id'] : null;
    $requisitionId = !empty($_POST['requisition_id']) ? (int)$_POST['requisition_id'] : null;
    $supplierId = !empty($_POST['supplier_id']) ? (int)$_POST['supplier_id'] : ($currentSupplier['id'] ?? null);
    $vendorName = trim($_POST['vendor_name'] ?? ($currentSupplier['company_name'] ?? $currentUserName));
    $vendorEmail = trim($_POST['vendor_email'] ?? ($currentSupplier['email'] ?? ($_SESSION['email'] ?? '')));
    $vendorPhone = trim($_POST['vendor_phone'] ?? ($currentSupplier['phone'] ?? ''));
    $quotedPrice = (float)($_POST['quoted_price'] ?? 0);
    $availableQty = max(1, (int)($_POST['available_qty'] ?? 1));
    $leadTimeDays = max(1, (int)($_POST['lead_time_days'] ?? 3));
    $brandOrSpecs = trim($_POST['brand_or_specs'] ?? '');
    $paymentTerms = trim($_POST['payment_terms'] ?? '30 Days Net');
    $notes = trim($_POST['notes'] ?? '');

    try {
        if ($itemName === '') {
            throw new RuntimeException('Item name is required for your supply quotation.');
        }
        if ($quotedPrice <= 0) {
            throw new RuntimeException('Please enter a valid quoted price greater than 0.');
        }
        if ($vendorName === '') {
            throw new RuntimeException('Please enter your vendor or company name.');
        }

        // Ensure tender exists in bidding_tenders so it connects seamlessly to bidding.php
        if (!$tenderId) {
            $tCode = 'TND-SUP-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));
            $tStmt = $pdo->prepare("INSERT INTO bidding_tenders (
                tender_code, title, category, quantity_needed, unit_measure,
                tender_type, transport_mode, origin, destination, cargo_type,
                estimated_volume, target_rate, urgency, status, service_level_req, created_by
            ) VALUES (?, ?, ?, ?, 'units', 'spot_auction', 'road', 'Certified Vendor Hub', 'Central Logistics Distribution Hub', ?, ?, ?, 'normal', 'open', ?, ?)");
            $tStmt->execute([
                $tCode, $itemName, $category, $availableQty, $category,
                $availableQty . ' units', $quotedPrice, $brandOrSpecs ?: 'Supply solicitation from Vendor Portal', 1
            ]);
            $tenderId = (int)$pdo->lastInsertId();
        }

        // Calculate scores for bidding evaluation matrix in bidding.php
        $benchRate = $quotedPrice;
        if ($tenderId > 0) {
            $tCheck = $pdo->prepare("SELECT target_rate FROM bidding_tenders WHERE id = ?");
            $tCheck->execute([$tenderId]);
            $benchRate = (float)($tCheck->fetchColumn() ?: $quotedPrice);
        }

        $costScore = ($quotedPrice > 0 && $benchRate > 0) ? min(100.0, round(($benchRate / $quotedPrice) * 100, 2)) : 85.0;
        $carrierScore = (float)($currentSupplier['rating'] ?? 88.0);
        $compositeScore = round(($costScore * 0.6) + ($carrierScore * 0.4), 2);
        $bidNotes = "Vendor Bid: " . ($brandOrSpecs ? "Specs: $brandOrSpecs. " : "") . ($paymentTerms ? "Terms: $paymentTerms. " : "") . $notes;

        // INSERT DIRECTLY INTO bidding_bids -> Immediately appears in bidding.php!
        $bidStmt = $pdo->prepare("INSERT INTO bidding_bids (
            tender_id, carrier_id, carrier_name, bid_amount, currency,
            transit_time_days, carrier_score, cost_score, composite_score,
            service_level, notes, status, quoted_qty, supplier_email, payment_terms
        ) VALUES (?, ?, ?, ?, 'PHP', ?, ?, ?, ?, ?, ?, 'submitted', ?, ?, ?)");
        $bidStmt->execute([
            $tenderId, $supplierId, $vendorName, $quotedPrice,
            $leadTimeDays, $carrierScore, $costScore, $compositeScore,
            $brandOrSpecs, $bidNotes, $availableQty, $vendorEmail, $paymentTerms
        ]);

        // Also record in vendor_supply_quotes for the vendor's tracking
        $ins = $pdo->prepare("INSERT INTO vendor_supply_quotes 
            (product_id, requisition_id, supplier_id, vendor_name, vendor_email, vendor_phone, category, item_name, quoted_price, available_qty, lead_time_days, brand_or_specs, payment_terms, notes, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'submitted')");
        $ins->execute([
            $productId, $requisitionId, $supplierId, $vendorName, $vendorEmail, $vendorPhone,
            $category, $itemName, $quotedPrice, $availableQty, $leadTimeDays, $brandOrSpecs, $paymentTerms, $notes
        ]);

        logAudit($currentUserId, 'submit_vendor_bid', 'bidding', "Vendor '$vendorName' bid ₱" . number_format($quotedPrice, 2) . " for needed supply '$itemName' (Tender #$tenderId)");
        createNotification(
            $pdo,
            "New Supplier Bid: {$itemName}",
            "{$vendorName} submitted a bid of PHP " . number_format($quotedPrice, 2) . " for {$itemName} (Tender #{$tenderId}).",
            'supplier_bid',
            'success',
            'bidding.php',
            null,
            'procurement_officer',
            null,
            true
        );
        $_SESSION['success'] = "🎉 Your bid of <strong>₱" . number_format($quotedPrice, 2) . "</strong> for <strong>" . htmlspecialchars($itemName) . "</strong> was submitted successfully! It is now actively visible in Freight Bidding (bidding.php).";
        header('Location: dashboard.php#my-quotes');
        exit();
    } catch (Throwable $e) {
        $error = "Error submitting bid: " . $e->getMessage();
    }
}

// ── Handle Action: Upload Supplier Invoice & Delivery Receipt for 3-Way Match ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'upload_po_docs') {
    $poId = (int)($_POST['po_id'] ?? 0);
    $invoiceRef = trim((string)($_POST['vendor_invoice_ref'] ?? ''));
    $drRef = trim((string)($_POST['delivery_receipt_ref'] ?? ''));
    $matchNotes = trim((string)($_POST['supplier_notes'] ?? ''));

    try {
        if ($poId <= 0) {
            throw new RuntimeException('Invalid Purchase Order selected.');
        }
        if ($invoiceRef === '' && $drRef === '') {
            throw new RuntimeException('Please provide at least a Vendor Invoice Reference or Delivery Receipt Reference.');
        }

        $poStmt = $pdo->prepare("SELECT id, po_number, supplier_id FROM purchase_orders WHERE id = ? LIMIT 1");
        $poStmt->execute([$poId]);
        $poRec = $poStmt->fetch(PDO::FETCH_ASSOC);
        if (!$poRec) {
            throw new RuntimeException('Purchase Order not found.');
        }
        if ($currentSupplier && !empty($poRec['supplier_id']) && (int)$poRec['supplier_id'] !== (int)$currentSupplier['id']) {
            throw new RuntimeException('Access denied: this Purchase Order belongs to another supplier.');
        }

        $uploadDir = dirname(__DIR__) . '/uploads/documents';
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0775, true);
        }

        $saveDocFile = static function (string $fieldName, string $prefix) use ($uploadDir): ?string {
            if (empty($_FILES[$fieldName]['name']) || ($_FILES[$fieldName]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                return null;
            }
            $ext = strtolower(pathinfo((string)$_FILES[$fieldName]['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], true)) {
                throw new RuntimeException('Allowed file formats: PDF, PNG, JPG, WEBP.');
            }
            if ((int)($_FILES[$fieldName]['size'] ?? 0) > 8 * 1024 * 1024) {
                throw new RuntimeException('File size exceeds 8MB limit.');
            }
            $fname = $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
            $dest = $uploadDir . '/' . $fname;
            if (!move_uploaded_file($_FILES[$fieldName]['tmp_name'], $dest)) {
                throw new RuntimeException('Failed to save uploaded document.');
            }
            return 'uploads/documents/' . $fname;
        };

        $invPath = $saveDocFile('invoice_file', 'inv_po' . $poId);
        $drPath = $saveDocFile('dr_file', 'dr_po' . $poId);

        $updateFields = ["updated_at = CURRENT_TIMESTAMP", "supplier_submitted_at = CURRENT_TIMESTAMP"];
        $updateParams = [];
        if ($invoiceRef !== '') {
            $updateFields[] = "vendor_invoice_ref = ?";
            $updateParams[] = $invoiceRef;
        }
        if ($drRef !== '') {
            $updateFields[] = "delivery_receipt_ref = ?";
            $updateParams[] = $drRef;
        }
        if ($invPath !== null) {
            $updateFields[] = "supplier_invoice_file = ?";
            $updateParams[] = $invPath;
        }
        if ($drPath !== null) {
            $updateFields[] = "supplier_dr_file = ?";
            $updateParams[] = $drPath;
        }
        if ($matchNotes !== '') {
            $updateFields[] = "three_way_matching_notes = ?";
            $updateParams[] = $matchNotes;
        }
        $updateParams[] = $poId;

        $pdo->prepare("UPDATE purchase_orders SET " . implode(', ', $updateFields) . " WHERE id = ?")->execute($updateParams);

        // Also register uploaded files in documents table for DTRS visibility
        if ($invPath !== null) {
            $docNum = 'INV-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));
            $pdo->prepare("INSERT INTO documents (document_number, document_type, title, description, file_path, file_url, related_module, reference_type, related_id, status, verification_status, is_archived, created_by, uploaded_by) VALUES (?, 'invoice', ?, ?, ?, ?, 'purchase_orders', 'purchase_orders', ?, 'pending', 'pending', FALSE, ?, ?)")
                ->execute([$docNum, "Supplier Invoice {$invoiceRef} ({$poRec['po_number']})", $matchNotes ?: 'Uploaded via Supplier Portal for 3-way matching', $invPath, '/' . $invPath, $poId, $currentUserId, $currentUserId]);
        }
        if ($drPath !== null) {
            $docNum = 'DR-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));
            $pdo->prepare("INSERT INTO documents (document_number, document_type, title, description, file_path, file_url, related_module, reference_type, related_id, status, verification_status, is_archived, created_by, uploaded_by) VALUES (?, 'packing_list', ?, ?, ?, ?, 'purchase_orders', 'purchase_orders', ?, 'pending', 'pending', FALSE, ?, ?)")
                ->execute([$docNum, "Delivery Receipt {$drRef} ({$poRec['po_number']})", $matchNotes ?: 'Uploaded via Supplier Portal for 3-way matching', $drPath, '/' . $drPath, $poId, $currentUserId, $currentUserId]);
        }

        logAudit($currentUserId, 'supplier_upload_3way_docs', 'purchase_orders', "Supplier uploaded 3-way match docs for {$poRec['po_number']} (Invoice: {$invoiceRef}, DR: {$drRef})");
        createNotification(
            $pdo,
            "3-Way Match Docs Uploaded: {$poRec['po_number']}",
            "Supplier submitted Invoice ({$invoiceRef}) / DR ({$drRef}) for {$poRec['po_number']}. Ready for procurement verification.",
            'three_way_match',
            'info',
            'purchase-orders.php?action=view&id=' . $poId,
            null,
            'procurement_officer',
            null,
            true
        );

        $_SESSION['success'] = "Documents & references submitted for <strong>" . htmlspecialchars((string)$poRec['po_number']) . "</strong>! Procurement has been notified for 3-way matching.";
        header('Location: dashboard.php#my-pos');
        exit();
    } catch (Throwable $e) {
        $error = "Error submitting PO documents: " . $e->getMessage();
    }
}

// ── Handle Action: Update Shipment Status & Tracking Number ──────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'update_shipment') {
    $shipmentDbId = (int)($_POST['shipment_db_id'] ?? 0);
    $trackingNumber = trim((string)($_POST['tracking_number'] ?? ''));
    $newStatus = trim((string)($_POST['shipment_status'] ?? 'in_transit'));
    $shipNotes = trim((string)($_POST['shipment_notes'] ?? ''));

    try {
        if (!in_array($newStatus, ['pending', 'in_transit', 'delayed', 'delivered'], true)) {
            throw new RuntimeException('Invalid shipment status selected.');
        }
        $shStmt = $pdo->prepare("SELECT s.id, s.shipment_id, s.po_id, po.supplier_id FROM shipments s LEFT JOIN purchase_orders po ON po.id = s.po_id WHERE s.id = ? LIMIT 1");
        $shStmt->execute([$shipmentDbId]);
        $shRec = $shStmt->fetch(PDO::FETCH_ASSOC);
        if (!$shRec) {
            throw new RuntimeException('Shipment not found.');
        }
        if ($currentSupplier && !empty($shRec['supplier_id']) && (int)$shRec['supplier_id'] !== (int)$currentSupplier['id']) {
            throw new RuntimeException('Access denied: this shipment belongs to another supplier.');
        }

        $actualArrivalSql = $newStatus === 'delivered' ? ', actual_arrival = COALESCE(actual_arrival, CURRENT_TIMESTAMP)' : '';
        $pdo->prepare("
            UPDATE shipments
            SET tracking_number = COALESCE(NULLIF(?, ''), tracking_number),
                status = ?,
                notes = CASE WHEN ? <> '' THEN ? ELSE notes END,
                last_supplier_update_at = CURRENT_TIMESTAMP,
                updated_by_supplier_id = ?,
                updated_at = CURRENT_TIMESTAMP
                {$actualArrivalSql}
            WHERE id = ?
        ")->execute([$trackingNumber, $newStatus, $shipNotes, $shipNotes, $currentSupplier['id'] ?? null, $shipmentDbId]);

        logAudit($currentUserId, 'supplier_update_shipment', 'shipments', "Supplier updated {$shRec['shipment_id']} status to {$newStatus} (Tracking: {$trackingNumber})");
        createNotification(
            $pdo,
            "Shipment Updated: {$shRec['shipment_id']}",
            "Supplier updated shipment {$shRec['shipment_id']} to " . strtoupper(str_replace('_', ' ', $newStatus)) . ($trackingNumber ? " (Tracking: {$trackingNumber})" : '') . ".",
            'shipment_update',
            $newStatus === 'delayed' ? 'warning' : 'info',
            'shipments.php?action=view&id=' . $shipmentDbId,
            null,
            'admin',
            null,
            false
        );

        $_SESSION['success'] = "Shipment <strong>" . htmlspecialchars((string)$shRec['shipment_id']) . "</strong> updated to <strong>" . htmlspecialchars(ucfirst(str_replace('_', ' ', $newStatus))) . "</strong>.";
        header('Location: dashboard.php#my-shipments');
        exit();
    } catch (Throwable $e) {
        $error = "Error updating shipment: " . $e->getMessage();
    }
}

// Fetch Supplier's Awarded Purchase Orders & Linked Shipments
$supplierPos = [];
$supplierShipments = [];
try {
    $driverPg = in_array(strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)), ['pgsql', 'postgres', 'postgresql'], true);
    $notArchSql = $driverPg ? 'is_archived = FALSE' : 'is_archived = 0';
    if ($currentSupplier && !empty($currentSupplier['id'])) {
        $poListStmt = $pdo->prepare("SELECT po.*, s.company_name AS supplier_name FROM purchase_orders po LEFT JOIN suppliers s ON s.id = po.supplier_id WHERE po.{$notArchSql} AND po.supplier_id = ? ORDER BY po.id DESC LIMIT 20");
        $poListStmt->execute([(int)$currentSupplier['id']]);
        $supplierPos = $poListStmt->fetchAll(PDO::FETCH_ASSOC);

        $shListStmt = $pdo->prepare("SELECT sh.*, po.po_number FROM shipments sh LEFT JOIN purchase_orders po ON po.id = sh.po_id WHERE sh.{$notArchSql} AND (po.supplier_id = ? OR LOWER(COALESCE(sh.carrier, '')) = LOWER(?)) ORDER BY sh.id DESC LIMIT 20");
        $shListStmt->execute([(int)$currentSupplier['id'], (string)$currentSupplier['company_name']]);
        $supplierShipments = $shListStmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        // Fallback for supplier accounts not yet mapped by email to a specific suppliers row
        $supplierPos = $pdo->query("SELECT po.*, s.company_name AS supplier_name FROM purchase_orders po LEFT JOIN suppliers s ON s.id = po.supplier_id WHERE po.{$notArchSql} AND po.status IN ('approved', 'shipped', 'received', 'completed') ORDER BY po.id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
        $supplierShipments = $pdo->query("SELECT sh.*, po.po_number FROM shipments sh LEFT JOIN purchase_orders po ON po.id = sh.po_id WHERE sh.{$notArchSql} ORDER BY sh.id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {}

// ── Defined Core Categories ──────────────────────────────────────────────────
$targetCategories = [
    'vehicle part' => [
        'title' => 'Vehicle Part',
        'icon' => 'fa-bus',
        'color' => '#2563EB',
        'bg' => '#EFF6FF',
        'border' => '#BFDBFE',
        'desc' => 'Fleet maintenance spares, OEM brake components, 24V alternators, engine oil, tires, and transport consumables.'
    ],
    'office supply' => [
        'title' => 'Office Supply',
        'icon' => 'fa-paperclip',
        'color' => '#059669',
        'bg' => '#ECFDF5',
        'border' => '#A7F3D0',
        'desc' => 'Thermal waybill paper rolls, dispatch printer toners, heavy duty laminators, stationery, and office administrative items.'
    ],
    'uniforms' => [
        'title' => 'Uniforms',
        'icon' => 'fa-tshirt',
        'color' => '#7C3AED',
        'bg' => '#F5F3FF',
        'border' => '#DDD6FE',
        'desc' => 'Tour guide quick-dry polo shirts, fleet driver high-visibility safety vests, guest rain ponchos, and staff caps.'
    ],
    'package' => [
        'title' => 'Package',
        'icon' => 'fa-box-open',
        'color' => '#D97706',
        'bg' => '#FFFBEB',
        'border' => '#FDE68A',
        'desc' => 'Corrugated shipping boxes, tamper-evident tape, courier bubble mailers, protective wraps, and strapping bands.'
    ],
];

// ── Query Needed Supplies From Company Database ─────────────────────────────
// 1. Fetch products needing replenishment or active in inventory
$dbProducts = [];
try {
    $pStmt = $pdo->query("SELECT p.id, p.sku, p.product_name, p.category, p.description, p.brand, p.unit_price, 
                                 p.unit_measure, p.current_stock, p.reorder_point, p.reorder_quantity, p.status,
                                 COALESCE(w.name, 'Main Distribution Center') as warehouse_name
                          FROM products p
                          LEFT JOIN warehouse_inventory wi ON wi.product_id = p.id
                          LEFT JOIN warehouses w ON w.id = wi.warehouse_id
                          WHERE p.is_archived = 0 AND p.status = 'active'
                          ORDER BY p.current_stock ASC, p.id DESC");
    $dbProducts = $pStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

// 2. Fetch Open Purchase Requisitions
$openRequisitions = [];
try {
    $rStmt = $pdo->query("SELECT pr.id, pr.pr_number, pr.title, pr.department, pr.required_date, pr.priority, pr.estimated_total,
                                 pri.quantity, pri.unit_price, p.product_name, p.sku, p.category
                          FROM purchase_requisitions pr
                          JOIN requisition_items pri ON pri.requisition_id = pr.id
                          JOIN products p ON p.id = pri.product_id
                          WHERE pr.is_archived = 0 AND pr.status IN ('pending_review', 'approved')
                          ORDER BY pr.id DESC");
    $openRequisitions = $rStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

// ── Structure Needed Supplies Grouped by Target Category ────────────────────
$neededSuppliesByCategory = [
    'vehicle part' => [],
    'office supply' => [],
    'uniforms' => [],
    'package' => []
];

// 1. Fetch Admin-Posted Supply Requirements directly from bidding_tenders (Step 2 of the workflow)
try {
    $tStmt = $pdo->query("SELECT id, tender_code, title, category, quantity_needed, unit_measure,
                                 target_rate, origin, destination, urgency, service_level_req, notes,
                                 deadline, created_at,
                                 (SELECT COUNT(*) FROM bidding_bids b WHERE b.tender_id = bidding_tenders.id) as bids_count
                          FROM bidding_tenders
                          WHERE status = 'open' AND is_archived = 0
                          ORDER BY id DESC");
    $openTenders = $tStmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($openTenders as $tender) {
        $rawCat = strtolower(trim($tender['category'] ?? ''));
        $matchedKey = null;
        if (strpos($rawCat, 'vehicle') !== false || strpos($rawCat, 'part') !== false || strpos($rawCat, 'fleet') !== false) {
            $matchedKey = 'vehicle part';
        } elseif (strpos($rawCat, 'office') !== false || strpos($rawCat, 'supply') !== false || strpos($rawCat, 'stationery') !== false) {
            $matchedKey = 'office supply';
        } elseif (strpos($rawCat, 'uniform') !== false || strpos($rawCat, 'apparel') !== false || strpos($rawCat, 'shirt') !== false) {
            $matchedKey = 'uniforms';
        } elseif (strpos($rawCat, 'package') !== false || strpos($rawCat, 'pack') !== false || strpos($rawCat, 'box') !== false) {
            $matchedKey = 'package';
        }
        if (!$matchedKey) $matchedKey = 'vehicle part';

        $neededSuppliesByCategory[$matchedKey][] = [
            'type' => 'admin_posted_tender',
            'tender_id' => $tender['id'],
            'product_id' => null,
            'requisition_id' => null,
            'title' => $tender['title'],
            'sku' => $tender['tender_code'],
            'category' => $matchedKey,
            'brand' => 'Admin Supply Posting (' . $tender['tender_code'] . ')',
            'description' => $tender['service_level_req'] ?: ($tender['notes'] ?: 'Company supply requirement posted by Administration for competitive vendor quoting.'),
            'needed_quantity' => max(1, (int)$tender['quantity_needed']),
            'current_stock' => 0,
            'unit_measure' => $tender['unit_measure'] ?: 'units',
            'benchmark_price' => (float)$tender['target_rate'] ?: 1500.00,
            'target_warehouse' => $tender['destination'] ?: 'Main Logistics Hub',
            'urgency' => ($tender['urgency'] === 'urgent') ? '⚡ Urgent Spot Need' : 'Standard Sourcing Need',
            'urgency_level' => ($tender['urgency'] === 'urgent') ? 'urgent' : 'normal',
            'bids_count' => (int)$tender['bids_count'],
        ];
    }
} catch (Throwable $e) {}

// Map inventory products into the 4 target categories
foreach ($dbProducts as $prod) {
    $rawCat = strtolower(trim($prod['category'] ?? ''));
    $matchedKey = null;

    if (strpos($rawCat, 'vehicle') !== false || strpos($rawCat, 'part') !== false || strpos($rawCat, 'fleet') !== false) {
        $matchedKey = 'vehicle part';
    } elseif (strpos($rawCat, 'office') !== false || strpos($rawCat, 'supply') !== false || strpos($rawCat, 'stationery') !== false) {
        $matchedKey = 'office supply';
    } elseif (strpos($rawCat, 'uniform') !== false || strpos($rawCat, 'apparel') !== false || strpos($rawCat, 'shirt') !== false) {
        $matchedKey = 'uniforms';
    } elseif (strpos($rawCat, 'package') !== false || strpos($rawCat, 'pack') !== false || strpos($rawCat, 'box') !== false) {
        $matchedKey = 'package';
    }

    if ($matchedKey) {
        $neededQty = max(10, (int)$prod['reorder_quantity'] ?: (max(1, (int)$prod['reorder_point'] * 2)));
        $isCritical = ((int)$prod['current_stock'] <= (int)$prod['reorder_point']);

        $neededSuppliesByCategory[$matchedKey][] = [
            'type' => 'inventory_replenishment',
            'product_id' => $prod['id'],
            'requisition_id' => null,
            'title' => $prod['product_name'],
            'sku' => $prod['sku'],
            'category' => $matchedKey,
            'brand' => $prod['brand'] ?: 'OEM Spec / Any Certified',
            'description' => $prod['description'] ?: 'High-durability commercial grade material complying with operations standards.',
            'needed_quantity' => $neededQty,
            'current_stock' => (int)$prod['current_stock'],
            'unit_measure' => $prod['unit_measure'] ?: 'units',
            'benchmark_price' => (float)$prod['unit_price'] ?: 1500.00,
            'target_warehouse' => $prod['warehouse_name'] ?? 'Main Logistics Warehouse',
            'urgency' => $isCritical ? 'Critical Stockout Risk' : 'Planned Replenishment',
            'urgency_level' => $isCritical ? 'urgent' : 'normal',
        ];
    }
}

// Map requisition items into target categories
foreach ($openRequisitions as $prItem) {
    $rawCat = strtolower(trim($prItem['category'] ?? ''));
    $matchedKey = null;

    if (strpos($rawCat, 'vehicle') !== false || strpos($rawCat, 'part') !== false) {
        $matchedKey = 'vehicle part';
    } elseif (strpos($rawCat, 'office') !== false || strpos($rawCat, 'supply') !== false) {
        $matchedKey = 'office supply';
    } elseif (strpos($rawCat, 'uniform') !== false || strpos($rawCat, 'apparel') !== false) {
        $matchedKey = 'uniforms';
    } elseif (strpos($rawCat, 'package') !== false || strpos($rawCat, 'pack') !== false) {
        $matchedKey = 'package';
    }

    if ($matchedKey) {
        $neededSuppliesByCategory[$matchedKey][] = [
            'type' => 'purchase_requisition',
            'product_id' => null,
            'requisition_id' => $prItem['id'],
            'title' => $prItem['product_name'] ?: $prItem['title'],
            'sku' => $prItem['sku'] ?: 'PR-' . $prItem['id'],
            'category' => $matchedKey,
            'brand' => 'Per PR #' . $prItem['pr_number'],
            'description' => "Procurement request for {$prItem['department']}. Delivery required by " . ($prItem['required_date'] ?: 'End of Month') . ".",
            'needed_quantity' => max(1, (int)$prItem['quantity']),
            'current_stock' => 0,
            'unit_measure' => 'units',
            'benchmark_price' => (float)$prItem['unit_price'] ?: 500.00,
            'target_warehouse' => 'Corporate Facility / ' . $prItem['department'],
            'urgency' => ucfirst($prItem['priority']) . ' Requisition',
            'urgency_level' => ($prItem['priority'] === 'urgent' || $prItem['priority'] === 'high') ? 'urgent' : 'normal',
        ];
    }
}

// ── Standard Default Sourcing Requirements (if category is empty) ───────────
$standardSeeds = [
    'vehicle part' => [
        [
            'title' => 'Commercial Tour Van Heavy Duty Ceramic Brake Pads & Rotors',
            'sku' => 'VP-BRK-201',
            'brand' => 'Brembo / Bosch / OEM Compatible',
            'description' => 'Front and rear ventilated ceramic friction brake pad sets for fleet passenger vans operating on mountain highways.',
            'needed_quantity' => 24,
            'current_stock' => 2,
            'unit_measure' => 'sets',
            'benchmark_price' => 4500.00,
            'target_warehouse' => 'Main Fleet Maintenance Depot',
            'urgency' => 'Urgent Replenishment',
            'urgency_level' => 'urgent',
        ],
        [
            'title' => 'Heavy Duty 24V 120A Tour Bus Alternator & Voltage Regulator',
            'sku' => 'VP-ALT-884',
            'brand' => 'Denso / Delco Remy / Certified OEM',
            'description' => 'Brushless high-output alternator with internal solid-state regulator for coach bus air-conditioning & electronics.',
            'needed_quantity' => 6,
            'current_stock' => 1,
            'unit_measure' => 'units',
            'benchmark_price' => 14800.00,
            'target_warehouse' => 'Main Fleet Maintenance Depot',
            'urgency' => 'Scheduled Sourcing',
            'urgency_level' => 'normal',
        ],
        [
            'title' => 'Fully Synthetic Commercial Fleet Engine Oil 15W-40 (200L Drum)',
            'sku' => 'VP-OIL-200L',
            'brand' => 'Shell Rimula / Mobil Delvac / Castrol',
            'description' => 'Heavy-duty diesel engine lubrication oil meeting API CK-4 / CJ-4 specifications for extended drain intervals.',
            'needed_quantity' => 4,
            'current_stock' => 0,
            'unit_measure' => 'drums',
            'benchmark_price' => 42000.00,
            'target_warehouse' => 'Main Distribution Center',
            'urgency' => 'Critical Stockout Risk',
            'urgency_level' => 'urgent',
        ],
    ],
    'office supply' => [
        [
            'title' => 'Direct Thermal Waybill Paper Rolls 100mm x 150mm (500 labels/roll)',
            'sku' => 'OS-THP-050',
            'brand' => 'Zebra / BarTender Compatible',
            'description' => 'Waterproof, oil-resistant direct thermal shipping barcode label rolls for warehouse packing lines and TMS dispatch.',
            'needed_quantity' => 180,
            'current_stock' => 15,
            'unit_measure' => 'rolls',
            'benchmark_price' => 280.00,
            'target_warehouse' => 'Central Logistics Hub',
            'urgency' => 'High Priority Replenishment',
            'urgency_level' => 'urgent',
        ],
        [
            'title' => 'High-Speed Commercial Office Document Laminator & Heavy Duty Pouches',
            'sku' => 'OS-LAM-012',
            'brand' => 'Fellowes / GBC / Royal Sovereign',
            'description' => 'Thermal pouch laminating machine up to A3 size with 250mic capacity for tour guest itineraries and guide ID badging.',
            'needed_quantity' => 8,
            'current_stock' => 2,
            'unit_measure' => 'units',
            'benchmark_price' => 3800.00,
            'target_warehouse' => 'Corporate Head Office',
            'urgency' => 'Planned Sourcing',
            'urgency_level' => 'normal',
        ],
        [
            'title' => 'Multi-Purpose Laser Copy Paper 80GSM Short & A4 Size (500 Sheets/Ream)',
            'sku' => 'OS-PPR-A4',
            'brand' => 'PaperOne / Double A',
            'description' => 'Premium high-whiteness laser copy reams for billing invoices, contracts, receipts, and customs manifests.',
            'needed_quantity' => 120,
            'current_stock' => 20,
            'unit_measure' => 'reams',
            'benchmark_price' => 240.00,
            'target_warehouse' => 'Administration Warehouse',
            'urgency' => 'Standard Monthly Supply',
            'urgency_level' => 'normal',
        ],
    ],
    'uniforms' => [
        [
            'title' => 'Tour Operations Quick-Dry Moisture Wicking Embroidered Polo Shirts',
            'sku' => 'UN-TSH-030',
            'brand' => 'Corporate Stitch / Dri-Fit Spec',
            'description' => 'Breathable UV-protective corporate polo shirts with embroidered logo. Sizes: S (15), M (35), L (35), XL (15).',
            'needed_quantity' => 100,
            'current_stock' => 12,
            'unit_measure' => 'pcs',
            'benchmark_price' => 650.00,
            'target_warehouse' => 'Central Distribution Hub',
            'urgency' => 'Urgent Replenishment',
            'urgency_level' => 'urgent',
        ],
        [
            'title' => 'Reflective High-Visibility Fleet Marshalling & Safety Vests',
            'sku' => 'UN-VES-014',
            'brand' => '3M Scotchlite Certified',
            'description' => 'Fluorescent neon yellow-green safety vests with 360-degree reflective bands and zipper pocket for ground handlers.',
            'needed_quantity' => 60,
            'current_stock' => 8,
            'unit_measure' => 'pcs',
            'benchmark_price' => 380.00,
            'target_warehouse' => 'Main Fleet Maintenance Depot',
            'urgency' => 'Safety Regulatory Requirement',
            'urgency_level' => 'urgent',
        ],
        [
            'title' => 'Weatherproof Field Windbreaker Jackets with Detachable Hood',
            'sku' => 'UN-WND-022',
            'brand' => 'NorthLine / Outdoor Pro',
            'description' => 'Waterproof ripstop nylon shell windbreaker with breathable mesh lining for outdoor field excursion coordinators.',
            'needed_quantity' => 45,
            'current_stock' => 5,
            'unit_measure' => 'pcs',
            'benchmark_price' => 1250.00,
            'target_warehouse' => 'Central Distribution Hub',
            'urgency' => 'Seasonal Procurement',
            'urgency_level' => 'normal',
        ],
    ],
    'package' => [
        [
            'title' => 'Heavy Duty 5-Ply Corrugated Shipping Cartons (450mm x 350mm x 300mm)',
            'sku' => 'PK-CRG-025',
            'brand' => 'EcoBox / MasterPack',
            'description' => 'Double-wall Kraft corrugated export cartons tested to 200lb crush resistance for inter-island tour merchandise transport.',
            'needed_quantity' => 600,
            'current_stock' => 50,
            'unit_measure' => 'pcs',
            'benchmark_price' => 125.00,
            'target_warehouse' => 'Central Logistics Hub',
            'urgency' => 'High Priority Replenishment',
            'urgency_level' => 'urgent',
        ],
        [
            'title' => 'Tamper-Evident Security Packaging Tape 48mm x 100m (Extra Strong Adhesive)',
            'sku' => 'PK-TPB-100',
            'brand' => 'Scotch / Tesa / SuperBOND',
            'description' => 'Industrial grade BOPP carton sealing adhesive tape with Void-Seal security indicator and high tensile strength.',
            'needed_quantity' => 250,
            'current_stock' => 25,
            'unit_measure' => 'rolls',
            'benchmark_price' => 175.00,
            'target_warehouse' => 'Main Distribution Center',
            'urgency' => 'Standard Monthly Supply',
            'urgency_level' => 'normal',
        ],
        [
            'title' => 'Biodegradable Air Cushion Bubble Wrap Rolls (500mm x 100m Roll)',
            'sku' => 'PK-BBL-500',
            'brand' => 'EcoCushion / AirProtect',
            'description' => 'Recyclable high-density protective bubble wrap cushioning for fragile audio-visual gear and glass merchandise.',
            'needed_quantity' => 40,
            'current_stock' => 4,
            'unit_measure' => 'rolls',
            'benchmark_price' => 1450.00,
            'target_warehouse' => 'Central Logistics Hub',
            'urgency' => 'Replenishment Needed',
            'urgency_level' => 'normal',
        ],
    ],
];

// Merge standard requirements into empty categories so vendors always see needed supplies
foreach ($standardSeeds as $catKey => $seedItems) {
    if (empty($neededSuppliesByCategory[$catKey])) {
        foreach ($seedItems as $sItem) {
            $sItem['type'] = 'company_requirement';
            $sItem['product_id'] = null;
            $sItem['requisition_id'] = null;
            $sItem['category'] = $catKey;
            $neededSuppliesByCategory[$catKey][] = $sItem;
        }
    }
}

// Calculate summary totals
$totalNeedsCount = 0;
foreach ($neededSuppliesByCategory as $catItems) {
    $totalNeedsCount += count($catItems);
}

// ── Query Recent Quotes Submitted by Vendors ─────────────────────────────────
$submittedQuotes = [];
try {
    $qStmt = $pdo->query("SELECT q.*, s.supplier_code 
                          FROM vendor_supply_quotes q 
                          LEFT JOIN suppliers s ON s.id = q.supplier_id 
                          ORDER BY q.id DESC LIMIT 20");
    $submittedQuotes = $qStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

$activeTab = strtolower(trim($_GET['category'] ?? 'all'));
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?php echo $theme; ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Supplier Dashboard - GlobalSCM</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary: #2563EB;
            --primary-dark: #1D4ED8;
            --secondary: #56CCF2;
            --accent: #059669;
            --bg: #F8FAFC;
            --card: #FFFFFF;
            --text: #1E293B;
            --secondary-text: #64748B;
            --border: #E2E8F0;
            --radius: 12px;
            --radius-sm: 8px;
            --shadow: 0 1px 3px rgba(0,0,0,0.06);
            --shadow-lg: 0 10px 30px rgba(0,0,0,0.08);
            --transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
        }
        [data-theme="dark"] {
            --bg: #0F172A;
            --card: #1E293B;
            --text: #F8FAFC;
            --secondary-text: #94A3B8;
            --border: #334155;
            --shadow: 0 1px 3px rgba(0,0,0,0.3);
            --shadow-lg: 0 10px 30px rgba(0,0,0,0.4);
        }
        * { margin:0; padding:0; box-sizing:border-box; }
        body {
            font-family: 'Poppins', sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.6;
            min-height: 100vh;
        }
        .app-container { display: flex; min-height: 100vh; }
        .main-content {
            flex: 1;
            margin-left: 280px;
            padding: 28px 36px 60px;
            max-width: 1500px;
        }
        @media (max-width: 768px) {
            .main-content { margin-left: 0; padding: 16px; }
        }

        /* Banner Hero */
        .portal-hero {
            background: linear-gradient(135deg, #1E3A8A 0%, #2563EB 50%, #3B82F6 100%);
            border-radius: 16px;
            padding: 28px 32px;
            color: #ffffff;
            margin-bottom: 24px;
            box-shadow: 0 8px 24px rgba(37, 99, 235, 0.2);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
        }
        .portal-hero h1 {
            font-size: 24px;
            font-weight: 700;
            margin-bottom: 6px;
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .portal-hero p {
            color: #DBEAFE;
            font-size: 14px;
            max-width: 720px;
            line-height: 1.5;
        }
        .portal-hero-badges {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
        }
        .hero-badge-pill {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(8px);
            border: 1px solid rgba(255, 255, 255, 0.25);
            padding: 8px 16px;
            border-radius: 30px;
            font-size: 13px;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        /* Stat Grid */
        .portal-stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 16px;
            margin-bottom: 24px;
        }
        .p-stat-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 18px 20px;
            box-shadow: var(--shadow);
            display: flex;
            align-items: center;
            gap: 16px;
            transition: var(--transition);
        }
        .p-stat-card:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-lg);
        }
        .p-stat-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            flex-shrink: 0;
        }
        .p-stat-card .val {
            font-size: 22px;
            font-weight: 700;
            color: var(--text);
            line-height: 1.2;
        }
        .p-stat-card .lbl {
            font-size: 12px;
            color: var(--secondary-text);
            font-weight: 500;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        /* Category Filter Tabs Bar */
        .category-tabs-bar {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 12px 16px;
            margin-bottom: 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 14px;
            box-shadow: var(--shadow);
        }
        .cat-tabs-group {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }
        .cat-tab-btn {
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            color: var(--secondary-text);
            background: var(--bg);
            border: 1px solid var(--border);
            transition: var(--transition);
            display: flex;
            align-items: center;
            gap: 8px;
            cursor: pointer;
        }
        .cat-tab-btn:hover {
            color: var(--text);
            border-color: #94A3B8;
        }
        .cat-tab-btn.active {
            background: var(--primary);
            color: #ffffff;
            border-color: var(--primary);
            box-shadow: 0 2px 8px rgba(37, 99, 235, 0.25);
        }
        .search-box {
            position: relative;
            min-width: 260px;
        }
        .search-box input {
            width: 100%;
            padding: 8px 14px 8px 36px;
            border: 1px solid var(--border);
            border-radius: 8px;
            font-size: 13px;
            background: var(--bg);
            color: var(--text);
            outline: none;
        }
        .search-box input:focus { border-color: var(--primary); }
        .search-box i {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--secondary-text);
            font-size: 13px;
        }

        /* Category Section */
        .category-section-block {
            margin-bottom: 32px;
        }
        .cat-section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-bottom: 12px;
            margin-bottom: 16px;
            border-bottom: 2px solid var(--border);
        }
        .cat-header-title {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .cat-header-title h2 {
            font-size: 18px;
            font-weight: 700;
            color: var(--text);
            margin: 0;
        }
        .cat-header-title span.badge-count {
            padding: 2px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 700;
        }

        /* Supply Items Grid */
        .supplies-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(360px, 1fr));
            gap: 18px;
        }
        .supply-card {
            background: var(--card);
            border: 1.5px solid var(--border);
            border-radius: var(--radius);
            padding: 20px;
            box-shadow: var(--shadow);
            transition: var(--transition);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: relative;
        }
        .supply-card:hover {
            transform: translateY(-3px);
            box-shadow: var(--shadow-lg);
            border-color: #93C5FD;
        }
        .supply-card-top {
            margin-bottom: 14px;
        }
        .supply-badge-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
            gap: 8px;
        }
        .supply-cat-tag {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            padding: 3px 8px;
            border-radius: 6px;
            letter-spacing: 0.5px;
        }
        .supply-urgency-tag {
            font-size: 11px;
            font-weight: 600;
            padding: 3px 8px;
            border-radius: 6px;
            display: flex;
            align-items: center;
            gap: 4px;
        }
        .supply-urgency-tag.urgent {
            background: #FEE2E2;
            color: #DC2626;
        }
        .supply-urgency-tag.normal {
            background: #E0E7FF;
            color: #4338CA;
        }
        .supply-card h3 {
            font-size: 15px;
            font-weight: 700;
            color: var(--text);
            margin-bottom: 4px;
            line-height: 1.4;
        }
        .supply-sku {
            font-size: 11px;
            color: var(--secondary-text);
            font-family: monospace;
            font-weight: 600;
            margin-bottom: 8px;
            display: block;
        }
        .supply-desc {
            font-size: 12.5px;
            color: var(--secondary-text);
            line-height: 1.5;
            margin-bottom: 14px;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        
        .supply-metrics {
            background: var(--bg);
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            padding: 10px 12px;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px;
            margin-bottom: 14px;
        }
        .metric-box .m-lbl {
            font-size: 10.5px;
            color: var(--secondary-text);
            text-transform: uppercase;
            font-weight: 600;
        }
        .metric-box .m-val {
            font-size: 14px;
            font-weight: 700;
            color: var(--text);
        }

        .supply-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            padding-top: 12px;
            border-top: 1px dashed var(--border);
        }
        .supply-dest {
            font-size: 11px;
            color: var(--secondary-text);
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .btn-quote {
            background: var(--primary);
            color: #ffffff;
            border: none;
            border-radius: var(--radius-sm);
            padding: 8px 16px;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
            transition: var(--transition);
            display: inline-flex;
            align-items: center;
            gap: 6px;
            flex-shrink: 0;
        }
        .btn-quote:hover {
            background: var(--primary-dark);
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.3);
        }

        /* Submitted Quotes Table Card */
        .quotes-history-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 24px;
            margin-top: 36px;
            box-shadow: var(--shadow);
        }
        .quotes-history-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
        }
        .quotes-history-header h3 {
            font-size: 17px;
            font-weight: 700;
            color: var(--text);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .custom-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        .custom-table th {
            text-align: left;
            padding: 10px 14px;
            background: var(--bg);
            border-bottom: 2px solid var(--border);
            color: var(--secondary-text);
            font-size: 11.5px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .custom-table td {
            padding: 12px 14px;
            border-bottom: 1px solid var(--border);
            color: var(--text);
        }
        .custom-table tr:hover td {
            background: rgba(37, 99, 235, 0.02);
        }

        /* Modal */
        .modal-overlay {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(15, 23, 42, 0.6);
            backdrop-filter: blur(4px);
            z-index: 1000;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .modal-body {
            background: var(--card);
            border-radius: 16px;
            max-width: 620px;
            width: 100%;
            max-height: 90vh;
            overflow-y: auto;
            box-shadow: var(--shadow-lg);
            padding: 28px;
            animation: modalPop 0.25s ease-out;
        }
        @keyframes modalPop {
            from { opacity: 0; transform: scale(0.96) translateY(-10px); }
            to { opacity: 1; transform: scale(1) translateY(0); }
        }
        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }
        .form-group {
            margin-bottom: 14px;
        }
        .form-group label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: var(--text);
            margin-bottom: 4px;
        }
        .form-group input, .form-group select, .form-group textarea {
            width: 100%;
            padding: 9px 12px;
            border: 1.5px solid var(--border);
            border-radius: var(--radius-sm);
            font-size: 13px;
            background: var(--bg);
            color: var(--text);
            outline: none;
            font-family: inherit;
        }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus {
            border-color: var(--primary);
        }

        /* Alert notifications */
        .alert-box {
            padding: 14px 18px;
            border-radius: 10px;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 12px;
            font-size: 13.5px;
        }
        .alert-success { background: #ECFDF5; border: 1px solid #A7F3D0; color: #065F46; }
        .alert-error { background: #FEF2F2; border: 1px solid #FCA5A5; color: #991B1B; }
    </style>
</head>
<body>
    <div class="app-container">
        <!-- Sidebar Navigation -->
        <?php require_once __DIR__ . '/partials/sidebar.php'; ?>

        <main class="main-content">
            <!-- Hero Banner -->
            <div class="portal-hero">
                <div>
                    <h1><i class="fas fa-th-large"></i> Supplier Dashboard &bull; Needed Supplies</h1>
                    <p>
                        Welcome to the GlobalSCM Supplier Network. Below are the operational supplies and procurement materials actively needed by the company, organized systematically by category. Submit your competitive supply quotes and delivery terms directly to our Procurement team.
                    </p>
                </div>
                <div class="portal-hero-badges">
                    <div class="hero-badge-pill">
                        <i class="fas fa-box-check"></i> <?php echo $totalNeedsCount; ?> Supplies Needed
                    </div>
                    <div class="hero-badge-pill">
                        <i class="fas fa-tag"></i> 4 Verified Categories
                    </div>
                    <?php if ($currentSupplier): ?>
                    <div class="hero-badge-pill" style="background: rgba(39, 174, 96, 0.25); border-color: rgba(39, 174, 96, 0.4);">
                        <i class="fas fa-handshake"></i> <?php echo htmlspecialchars($currentSupplier['company_name']); ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Notifications -->
            <?php if (!empty($_SESSION['success'])): ?>
                <div class="alert-box alert-success">
                    <i class="fas fa-check-circle" style="font-size:18px;"></i>
                    <div><?php echo $_SESSION['success']; unset($_SESSION['success']); ?></div>
                </div>
            <?php endif; ?>
            <?php if (!empty($error)): ?>
                <div class="alert-box alert-error">
                    <i class="fas fa-exclamation-triangle" style="font-size:18px;"></i>
                    <div><?php echo htmlspecialchars($error); ?></div>
                </div>
            <?php endif; ?>

            <!-- Global Category Stats -->
            <div class="portal-stats-grid">
                <?php foreach ($targetCategories as $catSlug => $cMeta): 
                    $catCount = count($neededSuppliesByCategory[$catSlug] ?? []);
                ?>
                <div class="p-stat-card" style="border-top: 3px solid <?php echo $cMeta['color']; ?>;">
                    <div class="p-stat-icon" style="background: <?php echo $cMeta['bg']; ?>; color: <?php echo $cMeta['color']; ?>;">
                        <i class="fas <?php echo $cMeta['icon']; ?>"></i>
                    </div>
                    <div>
                        <div class="val"><?php echo $catCount; ?></div>
                        <div class="lbl"><?php echo htmlspecialchars($cMeta['title']); ?></div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- Category Switcher Tabs & Live Search -->
            <div class="category-tabs-bar">
                <div class="cat-tabs-group">
                    <a href="dashboard.php?category=all" class="cat-tab-btn <?php echo $activeTab === 'all' ? 'active' : ''; ?>">
                        <i class="fas fa-layer-group"></i> All Needed Supplies (<?php echo $totalNeedsCount; ?>)
                    </a>
                    <?php foreach ($targetCategories as $catSlug => $cMeta): 
                        $cCount = count($neededSuppliesByCategory[$catSlug] ?? []);
                    ?>
                    <a href="dashboard.php?category=<?php echo urlencode($catSlug); ?>" class="cat-tab-btn <?php echo $activeTab === $catSlug ? 'active' : ''; ?>">
                        <i class="fas <?php echo $cMeta['icon']; ?>"></i> <?php echo htmlspecialchars($cMeta['title']); ?> (<?php echo $cCount; ?>)
                    </a>
                    <?php endforeach; ?>
                </div>
                <div class="search-box">
                    <i class="fas fa-search"></i>
                    <input type="text" id="supplySearchInput" placeholder="Filter needed supplies by name or SKU..." onkeyup="filterSupplies()">
                </div>
            </div>

            <!-- Supplies Grouped by Category -->
            <?php 
            foreach ($targetCategories as $catSlug => $cMeta): 
                if ($activeTab !== 'all' && $activeTab !== $catSlug) {
                    continue;
                }
                $supplies = $neededSuppliesByCategory[$catSlug] ?? [];
            ?>
            <section class="category-section-block" id="category-sec-<?php echo str_replace(' ', '-', $catSlug); ?>">
                <div class="cat-section-header">
                    <div class="cat-header-title">
                        <div style="width:36px; height:36px; border-radius:8px; background:<?php echo $cMeta['bg']; ?>; color:<?php echo $cMeta['color']; ?>; display:flex; align-items:center; justify-content:center; font-size:16px;">
                            <i class="fas <?php echo $cMeta['icon']; ?>"></i>
                        </div>
                        <div>
                            <h2><?php echo htmlspecialchars($cMeta['title']); ?></h2>
                            <p style="font-size:12px; color:var(--secondary-text); margin-top:2px;"><?php echo htmlspecialchars($cMeta['desc']); ?></p>
                        </div>
                    </div>
                    <span class="badge-count" style="background:<?php echo $cMeta['bg']; ?>; color:<?php echo $cMeta['color']; ?>; border:1px solid <?php echo $cMeta['border']; ?>;">
                        <?php echo count($supplies); ?> Requirement<?php echo count($supplies) !== 1 ? 's' : ''; ?>
                    </span>
                </div>

                <?php if (empty($supplies)): ?>
                    <div style="background:var(--card); border:1px dashed var(--border); border-radius:var(--radius); padding:32px; text-align:center; color:var(--secondary-text); font-size:13px;">
                        <i class="fas fa-box-open" style="font-size:28px; opacity:0.4; margin-bottom:8px; display:block;"></i>
                        No active supply requirements currently open in this category. Check back soon or view other categories.
                    </div>
                <?php else: ?>
                    <div class="supplies-grid">
                        <?php foreach ($supplies as $item): 
                            $urgencyClass = ($item['urgency_level'] ?? 'normal') === 'urgent' ? 'urgent' : 'normal';
                        ?>
                        <div class="supply-card" data-title="<?php echo htmlspecialchars(strtolower($item['title'] . ' ' . $item['sku'] . ' ' . $item['brand'])); ?>">
                            <div class="supply-card-top">
                                <div class="supply-badge-row">
                                    <span class="supply-cat-tag" style="background:<?php echo $cMeta['bg']; ?>; color:<?php echo $cMeta['color']; ?>;">
                                        <i class="fas <?php echo $cMeta['icon']; ?>"></i> <?php echo htmlspecialchars($cMeta['title']); ?>
                                    </span>
                                    <span class="supply-urgency-tag <?php echo $urgencyClass; ?>">
                                        <i class="fas fa-bolt"></i> <?php echo htmlspecialchars($item['urgency']); ?>
                                    </span>
                                </div>
                                <h3><?php echo htmlspecialchars($item['title']); ?></h3>
                                <span class="supply-sku">SKU: <?php echo htmlspecialchars($item['sku']); ?> &bull; Spec: <?php echo htmlspecialchars($item['brand']); ?></span>
                                <p class="supply-desc"><?php echo htmlspecialchars($item['description']); ?></p>

                                <div class="supply-metrics">
                                    <div class="metric-box">
                                        <div class="m-lbl">Required Volume</div>
                                        <div class="m-val" style="color:var(--primary);">
                                            <?php echo number_format($item['needed_quantity']); ?> <?php echo htmlspecialchars($item['unit_measure']); ?>
                                        </div>
                                    </div>
                                    <div class="metric-box">
                                        <div class="m-lbl">Target Budget (₱)</div>
                                        <div class="m-val" style="color:var(--accent);">
                                            ₱<?php echo number_format($item['benchmark_price'], 2); ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="supply-footer">
                                <span class="supply-dest">
                                    <i class="fas fa-box"></i> Direct Sourcing
                                </span>
                                <button type="button" class="btn-quote" 
                                    onclick="openQuoteModal(
                                        '<?php echo htmlspecialchars($item['title'], ENT_QUOTES); ?>',
                                        '<?php echo htmlspecialchars($catSlug, ENT_QUOTES); ?>',
                                        <?php echo (int)($item['product_id'] ?? 0); ?>,
                                        <?php echo (int)($item['requisition_id'] ?? 0); ?>,
                                        <?php echo (int)$item['needed_quantity']; ?>,
                                        <?php echo (float)$item['benchmark_price']; ?>,
                                        '<?php echo htmlspecialchars($item['unit_measure'], ENT_QUOTES); ?>',
                                        <?php echo (int)($item['tender_id'] ?? 0); ?>
                                    )">
                                    <i class="fas fa-hand-holding-usd"></i> Submit Bid
                                </button>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
            <?php endforeach; ?>

            <!-- Submitted Quotes Section -->
            <div class="quotes-history-card" id="my-quotes">
                <div class="quotes-history-header">
                    <h3><i class="fas fa-history" style="color:var(--primary);"></i> Recently Submitted Vendor Proposals &amp; Quotes</h3>
                    <span style="font-size:12px; color:var(--secondary-text);">Reviewed by SCIM Procurement Officers</span>
                </div>

                <?php 
                $visibleQuotes = array_filter($submittedQuotes, function($q) use ($activeTab) {
                    if ($activeTab === 'all') return true;
                    return strtolower(trim($q['category'])) === strtolower(trim($activeTab));
                });
                ?>
                <?php if (empty($visibleQuotes)): ?>
                    <div style="padding:24px; text-align:center; color:var(--secondary-text); font-size:13px;">
                        <i class="fas fa-file-invoice" style="font-size:24px; opacity:0.3; margin-bottom:6px; display:block;"></i>
                        No proposals recorded yet<?php echo $activeTab !== 'all' ? ' for ' . htmlspecialchars($activeTab) : ''; ?>. Select any needed supply above and click <strong>"Submit Bid"</strong> to present pricing to GlobalSCM.
                    </div>
                <?php else: ?>
                    <div style="overflow-x:auto;">
                        <table class="custom-table">
                            <thead>
                                <tr>
                                    <th>Ref #</th>
                                    <th>Vendor Name</th>
                                    <th>Category</th>
                                    <th>Supplied Item</th>
                                    <th>Quoted Price (₱)</th>
                                    <th>Available Qty</th>
                                    <th>Lead Time</th>
                                    <th>Status</th>
                                    <th>Submitted On</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($visibleQuotes as $q): ?>
                                <tr>
                                    <td style="font-family:monospace; font-weight:700; color:var(--primary);">
                                        #VQT-<?php echo str_pad($q['id'], 4, '0', STR_PAD_LEFT); ?>
                                    </td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($q['vendor_name']); ?></strong>
                                        <?php if (!empty($q['vendor_email'])): ?>
                                        <div style="font-size:11px; color:var(--secondary-text);"><?php echo htmlspecialchars($q['vendor_email']); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="supply-cat-tag" style="background:var(--bg); border:1px solid var(--border);">
                                            <?php echo htmlspecialchars(ucwords($q['category'])); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <strong style="color:var(--text);"><?php echo htmlspecialchars($q['item_name']); ?></strong>
                                        <?php if (!empty($q['brand_or_specs'])): ?>
                                        <div style="font-size:11px; color:var(--secondary-text);"><?php echo htmlspecialchars($q['brand_or_specs']); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="font-weight:700; color:var(--accent);">
                                        ₱<?php echo number_format($q['quoted_price'], 2); ?>
                                    </td>
                                    <td><?php echo number_format($q['available_qty']); ?> units</td>
                                    <td><?php echo (int)$q['lead_time_days']; ?> days</td>
                                    <td>
                                        <span style="display:inline-flex; align-items:center; gap:4px; font-weight:600; font-size:11px; padding:3px 8px; border-radius:6px; background:#EFF6FF; color:#1E40AF;">
                                            <i class="fas fa-check-circle"></i> <?php echo ucfirst($q['status']); ?>
                                        </span>
                                    </td>
                                    <td style="font-size:11.5px; color:var(--secondary-text);">
                                        <?php echo date('M d, Y h:i A', strtotime($q['created_at'])); ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- ===== MY AWARDED PURCHASE ORDERS & 3-WAY MATCH UPLOADS ===== -->
            <div class="quotes-section" id="my-pos" style="margin-top:26px;">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:10px;">
                    <div>
                        <h3 style="margin:0;font-size:17px;font-weight:700;display:flex;align-items:center;gap:8px;">
                            <i class="fas fa-file-invoice" style="color:var(--primary);"></i>
                            My Awarded Purchase Orders &amp; 3-Way Match Documents
                        </h3>
                        <p style="margin:3px 0 0;font-size:12px;color:var(--secondary-text);">View awarded POs and upload your Vendor Invoice &amp; Delivery Receipt for procurement 3-way matching.</p>
                    </div>
                    <span class="role-badge"><?php echo count($supplierPos); ?> Purchase Orders</span>
                </div>
                <?php if (empty($supplierPos)): ?>
                    <div style="text-align:center;padding:24px;color:var(--secondary-text);font-size:13px;">No awarded Purchase Orders assigned yet.</div>
                <?php else: ?>
                    <div style="overflow-x:auto;">
                        <table class="quotes-table" style="width:100%;border-collapse:collapse;">
                            <thead>
                                <tr>
                                    <th>PO Number</th>
                                    <th>Order / Expected</th>
                                    <th>Total Amount</th>
                                    <th>Status</th>
                                    <th>3-Way Match / Refs</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($supplierPos as $spo): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars((string)$spo['po_number']); ?></strong></td>
                                    <td style="font-size:12px;"><?php echo htmlspecialchars((string)($spo['order_date'] ?? '—')); ?> &rarr; <?php echo htmlspecialchars((string)($spo['expected_delivery'] ?? '—')); ?></td>
                                    <td><strong>₱<?php echo number_format((float)$spo['total_amount'], 2); ?></strong></td>
                                    <td><span style="padding:3px 9px;border-radius:999px;font-size:11px;font-weight:600;background:#EFF6FF;color:#1D4ED8;"><?php echo htmlspecialchars(ucfirst((string)$spo['status'])); ?></span></td>
                                    <td style="font-size:11.5px;color:var(--secondary-text);">
                                        <div>Match: <strong><?php echo htmlspecialchars(ucfirst((string)($spo['three_way_matching_status'] ?? 'pending'))); ?></strong></div>
                                        <div>Inv: <?php echo htmlspecialchars((string)($spo['vendor_invoice_ref'] ?: '—')); ?> &bull; DR: <?php echo htmlspecialchars((string)($spo['delivery_receipt_ref'] ?: '—')); ?></div>
                                    </td>
                                    <td>
                                        <button type="button" class="btn-quote" style="padding:6px 12px;font-size:12px;"
                                            onclick="openPoDocsModal(<?php echo (int)$spo['id']; ?>, '<?php echo htmlspecialchars((string)$spo['po_number'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($spo['vendor_invoice_ref'] ?? ''), ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($spo['delivery_receipt_ref'] ?? ''), ENT_QUOTES); ?>')">
                                            <i class="fas fa-upload"></i> Upload Invoice / DR
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- ===== MY SHIPMENTS & TRACKING UPDATES ===== -->
            <div class="quotes-section" id="my-shipments" style="margin-top:26px;">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:10px;">
                    <div>
                        <h3 style="margin:0;font-size:17px;font-weight:700;display:flex;align-items:center;gap:8px;">
                            <i class="fas fa-shipping-fast" style="color:#059669;"></i>
                            My Shipments &amp; Live Tracking Updates
                        </h3>
                        <p style="margin:3px 0 0;font-size:12px;color:var(--secondary-text);">Update waybill tracking numbers and live transit statuses directly for Tour-Sphere Logistics.</p>
                    </div>
                    <span class="role-badge"><?php echo count($supplierShipments); ?> Shipments</span>
                </div>
                <?php if (empty($supplierShipments)): ?>
                    <div style="text-align:center;padding:24px;color:var(--secondary-text);font-size:13px;">No shipments linked to your account yet.</div>
                <?php else: ?>
                    <div style="overflow-x:auto;">
                        <table class="quotes-table" style="width:100%;border-collapse:collapse;">
                            <thead>
                                <tr>
                                    <th>Shipment / PO</th>
                                    <th>Tracking #</th>
                                    <th>Route</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($supplierShipments as $ssh): ?>
                                <tr>
                                    <td>
                                        <strong><?php echo htmlspecialchars((string)$ssh['shipment_id']); ?></strong>
                                        <?php if (!empty($ssh['po_number'])): ?><div style="font-size:11px;color:var(--secondary-text);"><?php echo htmlspecialchars((string)$ssh['po_number']); ?></div><?php endif; ?>
                                    </td>
                                    <td><code><?php echo htmlspecialchars((string)($ssh['tracking_number'] ?: 'Pending')); ?></code></td>
                                    <td style="font-size:12px;"><?php echo htmlspecialchars((string)($ssh['origin'] ?? '')); ?> &rarr; <?php echo htmlspecialchars((string)($ssh['destination'] ?? '')); ?></td>
                                    <td><span style="padding:3px 9px;border-radius:999px;font-size:11px;font-weight:600;background:#ECFDF5;color:#065F46;"><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', (string)$ssh['status']))); ?></span></td>
                                    <td>
                                        <button type="button" class="btn-quote" style="padding:6px 12px;font-size:12px;background:#059669;"
                                            onclick="openShipmentUpdateModal(<?php echo (int)$ssh['id']; ?>, '<?php echo htmlspecialchars((string)$ssh['shipment_id'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($ssh['tracking_number'] ?? ''), ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)$ssh['status'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($ssh['notes'] ?? ''), ENT_QUOTES); ?>')">
                                            <i class="fas fa-edit"></i> Update Tracking
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </main>
    </div>

    <!-- ===== UPLOAD PO INVOICE / DR MODAL ===== -->
    <div id="poDocsModalOverlay" class="modal-overlay" style="display:none;">
        <div class="modal-body" style="max-width:500px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
                <h3 style="margin:0;font-size:16px;"><i class="fas fa-file-upload" style="color:var(--primary);"></i> Upload Invoice &amp; Delivery Receipt</h3>
                <button type="button" onclick="document.getElementById('poDocsModalOverlay').style.display='none'" style="background:none;border:none;font-size:20px;cursor:pointer;">&times;</button>
            </div>
            <p style="font-size:12px;color:var(--secondary-text);margin:0 0 14px;">Purchase Order: <strong id="poDocsPoLabel"></strong></p>
            <form method="POST" action="dashboard.php?action=upload_po_docs" enctype="multipart/form-data">
                <input type="hidden" name="po_id" id="poDocsPoId">
                <div class="form-group">
                    <label>Vendor Invoice Reference #</label>
                    <input type="text" name="vendor_invoice_ref" id="poDocsInvRef" placeholder="e.g., INV-2026-8841">
                </div>
                <div class="form-group">
                    <label>Upload Invoice File (PDF / Image, max 8MB)</label>
                    <input type="file" name="invoice_file" accept=".pdf,.png,.jpg,.jpeg,.webp">
                </div>
                <div class="form-group">
                    <label>Delivery Receipt (DR) Reference #</label>
                    <input type="text" name="delivery_receipt_ref" id="poDocsDrRef" placeholder="e.g., DR-2026-4412">
                </div>
                <div class="form-group">
                    <label>Upload Delivery Receipt File (PDF / Image, max 8MB)</label>
                    <input type="file" name="dr_file" accept=".pdf,.png,.jpg,.jpeg,.webp">
                </div>
                <div class="form-group">
                    <label>Notes for 3-Way Match Verification</label>
                    <textarea name="supplier_notes" rows="2" placeholder="Optional billing or delivery notes..."></textarea>
                </div>
                <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
                    <button type="button" class="btn btn-outline" onclick="document.getElementById('poDocsModalOverlay').style.display='none'">Cancel</button>
                    <button type="submit" class="btn-quote"><i class="fas fa-check"></i> Submit Documents</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ===== UPDATE SHIPMENT TRACKING MODAL ===== -->
    <div id="shipmentUpdateModalOverlay" class="modal-overlay" style="display:none;">
        <div class="modal-body" style="max-width:480px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
                <h3 style="margin:0;font-size:16px;"><i class="fas fa-truck" style="color:#059669;"></i> Update Shipment Status</h3>
                <button type="button" onclick="document.getElementById('shipmentUpdateModalOverlay').style.display='none'" style="background:none;border:none;font-size:20px;cursor:pointer;">&times;</button>
            </div>
            <p style="font-size:12px;color:var(--secondary-text);margin:0 0 14px;">Shipment: <strong id="shipModalCode"></strong></p>
            <form method="POST" action="dashboard.php?action=update_shipment">
                <input type="hidden" name="shipment_db_id" id="shipModalId">
                <div class="form-group">
                    <label>Tracking / Waybill Number *</label>
                    <input type="text" name="tracking_number" id="shipModalTracking" required placeholder="e.g., FCG-PH-998811">
                </div>
                <div class="form-group">
                    <label>Current Transit Status *</label>
                    <select name="shipment_status" id="shipModalStatus" required>
                        <option value="pending">Pending Pickup</option>
                        <option value="in_transit">In Transit</option>
                        <option value="delayed">Delayed</option>
                        <option value="delivered">Delivered</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Transit / POD Notes</label>
                    <textarea name="shipment_notes" id="shipModalNotes" rows="2" placeholder="Current checkpoint, vessel name, or delivery receiver..."></textarea>
                </div>
                <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
                    <button type="button" class="btn btn-outline" onclick="document.getElementById('shipmentUpdateModalOverlay').style.display='none'">Cancel</button>
                    <button type="submit" class="btn-quote" style="background:#059669;"><i class="fas fa-save"></i> Save Tracking Update</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ===== SUBMIT QUOTE MODAL ===== -->
    <div id="quoteModalOverlay" class="modal-overlay" style="display:none;">
        <div class="modal-body">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; border-bottom:1px solid var(--border); padding-bottom:10px;">
                <h3 style="margin:0; font-size:17px; font-weight:700; color:var(--text); display:flex; align-items:center; gap:8px;">
                    <i class="fas fa-file-invoice-dollar" style="color:var(--primary);"></i>
                    Submit Bid / Supply Proposal
                </h3>
                <button type="button" onclick="closeQuoteModal()" style="background:none; border:none; font-size:20px; cursor:pointer; color:var(--secondary-text);">&times;</button>
            </div>

            <div style="background:var(--bg); border:1px solid var(--border); border-radius:var(--radius-sm); padding:12px; margin-bottom:16px;">
                <div style="font-size:11px; color:var(--secondary-text); text-transform:uppercase; font-weight:600;">Selected Requirement</div>
                <div style="font-size:15px; font-weight:700; color:var(--text);" id="modalItemTitle">Item Name</div>
                <div style="font-size:12px; color:var(--primary); margin-top:3px;">
                    Category: <strong id="modalItemCat">Category</strong> &bull; Volume Needed: <strong id="modalItemQty">0</strong> <span id="modalItemUnit">units</span>
                </div>
            </div>

            <form method="POST" action="dashboard.php?action=submit_quote">
                <input type="hidden" name="item_name" id="formItemName">
                <input type="hidden" name="category" id="formItemCat">
                <input type="hidden" name="product_id" id="formProductId">
                <input type="hidden" name="requisition_id" id="formRequisitionId">
                <input type="hidden" name="tender_id" id="formTenderId">

                <div class="form-row">
                    <div class="form-group">
                        <label>Vendor / Supplier Name *</label>
                        <?php if (!empty($suppliersList)): ?>
                            <input type="text" name="vendor_name" id="formVendorName" required 
                                   value="<?php echo htmlspecialchars($currentSupplier['company_name'] ?? $currentUserName); ?>" 
                                   list="suppliersDatalist" placeholder="e.g., Apex Industrial Supplies">
                            <datalist id="suppliersDatalist">
                                <?php foreach ($suppliersList as $s): ?>
                                <option value="<?php echo htmlspecialchars($s['company_name']); ?>"><?php echo htmlspecialchars($s['supplier_code']); ?></option>
                                <?php endforeach; ?>
                            </datalist>
                        <?php else: ?>
                            <input type="text" name="vendor_name" id="formVendorName" required 
                                   value="<?php echo htmlspecialchars($currentUserName); ?>" placeholder="Your Company Name">
                        <?php endif; ?>
                    </div>
                    <div class="form-group">
                        <label>Contact Email</label>
                        <input type="email" name="vendor_email" 
                               value="<?php echo htmlspecialchars($currentSupplier['email'] ?? ($_SESSION['email'] ?? '')); ?>" 
                               placeholder="quotes@supplier.com">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Quoted Price Per Unit (₱) *</label>
                        <input type="number" step="0.01" min="0.01" name="quoted_price" id="formQuotedPrice" required placeholder="0.00" oninput="calculateTotalQuote()">
                    </div>
                    <div class="form-group">
                        <label>Available Quantity to Supply *</label>
                        <input type="number" min="1" name="available_qty" id="formAvailableQty" required value="1" oninput="calculateTotalQuote()">
                    </div>
                </div>

                <div style="background:#EFF6FF; border:1px solid #BFDBFE; border-radius:8px; padding:10px 14px; margin-bottom:14px; display:flex; justify-content:space-between; align-items:center;">
                    <span style="font-size:12px; color:#1E40AF; font-weight:600;">Estimated Total Proposal Value:</span>
                    <strong style="font-size:16px; color:#1D4ED8;" id="modalCalculatedTotal">₱0.00</strong>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Delivery Lead Time (Calendar Days) *</label>
                        <input type="number" min="1" max="90" name="lead_time_days" required value="3">
                    </div>
                    <div class="form-group">
                        <label>Payment / Credit Terms</label>
                        <select name="payment_terms">
                            <option value="30 Days Net">30 Days Net (Standard Corporate)</option>
                            <option value="15 Days Net">15 Days Net</option>
                            <option value="50% Advance, 50% on Delivery">50% Advance, 50% on Delivery</option>
                            <option value="Cash on Delivery (COD)">Cash on Delivery (COD)</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label>Brand Offered &amp; Technical Specifications</label>
                    <input type="text" name="brand_or_specs" placeholder="e.g., Genuine OEM certified, ISO 9001 quality test certified">
                </div>

                <div class="form-group">
                    <label>Vendor Proposal Notes / Inclusions / Warranty</label>
                    <textarea name="notes" rows="2" placeholder="e.g., Price includes freight delivery to destination warehouse and 1-year product replacement warranty."></textarea>
                </div>

                <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:18px;">
                    <button type="button" onclick="closeQuoteModal()" class="btn btn-outline" style="padding:8px 16px; border-radius:8px; font-size:13px;">Cancel</button>
                    <button type="submit" class="btn-quote" style="padding:9px 20px; font-size:13.5px;">
                        <i class="fas fa-paper-plane"></i> Submit Bid to Procurement
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openQuoteModal(title, category, productId, requisitionId, neededQty, benchmarkPrice, unitMeasure, tenderId) {
            document.getElementById('modalItemTitle').textContent = title;
            document.getElementById('modalItemCat').textContent = category.toUpperCase();
            document.getElementById('modalItemQty').textContent = Number(neededQty).toLocaleString();
            document.getElementById('modalItemUnit').textContent = unitMeasure || 'units';

            document.getElementById('formItemName').value = title;
            document.getElementById('formItemCat').value = category;
            document.getElementById('formProductId').value = productId || '';
            document.getElementById('formRequisitionId').value = requisitionId || '';
            document.getElementById('formTenderId').value = tenderId || '';
            document.getElementById('formAvailableQty').value = neededQty || 1;
            document.getElementById('formQuotedPrice').value = benchmarkPrice ? benchmarkPrice.toFixed(2) : '';

            calculateTotalQuote();
            document.getElementById('quoteModalOverlay').style.display = 'flex';
        }

        function closeQuoteModal() {
            document.getElementById('quoteModalOverlay').style.display = 'none';
        }

        function calculateTotalQuote() {
            var price = parseFloat(document.getElementById('formQuotedPrice').value || 0);
            var qty = parseInt(document.getElementById('formAvailableQty').value || 0, 10);
            var total = price * qty;
            document.getElementById('modalCalculatedTotal').textContent = '₱' + total.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
        }

        function filterSupplies() {
            var term = (document.getElementById('supplySearchInput').value || '').toLowerCase().trim();
            var cards = document.querySelectorAll('.supply-card');
            cards.forEach(function(card) {
                var title = card.getAttribute('data-title') || '';
                if (!term || title.indexOf(term) !== -1) {
                    card.style.display = 'flex';
                } else {
                    card.style.display = 'none';
                }
            });
        }

        // Close on backdrop click
        document.getElementById('quoteModalOverlay').addEventListener('click', function(e) {
            if (e.target === this) {
                closeQuoteModal();
            }
        });

        function openPoDocsModal(poId, poNum, invRef, drRef) {
            document.getElementById('poDocsPoId').value = poId;
            document.getElementById('poDocsPoLabel').textContent = poNum;
            document.getElementById('poDocsInvRef').value = invRef || '';
            document.getElementById('poDocsDrRef').value = drRef || '';
            document.getElementById('poDocsModalOverlay').style.display = 'flex';
        }

        function openShipmentUpdateModal(shId, shCode, tracking, status, notes) {
            document.getElementById('shipModalId').value = shId;
            document.getElementById('shipModalCode').textContent = shCode;
            document.getElementById('shipModalTracking').value = tracking || '';
            document.getElementById('shipModalStatus').value = status || 'in_transit';
            document.getElementById('shipModalNotes').value = notes || '';
            document.getElementById('shipmentUpdateModalOverlay').style.display = 'flex';
        }
    </script>
</body>
</html>
