<?php
// admin/dashboard.php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

if (!isLoggedIn()) {
    header('Location: ../login.php');
    exit();
}

// Define color constants if not already defined
if (!defined('COLOR_PRIMARY')) define('COLOR_PRIMARY', '#2F80ED');
if (!defined('COLOR_SECONDARY')) define('COLOR_SECONDARY', '#56CCF2');
if (!defined('COLOR_ACCENT')) define('COLOR_ACCENT', '#27AE60');
if (!defined('COLOR_BG')) define('COLOR_BG', '#F8FAFC');
if (!defined('COLOR_CARD')) define('COLOR_CARD', '#FFFFFF');
if (!defined('COLOR_TEXT')) define('COLOR_TEXT', '#1F2937');
if (!defined('COLOR_SECONDARY_TEXT')) define('COLOR_SECONDARY_TEXT', '#6B7280');
if (!defined('COLOR_BORDER')) define('COLOR_BORDER', '#EEF2F7');

// Get theme setting
$theme = getTheme();

// Define color constants if not already defined
if (!defined('COLOR_PRIMARY')) define('COLOR_PRIMARY', '#2F80ED');
if (!defined('COLOR_SECONDARY')) define('COLOR_SECONDARY', '#56CCF2');
if (!defined('COLOR_ACCENT')) define('COLOR_ACCENT', '#27AE60');
if (!defined('COLOR_BG')) define('COLOR_BG', '#F8FAFC');
if (!defined('COLOR_CARD')) define('COLOR_CARD', '#FFFFFF');
if (!defined('COLOR_TEXT')) define('COLOR_TEXT', '#1F2937');
if (!defined('COLOR_SECONDARY_TEXT')) define('COLOR_SECONDARY_TEXT', '#6B7280');
if (!defined('COLOR_BORDER')) define('COLOR_BORDER', '#EEF2F7');

$datePreset = isset($_GET['date_preset']) ? $_GET['date_preset'] : 'last_30';
$dateFrom = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$dateTo = isset($_GET['date_to']) ? $_GET['date_to'] : '';

// Set date range based on preset
switch ($datePreset) {
    case 'today':
        $dateFrom = date('Y-m-d');
        $dateTo = date('Y-m-d');
        break;
    case 'last_7':
        $dateFrom = date('Y-m-d', strtotime('-7 days'));
        $dateTo = date('Y-m-d');
        break;
    case 'this_month':
        $dateFrom = date('Y-m-01');
        $dateTo = date('Y-m-d');
        break;
    case 'custom':
        $dateFrom = isset($_GET['date_from']) ? $_GET['date_from'] : date('Y-m-d', strtotime('-30 days'));
        $dateTo = isset($_GET['date_to']) ? $_GET['date_to'] : date('Y-m-d');
        break;
    default: // last_30
        $dateFrom = date('Y-m-d', strtotime('-30 days'));
        $dateTo = date('Y-m-d');
}

// Override with custom dates if provided
if (!empty($_GET['date_from'])) $dateFrom = $_GET['date_from'];
if (!empty($_GET['date_to'])) $dateTo = $_GET['date_to'];

// ============================================
// STATS QUERIES
// ============================================

// Total Products
$stmt = $pdo->query("SELECT COUNT(*) as count FROM products WHERE is_archived = false");
$totalProducts = $stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0;

// Total Suppliers
$stmt = $pdo->query("SELECT COUNT(*) as count FROM suppliers WHERE is_archived = false");
$totalSuppliers = $stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0;

// Total Purchase Orders
$stmt = $pdo->query("SELECT COUNT(*) as count FROM purchase_orders WHERE is_archived = false");
$totalPOs = $stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0;

// Total Shipments
$stmt = $pdo->query("SELECT COUNT(*) as count FROM shipments WHERE is_archived = false");
$totalShipments = $stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0;

// Total Users
$stmt = $pdo->query("SELECT COUNT(*) as count FROM users WHERE is_archived = false");
$totalUsers = $stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0;

// Inventory Value
$stmt = $pdo->query("SELECT SUM(unit_price * current_stock) as total_value FROM products WHERE is_archived = false");
$inventoryValue = $stmt->fetch(PDO::FETCH_ASSOC)['total_value'] ?? 0;

// Low Stock Items
$stmt = $pdo->query("SELECT COUNT(*) as count FROM products WHERE current_stock <= reorder_point AND is_archived = false");
$lowStock = $stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0;

// Out of Stock Items
$stmt = $pdo->query("SELECT COUNT(*) as count FROM products WHERE current_stock = 0 AND is_archived = false");
$outOfStock = $stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0;

// Pending POs
$stmt = $pdo->query("SELECT COUNT(*) as count FROM purchase_orders WHERE status IN ('pending', 'approved') AND is_archived = false");
$pendingPOs = $stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0;

// Received POs (last 30 days)
$stmt = $pdo->prepare("SELECT COUNT(*) as count FROM purchase_orders WHERE status = 'received' AND DATE(created_at) >= ? AND is_archived = false");
$stmt->execute([$dateFrom]);
$receivedPOs = $stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0;

// Total PO Value (last 30 days)
$stmt = $pdo->prepare("SELECT SUM(total_amount) as total_value FROM purchase_orders WHERE DATE(created_at) >= ? AND is_archived = false");
$stmt->execute([$dateFrom]);
$totalPOValue = $stmt->fetch(PDO::FETCH_ASSOC)['total_value'] ?? 0;

// Stock Movements (last 30 days)
$stmt = $pdo->prepare("SELECT 
    SUM(CASE WHEN transaction_type = 'receiving' THEN quantity ELSE 0 END) as total_received,
    SUM(CASE WHEN transaction_type = 'issuance' THEN quantity ELSE 0 END) as total_issued
    FROM inventory_transactions 
    WHERE DATE(created_at) >= ?");
$stmt->execute([$dateFrom]);
$stockMovements = $stmt->fetch(PDO::FETCH_ASSOC);

// Top Products by Stock Value
$stmt = $pdo->query("SELECT product_name, sku, current_stock, unit_price, (current_stock * unit_price) as total_value 
                     FROM products 
                     WHERE is_archived = false AND current_stock > 0 
                     ORDER BY total_value DESC 
                     LIMIT 5");
$topProducts = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Supplier Performance
$stmt = $pdo->query("SELECT s.company_name, 
                     AVG(sp.on_time_delivery) as avg_on_time,
                     AVG(sp.quality_rate) as avg_quality,
                     AVG((sp.on_time_delivery + sp.quality_rate + sp.response_time)/3) as overall_score
                     FROM suppliers s
                     JOIN supplier_performance sp ON s.id = sp.supplier_id
                     WHERE s.is_archived = false
                     GROUP BY s.id
                     ORDER BY overall_score DESC
                     LIMIT 5");
$topSuppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Recent Activities
$stmt = $pdo->query("SELECT al.*, u.full_name as user_name 
                     FROM audit_logs al 
                     LEFT JOIN users u ON al.user_id = u.id 
                     ORDER BY al.created_at DESC 
                     LIMIT 10");
$recentActivities = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (($_GET['action'] ?? '') === 'export') {
    $format = strtolower(trim((string)($_GET['format'] ?? '')));
    $reportRows = [
        ['section' => 'Inventory', 'metric' => 'Total Products', 'value' => $totalProducts],
        ['section' => 'Inventory', 'metric' => 'Inventory Value', 'value' => number_format((float)$inventoryValue, 2, '.', '')],
        ['section' => 'Inventory', 'metric' => 'Low Stock Items', 'value' => $lowStock],
        ['section' => 'Inventory', 'metric' => 'Out of Stock Items', 'value' => $outOfStock],
        ['section' => 'Suppliers', 'metric' => 'Total Suppliers', 'value' => $totalSuppliers],
        ['section' => 'Procurement', 'metric' => 'Total Purchase Orders', 'value' => $totalPOs],
        ['section' => 'Procurement', 'metric' => 'Pending Purchase Orders', 'value' => $pendingPOs],
        ['section' => 'Procurement', 'metric' => 'Received Purchase Orders', 'value' => $receivedPOs],
        ['section' => 'Logistics', 'metric' => 'Total Shipments', 'value' => $totalShipments],
        ['section' => 'Inventory', 'metric' => 'Units Received', 'value' => (int)($stockMovements['total_received'] ?? 0)],
        ['section' => 'Inventory', 'metric' => 'Units Issued', 'value' => (int)($stockMovements['total_issued'] ?? 0)],
        ['section' => 'Period', 'metric' => 'From', 'value' => $dateFrom],
        ['section' => 'Period', 'metric' => 'To', 'value' => $dateTo]
    ];
    foreach ($topProducts as $product) {
        $reportRows[] = [
            'section' => 'Top Products',
            'metric' => $product['product_name'] . ' (' . $product['sku'] . ')',
            'value' => 'Stock ' . $product['current_stock'] . '; value ' . number_format((float)$product['total_value'], 2, '.', '')
        ];
    }

    require_once __DIR__ . '/../includes/report_export.php';
    exportTrackedReport($pdo, (int)$_SESSION['user_id'], 'reports', 'Supply Chain Report ' . $dateFrom . ' to ' . $dateTo, $format, $reportRows);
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
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?php echo $theme; ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - GlobalSCM</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        :root {
            --primary: <?php echo COLOR_PRIMARY; ?>;
            --secondary: <?php echo COLOR_SECONDARY; ?>;
            --accent: <?php echo COLOR_ACCENT; ?>;
            --bg: <?php echo COLOR_BG; ?>;
            --card: <?php echo COLOR_CARD; ?>;
            --text: <?php echo COLOR_TEXT; ?>;
            --secondary-text: <?php echo COLOR_SECONDARY_TEXT; ?>;
            --border: <?php echo COLOR_BORDER; ?>;
            --radius: 12px;
            --radius-sm: 8px;
            --shadow: 0 1px 3px rgba(0,0,0,0.06);
            --shadow-lg: 0 10px 40px rgba(0,0,0,0.08);
            --transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            --danger: #DC2626;
            --warning: #F59E0B;
        }
        
        [data-theme="dark"] {
            --bg: #0F172A;
            --card: #1E293B;
            --text: #E2E8F0;
            --secondary-text: #94A3B8;
            --border: #2D3748;
            --shadow: 0 1px 3px rgba(0,0,0,0.3);
            --shadow-lg: 0 10px 40px rgba(0,0,0,0.4);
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
            transition: var(--transition);
            line-height: 1.6;
            min-height: 100vh;
            width: 100%;
            overflow-x: hidden;
        }
        
        .admin-layout {
            display: flex;
            min-height: 100vh;
            width: 100%;
        }
        
        /* ===== SIDEBAR ===== */
        .sidebar {
            width: 280px;
            background: var(--card);
            border-right: 1px solid var(--border);
            padding: 24px 16px;
            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;
            overflow-y: auto;
            transition: var(--transition);
            z-index: 100;
            display: flex;
            flex-direction: column;
            box-shadow: var(--shadow);
        }
        
        .sidebar-brand {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 30px;
            padding-bottom: 20px;
            border-bottom: 1px solid var(--border);
        }
        
        .sidebar-brand > div {
            display: flex;
            flex-direction: column;
        }
        
        .sidebar-brand h2 {
            font-size: 20px;
            font-weight: 700;
            color: var(--primary);
        }
        
        .sidebar-brand span {
            font-size: 11px;
            color: var(--secondary-text);
            font-weight: 400;
            letter-spacing: 1px;
            text-transform: uppercase;
            display: block;
        }
        
        .sidebar-toggle-btn {
            display: none;
            background: none;
            border: none;
            font-size: 20px;
            color: var(--secondary-text);
            cursor: pointer;
            padding: 4px 8px;
            transition: var(--transition);
        }
        
        .sidebar-toggle-btn:hover {
            color: var(--text);
        }
        
        .nav-section {
            margin-bottom: 24px;
        }
        
        .nav-section-title {
            font-size: 10px;
            text-transform: uppercase;
            color: var(--secondary-text);
            font-weight: 600;
            letter-spacing: 1.2px;
            margin-bottom: 8px;
            padding: 0 12px;
        }
        
        .nav-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 14px;
            border-radius: var(--radius-sm);
            color: var(--secondary-text);
            text-decoration: none;
            transition: var(--transition);
            margin-bottom: 2px;
            cursor: pointer;
            font-size: 14px;
            font-weight: 500;
            position: relative;
        }
        
        .nav-item:hover,
        .nav-item.active {
            background: rgba(47, 128, 237, 0.08);
            color: var(--primary);
        }
        
        .nav-item i {
            width: 20px;
            font-size: 16px;
            text-align: center;
            flex-shrink: 0;
        }
        
        .nav-item .badge {
            margin-left: auto;
            background: var(--primary);
            color: white;
            padding: 2px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 600;
            min-width: 20px;
            text-align: center;
        }
        
        .nav-item.active::before {
            content: '';
            position: absolute;
            left: 0;
            top: 50%;
            transform: translateY(-50%);
            width: 3px;
            height: 28px;
            background: var(--primary);
            border-radius: 0 4px 4px 0;
        }
        
        .sidebar-profile {
            margin-top: auto;
            padding-top: 20px;
            border-top: 1px solid var(--border);
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 16px 12px 0;
        }
        
        .sidebar-profile .user-avatar {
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
            flex-shrink: 0;
        }
        
        .sidebar-profile .user-info {
            flex: 1;
            min-width: 0;
        }
        
        .sidebar-profile .user-info .name {
            font-size: 14px;
            font-weight: 500;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        
        .sidebar-profile .user-info .role {
            font-size: 12px;
            color: var(--secondary-text);
        }
        
        .sidebar-profile .status-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: var(--accent);
            flex-shrink: 0;
        }
        
        /* ===== MAIN CONTENT ===== */
        .main-content {
            margin-left: 280px;
            padding: 24px 32px 40px;
            flex: 1;
            min-height: 100vh;
            width: calc(100% - 280px);
            max-width: 100%;
            transition: var(--transition);
        }
        
        /* ===== TOP BAR ===== */
        .top-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 28px;
            padding: 16px 24px;
            background: var(--card);
            border-radius: var(--radius);
            border: 1px solid var(--border);
            box-shadow: var(--shadow);
            flex-wrap: wrap;
            gap: 12px;
            width: 100%;
        }
        
        .page-title h1 {
            font-size: 22px;
            font-weight: 600;
            color: var(--text);
        }
        
        .page-title p {
            color: var(--secondary-text);
            font-size: 14px;
            margin-top: 2px;
        }
        
        .top-bar-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        
        .top-bar-actions .dropdown {
            position: relative;
            display: inline-block;
        }
        
        .top-bar-actions .dropdown-content {
            display: none;
            position: absolute;
            right: 0;
            top: 100%;
            background: var(--card);
            min-width: 180px;
            box-shadow: var(--shadow-lg);
            border-radius: var(--radius-sm);
            border: 1px solid var(--border);
            z-index: 10;
            padding: 8px 0;
        }
        
        .top-bar-actions .dropdown-content.show {
            display: block;
        }
        
        .top-bar-actions .dropdown-content a {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 8px 16px;
            color: var(--text);
            text-decoration: none;
            font-size: 13px;
            transition: var(--transition);
        }
        
        .top-bar-actions .dropdown-content a:hover {
            background: rgba(47, 128, 237, 0.05);
            color: var(--primary);
        }
        
        .top-bar-actions .dropdown-content a i {
            width: 18px;
            color: var(--secondary-text);
        }
        
        /* ===== BUTTONS ===== */
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 8px 18px;
            border: none;
            border-radius: var(--radius-sm);
            font-family: 'Poppins', sans-serif;
            font-weight: 500;
            font-size: 14px;
            cursor: pointer;
            transition: var(--transition);
            text-decoration: none;
            white-space: nowrap;
        }
        
        .btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }
        
        .btn-primary {
            background: var(--primary);
            color: white;
        }
        .btn-primary:hover:not(:disabled) {
            background: #2563EB;
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(47, 128, 237, 0.3);
        }
        
        .btn-success {
            background: var(--accent);
            color: white;
        }
        .btn-success:hover:not(:disabled) {
            background: #059669;
            transform: translateY(-1px);
        }
        
        .btn-danger {
            background: #DC2626;
            color: white;
        }
        .btn-danger:hover:not(:disabled) {
            background: #B91C1C;
            transform: translateY(-1px);
        }
        
        .btn-warning {
            background: #F59E0B;
            color: white;
        }
        .btn-warning:hover:not(:disabled) {
            background: #D97706;
            transform: translateY(-1px);
        }
        
        .btn-outline {
            background: transparent;
            border: 1px solid var(--border);
            color: var(--text);
        }
        .btn-outline:hover:not(:disabled) {
            border-color: var(--primary);
            color: var(--primary);
            background: rgba(47, 128, 237, 0.04);
        }
        
        .btn-back {
            background: var(--bg);
            border: 1px solid var(--border);
            color: var(--text);
        }
        .btn-back:hover:not(:disabled) {
            border-color: var(--primary);
            color: var(--primary);
            background: rgba(47, 128, 237, 0.04);
        }
        
        .btn-sm {
            padding: 4px 10px;
            font-size: 12px;
            border-radius: 6px;
            gap: 4px;
        }
        
        .btn-fullscreen {
            background: var(--bg);
            border: 1px solid var(--border);
            color: var(--text);
            padding: 8px 14px;
        }
        .btn-fullscreen:hover:not(:disabled) {
            border-color: var(--primary);
            color: var(--primary);
            background: rgba(47, 128, 237, 0.04);
        }
        
        /* ===== DATE PRESETS ===== */
        .date-presets {
            display: flex;
            gap: 4px;
            flex-wrap: wrap;
            align-items: center;
        }
        
        .date-presets .preset-btn {
            padding: 6px 14px;
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            background: var(--bg);
            color: var(--text);
            cursor: pointer;
            font-family: 'Poppins', sans-serif;
            font-size: 12px;
            transition: var(--transition);
        }
        
        .date-presets .preset-btn:hover {
            border-color: var(--primary);
            color: var(--primary);
        }
        
        .date-presets .preset-btn.active {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }
        
        .date-presets input[type="date"] {
            padding: 6px 10px;
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            background: var(--bg);
            color: var(--text);
            font-family: 'Poppins', sans-serif;
            font-size: 12px;
        }
        
        .date-presets input[type="date"]:focus {
            outline: none;
            border-color: var(--primary);
        }
        
        /* ===== STATS GRID ===== */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 28px;
            width: 100%;
        }
        
        .stat-card {
            background: var(--card);
            padding: 20px 24px;
            border-radius: var(--radius);
            border: 1px solid var(--border);
            transition: var(--transition);
            box-shadow: var(--shadow);
            position: relative;
            overflow: hidden;
        }
        
        .stat-card::after {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: var(--primary);
            opacity: 0.3;
        }
        
        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: var(--shadow-lg);
        }
        
        .stat-card .label {
            font-size: 13px;
            color: var(--secondary-text);
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        
        .stat-card .label i {
            color: var(--primary);
            opacity: 0.5;
        }
        
        .stat-card .value {
            font-size: 28px;
            font-weight: 700;
            margin-top: 6px;
            color: var(--text);
        }
        
        .stat-card .sub-value {
            font-size: 13px;
            color: var(--secondary-text);
            margin-top: 4px;
        }
        
        /* ===== CHARTS ===== */
        .charts-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 28px;
        }
        
        .chart-card {
            background: var(--card);
            border-radius: var(--radius);
            border: 1px solid var(--border);
            padding: 20px;
            box-shadow: var(--shadow);
            transition: var(--transition);
        }
        
        .chart-card:hover {
            box-shadow: var(--shadow-lg);
        }
        
        .chart-card .chart-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
        }
        
        .chart-card .chart-header h3 {
            font-size: 15px;
            font-weight: 600;
        }
        
        .chart-card canvas {
            max-height: 250px;
            width: 100% !important;
        }
        
        /* ===== TABLE ===== */
        .table-container {
            background: var(--card);
            border-radius: var(--radius);
            border: 1px solid var(--border);
            overflow: hidden;
            box-shadow: var(--shadow);
            width: 100%;
        }
        
        .table-header {
            padding: 16px 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid var(--border);
            flex-wrap: wrap;
            gap: 10px;
        }
        
        .table-header h2 {
            font-size: 16px;
            font-weight: 600;
        }
        
        .table-wrapper {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            padding: 0;
            width: 100%;
        }
        
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px;
        }
        
        table thead {
            background: var(--bg);
        }
        
        table th {
            padding: 12px 16px;
            text-align: left;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: var(--secondary-text);
            border-bottom: 2px solid var(--border);
            font-weight: 600;
            white-space: nowrap;
        }
        
        table td {
            padding: 12px 16px;
            border-bottom: 1px solid var(--border);
            vertical-align: middle;
        }
        
        table tbody tr {
            transition: var(--transition);
        }
        
        table tbody tr:hover {
            background: rgba(47, 128, 237, 0.04);
        }
        
        table tbody tr:last-child td {
            border-bottom: none;
        }
        
        .status-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 3px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 500;
            min-width: 70px;
        }
        
        .status-active {
            background: #D1FAE5;
            color: #065F46;
        }
        
        .status-warning {
            background: #FEF3C7;
            color: #92400E;
        }
        
        .status-danger {
            background: #FEE2E2;
            color: #DC2626;
        }
        
        .role-badge {
            display: inline-block;
            padding: 3px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 500;
            background: rgba(47, 128, 237, 0.1);
            color: var(--primary);
        }
        
        .activity-item {
            display: flex;
            gap: 12px;
            padding: 10px 0;
            border-bottom: 1px solid var(--border);
            align-items: center;
        }
        
        .activity-item:last-child {
            border-bottom: none;
        }
        
        .activity-icon {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: rgba(47, 128, 237, 0.1);
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--primary);
            flex-shrink: 0;
        }
        
        .activity-content {
            flex: 1;
        }
        
        .activity-content .action {
            font-weight: 500;
            font-size: 14px;
        }
        
        .activity-content .details {
            font-size: 13px;
            color: var(--secondary-text);
        }
        
        .activity-content .time {
            font-size: 12px;
            color: var(--secondary-text);
        }
        
        .empty-state {
            text-align: center;
            padding: 30px;
            color: var(--secondary-text);
        }
        
        .empty-state i {
            font-size: 30px;
            display: block;
            margin-bottom: 10px;
            opacity: 0.3;
        }
        
        /* ===== FULLSCREEN TOGGLE ===== */
        .fullscreen-toggle {
            position: fixed;
            bottom: 20px;
            right: 20px;
            z-index: 50;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 50%;
            width: 48px;
            height: 48px;
            font-size: 20px;
            color: var(--text);
            cursor: pointer;
            transition: var(--transition);
            box-shadow: var(--shadow-lg);
            display: flex;
            align-items: center;
            justify-content: center;
        }
        
        .fullscreen-toggle:hover {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
            transform: scale(1.05);
        }
        
        /* ============================================
           RESPONSIVE
           ============================================ */
        
        @media (max-width: 1024px) {
            .main-content {
                padding: 20px 24px 32px;
                width: calc(100% - 280px);
            }
            
            .charts-grid {
                grid-template-columns: 1fr;
            }
        }
        
        @media (max-width: 768px) {
            .sidebar {
                width: 0;
                padding: 0;
                overflow: hidden;
                position: fixed;
                left: -320px;
                transition: left 0.3s cubic-bezier(0.4, 0, 0.2, 1);
                box-shadow: var(--shadow-lg);
            }
            
            .sidebar.open {
                left: 0;
                width: 300px;
                padding: 24px 16px;
            }
            
            .sidebar-toggle-btn {
                display: block;
            }
            
            .sidebar-overlay {
                display: none;
                position: fixed;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background: rgba(0,0,0,0.4);
                z-index: 99;
                backdrop-filter: blur(4px);
                -webkit-backdrop-filter: blur(4px);
            }
            
            .sidebar-overlay.active {
                display: block;
            }
            
            .main-content {
                margin-left: 0;
                padding: 16px;
                width: 100%;
                padding-top: 16px;
            }
            
            .top-bar {
                padding: 16px;
                gap: 12px;
            }
            
            .page-title h1 {
                font-size: 18px;
            }
            
            .page-title p {
                font-size: 13px;
            }
            
            .top-bar-actions {
                width: 100%;
                flex-wrap: wrap;
            }
            
            .top-bar-actions .btn {
                flex: 1;
                min-width: 100px;
                justify-content: center;
                font-size: 13px;
                padding: 8px 14px;
            }
            
            .date-presets {
                width: 100%;
                justify-content: center;
            }
            
            .date-presets .preset-btn {
                flex: 1;
                text-align: center;
                font-size: 11px;
                padding: 4px 8px;
            }
            
            .stats-grid {
                grid-template-columns: 1fr 1fr;
                gap: 12px;
            }
            
            .stat-card {
                padding: 16px;
            }
            
            .stat-card .value {
                font-size: 22px;
            }
            
            .charts-grid {
                grid-template-columns: 1fr;
                gap: 12px;
            }
            
            .chart-card {
                padding: 16px;
            }
            
            .chart-card canvas {
                max-height: 180px;
            }
            
            .table-header {
                flex-direction: column;
                align-items: flex-start;
                gap: 8px;
            }
            
            table {
                font-size: 13px;
            }
            
            table th,
            table td {
                padding: 10px 12px;
            }
            
            .fullscreen-toggle {
                bottom: 16px;
                right: 16px;
                width: 44px;
                height: 44px;
                font-size: 18px;
            }
        }
        
        @media (max-width: 480px) {
            .main-content {
                padding: 12px;
            }
            
            .top-bar {
                padding: 12px;
            }
            
            .top-bar-actions {
                flex-direction: column;
                align-items: stretch;
            }
            
            .top-bar-actions .btn {
                min-width: unset;
                width: 100%;
                justify-content: center;
                font-size: 13px;
                padding: 10px 14px;
            }
            
            .stats-grid {
                grid-template-columns: 1fr;
            }
            
            .date-presets {
                flex-wrap: wrap;
            }
            
            .date-presets .preset-btn {
                flex: 1;
                min-width: 60px;
                font-size: 10px;
                padding: 4px 6px;
            }
            
            table th,
            table td {
                padding: 8px 10px;
                font-size: 12px;
            }
            
            .fullscreen-toggle {
                bottom: 12px;
                right: 12px;
                width: 40px;
                height: 40px;
                font-size: 16px;
            }
        }
        
        @media print {
            .sidebar,
            .top-bar-actions,
            .btn,
            .no-print,
            .fullscreen-toggle {
                display: none !important;
            }
            
            .main-content {
                margin-left: 0 !important;
                padding: 20px !important;
                width: 100% !important;
            }
            
            .stat-card,
            .chart-card,
            .table-container {
                box-shadow: none !important;
                border: 1px solid #ddd !important;
            }
            
            body {
                background: white !important;
                color: black !important;
            }
        }
    </style>
</head>
<body>
    <!-- Sidebar Overlay -->
    <div class="sidebar-overlay" id="sidebarOverlay"></div>
    
    <!-- Fullscreen Toggle Button -->
    <button class="fullscreen-toggle no-print" id="fullscreenToggle" title="Toggle Fullscreen">
        <i class="fas fa-expand"></i>
    </button>
    
    <div class="admin-layout">
        <?php include 'partials/sidebar.php'; ?>
        
        <main class="main-content">
            <div class="top-bar">
                <div class="page-title">
                    <h1>Dashboard</h1>
                    <p>Supply chain analytics and insights overview</p>
                </div>
                <div class="top-bar-actions">
                    <!-- Back to Dashboard Button (already on dashboard, but shown as active) -->
                    <a href="dashboard.php" class="btn btn-back" style="border-color: var(--primary); color: var(--primary);">
                        <i class="fas fa-home"></i> Dashboard
                    </a>
                    
                    <!-- Date Presets -->
                    <div class="date-presets">
                        <button class="preset-btn <?php echo $datePreset === 'today' ? 'active' : ''; ?>" onclick="setDatePreset('today')">Today</button>
                        <button class="preset-btn <?php echo $datePreset === 'last_7' ? 'active' : ''; ?>" onclick="setDatePreset('last_7')">Last 7 Days</button>
                        <button class="preset-btn <?php echo $datePreset === 'this_month' ? 'active' : ''; ?>" onclick="setDatePreset('this_month')">This Month</button>
                        <button class="preset-btn <?php echo $datePreset === 'last_30' ? 'active' : ''; ?>" onclick="setDatePreset('last_30')">Last 30 Days</button>
                        <form method="GET" style="display: flex; gap: 4px; align-items: center;">
                            <input type="date" name="date_from" value="<?php echo $dateFrom; ?>" style="width: 120px;">
                            <span style="color: var(--secondary-text); font-size: 12px;">to</span>
                            <input type="date" name="date_to" value="<?php echo $dateTo; ?>" style="width: 120px;">
                            <input type="hidden" name="date_preset" value="custom">
                            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
                        </form>
                    </div>
                    
                    <!-- Export Dropdown -->
                    <div class="dropdown">
                        <button class="btn btn-outline" onclick="toggleExportDropdown()">
                            <i class="fas fa-download"></i> Export Report
                        </button>
                        <div class="dropdown-content" id="exportDropdown">
                            <a href="#" onclick="exportReport('pdf')">
                                <i class="fas fa-file-pdf"></i> Export PDF
                            </a>
                            <a href="#" onclick="exportReport('excel')">
                                <i class="fas fa-file-excel"></i> Export Excel
                            </a>
                        </div>
                    </div>

                    <!-- AI Daily Narrative Button -->
                    <button type="button" class="btn btn-primary" onclick="openAiNarrativeModal()" style="background: linear-gradient(135deg, #2563EB, #7C3AED); border:none; box-shadow: 0 4px 12px rgba(37,99,235,0.25);">
                        <i class="fas fa-robot"></i> AI Daily Narrative
                    </button>
                    
                    <a href="../logout.php" class="btn btn-outline">
                        <i class="fas fa-sign-out-alt"></i> Logout
                    </a>
                </div>
            </div>
            
            <!-- Stats -->
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="label"><i class="fas fa-box"></i> Total Products</div>
                    <div class="value"><?php echo number_format($totalProducts); ?></div>
                    <div class="sub-value"><?php echo $outOfStock; ?> out of stock</div>
                </div>
                <div class="stat-card">
                    <div class="label"><i class="fas fa-truck"></i> Total Suppliers</div>
                    <div class="value"><?php echo number_format($totalSuppliers); ?></div>
                    <div class="sub-value">Active vendors</div>
                </div>
                <div class="stat-card">
                    <div class="label"><i class="fas fa-file-invoice"></i> Purchase Orders</div>
                    <div class="value"><?php echo number_format($totalPOs); ?></div>
                    <div class="sub-value"><?php echo $pendingPOs; ?> pending</div>
                </div>
                <div class="stat-card">
                    <div class="label"><i class="fas fa-warehouse"></i> Inventory Value</div>
                    <div class="value">₱<?php echo number_format($inventoryValue, 2); ?></div>
                    <div class="sub-value">Total stock value</div>
                </div>
            </div>
            
            <!-- Additional Stats Row -->
            <div class="stats-grid" style="margin-bottom: 28px;">
                <div class="stat-card" style="border-color: var(--accent);">
                    <div class="label"><i class="fas fa-arrow-down" style="color: var(--accent);"></i> Received</div>
                    <div class="value" style="color: var(--accent);"><?php echo number_format($stockMovements['total_received'] ?? 0); ?></div>
                    <div class="sub-value">Units received (<?php echo $datePreset; ?>)</div>
                </div>
                <div class="stat-card" style="border-color: #DC2626;">
                    <div class="label"><i class="fas fa-arrow-up" style="color: #DC2626;"></i> Issued</div>
                    <div class="value" style="color: #DC2626;"><?php echo number_format($stockMovements['total_issued'] ?? 0); ?></div>
                    <div class="sub-value">Units issued (<?php echo $datePreset; ?>)</div>
                </div>
                <div class="stat-card" style="border-color: #1E40AF;">
                    <div class="label"><i class="fas fa-ship" style="color: #1E40AF;"></i> Total Shipments</div>
                    <div class="value" style="color: #1E40AF;"><?php echo number_format($totalShipments); ?></div>
                    <div class="sub-value">All shipments</div>
                </div>
                <div class="stat-card" style="border-color: #F59E0B;">
                    <div class="label"><i class="fas fa-exclamation-triangle" style="color: #F59E0B;"></i> Low Stock Items</div>
                    <div class="value" style="color: #F59E0B;"><?php echo number_format($lowStock); ?></div>
                    <div class="sub-value">Items below reorder point</div>
                </div>
            </div>
            
            <!-- Charts -->
            <div class="charts-grid">
                <!-- Inventory Value Trend -->
                <div class="chart-card">
                    <div class="chart-header">
                        <h3>Inventory Value Trend</h3>
                        <span class="role-badge">Top Products</span>
                    </div>
                    <canvas id="inventoryChart"></canvas>
                </div>
                
                <!-- Supplier Performance -->
                <div class="chart-card">
                    <div class="chart-header">
                        <h3>Supplier Performance Scorecard</h3>
                        <span class="role-badge">Overall Score</span>
                    </div>
                    <canvas id="supplierChart"></canvas>
                </div>
            </div>
            
            <!-- Recent Activity & Top Products -->
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 28px;">
                <!-- Recent Activity -->
                <div class="table-container">
                    <div class="table-header">
                        <h2><i class="fas fa-history" style="color: var(--primary);"></i> Recent Activity</h2>
                    </div>
                    <div style="padding: 16px 24px;">
                        <?php if (!empty($recentActivities)): ?>
                            <?php foreach ($recentActivities as $activity): ?>
                            <div class="activity-item">
                                <div class="activity-icon">
                                    <i class="fas fa-circle" style="font-size: 10px;"></i>
                                </div>
                                <div class="activity-content">
                                    <div class="action"><?php echo htmlspecialchars($activity['action']); ?></div>
                                    <div class="details"><?php echo htmlspecialchars($activity['description']); ?></div>
                                    <div class="time"><?php echo date('M d, Y h:i A', strtotime($activity['created_at'])); ?></div>
                                </div>
                                <span class="role-badge"><?php echo htmlspecialchars($activity['user_name'] ?? 'System'); ?></span>
                            </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-history"></i>
                                <p>No recent activity</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                
                <!-- Top Products -->
                <div class="table-container">
                    <div class="table-header">
                        <h2><i class="fas fa-chart-line" style="color: var(--accent);"></i> Top Products by Value</h2>
                    </div>
                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th>SKU</th>
                                    <th>Stock</th>
                                    <th>Value</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($topProducts)): ?>
                                    <?php foreach ($topProducts as $product): ?>
                                    <tr>
                                        <td><strong><?php echo htmlspecialchars($product['product_name']); ?></strong></td>
                                        <td><?php echo htmlspecialchars($product['sku']); ?></td>
                                        <td><?php echo number_format($product['current_stock']); ?></td>
                                        <td>₱<?php echo number_format($product['total_value'], 2); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="4" class="empty-state">
                                            <i class="fas fa-box"></i>
                                            <p>No products found</p>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </main>
    </div>
    
    <script>
        // ============================================
        // DATE PRESETS
        // ============================================
        function setDatePreset(preset) {
            var url = new URL(window.location.href);
            url.searchParams.set('date_preset', preset);
            url.searchParams.delete('date_from');
            url.searchParams.delete('date_to');
            window.location.href = url.toString();
        }
        
        // ============================================
        // EXPORT DROPDOWN
        // ============================================
        function toggleExportDropdown() {
            var dropdown = document.getElementById('exportDropdown');
            dropdown.classList.toggle('show');
        }
        
        document.addEventListener('click', function(event) {
            if (!event.target.closest('.dropdown')) {
                document.querySelectorAll('.dropdown-content').forEach(function(el) {
                    el.classList.remove('show');
                });
            }
        });
        
        function exportReport(format) {
            var url = new URL(window.location.href);
            url.searchParams.set('action', 'export');
            url.searchParams.set('format', format);
            window.location.href = url.toString();
        }
        
        // ============================================
        // CHARTS
        // ============================================
        document.addEventListener('DOMContentLoaded', function() {
            // Inventory Chart
            var ctx1 = document.getElementById('inventoryChart');
            if (ctx1) {
                var inventoryData = <?php 
                    $labels = [];
                    $values = [];
                    foreach ($topProducts as $product) {
                        $labels[] = $product['product_name'];
                        $values[] = $product['total_value'];
                    }
                    echo json_encode(['labels' => $labels, 'values' => $values]);
                ?>;
                
                new Chart(ctx1, {
                    type: 'bar',
                    data: {
                        labels: inventoryData.labels,
                        datasets: [{
                            label: 'Stock Value (₱)',
                            data: inventoryData.values,
                            backgroundColor: [
                                'rgba(47, 128, 237, 0.7)',
                                'rgba(86, 204, 242, 0.7)',
                                'rgba(39, 174, 96, 0.7)',
                                'rgba(245, 158, 11, 0.7)',
                                'rgba(220, 38, 38, 0.7)'
                            ],
                            borderColor: [
                                '#2F80ED',
                                '#56CCF2',
                                '#27AE60',
                                '#F59E0B',
                                '#DC2626'
                            ],
                            borderWidth: 2,
                            borderRadius: 4
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: {
                                display: false
                            }
                        },
                        scales: {
                            y: {
                                beginAtZero: true,
                                grid: {
                                    color: 'rgba(0,0,0,0.05)'
                                },
                                ticks: {
                                    callback: function(value) {
                                        return '₱' + value.toLocaleString();
                                    }
                                }
                            },
                            x: {
                                grid: {
                                    display: false
                                }
                            }
                        }
                    }
                });
            }
            
            // Supplier Chart
            var ctx2 = document.getElementById('supplierChart');
            if (ctx2) {
                var supplierData = <?php 
                    $labels = [];
                    $scores = [];
                    foreach ($topSuppliers as $supplier) {
                        $labels[] = $supplier['company_name'];
                        $scores[] = round($supplier['overall_score'] ?? 0, 1);
                    }
                    echo json_encode(['labels' => $labels, 'scores' => $scores]);
                ?>;
                
                new Chart(ctx2, {
                    type: 'bar',
                    data: {
                        labels: supplierData.labels,
                        datasets: [{
                            label: 'Overall Score %',
                            data: supplierData.scores,
                            backgroundColor: [
                                'rgba(39, 174, 96, 0.7)',
                                'rgba(47, 128, 237, 0.7)',
                                'rgba(86, 204, 242, 0.7)',
                                'rgba(245, 158, 11, 0.7)',
                                'rgba(220, 38, 38, 0.7)'
                            ],
                            borderColor: [
                                '#27AE60',
                                '#2F80ED',
                                '#56CCF2',
                                '#F59E0B',
                                '#DC2626'
                            ],
                            borderWidth: 2,
                            borderRadius: 4
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: {
                                display: false
                            }
                        },
                        scales: {
                            y: {
                                beginAtZero: true,
                                max: 100,
                                grid: {
                                    color: 'rgba(0,0,0,0.05)'
                                },
                                ticks: {
                                    callback: function(value) {
                                        return value + '%';
                                    }
                                }
                            },
                            x: {
                                grid: {
                                    display: false
                                }
                            }
                        }
                    }
                });
            }
        });
        
        // ============================================
        // FULLSCREEN TOGGLE
        // ============================================
        document.addEventListener('DOMContentLoaded', function() {
            var fullscreenBtn = document.getElementById('fullscreenToggle');
            var icon = fullscreenBtn.querySelector('i');
            
            fullscreenBtn.addEventListener('click', function() {
                if (!document.fullscreenElement) {
                    document.documentElement.requestFullscreen().catch(function(err) {
                        console.log('Fullscreen not supported');
                    });
                    icon.className = 'fas fa-compress';
                } else {
                    if (document.exitFullscreen) {
                        document.exitFullscreen();
                        icon.className = 'fas fa-expand';
                    }
                }
            });
            
            document.addEventListener('fullscreenchange', function() {
                if (document.fullscreenElement) {
                    icon.className = 'fas fa-compress';
                } else {
                    icon.className = 'fas fa-expand';
                }
            });
        });
        
        // ============================================
        // SIDEBAR TOGGLE (Mobile)
        // ============================================
        document.addEventListener('DOMContentLoaded', function() {
            var sidebar = document.querySelector('.sidebar');
            var overlay = document.getElementById('sidebarOverlay');
            
            var brand = document.querySelector('.sidebar-brand');
            if (brand) {
                var toggleBtn = document.createElement('button');
                toggleBtn.className = 'sidebar-toggle-btn';
                toggleBtn.innerHTML = '<i class="fas fa-bars"></i>';
                toggleBtn.setAttribute('aria-label', 'Toggle Sidebar');
                toggleBtn.addEventListener('click', function(e) {
                    e.stopPropagation();
                    sidebar.classList.toggle('open');
                    overlay.classList.toggle('active');
                });
                brand.appendChild(toggleBtn);
            }
            
            if (overlay) {
                overlay.addEventListener('click', function() {
                    sidebar.classList.remove('open');
                    overlay.classList.remove('active');
                });
            }
            
            window.addEventListener('resize', function() {
                if (window.innerWidth > 768 && sidebar.classList.contains('open')) {
                    sidebar.classList.remove('open');
                    overlay.classList.remove('active');
                }
            });
        });

        // ============================================
        // AI DAILY NARRATIVE REPORT MODAL & LOGIC
        // ============================================
        var currentNarrativeMarkdown = '';
        var currentNarrativeReport = null;

        function openAiNarrativeModal() {
            var modal = document.getElementById('aiNarrativeModal');
            if (modal) {
                modal.style.display = 'flex';
                loadAiNarrative();
            }
        }

        function closeAiNarrativeModal() {
            var modal = document.getElementById('aiNarrativeModal');
            if (modal) {
                modal.style.display = 'none';
            }
        }

        function buildSupplyChainDiagram(rep) {
            var raw = rep.raw_metrics || {};
            var sec = rep.sections || {};
            var rec = Number(raw.received_qty !== undefined ? raw.received_qty : (sec.warehouse && sec.warehouse.metrics ? sec.warehouse.metrics.received : 0));
            var iss = Number(raw.issued_qty !== undefined ? raw.issued_qty : (sec.warehouse && sec.warehouse.metrics ? sec.warehouse.metrics.issued : 0));
            var net = Number(raw.net_change !== undefined ? raw.net_change : (rec - iss));
            var poCount = Number(raw.po_count !== undefined ? raw.po_count : (sec.procurement && sec.procurement.metrics ? sec.procurement.metrics.po_count : 0));
            var poSpend = Number(raw.po_spend !== undefined ? raw.po_spend : (sec.procurement && sec.procurement.metrics ? sec.procurement.metrics.total_spend : 0));
            var shipments = Number(raw.shipments_count !== undefined ? raw.shipments_count : (sec.logistics && sec.logistics.metrics ? sec.logistics.metrics.shipments : 0));
            var activeBids = Number(sec.logistics && sec.logistics.metrics ? sec.logistics.metrics.active_bids : 0);
            var lowStock = Number(raw.low_stock_count !== undefined ? raw.low_stock_count : (sec.risk && sec.risk.metrics ? sec.risk.metrics.low_stock : 0));
            var outStock = Number(raw.out_of_stock_count !== undefined ? raw.out_of_stock_count : (sec.risk && sec.risk.metrics ? sec.risk.metrics.out_of_stock : 0));

            var totalMovement = rec + iss;
            var recPct = totalMovement > 0 ? Math.round((rec / totalMovement) * 100) : 50;
            var issPct = totalMovement > 0 ? (100 - recPct) : 50;

            var dHtml = '';
            dHtml += '<div class="ai-narrative-diagram-card" style="background:var(--card); border:1px solid var(--border); border-radius:14px; padding:20px; margin-bottom:20px; box-shadow:0 4px 16px rgba(0,0,0,0.04);">';
            
            // Diagram Header
            dHtml += '  <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; flex-wrap:wrap; gap:10px;">';
            dHtml += '    <div>';
            dHtml += '      <h4 style="margin:0; font-size:15px; font-weight:700; color:var(--text); display:flex; align-items:center; gap:8px;">';
            dHtml += '        <i class="fas fa-network-wired" style="color:#2563EB;"></i> Supply Chain Architecture &amp; Operational Flow Diagram';
            dHtml += '      </h4>';
            dHtml += '      <span style="font-size:11.5px; color:var(--secondary-text);">Synthesized operational sequence from procurement commitments through warehouse custody to fleet transits</span>';
            dHtml += '    </div>';
            dHtml += '    <span style="background:linear-gradient(135deg, rgba(37,99,235,0.1), rgba(124,58,237,0.1)); color:#2563EB; border:1px solid rgba(37,99,235,0.25); padding:4px 12px; border-radius:20px; font-size:11.5px; font-weight:600;"><i class="fas fa-project-diagram"></i> Live Pipeline Map</span>';
            dHtml += '  </div>';

            // Visual Pipeline Nodes
            dHtml += '  <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(130px, 1fr)); gap:10px; align-items:stretch; margin-bottom:18px;">';

            // Node 1: Procurement
            dHtml += '    <div style="background:var(--bg); border:1px solid rgba(37,99,235,0.3); border-top:3.5px solid #2563EB; border-radius:10px; padding:12px; text-align:center;">';
            dHtml += '      <div style="width:34px; height:34px; border-radius:8px; background:rgba(37,99,235,0.12); color:#2563EB; display:inline-flex; align-items:center; justify-content:center; margin-bottom:6px; font-size:14px;"><i class="fas fa-file-invoice-dollar"></i></div>';
            dHtml += '      <div style="font-size:10.5px; font-weight:700; text-transform:uppercase; color:var(--secondary-text); letter-spacing:0.5px;">1. Sourcing</div>';
            dHtml += '      <div style="font-size:15px; font-weight:700; color:var(--text); margin:3px 0;">' + poCount + ' Active POs</div>';
            dHtml += '      <div style="font-size:11px; color:#2563EB; font-weight:600;">₱' + Number(poSpend).toLocaleString(undefined, {minimumFractionDigits:2}) + '</div>';
            dHtml += '    </div>';

            // Node 2: Receiving
            dHtml += '    <div style="background:var(--bg); border:1px solid rgba(217,119,6,0.3); border-top:3.5px solid #D97706; border-radius:10px; padding:12px; text-align:center;">';
            dHtml += '      <div style="width:34px; height:34px; border-radius:8px; background:rgba(217,119,6,0.12); color:#D97706; display:inline-flex; align-items:center; justify-content:center; margin-bottom:6px; font-size:14px;"><i class="fas fa-dolly-flatbed"></i></div>';
            dHtml += '      <div style="font-size:10.5px; font-weight:700; text-transform:uppercase; color:var(--secondary-text); letter-spacing:0.5px;">2. Dock Intake</div>';
            dHtml += '      <div style="font-size:15px; font-weight:700; color:var(--text); margin:3px 0;">+' + rec.toLocaleString() + '</div>';
            dHtml += '      <div style="font-size:11px; color:#D97706; font-weight:600;">Inbound Units</div>';
            dHtml += '    </div>';

            // Node 3: Warehouse Hub
            dHtml += '    <div style="background:var(--bg); border:1px solid rgba(124,58,237,0.3); border-top:3.5px solid #7C3AED; border-radius:10px; padding:12px; text-align:center;">';
            dHtml += '      <div style="width:34px; height:34px; border-radius:8px; background:rgba(124,58,237,0.12); color:#7C3AED; display:inline-flex; align-items:center; justify-content:center; margin-bottom:6px; font-size:14px;"><i class="fas fa-warehouse"></i></div>';
            dHtml += '      <div style="font-size:10.5px; font-weight:700; text-transform:uppercase; color:var(--secondary-text); letter-spacing:0.5px;">3. Warehouse</div>';
            dHtml += '      <div style="font-size:15px; font-weight:700; color:' + (net >= 0 ? '#10B981' : '#DC2626') + '; margin:3px 0;">' + (net >= 0 ? '+' : '') + net.toLocaleString() + '</div>';
            dHtml += '      <div style="font-size:11px; color:#7C3AED; font-weight:600;">Net Balance</div>';
            dHtml += '    </div>';

            // Node 4: Dispatches
            dHtml += '    <div style="background:var(--bg); border:1px solid rgba(5,150,105,0.3); border-top:3.5px solid #059669; border-radius:10px; padding:12px; text-align:center;">';
            dHtml += '      <div style="width:34px; height:34px; border-radius:8px; background:rgba(5,150,105,0.12); color:#059669; display:inline-flex; align-items:center; justify-content:center; margin-bottom:6px; font-size:14px;"><i class="fas fa-boxes-packing"></i></div>';
            dHtml += '      <div style="font-size:10.5px; font-weight:700; text-transform:uppercase; color:var(--secondary-text); letter-spacing:0.5px;">4. Dispatches</div>';
            dHtml += '      <div style="font-size:15px; font-weight:700; color:var(--text); margin:3px 0;">-' + iss.toLocaleString() + '</div>';
            dHtml += '      <div style="font-size:11px; color:#059669; font-weight:600;">Issued Units</div>';
            dHtml += '    </div>';

            // Node 5: Transit & Logistics
            dHtml += '    <div style="background:var(--bg); border:1px solid rgba(8,145,178,0.3); border-top:3.5px solid #0891B2; border-radius:10px; padding:12px; text-align:center;">';
            dHtml += '      <div style="width:34px; height:34px; border-radius:8px; background:rgba(8,145,178,0.12); color:#0891B2; display:inline-flex; align-items:center; justify-content:center; margin-bottom:6px; font-size:14px;"><i class="fas fa-truck-moving"></i></div>';
            dHtml += '      <div style="font-size:10.5px; font-weight:700; text-transform:uppercase; color:var(--secondary-text); letter-spacing:0.5px;">5. Fleet Freight</div>';
            dHtml += '      <div style="font-size:15px; font-weight:700; color:var(--text); margin:3px 0;">' + shipments + ' Transits</div>';
            dHtml += '      <div style="font-size:11px; color:#0891B2; font-weight:600;">' + activeBids + ' Active Tenders</div>';
            dHtml += '    </div>';
            dHtml += '  </div>';

            // Risk & Flow Bar
            dHtml += '  <div style="background:var(--bg); border:1px solid var(--border); border-radius:10px; padding:14px; display:flex; flex-direction:column; gap:10px;">';
            dHtml += '    <div style="display:flex; justify-content:space-between; align-items:center; font-size:12px; flex-wrap:wrap; gap:8px;">';
            dHtml += '      <span style="font-weight:600; color:var(--text);"><i class="fas fa-chart-line" style="color:#2563EB;"></i> Warehouse Motion Ratio:</span>';
            dHtml += '      <div style="display:flex; gap:16px; font-size:12px;">';
            dHtml += '        <span style="color:#D97706; font-weight:600;"><i class="fas fa-arrow-down"></i> Inbound: ' + rec.toLocaleString() + ' (' + recPct + '%)</span>';
            dHtml += '        <span style="color:#059669; font-weight:600;"><i class="fas fa-arrow-up"></i> Outbound: ' + iss.toLocaleString() + ' (' + issPct + '%)</span>';
            dHtml += '      </div>';
            dHtml += '    </div>';

            // Progress Bar
            dHtml += '    <div style="height:10px; border-radius:5px; background:rgba(0,0,0,0.06); display:flex; overflow:hidden;">';
            dHtml += '      <div style="width:' + recPct + '%; background:linear-gradient(90deg, #F59E0B, #D97706);" title="Inbound ' + recPct + '%"></div>';
            dHtml += '      <div style="width:' + issPct + '%; background:linear-gradient(90deg, #10B981, #059669);" title="Outbound ' + issPct + '%"></div>';
            dHtml += '    </div>';

            // Risk Sentinel Strip
            var riskColor = (outStock > 0) ? '#DC2626' : (lowStock > 0 ? '#D97706' : '#10B981');
            var riskBg = (outStock > 0) ? 'rgba(220,38,38,0.08)' : (lowStock > 0 ? 'rgba(217,119,6,0.08)' : 'rgba(16,185,129,0.08)');
            dHtml += '    <div style="display:flex; justify-content:space-between; align-items:center; background:' + riskBg + '; border:1px solid ' + riskColor + '40; border-radius:8px; padding:8px 12px; font-size:12px; flex-wrap:wrap; gap:8px; margin-top:4px;">';
            dHtml += '      <span style="color:' + riskColor + '; font-weight:600;"><i class="fas fa-shield-alt"></i> Inventory Sentinel Status:</span>';
            dHtml += '      <div style="display:flex; gap:14px; font-size:12px;">';
            dHtml += '        <span style="color:' + (outStock > 0 ? '#DC2626' : 'var(--text)') + '; font-weight:600;"><i class="fas fa-times-circle"></i> ' + outStock + ' Zero-Stock Outages</span>';
            dHtml += '        <span style="color:' + (lowStock > 0 ? '#D97706' : 'var(--text)') + '; font-weight:600;"><i class="fas fa-exclamation-triangle"></i> ' + lowStock + ' Safety Threshold Breaches</span>';
            dHtml += '      </div>';
            dHtml += '    </div>';

            dHtml += '  </div>'; // end risk bar
            dHtml += '</div>'; // end card

            return dHtml;
        }

        function loadAiNarrative() {
            var dateVal = document.getElementById('aiReportDate').value || '<?php echo date("Y-m-d"); ?>';
            var loadingEl = document.getElementById('aiNarrativeLoading');
            var container = document.getElementById('aiNarrativeContainer');

            loadingEl.style.display = 'block';
            container.style.display = 'none';

            fetch('../api/report.php?action=narrative&date=' + encodeURIComponent(dateVal))
                .then(function(res) {
                    if (!res.ok) throw new Error('Failed to generate report');
                    return res.json();
                })
                .then(function(data) {
                    loadingEl.style.display = 'none';
                    container.style.display = 'block';

                    if (!data.success || !data.report) {
                        container.innerHTML = '<div style="color:#DC2626; padding:20px; text-align:center;">Failed to generate AI report: ' + (data.error || 'Unknown error') + '</div>';
                        return;
                    }

                    var rep = data.report;
                    currentNarrativeReport = rep;
                    currentNarrativeMarkdown = rep.full_markdown || rep.executive_summary;

                    var html = '';
                    
                    // Header Card
                    html += '<div style="background:var(--bg); border:1px solid var(--border); border-radius:12px; padding:18px; margin-bottom:20px;">';
                    html += '  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">';
                    html += '    <div>';
                    html += '      <h3 style="margin:0; font-size:18px; color:var(--text);">' + rep.formatted_date + '</h3>';
                    html += '      <small style="color:var(--secondary-text);">Synthesized at ' + rep.generated_at + '</small>';
                    html += '    </div>';
                    html += '    <span style="background:rgba(37,99,235,0.12); color:#2563EB; padding:4px 12px; border-radius:16px; font-size:12px; font-weight:600;"><i class="fas fa-check-circle"></i> AI Certified Briefing</span>';
                    html += '  </div>';
                    html += '</div>';

                    // Operational Architecture & Flow Diagram
                    html += buildSupplyChainDiagram(rep);

                    // System Operational Data Graphs
                    html += buildSystemDataGraphsHtml(rep);

                    // Sections
                    var sec = rep.sections;
                    if (sec) {
                        // Executive Overview
                        if (sec.executive) {
                            html += '<div style="background:var(--card); border:1px solid var(--border); border-left:4px solid #2563EB; border-radius:10px; padding:18px; margin-bottom:16px;">';
                            html += '  <h4 style="margin:0 0 8px; color:#2563EB; font-size:15px;"><i class="' + sec.executive.icon + '"></i> ' + sec.executive.title + '</h4>';
                            html += '  <p style="margin:0; font-size:13px; line-height:1.7; color:var(--text);">' + sec.executive.content + '</p>';
                            html += '</div>';
                        }

                        // Warehouse & Procurement 2-column grid
                        html += '<div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:16px;">';
                        if (sec.warehouse) {
                            html += '  <div style="background:var(--bg); border:1px solid var(--border); border-radius:10px; padding:16px;">';
                            html += '    <h4 style="margin:0 0 8px; color:var(--text); font-size:14px;"><i class="' + sec.warehouse.icon + '" style="color:#D97706;"></i> ' + sec.warehouse.title + '</h4>';
                            html += '    <p style="margin:0 0 10px; font-size:12px; line-height:1.6; color:var(--text);">' + sec.warehouse.content + '</p>';
                            if (sec.warehouse.metrics) {
                                html += '    <div style="display:flex; gap:12px; font-size:11px; color:var(--secondary-text); border-top:1px solid var(--border); padding-top:8px;">';
                                html += '      <span>Inbound: <strong>+' + Number(sec.warehouse.metrics.received).toLocaleString() + '</strong></span>';
                                html += '      <span>Outbound: <strong>-' + Number(sec.warehouse.metrics.issued).toLocaleString() + '</strong></span>';
                                html += '    </div>';
                            }
                            html += '  </div>';
                        }
                        if (sec.procurement) {
                            html += '  <div style="background:var(--bg); border:1px solid var(--border); border-radius:10px; padding:16px;">';
                            html += '    <h4 style="margin:0 0 8px; color:var(--text); font-size:14px;"><i class="' + sec.procurement.icon + '" style="color:#059669;"></i> ' + sec.procurement.title + '</h4>';
                            html += '    <p style="margin:0 0 10px; font-size:12px; line-height:1.6; color:var(--text);">' + sec.procurement.content + '</p>';
                            if (sec.procurement.metrics) {
                                html += '    <div style="display:flex; gap:12px; font-size:11px; color:var(--secondary-text); border-top:1px solid var(--border); padding-top:8px;">';
                                html += '      <span>POs: <strong>' + sec.procurement.metrics.po_count + '</strong></span>';
                                html += '      <span>Spend: <strong>₱' + Number(sec.procurement.metrics.total_spend).toLocaleString(undefined, {minimumFractionDigits:2}) + '</strong></span>';
                                html += '    </div>';
                            }
                            html += '  </div>';
                        }
                        html += '</div>';

                        // Logistics
                        if (sec.logistics) {
                            html += '<div style="background:var(--bg); border:1px solid var(--border); border-radius:10px; padding:16px; margin-bottom:16px;">';
                            html += '  <h4 style="margin:0 0 8px; color:var(--text); font-size:14px;"><i class="' + sec.logistics.icon + '" style="color:#2563EB;"></i> ' + sec.logistics.title + '</h4>';
                            html += '  <p style="margin:0; font-size:12px; line-height:1.6; color:var(--text);">' + sec.logistics.content + '</p>';
                            html += '</div>';
                        }

                        // Risk Watchlist
                        if (sec.risk) {
                            var isCriticalRisk = sec.risk.metrics && sec.risk.metrics.out_of_stock > 0;
                            html += '<div style="background:' + (isCriticalRisk ? 'rgba(220,38,38,0.06)' : 'var(--bg)') + '; border:1px solid ' + (isCriticalRisk ? '#FECACA' : 'var(--border)') + '; border-radius:10px; padding:16px; margin-bottom:16px;">';
                            html += '  <h4 style="margin:0 0 8px; color:' + (isCriticalRisk ? '#DC2626' : 'var(--text)') + '; font-size:14px;"><i class="' + sec.risk.icon + '"></i> ' + sec.risk.title + '</h4>';
                            html += '  <p style="margin:0; font-size:12px; line-height:1.6; color:var(--text);">' + sec.risk.content + '</p>';
                            html += '</div>';
                        }

                        // Directives
                        if (sec.directives && sec.directives.items && sec.directives.items.length > 0) {
                            html += '<div style="background:var(--card); border:1px solid var(--border); border-radius:10px; padding:18px;">';
                            html += '  <h4 style="margin:0 0 10px; color:var(--text); font-size:14px;"><i class="' + sec.directives.icon + '" style="color:#7C3AED;"></i> ' + sec.directives.title + '</h4>';
                            html += '  <ul style="margin:0; padding-left:20px; font-size:13px; line-height:1.7; color:var(--text);">';
                            sec.directives.items.forEach(function(item) {
                                html += '    <li style="margin-bottom:6px;">' + item + '</li>';
                            });
                            html += '  </ul>';
                            html += '</div>';
                        }
                    }

                    container.innerHTML = html;
                    setTimeout(function() {
                        renderAiNarrativeCharts(rep.graph_data);
                    }, 50);
                })
                .catch(function(err) {
                    loadingEl.style.display = 'none';
                    container.style.display = 'block';
                    container.innerHTML = '<div style="color:#DC2626; padding:20px; text-align:center;">Failed to connect to AI report service: ' + err.message + '</div>';
                });
        }

        var aiMovementChartInstance = null;
        var aiCategoryChartInstance = null;
        var aiProcurementChartInstance = null;

        function buildSystemDataGraphsHtml(rep) {
            var gHtml = '';
            gHtml += '<div class="narrative-charts-card" style="background:var(--card); border:1px solid var(--border); border-radius:14px; padding:20px; margin-bottom:20px; box-shadow:0 4px 16px rgba(0,0,0,0.04);">';
            
            gHtml += '  <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; flex-wrap:wrap; gap:8px;">';
            gHtml += '    <div>';
            gHtml += '      <h4 style="margin:0; font-size:15px; font-weight:700; color:var(--text); display:flex; align-items:center; gap:8px;">';
            gHtml += '        <i class="fas fa-chart-pie" style="color:#2563EB;"></i> System Operational Data Graphs &amp; Telemetry';
            gHtml += '      </h4>';
            gHtml += '      <span style="font-size:11.5px; color:var(--secondary-text);">Multi-dimensional warehouse movement, category asset distribution, and spend telemetry</span>';
            gHtml += '    </div>';
            gHtml += '    <span style="font-size:11.5px; background:rgba(37,99,235,0.08); color:#2563EB; border:1px solid rgba(37,99,235,0.2); padding:3px 10px; border-radius:12px; font-weight:600;"><i class="fas fa-database"></i> Live Database Graphs</span>';
            gHtml += '  </div>';

            // Top row: 2 charts
            gHtml += '  <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:16px;">';

            // Chart 1: Stock Movement Trend
            gHtml += '    <div style="background:var(--bg); border:1px solid var(--border); border-radius:12px; padding:16px;">';
            gHtml += '      <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">';
            gHtml += '        <span style="font-size:13px; font-weight:600; color:var(--text);"><i class="fas fa-arrows-split-up-and-left" style="color:#2563EB;"></i> Stock Velocity (Last 7 Days)</span>';
            gHtml += '        <small style="font-size:11px; color:var(--secondary-text);">Units</small>';
            gHtml += '      </div>';
            gHtml += '      <div style="position:relative; height:200px;">';
            gHtml += '        <canvas id="aiChartMovement"></canvas>';
            gHtml += '      </div>';
            gHtml += '    </div>';

            // Chart 2: Category Valuation
            gHtml += '    <div style="background:var(--bg); border:1px solid var(--border); border-radius:12px; padding:16px;">';
            gHtml += '      <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">';
            gHtml += '        <span style="font-size:13px; font-weight:600; color:var(--text);"><i class="fas fa-chart-pie" style="color:#7C3AED;"></i> Inventory Valuation by Category</span>';
            gHtml += '        <small style="font-size:11px; color:var(--secondary-text);">Asset Value (₱)</small>';
            gHtml += '      </div>';
            gHtml += '      <div style="position:relative; height:200px;">';
            gHtml += '        <canvas id="aiChartCategory"></canvas>';
            gHtml += '      </div>';
            gHtml += '    </div>';

            gHtml += '  </div>'; // end grid

            // Chart 3: Procurement PO Commitments by Status
            gHtml += '  <div style="background:var(--bg); border:1px solid var(--border); border-radius:12px; padding:16px;">';
            gHtml += '    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">';
            gHtml += '      <span style="font-size:13px; font-weight:600; color:var(--text);"><i class="fas fa-file-invoice-dollar" style="color:#059669;"></i> Procurement Spend by Purchase Order Status</span>';
            gHtml += '      <small style="font-size:11px; color:var(--secondary-text);">Total Commitments (₱)</small>';
            gHtml += '    </div>';
            gHtml += '    <div style="position:relative; height:150px;">';
            gHtml += '      <canvas id="aiChartProcurement"></canvas>';
            gHtml += '    </div>';
            gHtml += '  </div>';

            gHtml += '</div>'; // end card

            return gHtml;
        }

        function renderAiNarrativeCharts(graphData) {
            if (!window.Chart) return;
            graphData = graphData || {};

            if (aiMovementChartInstance) { try { aiMovementChartInstance.destroy(); } catch(e){} aiMovementChartInstance = null; }
            if (aiCategoryChartInstance) { try { aiCategoryChartInstance.destroy(); } catch(e){} aiCategoryChartInstance = null; }
            if (aiProcurementChartInstance) { try { aiProcurementChartInstance.destroy(); } catch(e){} aiProcurementChartInstance = null; }

            var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
            var gridColor = isDark ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.06)';
            var textColor = isDark ? '#E2E8F0' : '#1E293B';

            // 1. Stock Movement Chart
            var moveCanvas = document.getElementById('aiChartMovement');
            if (moveCanvas) {
                var trend = graphData.movement_trend || [];
                var labels = [];
                var recData = [];
                var issData = [];

                if (trend.length === 0) {
                    for (var i = 6; i >= 0; i--) {
                        var d = new Date();
                        d.setDate(d.getDate() - i);
                        labels.push(d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' }));
                        recData.push(0);
                        issData.push(0);
                    }
                } else {
                    trend.forEach(function(row) {
                        var dParts = (row.tx_date || '').split('-');
                        labels.push(dParts.length === 3 ? (dParts[1] + '/' + dParts[2]) : row.tx_date);
                        recData.push(Number(row.received) || 0);
                        issData.push(Number(row.issued) || 0);
                    });
                }

                aiMovementChartInstance = new Chart(moveCanvas, {
                    type: 'bar',
                    data: {
                        labels: labels,
                        datasets: [
                            {
                                label: 'Inbound Received',
                                data: recData,
                                backgroundColor: 'rgba(217, 119, 6, 0.85)',
                                borderRadius: 4
                            },
                            {
                                label: 'Outbound Issued',
                                data: issData,
                                backgroundColor: 'rgba(5, 150, 105, 0.85)',
                                borderRadius: 4
                            }
                        ]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: {
                                position: 'top',
                                labels: { boxWidth: 12, font: { size: 11, family: 'Poppins' }, color: textColor }
                            }
                        },
                        scales: {
                            x: { grid: { display: false }, ticks: { font: { size: 10 }, color: textColor } },
                            y: { beginAtZero: true, grid: { color: gridColor }, ticks: { font: { size: 10 }, color: textColor } }
                        }
                    }
                });
            }

            // 2. Category Valuation Chart
            var catCanvas = document.getElementById('aiChartCategory');
            if (catCanvas) {
                var catList = graphData.category_distribution || [];
                var catLabels = [];
                var catValues = [];
                var catColors = ['#2563EB', '#7C3AED', '#10B981', '#F59E0B', '#06B6D4', '#EC4899'];

                if (catList.length === 0) {
                    catLabels = ['Vehicle Part', 'Office Supply', 'Uniforms', 'Package'];
                    catValues = [0, 0, 0, 0];
                } else {
                    catList.forEach(function(item) {
                        catLabels.push(item.category_name);
                        catValues.push(Number(item.total_value) || 0);
                    });
                }

                aiCategoryChartInstance = new Chart(catCanvas, {
                    type: 'doughnut',
                    data: {
                        labels: catLabels,
                        datasets: [{
                            data: catValues,
                            backgroundColor: catColors.slice(0, catLabels.length),
                            borderWidth: 2,
                            borderColor: isDark ? '#1E293B' : '#FFFFFF'
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: {
                                position: 'right',
                                labels: { boxWidth: 10, font: { size: 11, family: 'Poppins' }, color: textColor }
                            },
                            tooltip: {
                                callbacks: {
                                    label: function(ctx) {
                                        return ctx.label + ': ₱' + Number(ctx.raw).toLocaleString();
                                    }
                                }
                            }
                        }
                    }
                });
            }

            // 3. Procurement PO Chart
            var poCanvas = document.getElementById('aiChartProcurement');
            if (poCanvas) {
                var poList = graphData.po_distribution || [];
                var poLabels = [];
                var poValues = [];
                var poColors = ['#059669', '#2563EB', '#D97706', '#DC2626', '#64748B'];

                if (poList.length === 0) {
                    poLabels = ['Approved', 'Pending', 'Received'];
                    poValues = [0, 0, 0];
                } else {
                    poList.forEach(function(item) {
                        poLabels.push((item.status || 'General').toUpperCase() + ' (' + item.count + ' POs)');
                        poValues.push(Number(item.total_amount) || 0);
                    });
                }

                aiProcurementChartInstance = new Chart(poCanvas, {
                    type: 'bar',
                    data: {
                        labels: poLabels,
                        datasets: [{
                            label: 'Committed Spend (₱)',
                            data: poValues,
                            backgroundColor: poColors.slice(0, poLabels.length),
                            borderRadius: 5
                        }]
                    },
                    options: {
                        indexAxis: 'y',
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: { display: false },
                            tooltip: {
                                callbacks: {
                                    label: function(ctx) {
                                        return 'Spend: ₱' + Number(ctx.raw).toLocaleString(undefined, {minimumFractionDigits:2});
                                    }
                                }
                            }
                        },
                        scales: {
                            x: {
                                beginAtZero: true,
                                grid: { color: gridColor },
                                ticks: {
                                    callback: function(v) { return '₱' + Number(v).toLocaleString(); },
                                    font: { size: 10 },
                                    color: textColor
                                }
                            },
                            y: { grid: { display: false }, ticks: { font: { size: 11 }, color: textColor } }
                        }
                    }
                });
            }
        }

        function prepareExportableHtml(container) {
            if (!container) return '';
            var clone = container.cloneNode(true);
            ['aiChartMovement', 'aiChartCategory', 'aiChartProcurement'].forEach(function(canvasId) {
                var orig = document.getElementById(canvasId);
                var target = clone.querySelector('#' + canvasId);
                if (orig && target) {
                    try {
                        var img = document.createElement('img');
                        img.src = orig.toDataURL('image/png');
                        img.style.width = '100%';
                        img.style.height = 'auto';
                        img.style.display = 'block';
                        img.style.borderRadius = '8px';
                        target.parentNode.replaceChild(img, target);
                    } catch(e) {}
                }
            });
            return clone.innerHTML;
        }

        function copyNarrativeText() {
            if (!currentNarrativeMarkdown) {
                alert('No narrative report loaded yet.');
                return;
            }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(currentNarrativeMarkdown).then(function() {
                    var btn = document.getElementById('btnCopyNarrative');
                    if (btn) {
                        btn.innerHTML = '<i class="fas fa-check"></i> Copied!';
                        setTimeout(function() {
                            btn.innerHTML = '<i class="fas fa-copy"></i> Copy Narrative';
                        }, 2000);
                    }
                });
            } else {
                alert('Copied report to clipboard.');
            }
        }

        function printAiNarrative() {
            var container = document.getElementById('aiNarrativeContainer');
            if (!container || !container.innerHTML) return;

            var printWin = window.open('', '_blank', 'width=850,height=900');
            if (!printWin) {
                alert('Please allow popups to print narrative report.');
                return;
            }

            var exportableHtml = prepareExportableHtml(container);

            printWin.document.write(
                '<!DOCTYPE html><html><head><title>GlobalSCM AI Narrative Daily Report</title>' +
                '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">' +
                '<style>' +
                'body { font-family: "Poppins", "Segoe UI", Arial, sans-serif; padding: 30px; color: #111; line-height: 1.6; }' +
                'h2, h3, h4 { color: #111; margin-top: 0; }' +
                'div { box-sizing: border-box; }' +
                '@media print { body { padding: 0; } }' +
                '</style></head><body>' +
                '<div style="text-align:center; border-bottom:2px solid #333; padding-bottom:15px; margin-bottom:25px;">' +
                '  <h1 style="margin:0; font-size:22px;">GlobalSCM Supply Chain Logistics</h1>' +
                '  <h2 style="margin:4px 0 0; font-size:16px; color:#555;">Daily Operational Narrative Briefing &amp; Architecture Diagram</h2>' +
                '</div>' +
                exportableHtml +
                '<script>window.onload = function(){ window.print(); };<\/script>' +
                '</body></html>'
            );
            printWin.document.close();
        }

        // ============================================
        // PRIVACY PASSWORD & ENCRYPTED DOWNLOAD LOGIC
        // ============================================
        function openDownloadPrivacyModal() {
            var container = document.getElementById('aiNarrativeContainer');
            if (!container || !container.innerHTML || !currentNarrativeReport) {
                alert('Please generate an AI narrative report first before downloading.');
                return;
            }
            var modal = document.getElementById('aiDownloadPrivacyModal');
            if (modal) {
                document.getElementById('privacyPasswordInput').value = '';
                document.getElementById('privacyPasswordConfirmInput').value = '';
                document.getElementById('privacyStatusMsg').innerText = '';
                modal.style.display = 'flex';
            }
        }

        function closeDownloadPrivacyModal() {
            var modal = document.getElementById('aiDownloadPrivacyModal');
            if (modal) {
                modal.style.display = 'none';
            }
        }

        function togglePasswordVisibility(inputId, iconId) {
            var inp = document.getElementById(inputId);
            var ico = document.getElementById(iconId);
            if (!inp || !ico) return;
            if (inp.type === 'password') {
                inp.type = 'text';
                ico.className = 'fas fa-eye-slash';
            } else {
                inp.type = 'password';
                ico.className = 'fas fa-eye';
            }
        }

        function generateRandomPasscode() {
            var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
            var code = 'SCM-';
            for (var i = 0; i < 6; i++) {
                code += chars.charAt(Math.floor(Math.random() * chars.length));
            }
            document.getElementById('privacyPasswordInput').value = code;
            document.getElementById('privacyPasswordConfirmInput').value = code;
            document.getElementById('privacyStatusMsg').innerText = 'Generated: ' + code;
            // Also reveal inputs temporarily so user sees what was generated
            document.getElementById('privacyPasswordInput').type = 'text';
            document.getElementById('privacyPasswordConfirmInput').type = 'text';
            document.getElementById('pwdToggleIcon1').className = 'fas fa-eye-slash';
            document.getElementById('pwdToggleIcon2').className = 'fas fa-eye-slash';
        }

        async function encryptAndDownloadReport() {
            var pwd1 = document.getElementById('privacyPasswordInput').value.trim();
            var pwd2 = document.getElementById('privacyPasswordConfirmInput').value.trim();
            var statusEl = document.getElementById('privacyStatusMsg');

            if (!pwd1) {
                alert('Please enter a privacy password.');
                return;
            }
            if (pwd1.length < 4) {
                alert('Password must be at least 4 characters for adequate privacy protection.');
                return;
            }
            if (pwd1 !== pwd2) {
                alert('Privacy passwords do not match. Please re-type to confirm.');
                return;
            }

            var btn = document.getElementById('btnEncryptDownload');
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Encrypting...';
            statusEl.innerText = 'Encrypting with AES-256-GCM...';

            try {
                var container = document.getElementById('aiNarrativeContainer');
                var reportHtml = container ? prepareExportableHtml(container) : '';
                var targetDate = document.getElementById('aiReportDate').value || '<?php echo date("Y-m-d"); ?>';
                var formattedDate = (currentNarrativeReport && currentNarrativeReport.formatted_date) ? currentNarrativeReport.formatted_date : targetDate;

                // Bundle full operational document
                var documentPayload = JSON.stringify({
                    report_title: 'GlobalSCM AI Operational Daily Narrative Report',
                    target_date: targetDate,
                    formatted_date: formattedDate,
                    generated_at: new Date().toISOString(),
                    content_html: reportHtml,
                    markdown: currentNarrativeMarkdown
                });

                // Generate random salt and IV
                var enc = new TextEncoder();
                var salt = window.crypto.getRandomValues(new Uint8Array(16));
                var iv = window.crypto.getRandomValues(new Uint8Array(12));

                // Derive key using PBKDF2 (SHA-256, 100,000 iterations)
                var passKey = await window.crypto.subtle.importKey(
                    "raw",
                    enc.encode(pwd1),
                    "PBKDF2",
                    false,
                    ["deriveKey"]
                );

                var aesKey = await window.crypto.subtle.deriveKey(
                    {
                        name: "PBKDF2",
                        salt: salt,
                        iterations: 100000,
                        hash: "SHA-256"
                    },
                    passKey,
                    { name: "AES-GCM", length: 256 },
                    false,
                    ["encrypt"]
                );

                var ciphertextBuffer = await window.crypto.subtle.encrypt(
                    { name: "AES-GCM", iv: iv },
                    aesKey,
                    enc.encode(documentPayload)
                );

                function toHex(buffer) {
                    return Array.from(new Uint8Array(buffer))
                        .map(function(b) { return b.toString(16).padStart(2, '0'); })
                        .join('');
                }

                var packageData = {
                    version: "1.0",
                    cipher: "AES-256-GCM",
                    kdf: "PBKDF2-SHA256-100000",
                    date: targetDate,
                    formatted_date: formattedDate,
                    salt: toHex(salt),
                    iv: toHex(iv),
                    ciphertext: toHex(ciphertextBuffer)
                };

                // Generate the self-decrypting standalone HTML file
                var fileHtml = '<!DOCTYPE html>\n' +
'<html lang="en">\n' +
'<head>\n' +
'    <meta charset="UTF-8">\n' +
'    <meta name="viewport" content="width=device-width, initial-scale=1.0">\n' +
'    <title>🔒 Protected - GlobalSCM AI Narrative (' + targetDate + ')</title>\n' +
'    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">\n' +
'    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">\n' +
'    <style>\n' +
'        :root {\n' +
'            --primary: #2563EB;\n' +
'            --bg: #F8FAFC;\n' +
'            --card: #FFFFFF;\n' +
'            --text: #1E293B;\n' +
'            --secondary-text: #64748B;\n' +
'            --border: #E2E8F0;\n' +
'        }\n' +
'        body {\n' +
'            font-family: "Poppins", -apple-system, BlinkMacSystemFont, sans-serif;\n' +
'            background: var(--bg);\n' +
'            color: var(--text);\n' +
'            margin: 0;\n' +
'            padding: 24px;\n' +
'            min-height: 100vh;\n' +
'            display: flex;\n' +
'            align-items: center;\n' +
'            justify-content: center;\n' +
'        }\n' +
'        .shield-card {\n' +
'            background: var(--card);\n' +
'            border: 1px solid var(--border);\n' +
'            border-radius: 18px;\n' +
'            max-width: 500px;\n' +
'            width: 100%;\n' +
'            padding: 32px;\n' +
'            box-shadow: 0 20px 40px rgba(0,0,0,0.08);\n' +
'            text-align: center;\n' +
'            animation: fadeIn 0.3s ease;\n' +
'        }\n' +
'        .icon-circle {\n' +
'            width: 64px;\n' +
'            height: 64px;\n' +
'            border-radius: 50%;\n' +
'            background: linear-gradient(135deg, rgba(37,99,235,0.12), rgba(16,185,129,0.12));\n' +
'            color: #2563EB;\n' +
'            display: inline-flex;\n' +
'            align-items: center;\n' +
'            justify-content: center;\n' +
'            font-size: 28px;\n' +
'            margin-bottom: 18px;\n' +
'        }\n' +
'        .input-group {\n' +
'            position: relative;\n' +
'            margin: 20px 0 14px;\n' +
'        }\n' +
'        .pwd-input {\n' +
'            width: 100%;\n' +
'            box-sizing: border-box;\n' +
'            padding: 12px 42px 12px 16px;\n' +
'            border: 1.5px solid var(--border);\n' +
'            border-radius: 10px;\n' +
'            font-size: 14px;\n' +
'            outline: none;\n' +
'            transition: border-color 0.2s;\n' +
'        }\n' +
'        .pwd-input:focus {\n' +
'            border-color: #2563EB;\n' +
'        }\n' +
'        .btn-unlock {\n' +
'            width: 100%;\n' +
'            padding: 13px;\n' +
'            background: linear-gradient(135deg, #2563EB, #1D4ED8);\n' +
'            color: white;\n' +
'            border: none;\n' +
'            border-radius: 10px;\n' +
'            font-weight: 600;\n' +
'            font-size: 14px;\n' +
'            cursor: pointer;\n' +
'            display: flex;\n' +
'            align-items: center;\n' +
'            justify-content: center;\n' +
'            gap: 8px;\n' +
'            box-shadow: 0 4px 14px rgba(37,99,235,0.25);\n' +
'        }\n' +
'        .btn-unlock:hover {\n' +
'            background: linear-gradient(135deg, #1D4ED8, #1E40AF);\n' +
'        }\n' +
'        .error-msg {\n' +
'            color: #DC2626;\n' +
'            font-size: 12.5px;\n' +
'            font-weight: 500;\n' +
'            margin-top: 10px;\n' +
'            display: none;\n' +
'        }\n' +
'        #reportWrapper {\n' +
'            display: none;\n' +
'            width: 100%;\n' +
'            max-width: 900px;\n' +
'            margin: 0 auto;\n' +
'        }\n' +
'        .top-action-bar {\n' +
'            display: flex;\n' +
'            justify-content: space-between;\n' +
'            align-items: center;\n' +
'            margin-bottom: 20px;\n' +
'            padding: 14px 20px;\n' +
'            background: white;\n' +
'            border-radius: 12px;\n' +
'            border: 1px solid var(--border);\n' +
'            box-shadow: 0 2px 8px rgba(0,0,0,0.04);\n' +
'        }\n' +
'        @keyframes fadeIn { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }\n' +
'        @keyframes shake { 0%, 100% { transform: translateX(0); } 20%, 60% { transform: translateX(-6px); } 40%, 80% { transform: translateX(6px); } }\n' +
'        @media print {\n' +
'            .no-print { display: none !important; }\n' +
'            body { padding: 0; background: white; }\n' +
'        }\n' +
'    </style>\n' +
'</head>\n' +
'<body>\n' +
'    <!-- Decryption Gate Challenge -->\n' +
'    <div id="lockScreen" class="shield-card">\n' +
'        <div class="icon-circle">\n' +
'            <i class="fas fa-shield-alt"></i>\n' +
'        </div>\n' +
'        <h2 style="margin:0 0 6px; font-size:20px; font-weight:700;">Confidential AI Narrative Report</h2>\n' +
'        <p style="margin:0 0 16px; font-size:13px; color:var(--secondary-text);">' + formattedDate + '</p>\n' +
'        <div style="background:rgba(37,99,235,0.08); border-radius:8px; padding:10px 14px; font-size:12px; color:#2563EB; font-weight:500; margin-bottom:14px; display:inline-flex; align-items:center; gap:6px;">\n' +
'            <i class="fas fa-lock"></i> Protected with AES-256-GCM Encryption\n' +
'        </div>\n' +
'        <p style="font-size:12.5px; color:var(--secondary-text); line-height:1.5; margin:0 0 16px;">This document contains sensitive supply chain metrics, diagrams, and spend authorizations. Enter privacy password to unlock:</p>\n' +
'        <form onsubmit="event.preventDefault(); unlockReport();">\n' +
'            <div class="input-group">\n' +
'                <input type="password" id="inputDecryptPwd" class="pwd-input" placeholder="Enter privacy password..." autofocus required>\n' +
'                <button type="button" onclick="toggleDecryptEye()" style="position:absolute; right:12px; top:50%; transform:translateY(-50%); border:none; background:none; color:var(--secondary-text); cursor:pointer;">\n' +
'                    <i class="fas fa-eye" id="decryptEyeIcon"></i>\n' +
'                </button>\n' +
'            </div>\n' +
'            <button type="submit" id="btnUnlock" class="btn-unlock">\n' +
'                <i class="fas fa-unlock"></i> Unlock &amp; View Report\n' +
'            </button>\n' +
'            <div id="decryptErrorMsg" class="error-msg"><i class="fas fa-exclamation-circle"></i> Access Denied: Incorrect privacy password.</div>\n' +
'        </form>\n' +
'    </div>\n' +
'\n' +
'    <!-- Decrypted Report Content -->\n' +
'    <div id="reportWrapper">\n' +
'        <div class="top-action-bar no-print">\n' +
'            <div style="display:flex; align-items:center; gap:10px;">\n' +
'                <span style="background:rgba(16,185,129,0.12); color:#10B981; padding:4px 10px; border-radius:12px; font-size:11.5px; font-weight:700;"><i class="fas fa-shield-check"></i> Decrypted</span>\n' +
'                <span style="font-size:13px; font-weight:600;">GlobalSCM AI Narrative Daily Report</span>\n' +
'            </div>\n' +
'            <div style="display:flex; gap:8px;">\n' +
'                <button type="button" onclick="window.print()" style="padding:7px 14px; background:#2563EB; color:white; border:none; border-radius:8px; font-size:12.5px; font-weight:600; cursor:pointer;"><i class="fas fa-print"></i> Print / PDF</button>\n' +
'                <button type="button" onclick="lockReportAgain()" style="padding:7px 14px; background:#F1F5F9; color:#475569; border:1px solid #CBD5E1; border-radius:8px; font-size:12.5px; font-weight:600; cursor:pointer;"><i class="fas fa-lock"></i> Lock</button>\n' +
'            </div>\n' +
'        </div>\n' +
'        <div id="decryptedReportContent"></div>\n' +
'    </div>\n' +
'\n' +
'    <script id="encryptedPayload" type="application/json">\n' +
JSON.stringify(packageData) + '\n' +
'    <\/script>\n' +
'\n' +
'    <script>\n' +
'        function toggleDecryptEye() {\n' +
'            var inp = document.getElementById("inputDecryptPwd");\n' +
'            var ico = document.getElementById("decryptEyeIcon");\n' +
'            if (inp.type === "password") {\n' +
'                inp.type = "text";\n' +
'                ico.className = "fas fa-eye-slash";\n' +
'            } else {\n' +
'                inp.type = "password";\n' +
'                ico.className = "fas fa-eye";\n' +
'            }\n' +
'        }\n' +
'        function lockReportAgain() {\n' +
'            document.getElementById("reportWrapper").style.display = "none";\n' +
'            document.getElementById("lockScreen").style.display = "block";\n' +
'            document.getElementById("inputDecryptPwd").value = "";\n' +
'            document.getElementById("decryptErrorMsg").style.display = "none";\n' +
'        }\n' +
'        async function unlockReport() {\n' +
'            var pwd = document.getElementById("inputDecryptPwd").value;\n' +
'            var errEl = document.getElementById("decryptErrorMsg");\n' +
'            var btn = document.getElementById("btnUnlock");\n' +
'            errEl.style.display = "none";\n' +
'            btn.disabled = true;\n' +
'            btn.innerHTML = "<i class=\'fas fa-spinner fa-spin\'></i> Decrypting...";\n' +
'            try {\n' +
'                var rawPkg = document.getElementById("encryptedPayload").textContent;\n' +
'                var pkg = JSON.parse(rawPkg);\n' +
'                function hex2buf(hex) {\n' +
'                    var bytes = new Uint8Array(hex.length / 2);\n' +
'                    for (var i = 0; i < bytes.length; i++) {\n' +
'                        bytes[i] = parseInt(hex.substr(i * 2, 2), 16);\n' +
'                    }\n' +
'                    return bytes.buffer;\n' +
'                }\n' +
'                var salt = hex2buf(pkg.salt);\n' +
'                var iv = hex2buf(pkg.iv);\n' +
'                var ciphertext = hex2buf(pkg.ciphertext);\n' +
'                var enc = new TextEncoder();\n' +
'                var passKey = await window.crypto.subtle.importKey(\n' +
'                    "raw", enc.encode(pwd), "PBKDF2", false, ["deriveKey"]\n' +
'                );\n' +
'                var aesKey = await window.crypto.subtle.deriveKey(\n' +
'                    { name: "PBKDF2", salt: salt, iterations: 100000, hash: "SHA-256" },\n' +
'                    passKey,\n' +
'                    { name: "AES-GCM", length: 256 },\n' +
'                    false,\n' +
'                    ["decrypt"]\n' +
'                );\n' +
'                var decryptedBuf = await window.crypto.subtle.decrypt(\n' +
'                    { name: "AES-GCM", iv: iv },\n' +
'                    aesKey,\n' +
'                    ciphertext\n' +
'                );\n' +
'                var decryptedJson = new TextDecoder().decode(decryptedBuf);\n' +
'                var doc = JSON.parse(decryptedJson);\n' +
'                document.getElementById("lockScreen").style.display = "none";\n' +
'                document.getElementById("reportWrapper").style.display = "block";\n' +
'                document.getElementById("decryptedReportContent").innerHTML = doc.content_html;\n' +
'            } catch (e) {\n' +
'                errEl.style.display = "block";\n' +
'                var lockBox = document.getElementById("lockScreen");\n' +
'                lockBox.style.animation = "shake 0.3s ease";\n' +
'                setTimeout(function(){ lockBox.style.animation = ""; }, 400);\n' +
'            } finally {\n' +
'                btn.disabled = false;\n' +
'                btn.innerHTML = "<i class=\'fas fa-unlock\'></i> Unlock &amp; View Report";\n' +
'            }\n' +
'        }\n' +
'    <\/script>\n' +
'</body>\n' +
'</html>';

                // Download file
                var blob = new Blob([fileHtml], { type: 'text/html;charset=utf-8' });
                var link = document.createElement('a');
                link.href = URL.createObjectURL(blob);
                link.download = 'GlobalSCM-Daily-Narrative-' + targetDate + '-Protected.html';
                document.body.appendChild(link);
                link.click();
                document.body.removeChild(link);

                closeDownloadPrivacyModal();
                alert('Protected report downloaded successfully!\n\nPrivacy Password: ' + pwd1 + '\n\nPlease remember or save this password. It is required to unlock the document.');
            } catch (err) {
                alert('Error creating encrypted report: ' + err.message);
            } finally {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-lock"></i> Encrypt &amp; Download';
            }
        }

        document.addEventListener('DOMContentLoaded', function() {
            if (window.location.search.indexOf('narrative=1') !== -1) {
                setTimeout(openAiNarrativeModal, 350);
            }
        });
    </script>

    <!-- AI Daily Narrative Modal -->
    <div id="aiNarrativeModal" class="modal-overlay" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.6); z-index:9999; justify-content:center; align-items:center; padding:20px; backdrop-filter:blur(4px);">
        <div style="background:var(--card); border:1px solid var(--border); border-radius:18px; width:100%; max-width:870px; max-height:92vh; overflow-y:auto; padding:28px; box-shadow:0 25px 50px rgba(0,0,0,0.25); display:flex; flex-direction:column;">
            <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:18px; border-bottom:1px solid var(--border); padding-bottom:14px;">
                <div>
                    <div style="display:inline-flex; align-items:center; gap:6px; background:linear-gradient(135deg, rgba(37,99,235,0.1), rgba(124,58,237,0.1)); color:#2563EB; padding:4px 12px; border-radius:20px; font-size:11px; font-weight:700; text-transform:uppercase; margin-bottom:6px;">
                        <i class="fas fa-brain"></i> GlobalSCM AI Intelligence
                    </div>
                    <h2 style="font-size:22px; font-weight:700; margin:0; color:var(--text); display:flex; align-items:center; gap:10px;">
                        AI Operational Daily Narrative Report
                    </h2>
                </div>
                <button type="button" onclick="closeAiNarrativeModal()" style="border:none; background:transparent; font-size:24px; color:var(--secondary-text); cursor:pointer;">&times;</button>
            </div>

            <!-- Date Picker & Controls Bar -->
            <div style="display:flex; justify-content:space-between; align-items:center; background:var(--bg); padding:14px 18px; border-radius:12px; border:1px solid var(--border); margin-bottom:20px; flex-wrap:wrap; gap:12px;">
                <div style="display:flex; align-items:center; gap:10px;">
                    <label style="font-size:12px; font-weight:600; text-transform:uppercase; color:var(--secondary-text);">Operation Date:</label>
                    <input type="date" id="aiReportDate" value="<?php echo date('Y-m-d'); ?>" style="padding:7px 12px; border:1px solid var(--border); border-radius:8px; background:var(--card); color:var(--text); font-size:13px; font-weight:500;">
                    <button type="button" onclick="loadAiNarrative()" class="btn btn-primary btn-sm" style="background:#2563EB;">
                        <i class="fas fa-sync-alt"></i> Generate Narrative
                    </button>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" onclick="openDownloadPrivacyModal()" class="btn btn-primary btn-sm" style="background: linear-gradient(135deg, #10B981, #059669); border:none; box-shadow: 0 4px 12px rgba(16,185,129,0.25);">
                        <i class="fas fa-shield-alt"></i> Download Protected Report
                    </button>
                    <button type="button" onclick="copyNarrativeText()" id="btnCopyNarrative" class="btn btn-outline btn-sm">
                        <i class="fas fa-copy"></i> Copy Narrative
                    </button>
                    <button type="button" onclick="printAiNarrative()" class="btn btn-outline btn-sm">
                        <i class="fas fa-print"></i> Print Briefing
                    </button>
                </div>
            </div>

            <!-- Report Content Body -->
            <div id="aiNarrativeLoading" style="display:none; text-align:center; padding:50px 20px;">
                <i class="fas fa-circle-notch fa-spin" style="font-size:36px; color:var(--primary); margin-bottom:14px;"></i>
                <div style="font-size:14px; color:var(--text); font-weight:500;">Synthesizing operational warehouse, procurement, and freight data...</div>
            </div>

            <div id="aiNarrativeContainer" style="display:block;">
                <!-- Populated dynamically via JS -->
            </div>
        </div>
    </div>

    <!-- AI Download Privacy Password Modal -->
    <div id="aiDownloadPrivacyModal" class="modal-overlay" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.65); z-index:10000; justify-content:center; align-items:center; padding:20px; backdrop-filter:blur(5px);">
        <div style="background:var(--card); border:1px solid var(--border); border-radius:16px; width:100%; max-width:480px; padding:26px; box-shadow:0 25px 50px rgba(0,0,0,0.3); animation:fadeIn 0.25s ease;">
            <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:16px;">
                <div style="display:flex; align-items:center; gap:12px;">
                    <div style="width:40px; height:40px; border-radius:10px; background:linear-gradient(135deg, rgba(16,185,129,0.15), rgba(5,150,105,0.2)); display:flex; align-items:center; justify-content:center; color:#10B981; font-size:18px;">
                        <i class="fas fa-lock"></i>
                    </div>
                    <div>
                        <h3 style="margin:0; font-size:17px; font-weight:700; color:var(--text);">Set Privacy Password</h3>
                        <p style="margin:0; font-size:12px; color:var(--secondary-text);">Encrypted &amp; Protected Document Download</p>
                    </div>
                </div>
                <button type="button" onclick="closeDownloadPrivacyModal()" style="border:none; background:transparent; font-size:22px; color:var(--secondary-text); cursor:pointer;">&times;</button>
            </div>

            <p style="font-size:13px; color:var(--secondary-text); line-height:1.5; margin-bottom:18px;">
                Set a privacy password so unauthorized users cannot access or view the operational diagrams, spend figures, and warehouse data without decrypting it first.
            </p>

            <form onsubmit="event.preventDefault(); encryptAndDownloadReport();">
                <div style="margin-bottom:14px;">
                    <label style="display:block; font-size:12px; font-weight:600; margin-bottom:6px; color:var(--text);">Privacy Password *</label>
                    <div style="position:relative;">
                        <input type="password" id="privacyPasswordInput" required minlength="4" placeholder="Enter privacy password..." style="width:100%; box-sizing:border-box; padding:10px 40px 10px 14px; border:1px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-size:13px;">
                        <button type="button" onclick="togglePasswordVisibility('privacyPasswordInput', 'pwdToggleIcon1')" style="position:absolute; right:10px; top:50%; transform:translateY(-50%); border:none; background:none; color:var(--secondary-text); cursor:pointer;">
                            <i class="fas fa-eye" id="pwdToggleIcon1"></i>
                        </button>
                    </div>
                </div>

                <div style="margin-bottom:16px;">
                    <label style="display:block; font-size:12px; font-weight:600; margin-bottom:6px; color:var(--text);">Confirm Privacy Password *</label>
                    <div style="position:relative;">
                        <input type="password" id="privacyPasswordConfirmInput" required minlength="4" placeholder="Re-enter privacy password..." style="width:100%; box-sizing:border-box; padding:10px 40px 10px 14px; border:1px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-size:13px;">
                        <button type="button" onclick="togglePasswordVisibility('privacyPasswordConfirmInput', 'pwdToggleIcon2')" style="position:absolute; right:10px; top:50%; transform:translateY(-50%); border:none; background:none; color:var(--secondary-text); cursor:pointer;">
                            <i class="fas fa-eye" id="pwdToggleIcon2"></i>
                        </button>
                    </div>
                </div>

                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
                    <button type="button" onclick="generateRandomPasscode()" class="btn btn-outline btn-sm" style="font-size:11.5px; padding:5px 10px;">
                        <i class="fas fa-key"></i> Generate Passcode
                    </button>
                    <span id="privacyStatusMsg" style="font-size:12px; color:#10B981; font-weight:500;"></span>
                </div>

                <div style="display:flex; justify-content:flex-end; gap:10px;">
                    <button type="button" onclick="closeDownloadPrivacyModal()" class="btn btn-outline btn-sm">Cancel</button>
                    <button type="submit" id="btnEncryptDownload" class="btn btn-primary btn-sm" style="background:#10B981; border:none; padding:9px 18px; color:white; font-weight:600;">
                        <i class="fas fa-lock"></i> Encrypt &amp; Download
                    </button>
                </div>
            </form>
        </div>
    </div>
</body>
</html>