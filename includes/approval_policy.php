<?php
declare(strict_types=1);

/**
 * includes/approval_policy.php
 * Multi-Step Approval Routing & Finance Budget Enforcement for PRs and POs.
 *
 * Policy Rules:
 *  1. High-Value Threshold (default PHP 100,000, configurable in system_settings.po_high_value_threshold):
 *     - Orders / Requisitions <= threshold: Single-tier approval (admin, super_admin, or procurement_officer).
 *     - Orders / Requisitions >  threshold: Two-tier executive routing — requires super_admin final sign-off.
 *  2. Budget Enforcement:
 *     - Links PRs & POs to approved Finance allocations in corporate_interdepartmental_requests
 *       (target_module = 'finance', status IN ('approved', 'completed')) and checks remaining balance.
 */

if (!function_exists('getHighValueApprovalThreshold')) {
    function getHighValueApprovalThreshold(PDO $pdo): float {
        try {
            $st = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'po_high_value_threshold' LIMIT 1");
            $st->execute();
            $val = $st->fetchColumn();
            if ($val !== false && is_numeric($val) && (float)$val > 0) {
                return (float)$val;
            }
        } catch (Throwable $e) {}
        return 100000.00;
    }
}

if (!function_exists('requiresSuperAdminApproval')) {
    function requiresSuperAdminApproval(PDO $pdo, float $amount): bool {
        return $amount > getHighValueApprovalThreshold($pdo);
    }
}

if (!function_exists('evaluateApprovalAuthority')) {
    function evaluateApprovalAuthority(PDO $pdo, float $amount, string $userRole): array {
        $threshold = getHighValueApprovalThreshold($pdo);
        $role = strtolower(trim($userRole));
        $needsExec = ($amount > $threshold);

        if (!$needsExec) {
            $allowed = in_array($role, ['admin', 'super_admin', 'procurement_officer'], true);
            return [
                'allowed' => $allowed,
                'tier' => 'standard',
                'requires_super_admin' => false,
                'threshold' => $threshold,
                'reason' => $allowed ? 'Eligible for standard single-tier approval.' : 'Your role cannot approve procurement orders.',
            ];
        }

        if ($role === 'super_admin') {
            return [
                'allowed' => true,
                'tier' => 'executive_super_admin',
                'requires_super_admin' => true,
                'threshold' => $threshold,
                'reason' => 'Executive high-value threshold (> ₱' . number_format($threshold, 2) . ') cleared by Super Admin.',
            ];
        }

        return [
            'allowed' => false,
            'tier' => 'executive_super_admin',
            'requires_super_admin' => true,
            'threshold' => $threshold,
            'reason' => 'High-value order (₱' . number_format($amount, 2) . ') exceeds the ₱' . number_format($threshold, 2) . ' threshold and requires Super Admin second-tier sign-off.',
        ];
    }
}

if (!function_exists('getApprovedFinanceBudgets')) {
    function getApprovedFinanceBudgets(PDO $pdo): array {
        try {
            $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            $isPg = in_array($driver, ['pgsql', 'postgres', 'postgresql'], true);
            $poNotArch = $isPg ? 'po.is_archived = FALSE' : 'po.is_archived = 0';

            $rows = $pdo->query("
                SELECT cir.id, cir.request_code, cir.title, cir.amount_requested, cir.status,
                       COALESCE((
                           SELECT SUM(po.total_amount)
                           FROM purchase_orders po
                           WHERE po.budget_request_id = cir.id
                             AND {$poNotArch}
                             AND po.status NOT IN ('cancelled', 'rejected')
                       ), 0) AS committed_amount
                FROM corporate_interdepartmental_requests cir
                WHERE cir.target_module = 'finance'
                  AND cir.status IN ('approved', 'completed')
                  AND COALESCE(cir.is_archived, 0) = 0
                ORDER BY cir.id DESC
            ")->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as &$r) {
                $alloc = (float)($r['amount_requested'] ?? 0);
                $used = (float)($r['committed_amount'] ?? 0);
                $r['remaining_amount'] = max(0.0, round($alloc - $used, 2));
                $r['utilization_pct'] = $alloc > 0 ? min(100.0, round(($used / $alloc) * 100, 1)) : 0.0;
            }
            unset($r);
            return $rows;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('validateFinanceBudgetLimit')) {
    function validateFinanceBudgetLimit(PDO $pdo, ?int $budgetRequestId, float $orderAmount, ?int $excludePoId = null): array {
        if ($budgetRequestId === null || $budgetRequestId <= 0) {
            return ['valid' => true, 'remaining' => null, 'message' => 'No specific Finance budget code linked.'];
        }
        try {
            $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            $isPg = in_array($driver, ['pgsql', 'postgres', 'postgresql'], true);
            $poNotArch = $isPg ? 'is_archived = FALSE' : 'is_archived = 0';

            $st = $pdo->prepare("SELECT id, request_code, title, amount_requested, status FROM corporate_interdepartmental_requests WHERE id = ? AND target_module = 'finance' LIMIT 1");
            $st->execute([$budgetRequestId]);
            $budget = $st->fetch(PDO::FETCH_ASSOC);
            if (!$budget) {
                return ['valid' => false, 'remaining' => 0.0, 'message' => 'Selected Finance budget allocation was not found.'];
            }
            if (!in_array(strtolower((string)$budget['status']), ['approved', 'completed'], true)) {
                return ['valid' => false, 'remaining' => 0.0, 'message' => "Finance budget {$budget['request_code']} is not yet approved (status: {$budget['status']})."];
            }

            $sumSql = "SELECT COALESCE(SUM(total_amount), 0) FROM purchase_orders WHERE budget_request_id = ? AND {$poNotArch} AND status NOT IN ('cancelled', 'rejected')";
            $sumParams = [$budgetRequestId];
            if ($excludePoId !== null && $excludePoId > 0) {
                $sumSql .= " AND id <> ?";
                $sumParams[] = $excludePoId;
            }
            $sumSt = $pdo->prepare($sumSql);
            $sumSt->execute($sumParams);
            $committed = (float)$sumSt->fetchColumn();
            $allocated = (float)$budget['amount_requested'];
            $remaining = round($allocated - $committed, 2);

            if ($orderAmount > $remaining + 0.001) {
                return [
                    'valid' => false,
                    'remaining' => max(0.0, $remaining),
                    'message' => "Budget exceeded: {$budget['request_code']} has ₱" . number_format(max(0.0, $remaining), 2) . " remaining (allocated ₱" . number_format($allocated, 2) . "), cannot commit ₱" . number_format($orderAmount, 2) . ".",
                ];
            }

            return [
                'valid' => true,
                'remaining' => round($remaining - $orderAmount, 2),
                'message' => "Within approved Finance budget {$budget['request_code']}.",
            ];
        } catch (Throwable $e) {
            return ['valid' => true, 'remaining' => null, 'message' => 'Budget validation skipped: ' . $e->getMessage()];
        }
    }
}
