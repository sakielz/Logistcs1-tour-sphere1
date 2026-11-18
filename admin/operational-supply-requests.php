<?php
// admin/operational-supply-requests.php
// Dedicated Portal exclusively for Admin and Super Admin to receive and process
// supply requests from the Fleet & Transportation Module and Tour Operation & Booking Module.

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

requireAuth(['admin', 'super_admin']);

$currentUserId = (int)($_SESSION['user_id'] ?? 1);
$currentUserRole = strtolower(trim($_SESSION['role'] ?? ''));
$currentUserName = $_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Administrator');

if ($currentUserRole !== 'admin' && $currentUserRole !== 'super_admin') {
    accessDenied();
}

$theme = getTheme();
$error = '';
$success = '';

// ── Ensure schema is ready ──────────────────────────────────────────────────
try {
    $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    if (in_array($driver, ['pgsql', 'postgres', 'postgresql'], true)) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS operational_supply_requests (
            id BIGSERIAL PRIMARY KEY,
            request_code VARCHAR(50) UNIQUE NOT NULL,
            source_module VARCHAR(50) NOT NULL,
            category VARCHAR(100) NOT NULL,
            item_name VARCHAR(255) NOT NULL,
            quantity_needed INTEGER NOT NULL DEFAULT 1,
            unit_measure VARCHAR(50) NOT NULL DEFAULT 'units',
            estimated_cost NUMERIC(15,2) DEFAULT 0.00,
            destination VARCHAR(255) DEFAULT 'Main Logistics Hub',
            urgency VARCHAR(50) DEFAULT 'normal',
            justification TEXT NULL,
            status VARCHAR(50) DEFAULT 'pending',
            tender_id BIGINT NULL,
            requested_by VARCHAR(150) DEFAULT 'Operations Team',
            created_by BIGINT NULL,
            created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
        )");
    }
} catch (Throwable $t) {}

// ── Handle Actions ──────────────────────────────────────────────────────────
$action = $_GET['action'] ?? '';

// 1. Intake / Create New Operational Supply Request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'create') {
    $sourceModule = trim($_POST['source_module'] ?? 'fleet_transportation');
    $category = strtolower(trim($_POST['category'] ?? 'vehicle part'));
    $itemName = trim($_POST['item_name'] ?? '');
    $quantity = max(1, (int)($_POST['quantity_needed'] ?? 1));
    $unitMeasure = trim($_POST['unit_measure'] ?? 'units');
    $estimatedCost = max(0.00, (float)($_POST['estimated_cost'] ?? 0));
    $destination = trim($_POST['destination'] ?? 'Main Fleet Terminal / Operations Hub');
    $urgency = trim($_POST['urgency'] ?? 'normal');
    $justification = trim($_POST['justification'] ?? '');
    $requestedBy = trim($_POST['requested_by'] ?? ($currentUserRole === 'super_admin' ? 'Super Admin Dispatch' : 'Admin Dispatch'));

    $validModules = ['fleet_transportation', 'tour_operations'];
    $validCats = ['vehicle part', 'office supply', 'uniforms', 'package'];

    if (!in_array($sourceModule, $validModules, true)) {
        $error = 'Invalid source module selected.';
    } elseif (!in_array($category, $validCats, true)) {
        $error = 'Invalid category selected. Must be: vehicle part, office supply, uniforms, or package.';
    } elseif (empty($itemName)) {
        $error = 'Please enter a valid item name or supply description.';
    } else {
        try {
            $prefix = ($sourceModule === 'fleet_transportation') ? 'REQ-FLT-' : 'REQ-OPS-';
            $requestCode = $prefix . date('Ym') . '-' . strtoupper(substr(uniqid(), -4));

            $stmt = $pdo->prepare("INSERT INTO operational_supply_requests (
                request_code, source_module, category, item_name, quantity_needed,
                unit_measure, estimated_cost, destination, urgency, justification,
                status, requested_by, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)");

            $stmt->execute([
                $requestCode, $sourceModule, $category, $itemName, $quantity,
                $unitMeasure, $estimatedCost, $destination, $urgency, $justification,
                $requestedBy, $currentUserId
            ]);

            logAudit($currentUserId, 'operational_supply_request', 'requests', "Received supply request: $itemName ($requestCode) from $sourceModule");

            $_SESSION['success'] = "Incoming supply request <strong>" . htmlspecialchars($itemName) . "</strong> ($requestCode) has been recorded successfully.";
            header('Location: operational-supply-requests.php');
            exit();
        } catch (Throwable $e) {
            $error = 'Error recording supply request: ' . $e->getMessage();
        }
    }
}

// 2. Approve and Broadcast directly to Vendor Sourcing Portal & Bidding
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'publish_to_sourcing') {
    $reqId = (int)($_POST['request_id'] ?? 0);
    $targetRate = max(0.01, (float)($_POST['target_rate'] ?? 0));
    $deadlineDays = max(3, (int)($_POST['deadline_days'] ?? 14));

    try {
        $stmt = $pdo->prepare("SELECT * FROM operational_supply_requests WHERE id = ?");
        $stmt->execute([$reqId]);
        $req = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$req) {
            $error = 'Supply request not found.';
        } else {
            if ($targetRate <= 0) {
                $targetRate = (float)$req['estimated_cost'];
                if ($targetRate <= 0) $targetRate = 5000.00;
            }

            // Create linked bidding tender
            $tenderCode = 'TND-REQ-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));
            $tenderType = ($req['urgency'] === 'critical' || $req['urgency'] === 'urgent') ? 'spot_auction' : 'contract_tender';
            $deadline = date('Y-m-d H:i:s', strtotime("+$deadlineDays days"));
            $volume = $req['quantity_needed'] . ' ' . $req['unit_measure'];
            $specs = "Inbound demand from " . ($req['source_module'] === 'fleet_transportation' ? 'Fleet & Transportation Module' : 'Tour Operation & Booking Module') . ".\nJustification: " . $req['justification'];
            $notes = "Originating Request Code: " . $req['request_code'] . ". Destination: " . $req['destination'];

            $tStmt = $pdo->prepare("INSERT INTO bidding_tenders (
                tender_code, title, category, quantity_needed, unit_measure,
                tender_type, transport_mode, origin, destination, cargo_type,
                estimated_volume, target_rate, urgency, deadline, service_level_req,
                notes, status, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, 'road', 'Certified Vendor Hub', ?, ?, ?, ?, ?, ?, ?, ?, 'open', ?)");

            $tStmt->execute([
                $tenderCode, $req['item_name'], $req['category'], $req['quantity_needed'], $req['unit_measure'],
                $tenderType, $req['destination'], $req['category'],
                $volume, $targetRate, $req['urgency'], $deadline, $specs,
                $notes, $currentUserId
            ]);

            // Get inserted tender ID
            $tenderId = (int)$pdo->lastInsertId();
            if ($tenderId <= 0) {
                $chk = $pdo->prepare("SELECT id FROM bidding_tenders WHERE tender_code = ?");
                $chk->execute([$tenderCode]);
                $tenderId = (int)$chk->fetchColumn();
            }

            // Update operational supply request
            $uStmt = $pdo->prepare("UPDATE operational_supply_requests SET status = 'published_to_sourcing', tender_id = ? WHERE id = ?");
            $uStmt->execute([$tenderId, $reqId]);

            logAudit($currentUserId, 'publish_to_sourcing', 'sourcing', "Broadcasted operational supply request {$req['request_code']} to Vendor Sourcing as tender $tenderCode");

            $_SESSION['success'] = "🚀 Operational supply request <strong>" . htmlspecialchars($req['item_name']) . "</strong> has been approved and published to the <strong>Vendor Portal</strong> ($tenderCode). Qualified vendors can now place bids!";
            header('Location: operational-supply-requests.php');
            exit();
        }
    } catch (Throwable $e) {
        $error = 'Failed to broadcast to vendor sourcing: ' . $e->getMessage();
    }
}

// 3. Direct Internal Approval (Warehouse Stock Reservation)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'approve_direct') {
    $reqId = (int)($_POST['request_id'] ?? 0);
    try {
        $stmt = $pdo->prepare("UPDATE operational_supply_requests SET status = 'approved' WHERE id = ? AND status = 'pending'");
        $stmt->execute([$reqId]);
        logAudit($currentUserId, 'approve_direct', 'requests', "Approved supply request ID $reqId for internal stock reservation");
        $_SESSION['success'] = "Supply request approved for direct internal fulfillment/warehouse dispatch.";
        header('Location: operational-supply-requests.php');
        exit();
    } catch (Throwable $e) {
        $error = 'Error approving request: ' . $e->getMessage();
    }
}

// 4. Reject Request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'reject') {
    $reqId = (int)($_POST['request_id'] ?? 0);
    $reason = trim($_POST['rejection_reason'] ?? 'Declined by Administrator');
    try {
        $stmt = $pdo->prepare("UPDATE operational_supply_requests SET status = 'rejected', justification = justification || ' [REJECTED: ' || ? || ']' WHERE id = ?");
        $stmt->execute([$reason, $reqId]);
        logAudit($currentUserId, 'reject_request', 'requests', "Rejected supply request ID $reqId. Reason: $reason");
        $_SESSION['info'] = "Supply request marked as rejected.";
        header('Location: operational-supply-requests.php');
        exit();
    } catch (Throwable $e) {
        $error = 'Error rejecting request: ' . $e->getMessage();
    }
}

// 5. Archive Request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'archive') {
    $reqId = (int)($_POST['request_id'] ?? 0);
    try {
        $stmt = $pdo->prepare("UPDATE operational_supply_requests SET is_archived = 1 WHERE id = ?");
        $stmt->execute([$reqId]);
        logAudit($currentUserId, 'archive_supply_request', 'requests', "Archived operational supply request ID $reqId");
        $_SESSION['success'] = "Operational supply request archived successfully. You can manage or restore it in the Archive module.";
        header('Location: operational-supply-requests.php');
        exit();
    } catch (Throwable $e) {
        $error = 'Error archiving request: ' . $e->getMessage();
    }
}

// ── Fetch & Filter Requests ────────────────────────────────────────────────
$filterModule = trim($_GET['module'] ?? 'all');
$filterCategory = trim($_GET['category'] ?? 'all');
$filterStatus = trim($_GET['status'] ?? 'all');
$search = trim($_GET['search'] ?? '');

$sql = "SELECT r.*, t.tender_code as linked_tender_code, t.status as tender_status,
        (SELECT COUNT(*) FROM tender_bids b WHERE b.tender_id = r.tender_id) as bids_count
        FROM operational_supply_requests r
        LEFT JOIN bidding_tenders t ON r.tender_id = t.id
        WHERE COALESCE(r.is_archived, 0) = 0";
$params = [];

if ($filterModule !== 'all') {
    $sql .= " AND r.source_module = ?";
    $params[] = $filterModule;
}
if ($filterCategory !== 'all') {
    $sql .= " AND r.category = ?";
    $params[] = $filterCategory;
}
if ($filterStatus !== 'all') {
    $sql .= " AND r.status = ?";
    $params[] = $filterStatus;
}
if (!empty($search)) {
    $sql .= " AND (r.item_name ILIKE ? OR r.request_code ILIKE ? OR r.destination ILIKE ? OR r.requested_by ILIKE ?)";
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$sql .= " ORDER BY r.created_at DESC";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $requests = [];
}

// ── Statistics ──────────────────────────────────────────────────────────────
$totalRequests = count($requests);
$fleetCount = 0;
$tourCount = 0;
$pendingCount = 0;
$publishedCount = 0;
$totalEstimatedValue = 0.00;

try {
    $statsStmt = $pdo->query("SELECT 
        COUNT(*) as total,
        COUNT(CASE WHEN source_module = 'fleet_transportation' THEN 1 END) as fleet_total,
        COUNT(CASE WHEN source_module = 'tour_operations' THEN 1 END) as tour_total,
        COUNT(CASE WHEN status = 'pending' THEN 1 END) as pending_total,
        COUNT(CASE WHEN status = 'published_to_sourcing' THEN 1 END) as published_total,
        COALESCE(SUM(estimated_cost), 0) as total_val
        FROM operational_supply_requests
        WHERE COALESCE(is_archived, 0) = 0");
    $statsRow = $statsStmt->fetch(PDO::FETCH_ASSOC);
    if ($statsRow) {
        $totalRequests = (int)$statsRow['total'];
        $fleetCount = (int)$statsRow['fleet_total'];
        $tourCount = (int)$statsRow['tour_total'];
        $pendingCount = (int)$statsRow['pending_total'];
        $publishedCount = (int)$statsRow['published_total'];
        $totalEstimatedValue = (float)$statsRow['total_val'];
    }
} catch (Throwable $t) {}

$categoryMeta = [
    'vehicle part' => ['name' => 'Vehicle Part', 'icon' => 'fa-bus', 'color' => '#2563EB', 'bg' => '#EFF6FF', 'border' => '#BFDBFE'],
    'office supply' => ['name' => 'Office Supply', 'icon' => 'fa-paperclip', 'color' => '#059669', 'bg' => '#ECFDF5', 'border' => '#A7F3D0'],
    'uniforms' => ['name' => 'Uniforms', 'icon' => 'fa-tshirt', 'color' => '#7C3AED', 'bg' => '#F5F3FF', 'border' => '#DDD6FE'],
    'package' => ['name' => 'Package', 'icon' => 'fa-box-open', 'color' => '#D97706', 'bg' => '#FFFBEB', 'border' => '#FDE68A'],
];
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?php echo htmlspecialchars($theme); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fleet &amp; Tour Operations Supply Portal - Admin Hub</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary: #2563EB;
            --primary-dark: #1D4ED8;
            --accent: #059669;
            --fleet: #2563EB;
            --tour: #7C3AED;
            --bg: #F8FAFC;
            --card: #FFFFFF;
            --text: #1E293B;
            --secondary-text: #64748B;
            --border: #E2E8F0;
            --radius: 12px;
            --radius-sm: 8px;
            --shadow: 0 1px 3px rgba(0,0,0,0.06);
            --shadow-lg: 0 10px 25px rgba(0,0,0,0.08);
            --transition: all 0.2s ease-in-out;
        }
        [data-theme="dark"] {
            --bg: #0F172A;
            --card: #1E293B;
            --text: #F8FAFC;
            --secondary-text: #94A3B8;
            --border: #334155;
            --shadow: 0 1px 3px rgba(0,0,0,0.3);
            --shadow-lg: 0 10px 25px rgba(0,0,0,0.4);
        }
        * { margin:0; padding:0; box-sizing:border-box; }
        body { font-family: 'Poppins', sans-serif; background: var(--bg); color: var(--text); line-height: 1.6; min-height: 100vh; }
        .app-container { display: flex; min-height: 100vh; }
        .main-content { flex: 1; margin-left: 280px; padding: 28px 36px 60px; max-width: 1600px; }
        @media (max-width: 768px) { .main-content { margin-left: 0; padding: 16px; } }

        /* Header Banner */
        .portal-header {
            background: linear-gradient(135deg, #0F172A 0%, #1E1B4B 45%, #2563EB 100%);
            border-radius: 16px;
            padding: 28px 32px;
            color: #ffffff;
            margin-bottom: 24px;
            box-shadow: 0 10px 25px rgba(15, 23, 42, 0.25);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
        }
        .portal-header h1 { font-size: 22px; font-weight: 700; margin-bottom: 6px; display: flex; align-items: center; gap: 12px; }
        .portal-header p { color: #CBD5E1; font-size: 13.5px; max-width: 780px; line-height: 1.5; }
        .portal-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        .btn-post {
            background: #2563EB;
            color: #ffffff;
            border: 1px solid #3B82F6;
            padding: 10px 20px;
            border-radius: 8px;
            font-size: 13.5px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.3);
            transition: var(--transition);
        }
        .btn-post:hover { background: #1D4ED8; transform: translateY(-1px); }
        .btn-secondary-link {
            background: rgba(255, 255, 255, 0.12);
            backdrop-filter: blur(8px);
            border: 1px solid rgba(255, 255, 255, 0.25);
            color: #ffffff;
            padding: 10px 18px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: var(--transition);
        }
        .btn-secondary-link:hover { background: rgba(255, 255, 255, 0.2); }

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 16px;
            margin-bottom: 24px;
        }
        .stat-card {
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
        .stat-card:hover { transform: translateY(-2px); box-shadow: var(--shadow-lg); }
        .stat-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            flex-shrink: 0;
        }
        .stat-info h3 { font-size: 11.5px; font-weight: 600; color: var(--secondary-text); text-transform: uppercase; letter-spacing: 0.5px; }
        .stat-info .stat-value { font-size: 22px; font-weight: 800; color: var(--text); margin-top: 2px; }

        /* Module Tabs */
        .module-tabs {
            display: flex;
            gap: 10px;
            margin-bottom: 20px;
            flex-wrap: wrap;
        }
        .module-tab {
            padding: 10px 18px;
            border-radius: 8px;
            text-decoration: none;
            font-size: 13.5px;
            font-weight: 600;
            color: var(--secondary-text);
            background: var(--card);
            border: 1px solid var(--border);
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: var(--transition);
        }
        .module-tab:hover { color: var(--primary); border-color: var(--primary); }
        .module-tab.active { background: var(--primary); color: #ffffff; border-color: var(--primary); box-shadow: 0 4px 12px rgba(37, 99, 235, 0.25); }
        .module-tab.active-fleet { background: #2563EB; color: #fff; border-color: #2563EB; }
        .module-tab.active-tour { background: #7C3AED; color: #fff; border-color: #7C3AED; }

        /* Filter Toolbar */
        .filter-toolbar {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 16px 20px;
            margin-bottom: 24px;
            box-shadow: var(--shadow);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 14px;
        }
        .filter-group { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
        .filter-select {
            padding: 8px 14px;
            border-radius: 8px;
            border: 1px solid var(--border);
            background: var(--bg);
            color: var(--text);
            font-size: 13px;
            font-weight: 500;
            outline: none;
        }
        .search-box {
            position: relative;
            display: flex;
            align-items: center;
        }
        .search-box input {
            padding: 8px 14px 8px 36px;
            border-radius: 8px;
            border: 1px solid var(--border);
            background: var(--bg);
            color: var(--text);
            font-size: 13px;
            width: 260px;
            outline: none;
        }
        .search-box i {
            position: absolute;
            left: 12px;
            color: var(--secondary-text);
            font-size: 13px;
        }

        /* Requests Table Card */
        .table-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            overflow: hidden;
        }
        .table-header {
            padding: 18px 24px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .table-header h2 { font-size: 16px; font-weight: 700; display: flex; align-items: center; gap: 8px; }
        .custom-table { width: 100%; border-collapse: collapse; font-size: 13px; text-align: left; }
        .custom-table th { background: var(--bg); padding: 12px 18px; font-weight: 600; color: var(--secondary-text); border-bottom: 1px solid var(--border); font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; }
        .custom-table td { padding: 14px 18px; border-bottom: 1px solid var(--border); vertical-align: middle; }
        .custom-table tr:last-child td { border-bottom: none; }
        .custom-table tr:hover td { background: rgba(37, 99, 235, 0.02); }

        /* Badges */
        .module-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 11.5px;
            font-weight: 700;
        }
        .module-fleet { background: #EFF6FF; color: #1D4ED8; border: 1px solid #BFDBFE; }
        .module-tour { background: #F5F3FF; color: #6D28D9; border: 1px solid #DDD6FE; }

        .cat-badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 600;
            text-transform: capitalize;
        }

        .urgency-badge {
            display: inline-block; padding: 2px 8px; border-radius: 6px; font-size: 10.5px; font-weight: 700; text-transform: uppercase;
        }
        .urgency-critical { background: #FEE2E2; color: #DC2626; border: 1px solid #FECACA; }
        .urgency-urgent { background: #FEF3C7; color: #D97706; border: 1px solid #FDE68A; }
        .urgency-normal { background: #EFF6FF; color: #2563EB; border: 1px solid #BFDBFE; }

        .status-pill {
            display: inline-flex; align-items: center; gap: 4px; padding: 3px 8px; border-radius: 6px; font-size: 11px; font-weight: 600; text-transform: uppercase;
        }
        .status-pending { background: #FEF3C7; color: #B45309; }
        .status-approved { background: #E0E7FF; color: #4338CA; }
        .status-published { background: #DCFCE7; color: #15803D; }
        .status-rejected { background: #FEE2E2; color: #B91C1C; }

        .action-btn-group { display: flex; gap: 6px; align-items: center; }
        .btn-action {
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            border: none;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            text-decoration: none;
            transition: var(--transition);
        }
        .btn-action-publish { background: #2563EB; color: #fff; }
        .btn-action-publish:hover { background: #1D4ED8; }
        .btn-action-direct { background: #10B981; color: #fff; }
        .btn-action-direct:hover { background: #059669; }
        .btn-action-reject { background: #EF4444; color: #fff; }
        .btn-action-reject:hover { background: #DC2626; }
        .btn-action-view { background: rgba(100, 116, 139, 0.12); color: var(--text); border: 1px solid var(--border); }
        .btn-action-view:hover { background: rgba(100, 116, 139, 0.2); }

        /* Modal Styles */
        .modal {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.65);
            backdrop-filter: blur(4px);
            z-index: 9999;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .modal.active { display: flex; }
        .modal-content {
            background: var(--card);
            border-radius: 16px;
            max-width: 650px;
            width: 100%;
            border: 1px solid var(--border);
            box-shadow: 0 20px 40px rgba(0,0,0,0.25);
            max-height: 90vh;
            overflow-y: auto;
        }
        .modal-header {
            padding: 20px 24px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .modal-header h3 { font-size: 17px; font-weight: 700; }
        .modal-close { background: none; border: none; font-size: 18px; color: var(--secondary-text); cursor: pointer; }
        .modal-body { padding: 24px; }
        .modal-footer {
            padding: 16px 24px;
            border-top: 1px solid var(--border);
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            background: var(--bg);
            border-bottom-left-radius: 16px;
            border-bottom-right-radius: 16px;
        }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 16px; }
        .form-group { margin-bottom: 16px; }
        .form-group label { display: block; font-size: 12.5px; font-weight: 600; margin-bottom: 6px; color: var(--text); }
        .form-group input, .form-group select, .form-group textarea {
            width: 100%;
            padding: 10px 14px;
            border-radius: 8px;
            border: 1px solid var(--border);
            background: var(--bg);
            color: var(--text);
            font-size: 13px;
            font-family: inherit;
            outline: none;
        }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { border-color: var(--primary); }

        .alert-bar { padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; font-size: 13px; display: flex; align-items: center; gap: 10px; }
        .alert-success { background: #DCFCE7; color: #15803D; border: 1px solid #BBF7D0; }
        .alert-error { background: #FEE2E2; color: #B91C1C; border: 1px solid #FECACA; }
        .alert-info { background: #EFF6FF; color: #1E40AF; border: 1px solid #BFDBFE; }
    </style>
</head>
<body>
    <div class="app-container">
        <!-- Sidebar Navigation -->
        <?php require_once __DIR__ . '/partials/sidebar.php'; ?>

        <main class="main-content">
            <!-- Header Banner -->
            <div class="portal-header">
                <div>
                    <h1><i class="fas fa-boxes-packing"></i> Fleet &amp; Tour Operations Supply Portal</h1>
                    <p>
                        Authorized Operations Intake Hub for <strong>Admin &amp; Super Admin</strong>. Receives, reviews, and dispatches supply demands from the <strong>Fleet &amp; Transportation Module</strong> and <strong>Tour Operation &amp; Booking Module</strong> directly to SCM Vendor Sourcing and Bidding.
                    </p>
                </div>
                <div class="portal-actions">
                    <a href="admin-sourcing.php" class="btn-secondary-link" title="Open Admin Sourcing Portal">
                        <i class="fas fa-bullhorn"></i> Admin Sourcing Portal
                    </a>
                    <a href="bidding.php" class="btn-secondary-link" title="Freight Bidding & Tenders">
                        <i class="fas fa-gavel"></i> Bidding Module
                    </a>
                </div>
            </div>

            <!-- Alerts -->
            <?php if (!empty($_SESSION['success'])): ?>
                <div class="alert-bar alert-success">
                    <i class="fas fa-check-circle"></i> <?php echo $_SESSION['success']; unset($_SESSION['success']); ?>
                </div>
            <?php endif; ?>
            <?php if (!empty($_SESSION['info'])): ?>
                <div class="alert-bar alert-info">
                    <i class="fas fa-info-circle"></i> <?php echo $_SESSION['info']; unset($_SESSION['info']); ?>
                </div>
            <?php endif; ?>
            <?php if (!empty($error)): ?>
                <div class="alert-bar alert-error">
                    <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($error); ?>
                </div>
            <?php endif; ?>

            <!-- Workflow Summary Banner -->
            <div style="background: var(--card); border: 1px solid var(--border); border-radius: var(--radius); padding: 14px 20px; margin-bottom: 24px; display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap;">
                <div style="display: flex; align-items: center; gap: 12px;">
                    <span style="width: 32px; height: 32px; border-radius: 50%; background: #EFF6FF; color: var(--primary); display: flex; align-items: center; justify-content: center; font-size: 14px;"><i class="fas fa-route"></i></span>
                    <span style="font-size: 13px; color: var(--secondary-text);">
                        <strong style="color: var(--text);">Connected Operational Workflow:</strong> 
                        Fleet &amp; Tour Ops submit needed supplies &rarr; Admin reviews &amp; approves &rarr; Auto-publishes to Vendor Portal &rarr; Suppliers submit bids &rarr; Evaluation in Bidding module.
                    </span>
                </div>
                <div>
                    <a href="corporate-requisitions.php" style="color: var(--primary); font-size: 13px; font-weight: 600; text-decoration: none;">
                        Corporate Requisitions (Finance &amp; Admin) <i class="fas fa-arrow-right"></i>
                    </a>
                </div>
            </div>

            <!-- Stats Overview -->
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-icon" style="background: #EFF6FF; color: #2563EB;">
                        <i class="fas fa-clipboard-list"></i>
                    </div>
                    <div class="stat-info">
                        <h3>Total Supply Requests</h3>
                        <div class="stat-value"><?php echo number_format($totalRequests); ?></div>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon" style="background: #EFF6FF; color: #1D4ED8;">
                        <i class="fas fa-bus"></i>
                    </div>
                    <div class="stat-info">
                        <h3>Fleet &amp; Transportation</h3>
                        <div class="stat-value"><?php echo number_format($fleetCount); ?></div>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon" style="background: #F5F3FF; color: #7C3AED;">
                        <i class="fas fa-map-marked-alt"></i>
                    </div>
                    <div class="stat-info">
                        <h3>Tour Operation &amp; Booking</h3>
                        <div class="stat-value"><?php echo number_format($tourCount); ?></div>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon" style="background: #FEF3C7; color: #B45309;">
                        <i class="fas fa-hourglass-half"></i>
                    </div>
                    <div class="stat-info">
                        <h3>Pending Review</h3>
                        <div class="stat-value"><?php echo number_format($pendingCount); ?></div>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon" style="background: #DCFCE7; color: #15803D;">
                        <i class="fas fa-coins"></i>
                    </div>
                    <div class="stat-info">
                        <h3>Total Est. Demand Value</h3>
                        <div class="stat-value">₱<?php echo number_format($totalEstimatedValue, 2); ?></div>
                    </div>
                </div>
            </div>

            <!-- Module Navigation Tabs -->
            <div class="module-tabs">
                <a href="operational-supply-requests.php?module=all&category=<?php echo urlencode($filterCategory); ?>&status=<?php echo urlencode($filterStatus); ?>" 
                   class="module-tab <?php echo $filterModule === 'all' ? 'active' : ''; ?>">
                    <i class="fas fa-th-large"></i> All Inbound Modules (<?php echo $totalRequests; ?>)
                </a>
                <a href="operational-supply-requests.php?module=fleet_transportation&category=<?php echo urlencode($filterCategory); ?>&status=<?php echo urlencode($filterStatus); ?>" 
                   class="module-tab <?php echo $filterModule === 'fleet_transportation' ? 'active-fleet' : ''; ?>">
                    <i class="fas fa-bus"></i> Fleet &amp; Transportation Module (<?php echo $fleetCount; ?>)
                </a>
                <a href="operational-supply-requests.php?module=tour_operations&category=<?php echo urlencode($filterCategory); ?>&status=<?php echo urlencode($filterStatus); ?>" 
                   class="module-tab <?php echo $filterModule === 'tour_operations' ? 'active-tour' : ''; ?>">
                    <i class="fas fa-compass"></i> Tour Operation &amp; Booking Module (<?php echo $tourCount; ?>)
                </a>
            </div>

            <!-- Filter Toolbar -->
            <div class="filter-toolbar">
                <form method="GET" action="operational-supply-requests.php" class="filter-group" id="filterForm">
                    <input type="hidden" name="module" value="<?php echo htmlspecialchars($filterModule); ?>">
                    
                    <div>
                        <select name="category" class="filter-select" onchange="document.getElementById('filterForm').submit()">
                            <option value="all" <?php echo $filterCategory === 'all' ? 'selected' : ''; ?>>All Supply Categories</option>
                            <option value="vehicle part" <?php echo $filterCategory === 'vehicle part' ? 'selected' : ''; ?>>Vehicle Part</option>
                            <option value="office supply" <?php echo $filterCategory === 'office supply' ? 'selected' : ''; ?>>Office Supply</option>
                            <option value="uniforms" <?php echo $filterCategory === 'uniforms' ? 'selected' : ''; ?>>Uniforms</option>
                            <option value="package" <?php echo $filterCategory === 'package' ? 'selected' : ''; ?>>Package</option>
                        </select>
                    </div>

                    <div>
                        <select name="status" class="filter-select" onchange="document.getElementById('filterForm').submit()">
                            <option value="all" <?php echo $filterStatus === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                            <option value="pending" <?php echo $filterStatus === 'pending' ? 'selected' : ''; ?>>Pending Admin Review</option>
                            <option value="published_to_sourcing" <?php echo $filterStatus === 'published_to_sourcing' ? 'selected' : ''; ?>>Published to Sourcing</option>
                            <option value="approved" <?php echo $filterStatus === 'approved' ? 'selected' : ''; ?>>Approved (Direct Stock)</option>
                            <option value="rejected" <?php echo $filterStatus === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                        </select>
                    </div>

                    <div class="search-box">
                        <i class="fas fa-search"></i>
                        <input type="text" name="search" value="<?php echo htmlspecialchars($search); ?>" placeholder="Search item, code, destination...">
                    </div>

                    <button type="submit" class="btn-action btn-action-view" style="padding: 8px 14px;">Filter</button>
                    <?php if ($filterModule !== 'all' || $filterCategory !== 'all' || $filterStatus !== 'all' || !empty($search)): ?>
                        <a href="operational-supply-requests.php" class="btn-action btn-action-view" style="padding: 8px 14px; text-decoration: none;">Reset</a>
                    <?php endif; ?>
                </form>

                <div style="font-size: 13px; color: var(--secondary-text);">
                    Showing <strong><?php echo count($requests); ?></strong> requests
                </div>
            </div>

            <!-- Table Card -->
            <div class="table-card">
                <div class="table-header">
                    <h2><i class="fas fa-inbox"></i> Inbound Operational Supply Requests</h2>
                    <span style="font-size: 12.5px; color: var(--secondary-text);">Strictly authorized for Admin &amp; Super Admin review</span>
                </div>
                <div style="overflow-x: auto;">
                    <table class="custom-table">
                        <thead>
                            <tr>
                                <th>Request Code</th>
                                <th>Source Module</th>
                                <th>Category</th>
                                <th>Item Description &amp; Scope</th>
                                <th>Qty &amp; Unit</th>
                                <th>Est. Cost</th>
                                <th>Destination Hub</th>
                                <th>Urgency</th>
                                <th>Status / Tender</th>
                                <th>Requested By</th>
                                <th style="text-align: right;">Admin Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($requests)): ?>
                                <tr>
                                    <td colspan="11" style="text-align: center; padding: 48px; color: var(--secondary-text);">
                                        <i class="fas fa-box-open" style="font-size: 36px; margin-bottom: 12px; display: block; opacity: 0.5;"></i>
                                        No operational supply requests found matching your filters.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($requests as $r): 
                                    $catInfo = $categoryMeta[$r['category']] ?? ['name' => ucfirst($r['category']), 'icon' => 'fa-box', 'color' => '#64748B', 'bg' => '#F1F5F9', 'border' => '#CBD5E1'];
                                    $isFleet = ($r['source_module'] === 'fleet_transportation');
                                ?>
                                <tr>
                                    <td>
                                        <strong style="color: var(--primary);"><?php echo htmlspecialchars($r['request_code']); ?></strong>
                                        <div style="font-size: 11px; color: var(--secondary-text);"><?php echo date('M d, Y', strtotime($r['created_at'])); ?></div>
                                    </td>
                                    <td>
                                        <?php if ($isFleet): ?>
                                            <span class="module-badge module-fleet">
                                                <i class="fas fa-bus"></i> Fleet &amp; Transport
                                            </span>
                                        <?php else: ?>
                                            <span class="module-badge module-tour">
                                                <i class="fas fa-compass"></i> Tour Ops &amp; Booking
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="cat-badge" style="background: <?php echo $catInfo['bg']; ?>; color: <?php echo $catInfo['color']; ?>; border: 1px solid <?php echo $catInfo['border']; ?>;">
                                            <i class="fas <?php echo $catInfo['icon']; ?>"></i> <?php echo $catInfo['name']; ?>
                                        </span>
                                    </td>
                                    <td style="max-width: 260px;">
                                        <div style="font-weight: 600; color: var(--text); line-height: 1.3;"><?php echo htmlspecialchars($r['item_name']); ?></div>
                                        <?php if (!empty($r['justification'])): ?>
                                            <div style="font-size: 11.5px; color: var(--secondary-text); margin-top: 3px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;" title="<?php echo htmlspecialchars($r['justification']); ?>">
                                                <i class="fas fa-info-circle"></i> <?php echo htmlspecialchars($r['justification']); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <strong><?php echo number_format($r['quantity_needed']); ?></strong> 
                                        <span style="font-size: 11.5px; color: var(--secondary-text);"><?php echo htmlspecialchars($r['unit_measure']); ?></span>
                                    </td>
                                    <td>
                                        <strong style="color: #059669;">₱<?php echo number_format((float)$r['estimated_cost'], 2); ?></strong>
                                    </td>
                                    <td>
                                        <span style="font-size: 12px; color: var(--text); display: inline-flex; align-items: center; gap: 4px;">
                                            <i class="fas fa-location-dot" style="color: #EF4444; font-size: 11px;"></i>
                                            <?php echo htmlspecialchars($r['destination']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="urgency-badge urgency-<?php echo htmlspecialchars($r['urgency']); ?>">
                                            <?php echo htmlspecialchars($r['urgency']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($r['status'] === 'published_to_sourcing'): ?>
                                            <span class="status-pill status-published">
                                                <i class="fas fa-bullhorn"></i> In Sourcing
                                            </span>
                                            <?php if (!empty($r['linked_tender_code'])): ?>
                                                <div style="font-size: 11px; margin-top: 4px;">
                                                    <a href="admin-sourcing.php" style="color: var(--primary); text-decoration: none; font-weight: 600;">
                                                        <?php echo htmlspecialchars($r['linked_tender_code']); ?>
                                                    </a>
                                                    <?php if ((int)$r['bids_count'] > 0): ?>
                                                        <a href="bidding.php" style="color: #059669; font-weight: 700; text-decoration: none; margin-left: 4px;">
                                                            (<?php echo (int)$r['bids_count']; ?> bids)
                                                        </a>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endif; ?>
                                        <?php elseif ($r['status'] === 'approved'): ?>
                                            <span class="status-pill status-approved">
                                                <i class="fas fa-check"></i> Approved
                                            </span>
                                        <?php elseif ($r['status'] === 'rejected'): ?>
                                            <span class="status-pill status-rejected">
                                                <i class="fas fa-ban"></i> Rejected
                                            </span>
                                        <?php else: ?>
                                            <span class="status-pill status-pending">
                                                <i class="fas fa-clock"></i> Pending Review
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-size: 12px; font-weight: 500;"><?php echo htmlspecialchars($r['requested_by']); ?></div>
                                    </td>
                                    <td style="text-align: right;">
                                        <div class="action-btn-group" style="justify-content: flex-end;">
                                            <?php if ($r['status'] === 'pending'): ?>
                                                <button type="button" class="btn-action btn-action-publish" 
                                                        onclick="openPublishModal(<?php echo (int)$r['id']; ?>, '<?php echo htmlspecialchars(addslashes($r['item_name'])); ?>', <?php echo (float)$r['estimated_cost']; ?>, '<?php echo htmlspecialchars($r['category']); ?>')"
                                                        title="Approve & broadcast directly to Vendor Sourcing Portal">
                                                    <i class="fas fa-bullhorn"></i> Publish to Sourcing
                                                </button>
                                                <form method="POST" action="operational-supply-requests.php?action=approve_direct" style="display:inline;" onsubmit="return confirm('Approve this request for direct warehouse fulfillment?');">
                                                    <input type="hidden" name="request_id" value="<?php echo (int)$r['id']; ?>">
                                                    <button type="submit" class="btn-action btn-action-direct" title="Approve for direct internal stock dispatch">
                                                        <i class="fas fa-check"></i>
                                                    </button>
                                                </form>
                                                <button type="button" class="btn-action btn-action-reject" 
                                                        onclick="openRejectModal(<?php echo (int)$r['id']; ?>, '<?php echo htmlspecialchars(addslashes($r['item_name'])); ?>')"
                                                        title="Reject Request">
                                                    <i class="fas fa-times"></i>
                                                </button>
                                            <?php elseif ($r['status'] === 'published_to_sourcing'): ?>
                                                <a href="admin-sourcing.php" class="btn-action btn-action-view" title="View in Admin Sourcing Portal">
                                                    <i class="fas fa-external-link-alt"></i> Sourcing
                                                </a>
                                                <a href="bidding.php" class="btn-action btn-action-view" style="color: var(--primary);" title="View incoming supplier bids in Bidding module">
                                                    <i class="fas fa-gavel"></i> Bids
                                                </a>
                                            <?php else: ?>
                                                <span style="font-size: 11.5px; color: var(--secondary-text); font-style: italic;">Processed</span>
                                            <?php endif; ?>
                                            <form method="POST" action="operational-supply-requests.php?action=archive" style="display:inline;" onsubmit="return confirm('Archive this supply request? It will be moved to Archive Management.');">
                                                <input type="hidden" name="request_id" value="<?php echo (int)$r['id']; ?>">
                                                <button type="submit" class="btn-action btn-action-view" style="color: #64748B;" title="Archive Request">
                                                    <i class="fas fa-archive"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>

    <!-- MODAL 1: Publish to Vendor Sourcing -->
    <div class="modal" id="publishModal">
        <div class="modal-content">
            <div class="modal-header">
                <h3><i class="fas fa-bullhorn" style="color: var(--primary);"></i> Broadcast to Vendor Portal</h3>
                <button type="button" class="modal-close" onclick="closePublishModal()">&times;</button>
            </div>
            <form method="POST" action="operational-supply-requests.php?action=publish_to_sourcing">
                <input type="hidden" name="request_id" id="publishReqId">
                <div class="modal-body">
                    <p style="font-size: 13.5px; color: var(--secondary-text); margin-bottom: 16px;">
                        Publishing this request will immediately create an active sourcing tender in the <strong>Vendor Portal</strong> organized under its category. Verified suppliers will be able to submit competitive price quotes which will flow directly into <strong>Bidding (bidding.php)</strong>.
                    </p>

                    <div style="background: var(--bg); border: 1px solid var(--border); border-radius: 8px; padding: 12px 16px; margin-bottom: 16px;">
                        <div style="font-size: 11px; text-transform: uppercase; color: var(--secondary-text); font-weight: 700;">Supply Item:</div>
                        <div id="publishItemName" style="font-weight: 700; font-size: 15px; color: var(--text);"></div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Target / Benchmark Benchmark Rate (₱) *</label>
                            <input type="number" step="0.01" min="0.01" name="target_rate" id="publishTargetRate" required>
                        </div>
                        <div class="form-group">
                            <label>Bidding Window Duration (Days) *</label>
                            <input type="number" name="deadline_days" value="14" min="3" max="60" required>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-action btn-action-view" onclick="closePublishModal()">Cancel</button>
                    <button type="submit" class="btn-post" style="background: #059669; border-color: #059669;">
                        <i class="fas fa-paper-plane"></i> Publish to Vendor Portal Now
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 3: Reject Request -->
    <div class="modal" id="rejectModal">
        <div class="modal-content" style="max-width: 480px;">
            <div class="modal-header">
                <h3><i class="fas fa-ban" style="color: #EF4444;"></i> Reject Supply Request</h3>
                <button type="button" class="modal-close" onclick="closeRejectModal()">&times;</button>
            </div>
            <form method="POST" action="operational-supply-requests.php?action=reject">
                <input type="hidden" name="request_id" id="rejectReqId">
                <div class="modal-body">
                    <p style="font-size: 13.5px; color: var(--secondary-text); margin-bottom: 14px;">
                        Please enter the reason for rejecting <strong id="rejectItemName" style="color: var(--text);"></strong>:
                    </p>
                    <div class="form-group">
                        <textarea name="rejection_reason" rows="3" required placeholder="e.g. Redundant stock already present in regional hub, budget ceiling exceeded, or duplicate requisition..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-action btn-action-view" onclick="closeRejectModal()">Cancel</button>
                    <button type="submit" class="btn-action btn-action-reject" style="padding: 10px 18px;">
                        <i class="fas fa-times-circle"></i> Confirm Rejection
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openPublishModal(id, itemName, estimatedCost, category) {
            document.getElementById('publishReqId').value = id;
            document.getElementById('publishItemName').innerText = itemName;
            document.getElementById('publishTargetRate').value = (estimatedCost > 0 ? estimatedCost : 5000).toFixed(2);
            document.getElementById('publishModal').classList.add('active');
        }
        function closePublishModal() {
            document.getElementById('publishModal').classList.remove('active');
        }

        function openRejectModal(id, itemName) {
            document.getElementById('rejectReqId').value = id;
            document.getElementById('rejectItemName').innerText = itemName;
            document.getElementById('rejectModal').classList.add('active');
        }
        function closeRejectModal() {
            document.getElementById('rejectModal').classList.remove('active');
        }

        // Close on escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closePublishModal();
                closeRejectModal();
            }
        });
    </script>
</body>
</html>
