<?php
// admin/partials/global_topbar.php
// Automatically renders the Global Command Bar (Ctrl+K Global Search, Unified Export,
// In-App Notification Bell & Inbox, and Profile Link) across all admin pages.

$gtRole = strtolower(trim((string)($_SESSION['role'] ?? 'employer')));
$gtExportModules = [
    ['key' => 'products', 'page' => 'inventory.php', 'label' => 'Inventory Products'],
    ['key' => 'stock_movements', 'page' => 'stock-movements.php', 'label' => 'Stock Movements'],
    ['key' => 'purchase_orders', 'page' => 'purchase-orders.php', 'label' => 'Purchase Orders'],
    ['key' => 'requisitions', 'page' => 'requisitions.php', 'label' => 'Purchase Requisitions'],
    ['key' => 'suppliers', 'page' => 'suppliers.php', 'label' => 'Suppliers'],
    ['key' => 'shipments', 'page' => 'shipments.php', 'label' => 'Shipments'],
    ['key' => 'documents', 'page' => 'documents.php', 'label' => 'Documents'],
    ['key' => 'warehouses', 'page' => 'warehouses.php', 'label' => 'Warehouses'],
    ['key' => 'contracts', 'page' => 'contracts.php', 'label' => 'Contracts'],
    ['key' => 'audit_logs', 'page' => 'logs.php', 'label' => 'Audit Logs'],
];
$gtAllowedExports = array_values(array_filter($gtExportModules, static function ($m) use ($gtRole) {
    return function_exists('roleCanAccessPage') ? roleCanAccessPage($m['page'], $gtRole) : true;
}));
?>
<style>
.ts-global-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 10px 16px;
    margin-bottom: 18px;
    background: var(--card, #ffffff);
    border: 1px solid var(--border, #e5e7eb);
    border-radius: 12px;
    position: relative;
    z-index: 90;
    flex-wrap: wrap;
}
.ts-gsearch-wrap {
    position: relative;
    flex: 1;
    min-width: 220px;
    max-width: 480px;
}
.ts-gsearch-input {
    width: 100%;
    padding: 8px 36px 8px 36px;
    border: 1.5px solid var(--border, #e5e7eb);
    border-radius: 9px;
    background: var(--bg, #f8fafc);
    color: var(--text, #1f2937);
    font-size: 13px;
    font-family: inherit;
    box-sizing: border-box;
}
.ts-gsearch-input:focus {
    outline: none;
    border-color: var(--primary, #2F80ED);
}
.ts-gsearch-icon {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--secondary-text, #6b7280);
    font-size: 13px;
}
.ts-gsearch-kbd {
    position: absolute;
    right: 10px;
    top: 50%;
    transform: translateY(-50%);
    font-size: 10px;
    padding: 2px 6px;
    border-radius: 5px;
    border: 1px solid var(--border, #e5e7eb);
    color: var(--secondary-text, #6b7280);
    pointer-events: none;
}
.ts-gsearch-results {
    display: none;
    position: absolute;
    top: calc(100% + 6px);
    left: 0;
    right: 0;
    background: var(--card, #ffffff);
    border: 1px solid var(--border, #e5e7eb);
    border-radius: 12px;
    box-shadow: 0 16px 36px rgba(0,0,0,0.18);
    max-height: 360px;
    overflow-y: auto;
    z-index: 1200;
}
.ts-gsearch-item {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 14px;
    text-decoration: none;
    color: var(--text, #1f2937);
    border-bottom: 1px solid var(--border, #e5e7eb);
    transition: background 0.12s;
}
.ts-gsearch-item:hover { background: rgba(47,128,237,0.08); }
.ts-gsearch-item:last-child { border-bottom: none; }
.ts-global-actions {
    display: flex;
    align-items: center;
    gap: 10px;
}
.ts-gb-btn {
    position: relative;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 7px 12px;
    border-radius: 9px;
    border: 1px solid var(--border, #e5e7eb);
    background: var(--bg, #f8fafc);
    color: var(--text, #1f2937);
    font-size: 12.5px;
    font-weight: 500;
    cursor: pointer;
    text-decoration: none;
    font-family: inherit;
}
.ts-gb-btn:hover { border-color: var(--primary, #2F80ED); color: var(--primary, #2F80ED); }
.ts-notif-badge {
    position: absolute;
    top: -5px;
    right: -5px;
    background: #EF4444;
    color: #fff;
    font-size: 10px;
    font-weight: 700;
    min-width: 18px;
    height: 18px;
    border-radius: 999px;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 0 4px;
}
.ts-popover {
    display: none;
    position: absolute;
    right: 0;
    top: calc(100% + 8px);
    width: 340px;
    max-width: 92vw;
    background: var(--card, #ffffff);
    border: 1px solid var(--border, #e5e7eb);
    border-radius: 12px;
    box-shadow: 0 18px 40px rgba(0,0,0,0.2);
    z-index: 1200;
    overflow: hidden;
}
.ts-popover-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 12px 14px;
    border-bottom: 1px solid var(--border, #e5e7eb);
    font-size: 13px;
    font-weight: 600;
}
.ts-notif-list { max-height: 330px; overflow-y: auto; }
.ts-notif-row {
    display: block;
    padding: 10px 14px;
    border-bottom: 1px solid var(--border, #e5e7eb);
    text-decoration: none;
    color: var(--text, #1f2937);
    font-size: 12px;
}
.ts-notif-row.unread { background: rgba(47,128,237,0.06); }
.ts-notif-row:hover { background: rgba(47,128,237,0.1); }
</style>

<template id="tsGlobalBarTemplate">
    <div class="ts-global-bar" id="tsGlobalCommandBar">
        <div class="ts-gsearch-wrap">
            <i class="fas fa-search ts-gsearch-icon"></i>
            <input type="text" id="tsGlobalSearchInput" class="ts-gsearch-input" placeholder="Global Search: SKU, PO#, Tracking#, Supplier, Document..." autocomplete="off">
            <span class="ts-gsearch-kbd">Ctrl+K</span>
            <div id="tsGlobalSearchResults" class="ts-gsearch-results"></div>
        </div>
        <div class="ts-global-actions">
            <?php if (!empty($gtAllowedExports)): ?>
            <div style="position:relative;">
                <button type="button" class="ts-gb-btn" id="tsUnifiedExportBtn" title="Unified Export (CSV / JSON)">
                    <i class="fas fa-download"></i> <span>Export</span>
                </button>
                <div class="ts-popover" id="tsUnifiedExportMenu" style="width:260px;">
                    <div class="ts-popover-head"><span>Unified Data Export</span><small style="color:var(--secondary-text);">CSV / JSON</small></div>
                    <div style="max-height:280px;overflow-y:auto;">
                        <?php foreach ($gtAllowedExports as $em): ?>
                        <div style="display:flex;align-items:center;justify-content:space-between;padding:8px 12px;border-bottom:1px solid var(--border);font-size:12px;">
                            <span><?php echo htmlspecialchars($em['label']); ?></span>
                            <span style="display:flex;gap:6px;">
                                <a href="../api/unified-export.php?module=<?php echo urlencode($em['key']); ?>&amp;format=csv" style="color:var(--primary);font-weight:600;text-decoration:none;">CSV</a>
                                <a href="../api/unified-export.php?module=<?php echo urlencode($em['key']); ?>&amp;format=json" style="color:var(--secondary-text);font-weight:600;text-decoration:none;">JSON</a>
                            </span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <div style="position:relative;">
                <button type="button" class="ts-gb-btn" id="tsNotifBellBtn" title="Notifications &amp; Alerts" aria-label="Notifications">
                    <i class="fas fa-bell"></i>
                    <span class="ts-notif-badge" id="tsNotifBadge">0</span>
                </button>
                <div class="ts-popover" id="tsNotifDropdown">
                    <div class="ts-popover-head">
                        <span><i class="fas fa-bell" style="color:var(--primary);"></i> Notifications</span>
                        <button type="button" id="tsMarkAllReadBtn" style="border:none;background:none;color:var(--primary);font-size:11.5px;font-weight:600;cursor:pointer;">Mark all read</button>
                    </div>
                    <div class="ts-notif-list" id="tsNotifList">
                        <div style="padding:18px;text-align:center;color:var(--secondary-text);font-size:12px;">Loading alerts...</div>
                    </div>
                </div>
            </div>

            <a href="profile.php" class="ts-gb-btn" title="My Profile">
                <i class="fas fa-user-circle" style="color:var(--primary);"></i>
                <span><?php echo htmlspecialchars($_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Profile')); ?></span>
            </a>
        </div>
    </div>
</template>

<script>
(function() {
    document.addEventListener('DOMContentLoaded', function() {
        var main = document.querySelector('main.main-content, .main-content');
        var tpl = document.getElementById('tsGlobalBarTemplate');
        if (!main || !tpl || document.getElementById('tsGlobalCommandBar')) return;
        main.insertBefore(tpl.content.cloneNode(true), main.firstChild);

        var searchInput = document.getElementById('tsGlobalSearchInput');
        var searchBox = document.getElementById('tsGlobalSearchResults');
        var notifBtn = document.getElementById('tsNotifBellBtn');
        var notifDrop = document.getElementById('tsNotifDropdown');
        var notifList = document.getElementById('tsNotifList');
        var notifBadge = document.getElementById('tsNotifBadge');
        var markAllBtn = document.getElementById('tsMarkAllReadBtn');
        var exportBtn = document.getElementById('tsUnifiedExportBtn');
        var exportMenu = document.getElementById('tsUnifiedExportMenu');

        function esc(s) {
            return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
        }

        // Ctrl+K / Cmd+K shortcut
        document.addEventListener('keydown', function(e) {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                if (searchInput) { searchInput.focus(); searchInput.select(); }
            }
        });

        // Global Search
        var searchTimer = null;
        if (searchInput && searchBox) {
            searchInput.addEventListener('input', function() {
                clearTimeout(searchTimer);
                var q = searchInput.value.trim();
                if (q.length < 2) {
                    searchBox.style.display = 'none';
                    return;
                }
                searchTimer = setTimeout(function() {
                    fetch('../api/global-search.php?q=' + encodeURIComponent(q))
                        .then(function(r) { return r.json(); })
                        .then(function(data) {
                            if (!data.success || !data.results || data.results.length === 0) {
                                searchBox.innerHTML = '<div style="padding:14px;text-align:center;font-size:12px;color:var(--secondary-text);">No matches found for "' + esc(q) + '"</div>';
                            } else {
                                searchBox.innerHTML = data.results.map(function(item) {
                                    return '<a class="ts-gsearch-item" href="' + esc(item.url) + '">'
                                        + '<i class="fas ' + esc(item.icon) + '" style="color:var(--primary);width:16px;text-align:center;"></i>'
                                        + '<div style="min-width:0;flex:1;">'
                                        + '<div style="font-size:12.5px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + esc(item.title) + '</div>'
                                        + '<div style="font-size:11px;color:var(--secondary-text);">' + esc(item.type) + ' &bull; ' + esc(item.subtitle) + '</div>'
                                        + '</div></a>';
                                }).join('');
                            }
                            searchBox.style.display = 'block';
                        })
                        .catch(function() { searchBox.style.display = 'none'; });
                }, 220);
            });
        }

        // Notifications loader
        function loadNotifications(refresh) {
            fetch('../api/notifications.php' + (refresh ? '?refresh=1' : ''))
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (!data.success) return;
                    var count = Number(data.unread_count || 0);
                    if (notifBadge) {
                        notifBadge.textContent = count > 99 ? '99+' : String(count);
                        notifBadge.style.display = count > 0 ? 'inline-flex' : 'none';
                    }
                    if (!notifList) return;
                    if (!data.notifications || data.notifications.length === 0) {
                        notifList.innerHTML = '<div style="padding:20px;text-align:center;color:var(--secondary-text);font-size:12px;">All caught up — no active alerts.</div>';
                        return;
                    }
                    notifList.innerHTML = data.notifications.map(function(n) {
                        var isUnread = (n.is_read === false || n.is_read === 0 || n.is_read === '0' || n.is_read === 'f');
                        var sevColor = n.severity === 'danger' ? '#EF4444' : (n.severity === 'warning' ? '#F59E0B' : (n.severity === 'success' ? '#10B981' : '#2F80ED'));
                        return '<a href="' + esc(n.link || '#') + '" class="ts-notif-row ' + (isUnread ? 'unread' : '') + '" data-notif-id="' + esc(n.id) + '">'
                            + '<div style="display:flex;align-items:center;gap:6px;font-weight:600;margin-bottom:2px;">'
                            + '<span style="width:8px;height:8px;border-radius:50%;background:' + sevColor + ';display:inline-block;flex-shrink:0;"></span>'
                            + '<span>' + esc(n.title) + '</span>'
                            + '</div>'
                            + '<div style="color:var(--secondary-text);line-height:1.35;">' + esc(n.message) + '</div>'
                            + '</a>';
                    }).join('');

                    notifList.querySelectorAll('[data-notif-id]').forEach(function(el) {
                        el.addEventListener('click', function() {
                            var nid = el.getAttribute('data-notif-id');
                            if (nid) {
                                fetch('../api/notifications.php?action=mark_read&id=' + encodeURIComponent(nid), { method: 'POST', keepalive: true });
                            }
                        });
                    });
                })
                .catch(function() {});
        }

        if (notifBtn && notifDrop) {
            notifBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                if (exportMenu) exportMenu.style.display = 'none';
                var show = notifDrop.style.display !== 'block';
                notifDrop.style.display = show ? 'block' : 'none';
                if (show) loadNotifications(true);
            });
            loadNotifications(false);
        }

        if (markAllBtn) {
            markAllBtn.addEventListener('click', function() {
                fetch('../api/notifications.php?action=mark_all_read', { method: 'POST' })
                    .then(function() { loadNotifications(false); });
            });
        }

        if (exportBtn && exportMenu) {
            exportBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                if (notifDrop) notifDrop.style.display = 'none';
                exportMenu.style.display = exportMenu.style.display === 'block' ? 'none' : 'block';
            });
        }

        document.addEventListener('click', function(e) {
            if (searchBox && !e.target.closest('.ts-gsearch-wrap')) searchBox.style.display = 'none';
            if (notifDrop && !e.target.closest('#tsNotifBellBtn') && !e.target.closest('#tsNotifDropdown')) notifDrop.style.display = 'none';
            if (exportMenu && !e.target.closest('#tsUnifiedExportBtn') && !e.target.closest('#tsUnifiedExportMenu')) exportMenu.style.display = 'none';
        });
    });
})();
</script>
