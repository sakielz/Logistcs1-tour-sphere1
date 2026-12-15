<?php
declare(strict_types=1);

// admin/profile.php
// Self-Service User Profile, Password Management, Active Sessions & Login History
// Accessible by all authenticated roles (whitelisted in includes/auth.php).

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/../includes/notifications.php';

requireAuth();

if (!defined('COLOR_PRIMARY')) define('COLOR_PRIMARY', '#2F80ED');
if (!defined('COLOR_SECONDARY')) define('COLOR_SECONDARY', '#56CCF2');
if (!defined('COLOR_ACCENT')) define('COLOR_ACCENT', '#27AE60');
if (!defined('COLOR_BG')) define('COLOR_BG', '#F8FAFC');
if (!defined('COLOR_CARD')) define('COLOR_CARD', '#FFFFFF');
if (!defined('COLOR_TEXT')) define('COLOR_TEXT', '#1F2937');
if (!defined('COLOR_SECONDARY_TEXT')) define('COLOR_SECONDARY_TEXT', '#6B7280');
if (!defined('COLOR_BORDER')) define('COLOR_BORDER', '#EEF2F7');

$theme = getTheme();
$userId = (int)($_SESSION['user_id'] ?? 0);
$currentSessionId = session_id();
$error = '';
$success = '';

// Record / touch active session entry cleanly
try {
    $chkSess = $pdo->prepare("SELECT id FROM user_sessions WHERE user_id = ? AND session_id = ? LIMIT 1");
    $chkSess->execute([$userId, $currentSessionId]);
    if ($chkSess->fetchColumn()) {
        $pdo->prepare("UPDATE user_sessions SET last_activity = CURRENT_TIMESTAMP, ip_address = ?, user_agent = ? WHERE user_id = ? AND session_id = ?")
            ->execute([getClientIP(), substr(getUserAgent(), 0, 255), $userId, $currentSessionId]);
    } else {
        $pdo->prepare("INSERT INTO user_sessions (user_id, session_id, ip_address, user_agent) VALUES (?, ?, ?, ?)")
            ->execute([$userId, $currentSessionId, getClientIP(), substr(getUserAgent(), 0, 255)]);
    }
} catch (Throwable $e) {
    // Non-fatal if user_sessions not yet migrated
}

// Fetch current user record
$userStmt = $pdo->prepare("SELECT id, username, email, role, full_name, is_active, two_factor_enabled, last_login, created_at FROM users WHERE id = ? LIMIT 1");
$userStmt->execute([$userId]);
$profileUser = $userStmt->fetch(PDO::FETCH_ASSOC);

if (!$profileUser) {
    header('Location: ../logout.php');
    exit();
}

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = $_POST['profile_action'] ?? '';
    $csrf = $_POST['csrf_token'] ?? '';

    if (!verifyCSRFToken($csrf)) {
        $error = 'Invalid security token. Please refresh and try again.';
    } elseif ($postAction === 'update_profile') {
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));

        if ($fullName === '' || strlen($fullName) < 2) {
            $error = 'Please enter a valid full name (at least 2 characters).';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            try {
                $dup = $pdo->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(?) AND id <> ? LIMIT 1");
                $dup->execute([$email, $userId]);
                if ($dup->fetchColumn()) {
                    $error = 'That email address is already registered to another account.';
                } else {
                    $pdo->prepare("UPDATE users SET full_name = ?, email = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                        ->execute([$fullName, $email, $userId]);
                    $_SESSION['full_name'] = $fullName;
                    $_SESSION['email'] = $email;
                    $profileUser['full_name'] = $fullName;
                    $profileUser['email'] = $email;
                    logAudit($userId, 'update_profile', 'auth', "Updated profile details (Name: {$fullName}, Email: {$email})");
                    $success = 'Profile information updated successfully.';
                }
            } catch (Throwable $e) {
                $error = 'Unable to update profile: ' . $e->getMessage();
            }
        }
    } elseif ($postAction === 'change_password') {
        $currentPwd = (string)($_POST['current_password'] ?? '');
        $newPwd = (string)($_POST['new_password'] ?? '');
        $confirmPwd = (string)($_POST['confirm_password'] ?? '');

        $pwdStmt = $pdo->prepare("SELECT password FROM users WHERE id = ? LIMIT 1");
        $pwdStmt->execute([$userId]);
        $storedHash = (string)$pwdStmt->fetchColumn();

        if (!password_verify($currentPwd, $storedHash)) {
            $error = 'Current password is incorrect.';
        } elseif (strlen($newPwd) < 8) {
            $error = 'New password must be at least 8 characters long.';
        } elseif ($newPwd !== $confirmPwd) {
            $error = 'New password and confirmation do not match.';
        } else {
            try {
                $newHash = password_hash($newPwd, PASSWORD_BCRYPT);
                $pdo->prepare("UPDATE users SET password = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                    ->execute([$newHash, $userId]);
                logAudit($userId, 'change_password', 'auth', 'User changed account password via My Profile');
                createNotification($pdo, 'Password Changed', 'Your Tour-Sphere account password was updated successfully.', 'security', 'info', 'profile.php', $userId, null, null, true);
                $success = 'Password changed successfully. A confirmation alert has been logged.';
            } catch (Throwable $e) {
                $error = 'Unable to update password: ' . $e->getMessage();
            }
        }
    } elseif ($postAction === 'revoke_other_sessions') {
        try {
            $del = $pdo->prepare("DELETE FROM user_sessions WHERE user_id = ? AND session_id <> ?");
            $del->execute([$userId, $currentSessionId]);
            logAudit($userId, 'revoke_sessions', 'auth', 'Revoked other active sessions from profile');
            $success = 'All other tracked sessions have been signed out.';
        } catch (Throwable $e) {
            $error = 'Unable to revoke sessions: ' . $e->getMessage();
        }
    }
}

// Fetch Active Sessions & Login / Account Activity History
$activeSessions = [];
try {
    $st = $pdo->prepare("SELECT * FROM user_sessions WHERE user_id = ? ORDER BY last_activity DESC LIMIT 15");
    $st->execute([$userId]);
    $activeSessions = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

$loginHistory = [];
try {
    $st = $pdo->prepare("SELECT action, module, description, ip_address, user_agent, created_at FROM audit_logs WHERE user_id = ? ORDER BY created_at DESC LIMIT 20");
    $st->execute([$userId]);
    $loginHistory = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

$csrfToken = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?php echo htmlspecialchars($theme); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile - Tour-Sphere Logistics</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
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
        }
        [data-theme="dark"] {
            --bg: #0F172A;
            --card: #1E293B;
            --text: #F8FAFC;
            --secondary-text: #94A3B8;
            --border: #334155;
        }
        .main-content {
            margin-left: 260px;
            flex: 1;
            padding: 28px;
            min-width: 0;
        }
        .top-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            margin-bottom: 24px;
            flex-wrap: wrap;
        }
        .page-title h1 { margin: 0; font-size: 24px; font-weight: 700; color: var(--text); }
        .page-title p { margin: 4px 0 0; font-size: 13px; color: var(--secondary-text); }
        .profile-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 22px;
            margin-bottom: 24px;
        }
        @media (max-width: 960px) {
            .main-content { margin-left: 0; padding: 16px; }
            .profile-grid { grid-template-columns: 1fr; }
        }
        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 22px;
        }
        .card h2 {
            margin: 0 0 16px;
            font-size: 16px;
            font-weight: 600;
            color: var(--text);
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .form-group { margin-bottom: 14px; }
        .form-group label { display: block; font-size: 12.5px; font-weight: 600; color: var(--text); margin-bottom: 6px; }
        .form-group input {
            width: 100%;
            padding: 10px 12px;
            border: 1.5px solid var(--border);
            border-radius: 9px;
            background: var(--bg);
            color: var(--text);
            font-family: inherit;
            font-size: 13.5px;
            box-sizing: border-box;
        }
        .form-group input:disabled { opacity: 0.65; cursor: not-allowed; }
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 9px 16px;
            border-radius: 9px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            border: 1px solid transparent;
            font-family: inherit;
        }
        .btn-primary { background: var(--primary); color: #fff; }
        .btn-outline { background: transparent; border-color: var(--border); color: var(--text); }
        .btn-danger { background: #DC2626; color: #fff; }
        .alert { padding: 12px 16px; border-radius: 10px; margin-bottom: 18px; font-size: 13.5px; display: flex; align-items: center; gap: 10px; }
        .alert-success { background: #D1FAE5; color: #065F46; border: 1px solid #A7F3D0; }
        .alert-error { background: #FEE2E2; color: #991B1B; border: 1px solid #FECACA; }
        .badge { display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 600; }
        .badge-green { background: #D1FAE5; color: #065F46; }
        .badge-blue { background: rgba(47,128,237,0.12); color: var(--primary); }
        .badge-warn { background: #FEF3C7; color: #92400E; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { padding: 10px 12px; border-bottom: 1px solid var(--border); text-align: left; }
        th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; color: var(--secondary-text); }
        .table-wrap { overflow-x: auto; }
    </style>
</head>
<body>
    <div class="admin-layout">
        <?php include __DIR__ . '/partials/sidebar.php'; ?>
        <main class="main-content">
            <div class="top-bar">
                <div class="page-title">
                    <h1><i class="fas fa-user-circle" style="color: var(--primary);"></i> My Profile</h1>
                    <p>Manage your personal details, password, active sessions, and account activity</p>
                </div>
                <div style="display:flex;gap:10px;flex-wrap:wrap;">
                    <a href="security.php" class="btn btn-outline"><i class="fas fa-shield-alt"></i> 2FA Security</a>
                    <a href="dashboard.php" class="btn btn-outline"><i class="fas fa-arrow-left"></i> Dashboard</a>
                </div>
            </div>

            <?php if ($success !== ''): ?>
                <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($success); ?></div>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>

            <div class="card" style="margin-bottom: 22px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:16px;">
                <div style="display:flex; align-items:center; gap:16px;">
                    <div style="width:56px;height:56px;border-radius:50%;background:var(--primary);color:#fff;display:flex;align-items:center;justify-content:center;font-size:22px;font-weight:700;">
                        <?php echo htmlspecialchars(strtoupper(substr((string)$profileUser['full_name'], 0, 1))); ?>
                    </div>
                    <div>
                        <div style="font-size:18px;font-weight:700;"><?php echo htmlspecialchars((string)$profileUser['full_name']); ?></div>
                        <div style="font-size:13px;color:var(--secondary-text);">
                            @<?php echo htmlspecialchars((string)$profileUser['username']); ?> &bull; <?php echo htmlspecialchars((string)$profileUser['email']); ?>
                        </div>
                    </div>
                </div>
                <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                    <span class="badge badge-blue"><i class="fas fa-id-badge"></i> <?php echo htmlspecialchars(ucwords(str_replace('_', ' ', (string)$profileUser['role']))); ?></span>
                    <?php if (!empty($profileUser['two_factor_enabled'])): ?>
                        <span class="badge badge-green"><i class="fas fa-lock"></i> 2FA Enabled</span>
                    <?php else: ?>
                        <span class="badge badge-warn"><i class="fas fa-unlock"></i> 2FA Off</span>
                    <?php endif; ?>
                    <span style="font-size:12px;color:var(--secondary-text);">Last login: <?php echo htmlspecialchars((string)($profileUser['last_login'] ?? 'Current session')); ?></span>
                </div>
            </div>

            <div class="profile-grid">
                <!-- Update Profile Card -->
                <div class="card">
                    <h2><i class="fas fa-user-edit" style="color:var(--primary);"></i> Profile Information</h2>
                    <form method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                        <input type="hidden" name="profile_action" value="update_profile">
                        <div class="form-group">
                            <label>Username</label>
                            <input type="text" value="<?php echo htmlspecialchars((string)$profileUser['username']); ?>" disabled>
                        </div>
                        <div class="form-group">
                            <label>Full Name *</label>
                            <input type="text" name="full_name" required value="<?php echo htmlspecialchars((string)$profileUser['full_name']); ?>">
                        </div>
                        <div class="form-group">
                            <label>Email Address *</label>
                            <input type="email" name="email" required value="<?php echo htmlspecialchars((string)$profileUser['email']); ?>">
                        </div>
                        <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save Profile</button>
                    </form>
                </div>

                <!-- Change Password Card -->
                <div class="card">
                    <h2><i class="fas fa-key" style="color:#F59E0B;"></i> Change Password</h2>
                    <form method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                        <input type="hidden" name="profile_action" value="change_password">
                        <div class="form-group">
                            <label>Current Password *</label>
                            <input type="password" name="current_password" required autocomplete="current-password">
                        </div>
                        <div class="form-group">
                            <label>New Password * (min 8 characters)</label>
                            <input type="password" name="new_password" required minlength="8" autocomplete="new-password">
                        </div>
                        <div class="form-group">
                            <label>Confirm New Password *</label>
                            <input type="password" name="confirm_password" required minlength="8" autocomplete="new-password">
                        </div>
                        <button type="submit" class="btn btn-primary"><i class="fas fa-lock"></i> Update Password</button>
                    </form>
                </div>
            </div>

            <!-- Active Sessions Card -->
            <div class="card" style="margin-bottom: 22px;">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
                    <h2 style="margin:0;"><i class="fas fa-desktop" style="color:#10B981;"></i> Active Sessions</h2>
                    <form method="POST" onsubmit="return confirm('Sign out all other tracked sessions?');">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                        <input type="hidden" name="profile_action" value="revoke_other_sessions">
                        <button type="submit" class="btn btn-outline"><i class="fas fa-sign-out-alt"></i> Sign Out Other Sessions</button>
                    </form>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr><th>Status</th><th>IP Address</th><th>Browser / Device</th><th>Last Activity</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($activeSessions as $sess): ?>
                            <tr>
                                <td>
                                    <?php if (($sess['session_id'] ?? '') === $currentSessionId): ?>
                                        <span class="badge badge-green">Current Session</span>
                                    <?php else: ?>
                                        <span class="badge badge-blue">Active</span>
                                    <?php endif; ?>
                                </td>
                                <td><code><?php echo htmlspecialchars((string)($sess['ip_address'] ?? 'Unknown')); ?></code></td>
                                <td style="max-width:420px;word-break:break-word;"><?php echo htmlspecialchars(substr((string)($sess['user_agent'] ?? 'Unknown'), 0, 110)); ?></td>
                                <td><?php echo htmlspecialchars((string)($sess['last_activity'] ?? $sess['created_at'] ?? '')); ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($activeSessions)): ?>
                            <tr><td colspan="4" style="color:var(--secondary-text);text-align:center;">Current session active (<?php echo htmlspecialchars(getClientIP()); ?>)</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Login & Account Activity History -->
            <div class="card">
                <h2><i class="fas fa-history" style="color:var(--primary);"></i> Recent Login &amp; Account Activity</h2>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr><th>Timestamp</th><th>Module</th><th>Action</th><th>Details</th><th>IP Address</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($loginHistory as $log): ?>
                            <tr>
                                <td style="white-space:nowrap;"><?php echo htmlspecialchars((string)$log['created_at']); ?></td>
                                <td><span class="badge badge-blue"><?php echo htmlspecialchars((string)$log['module']); ?></span></td>
                                <td><strong><?php echo htmlspecialchars((string)$log['action']); ?></strong></td>
                                <td><?php echo htmlspecialchars((string)($log['description'] ?? '')); ?></td>
                                <td><code><?php echo htmlspecialchars((string)($log['ip_address'] ?? '—')); ?></code></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($loginHistory)): ?>
                            <tr><td colspan="5" style="color:var(--secondary-text);text-align:center;">No recent account activity logged yet.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>
</body>
</html>
