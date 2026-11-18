<?php
// admin/corporate-requisitions.php
// Dedicated Portal exclusively for Admin and Super Admin to request financial allocations
// in the Finance Module and personnel/employees in the Facilities & Administration Module.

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
        $pdo->exec("CREATE TABLE IF NOT EXISTS corporate_interdepartmental_requests (
            id BIGSERIAL PRIMARY KEY,
            request_code VARCHAR(50) UNIQUE NOT NULL,
            target_module VARCHAR(50) NOT NULL,
            request_type VARCHAR(100) NOT NULL,
            title VARCHAR(255) NOT NULL,
            amount_requested NUMERIC(15,2) DEFAULT 0.00,
            headcount_requested INTEGER DEFAULT 0,
            required_date DATE NULL,
            urgency VARCHAR(50) DEFAULT 'normal',
            department_unit VARCHAR(150) NOT NULL,
            justification TEXT NULL,
            status VARCHAR(50) DEFAULT 'pending',
            approved_by BIGINT NULL,
            approval_notes TEXT NULL,
            created_by BIGINT NULL,
            created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
        )");
    }
} catch (Throwable $t) {}

// ── Handle Actions ──────────────────────────────────────────────────────────
$action = $_GET['action'] ?? '';

// 1. Create New Corporate Requisition (Finance or Facilities/Admin)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'create') {
    $targetModule = trim($_POST['target_module'] ?? 'facilities_admin');
    $requestType = trim($_POST['request_type'] ?? '');
    $title = trim($_POST['title'] ?? '');
    $amountRequested = ($targetModule === 'finance') ? max(0.00, (float)($_POST['amount_requested'] ?? 0)) : 0.00;
    $headcountRequested = ($targetModule === 'facilities_admin') ? max(0, (int)($_POST['headcount_requested'] ?? 0)) : 0;
    $requiredDate = ($targetModule === 'facilities_admin' && !empty($_POST['required_date_fac']))
        ? trim($_POST['required_date_fac'])
        : (!empty($_POST['required_date']) ? trim($_POST['required_date']) : date('Y-m-d', strtotime('+7 days')));
    $urgency = trim($_POST['urgency'] ?? 'normal');
    $departmentUnit = 'Supply Chain & Inventory Employee';
    $justification = trim($_POST['justification'] ?? '');

    $validModules = ['finance', 'facilities_admin'];
    if (!in_array($targetModule, $validModules, true)) {
        $error = 'Invalid target module specified.';
    } elseif (empty($title)) {
        $error = 'Please enter a descriptive requisition title.';
    } elseif ($targetModule === 'finance' && $amountRequested <= 0) {
        $error = 'Please specify a valid financial amount (₱) requested.';
    } elseif ($targetModule === 'facilities_admin' && $headcountRequested <= 0) {
        $error = 'Please specify the headcount of personnel/employees requested.';
    } else {
        try {
            $prefix = ($targetModule === 'finance') ? 'CRQ-FIN-' : 'CRQ-FAC-';
            $requestCode = $prefix . date('Ym') . '-' . strtoupper(substr(uniqid(), -4));

            $stmt = $pdo->prepare("INSERT INTO corporate_interdepartmental_requests (
                request_code, target_module, request_type, title,
                amount_requested, headcount_requested, required_date,
                urgency, department_unit, justification, status, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)");

            $stmt->execute([
                $requestCode, $targetModule, $requestType, $title,
                $amountRequested, $headcountRequested, $requiredDate,
                $urgency, $departmentUnit, $justification, $currentUserId
            ]);

            logAudit($currentUserId, 'create_corporate_requisition', 'interdepartmental', "Submitted corporate requisition: $title ($requestCode) targeting $targetModule");

            $_SESSION['success'] = "Corporate requisition <strong>" . htmlspecialchars($title) . "</strong> ($requestCode) has been submitted successfully to the " . ($targetModule === 'finance' ? 'Finance Module' : 'Facilities & Administration Module') . ".";
            header('Location: corporate-requisitions.php');
            exit();
        } catch (Throwable $e) {
            $error = 'Failed to submit requisition: ' . $e->getMessage();
        }
    }
}

// 2. Approve Requisition
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'approve') {
    $reqId = (int)($_POST['request_id'] ?? 0);
    $notes = trim($_POST['approval_notes'] ?? 'Approved by Executive Admin.');
    try {
        $stmt = $pdo->prepare("UPDATE corporate_interdepartmental_requests SET status = 'approved', approved_by = ?, approval_notes = ? WHERE id = ?");
        $stmt->execute([$currentUserId, $notes, $reqId]);
        logAudit($currentUserId, 'approve_corporate_requisition', 'interdepartmental', "Approved corporate requisition ID $reqId");
        $_SESSION['success'] = "Requisition approved successfully. Ready for disbursement/fulfillment.";
        header('Location: corporate-requisitions.php');
        exit();
    } catch (Throwable $e) {
        $error = 'Error approving requisition: ' . $e->getMessage();
    }
}

// 3. Mark Disbursed / Fulfilled
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'complete') {
    $reqId = (int)($_POST['request_id'] ?? 0);
    $completionStatus = trim($_POST['status'] ?? 'fulfilled'); // 'disbursed' or 'fulfilled'
    $notes = trim($_POST['completion_notes'] ?? 'Resource successfully allocated.');

    if (!in_array($completionStatus, ['disbursed', 'fulfilled'], true)) {
        $completionStatus = 'fulfilled';
    }

    try {
        $stmt = $pdo->prepare("UPDATE corporate_interdepartmental_requests SET status = ?, approval_notes = COALESCE(approval_notes, '') || ' [COMPLETED: ' || ? || ']' WHERE id = ?");
        $stmt->execute([$completionStatus, $notes, $reqId]);
        logAudit($currentUserId, 'complete_corporate_requisition', 'interdepartmental', "Marked requisition ID $reqId as $completionStatus");
        $_SESSION['success'] = "Requisition marked as <strong>" . ucfirst($completionStatus) . "</strong>.";
        header('Location: corporate-requisitions.php');
        exit();
    } catch (Throwable $e) {
        $error = 'Error completing requisition: ' . $e->getMessage();
    }
}

// 4. Reject Requisition
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'reject') {
    $reqId = (int)($_POST['request_id'] ?? 0);
    $reason = trim($_POST['rejection_reason'] ?? 'Declined by Administration.');
    try {
        $stmt = $pdo->prepare("UPDATE corporate_interdepartmental_requests SET status = 'rejected', approval_notes = 'REJECTED: ' || ? WHERE id = ?");
        $stmt->execute([$reason, $reqId]);
        logAudit($currentUserId, 'reject_corporate_requisition', 'interdepartmental', "Rejected requisition ID $reqId. Reason: $reason");
        $_SESSION['info'] = "Requisition has been marked as rejected.";
        header('Location: corporate-requisitions.php');
        exit();
    } catch (Throwable $e) {
        $error = 'Error rejecting requisition: ' . $e->getMessage();
    }
}

// 5. Archive Requisition
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'archive') {
    $reqId = (int)($_POST['request_id'] ?? 0);
    try {
        $stmt = $pdo->prepare("UPDATE corporate_interdepartmental_requests SET is_archived = 1 WHERE id = ?");
        $stmt->execute([$reqId]);
        logAudit($currentUserId, 'archive_corporate_requisition', 'interdepartmental', "Archived corporate requisition ID $reqId");
        $_SESSION['success'] = "Corporate requisition archived successfully. You can review or restore it in the Archive module.";
        header('Location: corporate-requisitions.php');
        exit();
    } catch (Throwable $e) {
        $error = 'Error archiving requisition: ' . $e->getMessage();
    }
}

// ── Fetch & Filter ──────────────────────────────────────────────────────────
$filterModule = trim($_GET['module'] ?? 'all');
$filterStatus = trim($_GET['status'] ?? 'all');
$filterUrgency = trim($_GET['urgency'] ?? 'all');
$search = trim($_GET['search'] ?? '');

$sql = "SELECT r.*, u.full_name as submitter_name, a.full_name as approver_name
        FROM corporate_interdepartmental_requests r
        LEFT JOIN users u ON r.created_by = u.id
        LEFT JOIN users a ON r.approved_by = a.id
        WHERE COALESCE(r.is_archived, 0) = 0";
$params = [];

if ($filterModule !== 'all') {
    $sql .= " AND r.target_module = ?";
    $params[] = $filterModule;
}
if ($filterStatus !== 'all') {
    $sql .= " AND r.status = ?";
    $params[] = $filterStatus;
}
if ($filterUrgency !== 'all') {
    $sql .= " AND r.urgency = ?";
    $params[] = $filterUrgency;
}
if (!empty($search)) {
    $sql .= " AND (r.title ILIKE ? OR r.request_code ILIKE ? OR r.department_unit ILIKE ? OR r.request_type ILIKE ?)";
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
    $requisitions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $requisitions = [];
}

// ── Statistics ──────────────────────────────────────────────────────────────
$totalCount = 0;
$financeCount = 0;
$facilitiesCount = 0;
$pendingCount = 0;
$totalFundsRequested = 0.00;
$totalHeadcountRequested = 0;

try {
    $statSql = "SELECT 
        COUNT(*) as total,
        COUNT(CASE WHEN target_module = 'finance' THEN 1 END) as finance_total,
        COUNT(CASE WHEN target_module = 'facilities_admin' THEN 1 END) as facilities_total,
        COUNT(CASE WHEN status = 'pending' THEN 1 END) as pending_total,
        COALESCE(SUM(CASE WHEN target_module = 'finance' THEN amount_requested ELSE 0 END), 0) as total_funds,
        COALESCE(SUM(CASE WHEN target_module = 'facilities_admin' THEN headcount_requested ELSE 0 END), 0) as total_headcount
        FROM corporate_interdepartmental_requests
        WHERE COALESCE(is_archived, 0) = 0";
    $sRow = $pdo->query($statSql)->fetch(PDO::FETCH_ASSOC);
    if ($sRow) {
        $totalCount = (int)$sRow['total'];
        $financeCount = (int)$sRow['finance_total'];
        $facilitiesCount = (int)$sRow['facilities_total'];
        $pendingCount = (int)$sRow['pending_total'];
        $totalFundsRequested = (float)$sRow['total_funds'];
        $totalHeadcountRequested = (int)$sRow['total_headcount'];
    }
} catch (Throwable $t) {}
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?php echo htmlspecialchars($theme); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Corporate Requisitions Portal (Finance &amp; Facilities) - Admin Hub</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary: #2563EB;
            --primary-dark: #1D4ED8;
            --finance: #D97706;
            --facilities: #059669;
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
            background: linear-gradient(135deg, #0F172A 0%, #1E293B 40%, #047857 100%);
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
        .btn-create {
            background: #10B981;
            color: #ffffff;
            border: 1px solid #059669;
            padding: 10px 20px;
            border-radius: 8px;
            font-size: 13.5px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
            box-shadow: 0 4px 12px rgba(16, 185, 129, 0.3);
            transition: var(--transition);
        }
        .btn-create:hover { background: #059669; transform: translateY(-1px); }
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
        .module-tab.active-finance { background: #D97706; color: #fff; border-color: #D97706; box-shadow: 0 4px 12px rgba(217, 119, 6, 0.25); }
        .module-tab.active-facilities { background: #059669; color: #fff; border-color: #059669; box-shadow: 0 4px 12px rgba(5, 150, 105, 0.25); }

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

        /* Table Card */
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
        .custom-table tr:hover td { background: rgba(16, 185, 129, 0.02); }

        /* Badges */
        .target-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 11.5px;
            font-weight: 700;
        }
        .target-finance { background: #FEF3C7; color: #B45309; border: 1px solid #FDE68A; }
        .target-facilities { background: #ECFDF5; color: #047857; border: 1px solid #A7F3D0; }

        .type-pill {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 600;
            background: var(--bg);
            border: 1px solid var(--border);
            color: var(--text);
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
        .status-disbursed { background: #DCFCE7; color: #15803D; }
        .status-fulfilled { background: #D1FAE5; color: #047857; }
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
        .btn-action-approve { background: #2563EB; color: #fff; }
        .btn-action-approve:hover { background: #1D4ED8; }
        .btn-action-complete { background: #10B981; color: #fff; }
        .btn-action-complete:hover { background: #059669; }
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

        .type-toggle-btn {
            flex: 1;
            padding: 12px;
            border-radius: 8px;
            border: 1px solid var(--border);
            background: var(--bg);
            color: var(--text);
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            text-align: center;
            transition: var(--transition);
        }
        .type-toggle-btn.active-fin {
            background: #FEF3C7;
            color: #B45309;
            border-color: #F59E0B;
        }
        .type-toggle-btn.active-fac {
            background: #D1FAE5;
            color: #047857;
            border-color: #10B981;
        }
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
                    <h1><i class="fas fa-handshake"></i> Corporate Interdepartmental Requisitions Portal</h1>
                    <p>
                        Executive Portal for <strong>Admin &amp; Super Admin</strong> to request financial allocations directly from the <strong>Finance Module</strong> and personnel/employees from the <strong>Facilities &amp; Administration Module</strong>.
                    </p>
                </div>
                <div class="portal-actions">
                    <button type="button" onclick="openRequisitionModal()" class="btn-create">
                        <i class="fas fa-plus-circle"></i> New Corporate Requisition
                    </button>
                    <a href="operational-supply-requests.php" class="btn-secondary-link" title="Open Fleet & Tour Operations Supply Portal">
                        <i class="fas fa-boxes-packing"></i> Fleet &amp; Tour Supply Requests
                    </a>
                    <a href="requisitions.php" class="btn-secondary-link" title="Procurement Purchase Requisitions">
                        <i class="fas fa-clipboard-list"></i> Purchase Requisitions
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
                    <span style="width: 32px; height: 32px; border-radius: 50%; background: #ECFDF5; color: #059669; display: flex; align-items: center; justify-content: center; font-size: 14px;"><i class="fas fa-sitemap"></i></span>
                    <span style="font-size: 13px; color: var(--secondary-text);">
                        <strong style="color: var(--text);">Interdepartmental Operations Matrix:</strong> 
                        Admins request Capex/Cash Advances &rarr; Finance approves and disburses funds. Admins request drivers, guides, mechanics &amp; facilities &rarr; Facilities &amp; Administration sources and fulfills staffing.
                    </span>
                </div>
            </div>

            <!-- Stats Overview -->
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-icon" style="background: #EFF6FF; color: #2563EB;">
                        <i class="fas fa-file-invoice"></i>
                    </div>
                    <div class="stat-info">
                        <h3>Total Requisitions</h3>
                        <div class="stat-value"><?php echo number_format($totalCount); ?></div>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon" style="background: #FEF3C7; color: #D97706;">
                        <i class="fas fa-coins"></i>
                    </div>
                    <div class="stat-info">
                        <h3>Finance Module Requests</h3>
                        <div class="stat-value"><?php echo number_format($financeCount); ?></div>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon" style="background: #ECFDF5; color: #059669;">
                        <i class="fas fa-users-cog"></i>
                    </div>
                    <div class="stat-info">
                        <h3>Facilities &amp; Admin</h3>
                        <div class="stat-value"><?php echo number_format($facilitiesCount); ?></div>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon" style="background: #EFF6FF; color: #1D4ED8;">
                        <i class="fas fa-wallet"></i>
                    </div>
                    <div class="stat-info">
                        <h3>Total Funds Requested</h3>
                        <div class="stat-value">₱<?php echo number_format($totalFundsRequested, 2); ?></div>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon" style="background: #F5F3FF; color: #7C3AED;">
                        <i class="fas fa-user-plus"></i>
                    </div>
                    <div class="stat-info">
                        <h3>Total Headcount Req.</h3>
                        <div class="stat-value"><?php echo number_format($totalHeadcountRequested); ?> pax</div>
                    </div>
                </div>
            </div>

            <!-- Module Navigation Tabs -->
            <div class="module-tabs">
                <a href="corporate-requisitions.php?module=all&status=<?php echo urlencode($filterStatus); ?>&urgency=<?php echo urlencode($filterUrgency); ?>" 
                   class="module-tab <?php echo $filterModule === 'all' ? 'active' : ''; ?>">
                    <i class="fas fa-th-large"></i> All Requisitions (<?php echo $totalCount; ?>)
                </a>
                <a href="corporate-requisitions.php?module=finance&status=<?php echo urlencode($filterStatus); ?>&urgency=<?php echo urlencode($filterUrgency); ?>" 
                   class="module-tab <?php echo $filterModule === 'finance' ? 'active-finance' : ''; ?>">
                    <i class="fas fa-coins"></i> Finance Module (Financial &amp; Budget) (<?php echo $financeCount; ?>)
                </a>
                <a href="corporate-requisitions.php?module=facilities_admin&status=<?php echo urlencode($filterStatus); ?>&urgency=<?php echo urlencode($filterUrgency); ?>" 
                   class="module-tab <?php echo $filterModule === 'facilities_admin' ? 'active-facilities' : ''; ?>">
                    <i class="fas fa-building-user"></i> Facilities &amp; Administration Module (Staff &amp; Facilities) (<?php echo $facilitiesCount; ?>)
                </a>
            </div>

            <!-- Filter Toolbar -->
            <div class="filter-toolbar">
                <form method="GET" action="corporate-requisitions.php" class="filter-group" id="filterForm">
                    <input type="hidden" name="module" value="<?php echo htmlspecialchars($filterModule); ?>">
                    
                    <div>
                        <select name="status" class="filter-select" onchange="document.getElementById('filterForm').submit()">
                            <option value="all" <?php echo $filterStatus === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                            <option value="pending" <?php echo $filterStatus === 'pending' ? 'selected' : ''; ?>>Pending Approval</option>
                            <option value="approved" <?php echo $filterStatus === 'approved' ? 'selected' : ''; ?>>Approved</option>
                            <option value="disbursed" <?php echo $filterStatus === 'disbursed' ? 'selected' : ''; ?>>Disbursed (Finance)</option>
                            <option value="fulfilled" <?php echo $filterStatus === 'fulfilled' ? 'selected' : ''; ?>>Fulfilled (HR/Facilities)</option>
                            <option value="rejected" <?php echo $filterStatus === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                        </select>
                    </div>

                    <div>
                        <select name="urgency" class="filter-select" onchange="document.getElementById('filterForm').submit()">
                            <option value="all" <?php echo $filterUrgency === 'all' ? 'selected' : ''; ?>>All Urgencies</option>
                            <option value="normal" <?php echo $filterUrgency === 'normal' ? 'selected' : ''; ?>>Normal</option>
                            <option value="urgent" <?php echo $filterUrgency === 'urgent' ? 'selected' : ''; ?>>Urgent</option>
                            <option value="critical" <?php echo $filterUrgency === 'critical' ? 'selected' : ''; ?>>Critical</option>
                        </select>
                    </div>

                    <div class="search-box">
                        <i class="fas fa-search"></i>
                        <input type="text" name="search" value="<?php echo htmlspecialchars($search); ?>" placeholder="Search title, code, department...">
                    </div>

                    <button type="submit" class="btn-action btn-action-view" style="padding: 8px 14px;">Filter</button>
                    <?php if ($filterModule !== 'all' || $filterStatus !== 'all' || $filterUrgency !== 'all' || !empty($search)): ?>
                        <a href="corporate-requisitions.php" class="btn-action btn-action-view" style="padding: 8px 14px; text-decoration: none;">Reset</a>
                    <?php endif; ?>
                </form>

                <div style="font-size: 13px; color: var(--secondary-text);">
                    Showing <strong><?php echo count($requisitions); ?></strong> corporate requisitions
                </div>
            </div>

            <!-- Table Card -->
            <div class="table-card">
                <div class="table-header">
                    <h2><i class="fas fa-list-check"></i> Interdepartmental Corporate Requisitions</h2>
                    <span style="font-size: 12.5px; color: var(--secondary-text);">Restricted to Admin &amp; Super Admin</span>
                </div>
                <div style="overflow-x: auto;">
                    <table class="custom-table">
                        <thead>
                            <tr>
                                <th>Requisition Code</th>
                                <th>Target Module</th>
                                <th>Category / Type</th>
                                <th>Title &amp; Justification</th>
                                <th>Resource Requested</th>
                                <th>Dept / Division</th>
                                <th>Required Date</th>
                                <th>Urgency</th>
                                <th>Status</th>
                                <th>Approver &amp; Notes</th>
                                <th style="text-align: right;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($requisitions)): ?>
                                <tr>
                                    <td colspan="11" style="text-align: center; padding: 48px; color: var(--secondary-text);">
                                        <i class="fas fa-folder-open" style="font-size: 36px; margin-bottom: 12px; display: block; opacity: 0.5;"></i>
                                        No corporate requisitions found matching your criteria.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($requisitions as $rq): 
                                    $isFinance = ($rq['target_module'] === 'finance');
                                ?>
                                <tr>
                                    <td>
                                        <strong style="color: var(--primary);"><?php echo htmlspecialchars($rq['request_code']); ?></strong>
                                        <div style="font-size: 11px; color: var(--secondary-text);"><?php echo date('M d, Y', strtotime($rq['created_at'])); ?></div>
                                    </td>
                                    <td>
                                        <?php if ($isFinance): ?>
                                            <span class="target-badge target-finance">
                                                <i class="fas fa-coins"></i> Finance
                                            </span>
                                        <?php else: ?>
                                            <span class="target-badge target-facilities">
                                                <i class="fas fa-building-user"></i> Facilities &amp; Admin
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="type-pill"><?php echo htmlspecialchars($rq['request_type']); ?></span>
                                    </td>
                                    <td style="max-width: 250px;">
                                        <div style="font-weight: 600; color: var(--text); line-height: 1.3;"><?php echo htmlspecialchars($rq['title']); ?></div>
                                        <?php if (!empty($rq['justification'])): ?>
                                            <div style="font-size: 11.5px; color: var(--secondary-text); margin-top: 3px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;" title="<?php echo htmlspecialchars($rq['justification']); ?>">
                                                <?php echo htmlspecialchars($rq['justification']); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($isFinance): ?>
                                            <strong style="color: #D97706; font-size: 14px;">₱<?php echo number_format((float)$rq['amount_requested'], 2); ?></strong>
                                        <?php else: ?>
                                            <?php if ((int)$rq['headcount_requested'] > 0): ?>
                                                <strong style="color: #059669; font-size: 14px;"><?php echo number_format($rq['headcount_requested']); ?> Personnel</strong>
                                            <?php else: ?>
                                                <span style="font-size: 12px; color: var(--secondary-text);">Facility Service</span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span style="font-size: 12px; font-weight: 500;"><?php echo htmlspecialchars($rq['department_unit']); ?></span>
                                    </td>
                                    <td>
                                        <span style="font-size: 12px; color: var(--text);">
                                            <i class="far fa-calendar-alt" style="color: var(--secondary-text); margin-right: 3px;"></i>
                                            <?php echo !empty($rq['required_date']) ? date('M d, Y', strtotime($rq['required_date'])) : 'Flexible'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="urgency-badge urgency-<?php echo htmlspecialchars($rq['urgency']); ?>">
                                            <?php echo htmlspecialchars($rq['urgency']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($rq['status'] === 'approved'): ?>
                                            <span class="status-pill status-approved"><i class="fas fa-check"></i> Approved</span>
                                        <?php elseif ($rq['status'] === 'disbursed'): ?>
                                            <span class="status-pill status-disbursed"><i class="fas fa-hand-holding-usd"></i> Disbursed</span>
                                        <?php elseif ($rq['status'] === 'fulfilled'): ?>
                                            <span class="status-pill status-fulfilled"><i class="fas fa-user-check"></i> Fulfilled</span>
                                        <?php elseif ($rq['status'] === 'rejected'): ?>
                                            <span class="status-pill status-rejected"><i class="fas fa-times-circle"></i> Rejected</span>
                                        <?php else: ?>
                                            <span class="status-pill status-pending"><i class="fas fa-clock"></i> Pending Review</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="max-width: 180px;">
                                        <?php if (!empty($rq['approver_name'])): ?>
                                            <div style="font-size: 11.5px; font-weight: 600; color: var(--text);"><?php echo htmlspecialchars($rq['approver_name']); ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($rq['approval_notes'])): ?>
                                            <div style="font-size: 11px; color: var(--secondary-text); font-style: italic; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?php echo htmlspecialchars($rq['approval_notes']); ?>">
                                                <?php echo htmlspecialchars($rq['approval_notes']); ?>
                                            </div>
                                        <?php else: ?>
                                            <span style="font-size: 11px; color: var(--secondary-text);">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align: right;">
                                        <div class="action-btn-group" style="justify-content: flex-end;">
                                            <?php if ($rq['status'] === 'pending'): ?>
                                                <button type="button" class="btn-action btn-action-approve" 
                                                        onclick="openApproveModal(<?php echo (int)$rq['id']; ?>, '<?php echo htmlspecialchars(addslashes($rq['title'])); ?>')"
                                                        title="Approve Requisition">
                                                    <i class="fas fa-check"></i> Approve
                                                </button>
                                                <button type="button" class="btn-action btn-action-reject" 
                                                        onclick="openRejectModal(<?php echo (int)$rq['id']; ?>, '<?php echo htmlspecialchars(addslashes($rq['title'])); ?>')"
                                                        title="Reject Requisition">
                                                    <i class="fas fa-times"></i>
                                                </button>
                                            <?php elseif ($rq['status'] === 'approved'): ?>
                                                <?php if ($isFinance): ?>
                                                    <button type="button" class="btn-action btn-action-complete" 
                                                            onclick="openCompleteModal(<?php echo (int)$rq['id']; ?>, 'disbursed', '<?php echo htmlspecialchars(addslashes($rq['title'])); ?>')"
                                                            title="Mark funds as disbursed by Finance">
                                                        <i class="fas fa-hand-holding-usd"></i> Disburse Funds
                                                    </button>
                                                <?php else: ?>
                                                    <button type="button" class="btn-action btn-action-complete" 
                                                            onclick="openCompleteModal(<?php echo (int)$rq['id']; ?>, 'fulfilled', '<?php echo htmlspecialchars(addslashes($rq['title'])); ?>')"
                                                            title="Mark personnel / facilities as onboarded/fulfilled">
                                                        <i class="fas fa-user-check"></i> Mark Fulfilled
                                                    </button>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span style="font-size: 11.5px; color: var(--secondary-text); font-style: italic;">Settled</span>
                                            <?php endif; ?>
                                            <form method="POST" action="corporate-requisitions.php?action=archive" style="display:inline;" onsubmit="return confirm('Archive this corporate requisition? It will be moved to Archive Management.');">
                                                <input type="hidden" name="request_id" value="<?php echo (int)$rq['id']; ?>">
                                                <button type="submit" class="btn-action btn-action-view" style="color: #64748B;" title="Archive Requisition">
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

    <!-- MODAL 1: Create Corporate Requisition -->
    <div class="modal" id="requisitionModal">
        <div class="modal-content">
            <div class="modal-header">
                <h3><i class="fas fa-plus-circle" style="color: #10B981;"></i> New Corporate Interdepartmental Requisition</h3>
                <button type="button" class="modal-close" onclick="closeRequisitionModal()">&times;</button>
            </div>
            <form method="POST" action="corporate-requisitions.php?action=create">
                <input type="hidden" name="target_module" id="targetModuleInput" value="facilities_admin">
                <div class="modal-body">
                    <label style="font-size: 12.5px; font-weight: 600; display: block; margin-bottom: 8px;">Select Destination Department / Target Module *</label>
                    <div style="display: flex; gap: 12px; margin-bottom: 20px;">
                        <button type="button" class="type-toggle-btn" id="btnToggleFinance" onclick="selectModule('finance')">
                            <i class="fas fa-coins"></i> Finance Module (Financial &amp; Budget)
                        </button>
                        <button type="button" class="type-toggle-btn active-fac" id="btnToggleFacilities" onclick="selectModule('facilities_admin')">
                            <i class="fas fa-building-user"></i> Facilities &amp; Admin (Staff &amp; Facilities)
                        </button>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Requisition Category / Type *</label>
                            <select name="request_type" id="requestTypeSelect" required>
                                <!-- Populated dynamically by JS -->
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Requesting Unit / Division *</label>
                            <div style="position: relative;">
                                <select name="department_unit" id="departmentUnitSelect" required style="background: rgba(0, 0, 0, 0.04); cursor: not-allowed; pointer-events: none; font-weight: 500; appearance: none; -webkit-appearance: none; padding-right: 32px;" tabindex="-1" aria-readonly="true">
                                    <option value="Supply Chain & Inventory Employee" selected>Supply Chain &amp; Inventory Employee</option>
                                </select>
                                <i class="fas fa-lock" style="position: absolute; right: 12px; top: 50%; transform: translateY(-50%); font-size: 12px; color: var(--secondary-text); pointer-events: none;"></i>
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Requisition Title / Summary *</label>
                        <input type="text" name="title" required placeholder="e.g. Q4 Regional Fuel & Highway Toll Float Allocation">
                    </div>

                    <!-- Dynamic Section: Finance Amount or Headcount -->
                    <div id="financeFields">
                        <div class="form-row">
                            <div class="form-group">
                                <label>Amount Requested (₱) *</label>
                                <input type="number" step="0.01" min="1" name="amount_requested" value="50000.00" id="amountInput">
                            </div>
                            <div class="form-group">
                                <label>Date Funds Required *</label>
                                <input type="date" name="required_date" value="<?php echo date('Y-m-d', strtotime('+7 days')); ?>">
                            </div>
                        </div>
                    </div>

                    <div id="facilitiesFields" style="display: none;">
                        <div class="form-row">
                            <div class="form-group">
                                <label>Headcount of Personnel / Employees Requested *</label>
                                <input type="number" min="0" name="headcount_requested" value="1" id="headcountInput">
                            </div>
                            <div class="form-group">
                                <label>Target Onboarding / Readiness Date *</label>
                                <input type="date" name="required_date_fac" value="<?php echo date('Y-m-d', strtotime('+14 days')); ?>">
                            </div>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Urgency Level *</label>
                            <select name="urgency" required>
                                <option value="normal">Normal</option>
                                <option value="urgent">Urgent</option>
                                <option value="critical">Critical (Immediate Operational Impact)</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Business Case &amp; Justification *</label>
                        <textarea name="justification" rows="3" required placeholder="Detailed operational justification for the requested finance allocation or employee headcount..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-action btn-action-view" onclick="closeRequisitionModal()">Cancel</button>
                    <button type="submit" class="btn-create"><i class="fas fa-paper-plane"></i> Submit Requisition</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 2: Approve Requisition -->
    <div class="modal" id="approveModal">
        <div class="modal-content" style="max-width: 500px;">
            <div class="modal-header">
                <h3><i class="fas fa-check-circle" style="color: #2563EB;"></i> Approve Corporate Requisition</h3>
                <button type="button" class="modal-close" onclick="closeApproveModal()">&times;</button>
            </div>
            <form method="POST" action="corporate-requisitions.php?action=approve">
                <input type="hidden" name="request_id" id="approveReqId">
                <div class="modal-body">
                    <p style="font-size: 13.5px; color: var(--secondary-text); margin-bottom: 14px;">
                        Approve <strong id="approveTitle" style="color: var(--text);"></strong> for fulfillment?
                    </p>
                    <div class="form-group">
                        <label>Executive Approval Notes / Directive:</label>
                        <textarea name="approval_notes" rows="3" placeholder="e.g. Approved under FY budget envelope. Authorized for disbursement..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-action btn-action-view" onclick="closeApproveModal()">Cancel</button>
                    <button type="submit" class="btn-action btn-action-approve" style="padding: 10px 18px;">
                        <i class="fas fa-check"></i> Confirm Approval
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 3: Mark Disbursed / Fulfilled -->
    <div class="modal" id="completeModal">
        <div class="modal-content" style="max-width: 500px;">
            <div class="modal-header">
                <h3><i class="fas fa-check-double" style="color: #10B981;"></i> <span id="completeModalTitle">Mark Completed</span></h3>
                <button type="button" class="modal-close" onclick="closeCompleteModal()">&times;</button>
            </div>
            <form method="POST" action="corporate-requisitions.php?action=complete">
                <input type="hidden" name="request_id" id="completeReqId">
                <input type="hidden" name="status" id="completeStatusInput" value="fulfilled">
                <div class="modal-body">
                    <p style="font-size: 13.5px; color: var(--secondary-text); margin-bottom: 14px;">
                        Record completion for <strong id="completeTitle" style="color: var(--text);"></strong>:
                    </p>
                    <div class="form-group">
                        <label>Completion / Disbursement Reference Notes:</label>
                        <textarea name="completion_notes" rows="3" placeholder="e.g. Disbursed via Bank Transfer Ref #BT-88910 or Employee Onboarding Batch #EMP-12 completed..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-action btn-action-view" onclick="closeCompleteModal()">Cancel</button>
                    <button type="submit" class="btn-action btn-action-complete" style="padding: 10px 18px;">
                        <i class="fas fa-check-circle"></i> Save &amp; Mark Completed
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 4: Reject Requisition -->
    <div class="modal" id="rejectModal">
        <div class="modal-content" style="max-width: 480px;">
            <div class="modal-header">
                <h3><i class="fas fa-ban" style="color: #EF4444;"></i> Reject Corporate Requisition</h3>
                <button type="button" class="modal-close" onclick="closeRejectModal()">&times;</button>
            </div>
            <form method="POST" action="corporate-requisitions.php?action=reject">
                <input type="hidden" name="request_id" id="rejectReqId">
                <div class="modal-body">
                    <p style="font-size: 13.5px; color: var(--secondary-text); margin-bottom: 14px;">
                        State the reason for rejecting <strong id="rejectTitle" style="color: var(--text);"></strong>:
                    </p>
                    <div class="form-group">
                        <textarea name="rejection_reason" rows="3" required placeholder="e.g. Budget ceiling reached, hiring freeze in place, or alternative asset reassignment recommended..."></textarea>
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
        const financeTypes = [
            'Budget Allocation',
            'Cash Advance (Fuel / Tolls / Field Operations)',
            'Capital Expenditure (CapEx)',
            'Vendor / Supplier Disbursement',
            'Emergency Operational Contingency Fund'
        ];

        const facilitiesTypes = [
            'Procurement Officer',
            'Warehouse Operator',
            'Inventory Controler',
            'Auditor',
            'Bidding Operator',
            'Service Coordinator'
        ];

        function selectModule(mod) {
            document.getElementById('targetModuleInput').value = mod;
            const btnFin = document.getElementById('btnToggleFinance');
            const btnFac = document.getElementById('btnToggleFacilities');
            const finFields = document.getElementById('financeFields');
            const facFields = document.getElementById('facilitiesFields');
            const typeSelect = document.getElementById('requestTypeSelect');

            typeSelect.innerHTML = '';
            if (mod === 'finance') {
                btnFin.className = 'type-toggle-btn active-fin';
                btnFac.className = 'type-toggle-btn';
                finFields.style.display = 'block';
                facFields.style.display = 'none';

                financeTypes.forEach(t => {
                    const opt = document.createElement('option');
                    opt.value = t;
                    opt.textContent = t;
                    typeSelect.appendChild(opt);
                });
            } else {
                btnFin.className = 'type-toggle-btn';
                btnFac.className = 'type-toggle-btn active-fac';
                finFields.style.display = 'none';
                facFields.style.display = 'block';

                facilitiesTypes.forEach(t => {
                    const opt = document.createElement('option');
                    opt.value = t;
                    opt.textContent = t;
                    typeSelect.appendChild(opt);
                });
            }
        }

        // Initialize types (Default: Facilities & Admin / Staffing)
        selectModule('facilities_admin');

        function openRequisitionModal() {
            const deptSelect = document.getElementById('departmentUnitSelect');
            if (deptSelect) {
                deptSelect.value = 'Supply Chain & Inventory Employee';
            }
            selectModule('facilities_admin');
            document.getElementById('requisitionModal').classList.add('active');
        }
        function closeRequisitionModal() {
            document.getElementById('requisitionModal').classList.remove('active');
        }

        function openApproveModal(id, title) {
            document.getElementById('approveReqId').value = id;
            document.getElementById('approveTitle').innerText = title;
            document.getElementById('approveModal').classList.add('active');
        }
        function closeApproveModal() {
            document.getElementById('approveModal').classList.remove('active');
        }

        function openCompleteModal(id, status, title) {
            document.getElementById('completeReqId').value = id;
            document.getElementById('completeStatusInput').value = status;
            document.getElementById('completeTitle').innerText = title;
            document.getElementById('completeModalTitle').innerText = (status === 'disbursed') ? 'Disburse Funds (Finance)' : 'Fulfill Staffing / Facility';
            document.getElementById('completeModal').classList.add('active');
        }
        function closeCompleteModal() {
            document.getElementById('completeModal').classList.remove('active');
        }

        function openRejectModal(id, title) {
            document.getElementById('rejectReqId').value = id;
            document.getElementById('rejectTitle').innerText = title;
            document.getElementById('rejectModal').classList.add('active');
        }
        function closeRejectModal() {
            document.getElementById('rejectModal').classList.remove('active');
        }

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closeRequisitionModal();
                closeApproveModal();
                closeCompleteModal();
                closeRejectModal();
            }
        });
    </script>
</body>
</html>
