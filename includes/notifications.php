<?php
declare(strict_types=1);

/**
 * includes/notifications.php
 * In-App Notification Bell + Automated Operational Alert & Email Engine.
 */

require_once __DIR__ . '/mailer.php';

if (!function_exists('tsEnsureNotificationsTable')) {
    function tsEnsureNotificationsTable(PDO $pdo): void {
        static $done = false;
        if ($done) return;
        $done = true;
        $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        try {
            if (in_array($driver, ['pgsql', 'postgres', 'postgresql'], true)) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
                    id BIGSERIAL PRIMARY KEY,
                    user_id BIGINT NULL,
                    role_target VARCHAR(50) NULL,
                    type VARCHAR(60) NOT NULL DEFAULT 'system',
                    severity VARCHAR(20) NOT NULL DEFAULT 'info',
                    title VARCHAR(255) NOT NULL,
                    message TEXT NOT NULL,
                    link VARCHAR(255) NULL,
                    dedupe_key VARCHAR(160) NULL,
                    is_read BOOLEAN NOT NULL DEFAULT FALSE,
                    email_sent BOOLEAN NOT NULL DEFAULT FALSE,
                    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
                )");
            } elseif ($driver === 'sqlite') {
                $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NULL,
                    role_target TEXT NULL,
                    type TEXT NOT NULL DEFAULT 'system',
                    severity TEXT NOT NULL DEFAULT 'info',
                    title TEXT NOT NULL,
                    message TEXT NOT NULL,
                    link TEXT NULL,
                    dedupe_key TEXT NULL,
                    is_read INTEGER NOT NULL DEFAULT 0,
                    email_sent INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP
                )");
            }
        } catch (Throwable $e) {}
    }
}

/**
 * Create an in-app notification (deduplicated if $dedupeKey is provided) and optionally email recipients.
 */
if (!function_exists('createNotification')) {
    function createNotification(
        PDO $pdo,
        string $title,
        string $message,
        string $type = 'system',
        string $severity = 'info',
        ?string $link = null,
        ?int $userId = null,
        ?string $roleTarget = 'admin',
        ?string $dedupeKey = null,
        bool $sendEmail = false
    ): bool {
        tsEnsureNotificationsTable($pdo);
        $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $isPg = in_array($driver, ['pgsql', 'postgres', 'postgresql'], true);

        try {
            if ($dedupeKey !== null && $dedupeKey !== '') {
                $chk = $pdo->prepare("SELECT id FROM notifications WHERE dedupe_key = ? LIMIT 1");
                $chk->execute([$dedupeKey]);
                if ($chk->fetchColumn()) {
                    return false;
                }
            }

            $emailSent = false;
            if ($sendEmail) {
                try {
                    $emails = [];
                    if ($userId !== null && $userId > 0) {
                        $st = $pdo->prepare("SELECT email FROM users WHERE id = ? LIMIT 1");
                        $st->execute([$userId]);
                        $em = $st->fetchColumn();
                        if ($em) $emails[] = (string)$em;
                    } elseif ($roleTarget !== null && $roleTarget !== '') {
                        $activeCond = $isPg ? 'is_active = TRUE AND is_archived = FALSE' : 'is_active = 1 AND is_archived = 0';
                        $st = $pdo->prepare("SELECT email FROM users WHERE LOWER(role) = LOWER(?) AND {$activeCond} LIMIT 5");
                        $st->execute([$roleTarget]);
                        $emails = array_filter($st->fetchAll(PDO::FETCH_COLUMN));
                    }

                    $html = "<div style='font-family:Arial,sans-serif;max-width:560px;padding:20px;border:1px solid #e5e7eb;border-radius:10px;'>"
                        . "<h2 style='margin:0 0 8px;color:#2F80ED;'>Tour-Sphere Logistics Alert</h2>"
                        . "<h3 style='margin:0 0 10px;color:#111827;'>" . htmlspecialchars($title) . "</h3>"
                        . "<p style='color:#374151;line-height:1.5;'>" . nl2br(htmlspecialchars($message)) . "</p>"
                        . "</div>";

                    foreach ($emails as $recipient) {
                        $res = sendTransactionalEmail((string)$recipient, "[Tour-Sphere] {$title}", $html);
                        if (!empty($res['sent'])) {
                            $emailSent = true;
                        }
                    }
                } catch (Throwable $mailEx) {
                    // Never let an email dispatch failure prevent the in-app notification from saving
                }
            }

            $sql = "INSERT INTO notifications (user_id, role_target, type, severity, title, message, link, dedupe_key, is_read, email_sent)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, " . ($isPg ? 'FALSE' : '0') . ", " . ($isPg ? ($emailSent ? 'TRUE' : 'FALSE') : ($emailSent ? '1' : '0')) . ")";
            $ins = $pdo->prepare($sql);
            $ins->execute([$userId, $roleTarget, $type, $severity, $title, $message, $link, $dedupeKey]);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}

/**
 * Sync real-time operational alerts into notifications (throttled per session to avoid overhead).
 */
if (!function_exists('syncOperationalNotifications')) {
    function syncOperationalNotifications(PDO $pdo, bool $force = false): void {
        if (!$force && isset($_SESSION['last_notif_sync']) && (time() - (int)$_SESSION['last_notif_sync']) < 90) {
            return;
        }
        $_SESSION['last_notif_sync'] = time();
        tsEnsureNotificationsTable($pdo);

        $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $isPg = in_array($driver, ['pgsql', 'postgres', 'postgresql'], true);
        $notArchived = $isPg ? 'is_archived = FALSE' : 'is_archived = 0';
        $today = date('Y-m-d');
        $in30Days = date('Y-m-d', strtotime('+30 days'));

        try {
            // 1. Low / Critical Stock Alerts
            $lowStmt = $pdo->query("SELECT id, sku, product_name, current_stock, reorder_point, safety_stock FROM products WHERE {$notArchived} AND ((safety_stock > 0 AND current_stock <= safety_stock) OR (reorder_point > 0 AND current_stock <= reorder_point)) ORDER BY current_stock ASC LIMIT 5");
            foreach ($lowStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $isCrit = ((int)$p['current_stock'] <= 0 || ((int)$p['safety_stock'] > 0 && (int)$p['current_stock'] <= (int)$p['safety_stock']));
                createNotification(
                    $pdo,
                    ($isCrit ? 'Critical Stock: ' : 'Low Stock: ') . $p['product_name'],
                    "SKU {$p['sku']} has {$p['current_stock']} units remaining (reorder point: {$p['reorder_point']}).",
                    'stock_alert',
                    $isCrit ? 'danger' : 'warning',
                    'inventory.php?filter=low_stock',
                    null,
                    'admin',
                    "stock_alert_{$p['id']}_{$today}"
                );
            }

            // 2. Expiring Inventory Batches (next 30 days)
            $expStmt = $pdo->prepare("SELECT ib.id, ib.batch_number, ib.expiry_date, p.product_name FROM inventory_batches ib JOIN products p ON p.id = ib.product_id WHERE ib.quality_status = 'accepted' AND ib.available_quantity > 0 AND ib.expiry_date IS NOT NULL AND ib.expiry_date <= ? ORDER BY ib.expiry_date ASC LIMIT 5");
            $expStmt->execute([$in30Days]);
            foreach ($expStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
                createNotification(
                    $pdo,
                    'Expiring Batch: ' . $b['batch_number'],
                    "{$b['product_name']} (Batch {$b['batch_number']}) expires on {$b['expiry_date']}.",
                    'batch_expiry',
                    'warning',
                    'inventory.php?filter=expiring',
                    null,
                    'admin',
                    "batch_exp_{$b['id']}_{$today}"
                );
            }

            // 3. Expiring Procurement Contracts (next 30 days)
            $ctrStmt = $pdo->prepare("SELECT id, contract_number, title, end_date FROM procurement_contracts WHERE {$notArchived} AND status = 'active' AND end_date BETWEEN ? AND ? ORDER BY end_date ASC LIMIT 5");
            $ctrStmt->execute([$today, $in30Days]);
            foreach ($ctrStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
                createNotification(
                    $pdo,
                    'Contract Expiring Soon: ' . $c['contract_number'],
                    "{$c['title']} expires on {$c['end_date']}. Review for renewal.",
                    'contract_expiry',
                    'warning',
                    'contracts.php',
                    null,
                    'procurement_officer',
                    "ctr_exp_{$c['id']}_{$today}"
                );
            }

            // 4. Pending PR / PO Approvals
            $prCount = (int)$pdo->query("SELECT COUNT(*) FROM purchase_requisitions WHERE {$notArchived} AND status = 'pending_review'")->fetchColumn();
            if ($prCount > 0) {
                createNotification(
                    $pdo,
                    "{$prCount} Purchase Requisition(s) Pending Review",
                    "There are {$prCount} purchase requisitions awaiting procurement approval.",
                    'approval_request',
                    'info',
                    'requisitions.php',
                    null,
                    'procurement_officer',
                    "pending_prs_{$prCount}_{$today}"
                );
            }

            $poCount = (int)$pdo->query("SELECT COUNT(*) FROM purchase_orders WHERE {$notArchived} AND approval_status = 'pending_review'")->fetchColumn();
            if ($poCount > 0) {
                createNotification(
                    $pdo,
                    "{$poCount} Purchase Order(s) Awaiting Approval",
                    "There are {$poCount} purchase orders pending approval review.",
                    'approval_request',
                    'info',
                    'purchase-orders.php',
                    null,
                    'admin',
                    "pending_pos_{$poCount}_{$today}"
                );
            }

            // 5. Recent Supplier Bids
            $bidStmt = $pdo->query("SELECT b.id, b.carrier_name, b.bid_amount, t.tender_code FROM bidding_bids b JOIN bidding_tenders t ON t.id = b.tender_id WHERE b.status = 'submitted' ORDER BY b.id DESC LIMIT 3");
            foreach ($bidStmt->fetchAll(PDO::FETCH_ASSOC) as $bid) {
                createNotification(
                    $pdo,
                    'Supplier Bid Received: ' . $bid['tender_code'],
                    "{$bid['carrier_name']} submitted a bid of PHP " . number_format((float)$bid['bid_amount'], 2) . ".",
                    'supplier_bid',
                    'success',
                    'bidding.php',
                    null,
                    'admin',
                    "bid_received_{$bid['id']}"
                );
            }
        } catch (Throwable $e) {
            // Non-fatal
        }
    }
}

if (!function_exists('getUserNotifications')) {
    function getUserNotifications(PDO $pdo, int $userId, string $role, int $limit = 15): array {
        tsEnsureNotificationsTable($pdo);
        $role = strtolower(trim($role));
        $isAdminRole = in_array($role, ['admin', 'super_admin'], true);

        try {
            if ($isAdminRole) {
                $stmt = $pdo->prepare("SELECT * FROM notifications WHERE user_id = ? OR user_id IS NULL ORDER BY is_read ASC, created_at DESC LIMIT ?");
                $stmt->execute([$userId, $limit]);
            } else {
                $stmt = $pdo->prepare("SELECT * FROM notifications WHERE user_id = ? OR LOWER(COALESCE(role_target, '')) = ? ORDER BY is_read ASC, created_at DESC LIMIT ?");
                $stmt->execute([$userId, $role, $limit]);
            }
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('getUnreadNotificationsCount')) {
    function getUnreadNotificationsCount(PDO $pdo, int $userId, string $role): int {
        tsEnsureNotificationsTable($pdo);
        $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $unreadCond = in_array($driver, ['pgsql', 'postgres', 'postgresql'], true) ? 'is_read = FALSE' : 'is_read = 0';
        $role = strtolower(trim($role));
        $isAdminRole = in_array($role, ['admin', 'super_admin'], true);

        try {
            if ($isAdminRole) {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE {$unreadCond} AND (user_id = ? OR user_id IS NULL)");
                $stmt->execute([$userId]);
            } else {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE {$unreadCond} AND (user_id = ? OR LOWER(COALESCE(role_target, '')) = ?)");
                $stmt->execute([$userId, $role]);
            }
            return (int)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}
