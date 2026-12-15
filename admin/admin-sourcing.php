<?php
// admin/admin-sourcing.php
// Dedicated Portal exclusively for Admin and Super Admin to post company supply needs.
// Flow: Admin posts needed supplies here -> displayed in vendor-portal.php -> when vendor bids, it appears in bidding.php.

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

// ── Ensure schema columns exist ─────────────────────────────────────────────
try {
    $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    if (in_array($driver, ['pgsql', 'postgres', 'postgresql'], true)) {
        $pdo->exec("ALTER TABLE bidding_tenders ADD COLUMN IF NOT EXISTS category VARCHAR(100) DEFAULT 'vehicle part'");
        $pdo->exec("ALTER TABLE bidding_tenders ADD COLUMN IF NOT EXISTS quantity_needed INTEGER DEFAULT 1");
        $pdo->exec("ALTER TABLE bidding_tenders ADD COLUMN IF NOT EXISTS unit_measure VARCHAR(50) DEFAULT 'units'");
        $pdo->exec("ALTER TABLE bidding_tenders ADD COLUMN IF NOT EXISTS urgency VARCHAR(50) DEFAULT 'normal'");
        $pdo->exec("ALTER TABLE bidding_tenders ADD COLUMN IF NOT EXISTS destination_warehouse_id BIGINT NULL");
    }
} catch (Throwable $t) {}

// ── Fetch active warehouses for destination selection ───────────────────────
$warehouses = [];
try {
    $driverPgW = in_array(strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)), ['pgsql', 'postgres', 'postgresql'], true);
    $wNotArch = $driverPgW ? 'is_archived = FALSE' : 'is_archived = 0';
    $wStmt = $pdo->query("SELECT id, name, warehouse_code, location FROM warehouses WHERE {$wNotArch} AND status = 'active' ORDER BY name ASC");
    $warehouses = $wStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

// ── Handle Post New Supply Need ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'create') {
    $title = trim($_POST['title'] ?? '');
    $category = strtolower(trim($_POST['category'] ?? 'vehicle part'));
    $quantity = max(1, (int)($_POST['quantity_needed'] ?? 1));
    $unitMeasure = trim($_POST['unit_measure'] ?? 'units');
    $targetRate = max(0.01, (float)($_POST['target_rate'] ?? 0));
    $warehouseId = !empty($_POST['destination_warehouse_id']) ? (int)$_POST['destination_warehouse_id'] : null;
    $urgency = trim($_POST['urgency'] ?? 'normal');
    $deadline = !empty($_POST['deadline']) ? trim($_POST['deadline']) : date('Y-m-d H:i:s', strtotime('+14 days'));
    $specs = trim($_POST['service_level_req'] ?? '');
    $notes = trim($_POST['notes'] ?? '');

    // Resolve warehouse name for destination
    $destination = 'Main Logistics Hub / Designated DC';
    if ($warehouseId) {
        foreach ($warehouses as $w) {
            if ((int)$w['id'] === $warehouseId) {
                $destination = $w['name'] . ' (' . $w['warehouse_code'] . ')';
                break;
            }
        }
    }

    if (empty($title)) {
        $error = 'Please enter a clear supply item title or material description.';
    } elseif ($targetRate <= 0) {
        $error = 'Please specify a valid benchmark or target rate (₱).';
    } else {
        try {
            $tenderCode = 'TND-SUP-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));
            $tenderType = ($urgency === 'urgent') ? 'spot_auction' : 'contract_tender';
            $cargoType = $category;
            $estimatedVolume = $quantity . ' ' . $unitMeasure;
            $origin = 'Certified Vendor Distribution Hub';

            $stmt = $pdo->prepare("INSERT INTO bidding_tenders (
                tender_code, title, category, quantity_needed, unit_measure,
                tender_type, transport_mode, origin, destination, cargo_type,
                estimated_volume, target_rate, urgency, destination_warehouse_id,
                deadline, service_level_req, notes, status, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, 'road', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', ?)");

            $stmt->execute([
                $tenderCode, $title, $category, $quantity, $unitMeasure,
                $tenderType, $origin, $destination, $cargoType,
                $estimatedVolume, $targetRate, $urgency, $warehouseId,
                $deadline, $specs, $notes, $currentUserId
            ]);

            logAudit($currentUserId, 'post_supply_need', 'sourcing', "Admin posted supply requirement: $title ($tenderCode) in category $category");

            $_SESSION['success'] = "🎉 Supply need <strong>" . htmlspecialchars($title) . "</strong> ($tenderCode) posted successfully! It is now immediately visible in the Vendor Portal for registered suppliers to submit bids.";
            header('Location: admin-sourcing.php');
            exit();
        } catch (Throwable $e) {
            $error = 'Error posting supply requirement: ' . $e->getMessage();
        }
    }
}

// ── Handle Action: Close / Archive Solicitation ──────────────────────────────
if (($_GET['action'] ?? '') === 'close' && !empty($_GET['id'])) {
    $id = (int)$_GET['id'];
    try {
        $pdo->prepare("UPDATE bidding_tenders SET status = 'closed', updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$id]);
        $_SESSION['success'] = "Supply solicitation closed successfully.";
        header('Location: admin-sourcing.php');
        exit();
    } catch (Throwable $e) {
        $error = 'Error closing solicitation: ' . $e->getMessage();
    }
}

// ── Handle Action: Archive Solicitation ──────────────────────────────────────
if (($_GET['action'] ?? '') === 'archive' && !empty($_GET['id'])) {
    $id = (int)$_GET['id'];
    try {
        archiveRecord('bidding_tenders', $id);
        logAudit($currentUserId, 'archive_tender', 'sourcing', "Archived tender ID $id");
        $_SESSION['success'] = "Supply solicitation archived successfully. It is now stored in Archive Management.";
        header('Location: admin-sourcing.php');
        exit();
    } catch (Throwable $e) {
        $error = 'Error archiving solicitation: ' . $e->getMessage();
    }
}

// ── Query Posted Supplies & Bid Counts ───────────────────────────────────────
$search = trim($_GET['search'] ?? '');
$catFilter = trim($_GET['category'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');

$where = ["is_archived = 0"];
$params = [];

if ($search !== '') {
    $where[] = "(tender_code LIKE ? OR title LIKE ? OR destination LIKE ? OR service_level_req LIKE ?)";
    $like = '%' . $search . '%';
    $params[] = $like; $params[] = $like; $params[] = $like; $params[] = $like;
}
if ($catFilter !== '') {
    $where[] = "LOWER(category) = LOWER(?)";
    $params[] = $catFilter;
}
if ($statusFilter !== '') {
    $where[] = "status = ?";
    $params[] = $statusFilter;
}

$whereSql = implode(' AND ', $where);

try {
    $sql = "SELECT t.*, 
                   (SELECT COUNT(*) FROM bidding_bids b WHERE b.tender_id = t.id) as bids_count,
                   (SELECT MIN(b.bid_amount) FROM bidding_bids b WHERE b.tender_id = t.id) as lowest_bid,
                   u.full_name as created_by_name
            FROM bidding_tenders t
            LEFT JOIN users u ON u.id = t.created_by
            WHERE $whereSql
            ORDER BY CASE WHEN t.status = 'open' THEN 1 WHEN t.status = 'awarded' THEN 2 ELSE 3 END, t.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $supplyPostings = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $supplyPostings = [];
}

// Stats Overview
$totalPosted = count($supplyPostings);
$openCount = 0;
$awardedCount = 0;
$totalBidsReceived = 0;
foreach ($supplyPostings as $p) {
    if ($p['status'] === 'open') $openCount++;
    if ($p['status'] === 'awarded') $awardedCount++;
    $totalBidsReceived += (int)($p['bids_count'] ?? 0);
}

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
    <title>Admin Sourcing &amp; Needed Supplies Portal - GlobalSCM</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary: #2563EB;
            --primary-dark: #1D4ED8;
            --accent: #059669;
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
        .main-content { flex: 1; margin-left: 280px; padding: 28px 36px 60px; max-width: 1560px; }
        @media (max-width: 768px) { .main-content { margin-left: 0; padding: 16px; } }

        /* Header Banner */
        .portal-header {
            background: linear-gradient(135deg, #0F172A 0%, #1E293B 50%, #2563EB 100%);
            border-radius: 16px;
            padding: 28px 32px;
            color: #ffffff;
            margin-bottom: 24px;
            box-shadow: 0 10px 25px rgba(15, 23, 42, 0.2);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
        }
        .portal-header h1 { font-size: 23px; font-weight: 700; margin-bottom: 6px; display: flex; align-items: center; gap: 10px; }
        .portal-header p { color: #CBD5E1; font-size: 13.5px; max-width: 750px; line-height: 1.5; }
        .portal-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        .btn-post {
            background: #2563EB;
            color: #ffffff;
            border: 1px solid #3B82F6;
            padding: 10px 22px;
            border-radius: 8px;
            font-size: 14px;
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
        .btn-bidding-link {
            background: rgba(255, 255, 255, 0.12);
            backdrop-filter: blur(8px);
            border: 1px solid rgba(255, 255, 255, 0.25);
            color: #ffffff;
            padding: 10px 20px;
            border-radius: 8px;
            font-size: 13.5px;
            font-weight: 600;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: var(--transition);
        }
        .btn-bidding-link:hover { background: rgba(255, 255, 255, 0.2); }

        /* Stats */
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
        }
        .stat-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
        }
        .stat-card .val { font-size: 24px; font-weight: 700; color: var(--text); }
        .stat-card .lbl { font-size: 12px; color: var(--secondary-text); font-weight: 500; text-transform: uppercase; }

        /* Workflow Ribbon */
        .workflow-ribbon {
            background: var(--card);
            border: 1px solid var(--border);
            border-left: 4px solid var(--primary);
            border-radius: var(--radius);
            padding: 14px 20px;
            margin-bottom: 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            font-size: 13px;
        }
        .wf-step { display: flex; align-items: center; gap: 8px; font-weight: 500; }
        .wf-num {
            width: 22px; height: 22px; border-radius: 50%; background: var(--primary); color: #fff;
            display: flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 700;
        }

        /* Filter bar */
        .filter-bar {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 14px 18px;
            margin-bottom: 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .filter-form { display: flex; gap: 10px; flex-wrap: wrap; flex: 1; }
        .filter-form input, .filter-form select {
            padding: 8px 14px;
            border: 1px solid var(--border);
            border-radius: 8px;
            background: var(--bg);
            color: var(--text);
            font-size: 13px;
            outline: none;
        }
        .filter-form input:focus, .filter-form select:focus { border-color: var(--primary); }

        /* Table */
        .table-wrap {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            overflow: hidden;
            box-shadow: var(--shadow);
        }
        .table-header {
            padding: 16px 20px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .table-header h2 { font-size: 16px; font-weight: 600; }
        .custom-table { width: 100%; border-collapse: collapse; font-size: 13px; text-align: left; }
        .custom-table th { background: var(--bg); padding: 12px 18px; font-weight: 600; color: var(--secondary-text); border-bottom: 1px solid var(--border); font-size: 11.5px; text-transform: uppercase; }
        .custom-table td { padding: 14px 18px; border-bottom: 1px solid var(--border); vertical-align: middle; }
        .custom-table tr:last-child td { border-bottom: none; }
        .custom-table tr:hover td { background: rgba(0,0,0,0.015); }

        .cat-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
        }
        .urgency-badge {
            display: inline-block; padding: 2px 8px; border-radius: 6px; font-size: 11px; font-weight: 700; text-transform: uppercase;
        }
        .urgency-urgent { background: #FEE2E2; color: #DC2626; }
        .urgency-normal { background: #EFF6FF; color: #2563EB; }

        .status-pill {
            padding: 3px 8px; border-radius: 6px; font-size: 11px; font-weight: 600; text-transform: uppercase;
        }
        .status-open { background: #DCFCE7; color: #15803D; }
        .status-awarded { background: #E0E7FF; color: #4338CA; }
        .status-closed { background: #F1F5F9; color: #64748B; }

        /* Modal */
        .modal-overlay {
            position: fixed; inset: 0; background: rgba(0,0,0,0.6); backdrop-filter: blur(4px);
            display: flex; justify-content: center; align-items: center; z-index: 9999; padding: 20px;
        }
        .modal-body {
            background: var(--card); border: 1px solid var(--border); border-radius: 16px;
            width: 100%; max-width: 680px; max-height: 90vh; overflow-y: auto; padding: 26px;
            box-shadow: 0 20px 40px rgba(0,0,0,0.25);
        }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px; }
        .form-group { margin-bottom: 14px; }
        .form-group label { display: block; font-size: 12px; font-weight: 600; text-transform: uppercase; color: var(--secondary-text); margin-bottom: 6px; }
        .form-group input, .form-group select, .form-group textarea {
            width: 100%; padding: 10px 14px; border: 1px solid var(--border); border-radius: 8px;
            background: var(--bg); color: var(--text); font-size: 13px; outline: none;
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
                    <h1><i class="fas fa-bullhorn"></i> Admin Sourcing &amp; Needed Supplies Portal</h1>
                    <p>
                        Authorized Portal for Administrators and Super Administrators to post, broadcast, and solicit company supply requirements directly to verified suppliers. Posted items immediately propagate to the Vendor Portal for competitive quotes.
                    </p>
                </div>
                <div class="portal-actions">
                    <button type="button" onclick="openPostModal()" class="btn-post">
                        <i class="fas fa-plus-circle"></i> Post Needed Supply
                    </button>
                    <a href="bidding.php" class="btn-bidding-link" title="Review incoming carrier bids and award tenders">
                        <i class="fas fa-gavel"></i> View Bidding Module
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

            <!-- Workflow Guide -->
            <div class="workflow-ribbon">
                <div class="wf-step">
                    <span class="wf-num">1</span>
                    <span>Admin posts supply need (Category, Benchmark Price, Warehouse)</span>
                </div>
                <i class="fas fa-arrow-right" style="color:var(--secondary-text); font-size:12px;"></i>
                <div class="wf-step">
                    <span class="wf-num">2</span>
                    <span>Displays in <strong>Vendor Portal</strong> for supplier quotes</span>
                </div>
                <i class="fas fa-arrow-right" style="color:var(--secondary-text); font-size:12px;"></i>
                <div class="wf-step">
                    <span class="wf-num">3</span>
                    <span>Vendor bids appear in <strong>bidding.php</strong> for review &amp; award</span>
                </div>
            </div>

            <!-- Stats -->
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-icon" style="background: rgba(37, 99, 235, 0.1); color: var(--primary);">
                        <i class="fas fa-boxes"></i>
                    </div>
                    <div>
                        <div class="val"><?php echo $totalPosted; ?></div>
                        <div class="lbl">Total Supply Solicitations</div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon" style="background: rgba(5, 150, 105, 0.1); color: var(--accent);">
                        <i class="fas fa-hourglass-half"></i>
                    </div>
                    <div>
                        <div class="val" style="color:var(--accent);"><?php echo $openCount; ?></div>
                        <div class="lbl">Live Open for Bidding</div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon" style="background: rgba(124, 58, 237, 0.1); color: #7C3AED;">
                        <i class="fas fa-comments-dollar"></i>
                    </div>
                    <div>
                        <div class="val" style="color:#7C3AED;"><?php echo $totalBidsReceived; ?></div>
                        <div class="lbl">Supplier Bids Received</div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon" style="background: rgba(217, 119, 6, 0.1); color: #D97706;">
                        <i class="fas fa-trophy"></i>
                    </div>
                    <div>
                        <div class="val" style="color:#D97706;"><?php echo $awardedCount; ?></div>
                        <div class="lbl">Awarded &amp; Pushed to TMS</div>
                    </div>
                </div>
            </div>

            <!-- Filter Bar -->
            <div class="filter-bar">
                <form method="GET" action="admin-sourcing.php" class="filter-form">
                    <input type="text" name="search" placeholder="Search item title, code, warehouse..." value="<?php echo htmlspecialchars($search); ?>" style="width: 260px;">
                    <select name="category">
                        <option value="">All Categories</option>
                        <option value="vehicle part" <?php echo $catFilter === 'vehicle part' ? 'selected' : ''; ?>>Vehicle Part</option>
                        <option value="office supply" <?php echo $catFilter === 'office supply' ? 'selected' : ''; ?>>Office Supply</option>
                        <option value="uniforms" <?php echo $catFilter === 'uniforms' ? 'selected' : ''; ?>>Uniforms</option>
                        <option value="package" <?php echo $catFilter === 'package' ? 'selected' : ''; ?>>Package</option>
                    </select>
                    <select name="status">
                        <option value="">All Statuses</option>
                        <option value="open" <?php echo $statusFilter === 'open' ? 'selected' : ''; ?>>Open / Accepting Bids</option>
                        <option value="awarded" <?php echo $statusFilter === 'awarded' ? 'selected' : ''; ?>>Awarded</option>
                        <option value="closed" <?php echo $statusFilter === 'closed' ? 'selected' : ''; ?>>Closed</option>
                    </select>
                    <button type="submit" class="btn-post" style="padding: 8px 16px; font-size:13px;">
                        <i class="fas fa-search"></i> Filter
                    </button>
                    <?php if ($search !== '' || $catFilter !== '' || $statusFilter !== ''): ?>
                        <a href="admin-sourcing.php" style="font-size:12px; color:var(--secondary-text); align-self:center; margin-left:6px;">Reset</a>
                    <?php endif; ?>
                </form>
                <button type="button" onclick="openPostModal()" class="btn-post" style="padding:8px 16px; font-size:13px;">
                    <i class="fas fa-plus"></i> New Solicitation
                </button>
            </div>

            <!-- Posted Supplies Table -->
            <div class="table-wrap">
                <div class="table-header">
                    <h2><i class="fas fa-list-alt" style="color:var(--primary);"></i> Posted Company Supply Requirements</h2>
                    <span style="font-size:12px; color:var(--secondary-text);"><?php echo count($supplyPostings); ?> items posted</span>
                </div>

                <?php if (empty($supplyPostings)): ?>
                    <div style="padding: 40px 20px; text-align: center; color: var(--secondary-text);">
                        <i class="fas fa-clipboard-list" style="font-size: 36px; opacity: 0.3; margin-bottom: 10px; display: block;"></i>
                        No supply requirements posted yet. Click <strong>"Post Needed Supply"</strong> above to solicit bids from vendors.
                    </div>
                <?php else: ?>
                    <div style="overflow-x: auto;">
                        <table class="custom-table">
                            <thead>
                                <tr>
                                    <th>Ref Code</th>
                                    <th>Category</th>
                                    <th>Supply / Material Title</th>
                                    <th>Required Qty</th>
                                    <th>Target Benchmark (₱)</th>
                                    <th>Delivery Destination</th>
                                    <th>Bids Received</th>
                                    <th>Status</th>
                                    <th style="text-align: right;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($supplyPostings as $s): 
                                    $catKey = strtolower(trim($s['category'] ?? 'vehicle part'));
                                    $cMeta = $categoryMeta[$catKey] ?? $categoryMeta['vehicle part'];
                                    $bidsCount = (int)($s['bids_count'] ?? 0);
                                ?>
                                <tr>
                                    <td>
                                        <span style="font-family: monospace; font-weight: 700; color: var(--primary);">
                                            <?php echo htmlspecialchars($s['tender_code']); ?>
                                        </span>
                                        <div style="font-size: 11px; color: var(--secondary-text);">
                                            <?php echo date('M d, Y', strtotime($s['created_at'])); ?>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="cat-badge" style="background: <?php echo $cMeta['bg']; ?>; color: <?php echo $cMeta['color']; ?>; border: 1px solid <?php echo $cMeta['border']; ?>;">
                                            <i class="fas <?php echo $cMeta['icon']; ?>"></i>
                                            <?php echo htmlspecialchars($cMeta['name']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <strong style="color: var(--text); font-size: 13.5px;"><?php echo htmlspecialchars($s['title']); ?></strong>
                                        <?php if (!empty($s['service_level_req'])): ?>
                                        <div style="font-size: 11.5px; color: var(--secondary-text); max-width: 380px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                            <?php echo htmlspecialchars($s['service_level_req']); ?>
                                        </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <strong><?php echo number_format((int)$s['quantity_needed']); ?></strong>
                                        <span style="font-size: 11px; color: var(--secondary-text);"><?php echo htmlspecialchars($s['unit_measure'] ?: 'units'); ?></span>
                                    </td>
                                    <td>
                                        <strong style="color: var(--accent); font-size: 14px;">₱<?php echo number_format((float)$s['target_rate'], 2); ?></strong>
                                        <span style="font-size: 11px; color: var(--secondary-text); display: block;">Per Unit / Total Target</span>
                                    </td>
                                    <td>
                                        <div style="font-size: 12.5px; font-weight: 500;">
                                            <i class="fas fa-map-marker-alt" style="color: #DC2626; font-size: 11px;"></i>
                                            <?php echo htmlspecialchars($s['destination']); ?>
                                        </div>
                                        <span class="urgency-badge urgency-<?php echo ($s['urgency'] === 'urgent') ? 'urgent' : 'normal'; ?>">
                                            <?php echo ucfirst($s['urgency'] ?? 'normal'); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($bidsCount > 0): ?>
                                            <a href="bidding.php#tender-<?php echo $s['id']; ?>" style="text-decoration: none;">
                                                <span style="display: inline-flex; align-items: center; gap: 5px; font-weight: 700; color: #166534; background: #DCFCE7; padding: 4px 10px; border-radius: 20px; font-size: 11.5px;">
                                                    <i class="fas fa-gavel"></i> <?php echo $bidsCount; ?> Bid<?php echo $bidsCount === 1 ? '' : 's'; ?>
                                                </span>
                                            </a>
                                            <?php if ($s['lowest_bid']): ?>
                                            <div style="font-size: 11px; color: var(--accent); margin-top: 3px;">
                                                Lowest: ₱<?php echo number_format((float)$s['lowest_bid'], 2); ?>
                                            </div>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span style="color: var(--secondary-text); font-size: 12px;">0 bids yet</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="status-pill status-<?php echo htmlspecialchars($s['status']); ?>">
                                            <?php echo ucfirst($s['status']); ?>
                                        </span>
                                    </td>
                                    <td style="text-align: right; white-space: nowrap;">
                                        <a href="bidding.php#tender-<?php echo $s['id']; ?>" class="btn-post" style="padding: 6px 12px; font-size: 12px; background: #EFF6FF; color: #1D4ED8; border-color: #BFDBFE;" title="Review Bids in Bidding Module">
                                            <i class="fas fa-balance-scale"></i> Review in Bidding
                                        </a>
                                        <?php if ($s['status'] === 'open'): ?>
                                        <a href="admin-sourcing.php?action=close&id=<?php echo $s['id']; ?>" onclick="return confirm('Close this supply solicitation?');" style="color: var(--secondary-text); font-size: 13px; margin-left: 8px; text-decoration: none;" title="Close Solicitation">
                                            <i class="fas fa-times-circle"></i>
                                        </a>
                                        <?php endif; ?>
                                        <a href="admin-sourcing.php?action=archive&id=<?php echo $s['id']; ?>" onclick="return confirm('Archive this supply solicitation? It will be moved to Archive Management.');" style="color: var(--secondary-text); font-size: 13px; margin-left: 8px; text-decoration: none;" title="Archive Solicitation">
                                            <i class="fas fa-archive"></i>
                                        </a>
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

    <!-- ===== POST NEEDED SUPPLY MODAL ===== -->
    <div id="postSupplyModal" class="modal-overlay" style="display: none;">
        <div class="modal-body">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid var(--border);">
                <h3 style="margin: 0; font-size: 18px; font-weight: 700; color: var(--text); display: flex; align-items: center; gap: 10px;">
                    <i class="fas fa-plus-circle" style="color: var(--primary);"></i> Post Needed Supply Requirement
                </h3>
                <button type="button" onclick="closePostModal()" style="border: none; background: transparent; font-size: 20px; color: var(--secondary-text); cursor: pointer;">&times;</button>
            </div>

            <p style="font-size: 13px; color: var(--secondary-text); margin-bottom: 18px;">
                Specify the supply or material needed. Once posted, this requirement is broadcast directly to certified suppliers via the <strong>Vendor Portal</strong>, and vendor quotes will appear in <strong>Freight Bidding (bidding.php)</strong>.
            </p>

            <form method="POST" action="admin-sourcing.php?action=create">
                <div class="form-group">
                    <label>Supply / Item Title *</label>
                    <input type="text" name="title" required placeholder="e.g., Commercial Bus Fleet Brake Shoe Set, Thermal Waybill Paper Rolls 100x150mm">
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Category *</label>
                        <select name="category" required>
                            <option value="vehicle part">Vehicle Part</option>
                            <option value="office supply">Office Supply</option>
                            <option value="uniforms">Uniforms</option>
                            <option value="package">Package</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Urgency Level</label>
                        <select name="urgency">
                            <option value="normal">Standard Sourcing Replenishment</option>
                            <option value="urgent">⚡ Urgent Spot Sourcing (Immediate Need)</option>
                        </select>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Required Quantity *</label>
                        <input type="number" name="quantity_needed" min="1" required value="20" placeholder="e.g., 50">
                    </div>
                    <div class="form-group">
                        <label>Unit of Measure *</label>
                        <input type="text" name="unit_measure" required value="pcs" placeholder="e.g., pcs, sets, rolls, boxes, kits">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Target / Benchmark Price (₱) *</label>
                        <input type="number" step="0.01" min="0.01" name="target_rate" required placeholder="e.g., 1500.00">
                    </div>
                    <div class="form-group">
                        <label>Bid Submission Deadline</label>
                        <input type="datetime-local" name="deadline" value="<?php echo date('Y-m-d\TH:i', strtotime('+14 days')); ?>">
                    </div>
                </div>

                <div class="form-group">
                    <label>Destination Warehouse Delivery Location *</label>
                    <select name="destination_warehouse_id" required>
                        <?php foreach ($warehouses as $wh): ?>
                        <option value="<?php echo (int)$wh['id']; ?>">
                            <?php echo htmlspecialchars($wh['name'] . ' (' . $wh['warehouse_code'] . ') - ' . $wh['city']); ?>
                        </option>
                        <?php endforeach; ?>
                        <?php if (empty($warehouses)): ?>
                        <option value="1">Central Logistics Distribution Hub (Main)</option>
                        <?php endif; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label>Technical Specifications / Quality Standards / OEM Requirements</label>
                    <textarea name="service_level_req" rows="2" placeholder="e.g., Must meet ISO 9001 certified standards, OEM compatibility, minimum 6-month replacement warranty."></textarea>
                </div>

                <div class="form-group">
                    <label>Additional Notes / Packaging Requirements</label>
                    <textarea name="notes" rows="2" placeholder="e.g., Palletized delivery, inclusion of material safety data sheet (MSDS)."></textarea>
                </div>

                <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px; padding-top: 14px; border-top: 1px solid var(--border);">
                    <button type="button" onclick="closePostModal()" class="btn-bidding-link" style="color: var(--text); border-color: var(--border);">Cancel</button>
                    <button type="submit" class="btn-post">
                        <i class="fas fa-paper-plane"></i> Publish to Vendor Portal
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openPostModal() {
            document.getElementById('postSupplyModal').style.display = 'flex';
        }
        function closePostModal() {
            document.getElementById('postSupplyModal').style.display = 'none';
        }
        document.getElementById('postSupplyModal').addEventListener('click', function(e) {
            if (e.target === this) closePostModal();
        });
    </script>
</body>
</html>
