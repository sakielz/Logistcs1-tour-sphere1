<?php
// includes/qr_scanner_modal.php
// Reusable Live In-Browser QR / Barcode Camera Scanner (powered by html5-qrcode)
// Supports modes: 'inventory', 'stock_movements', 'purchase_orders'
$qrScannerMode = $qrScannerMode ?? 'inventory';
?>
<div id="tsQrScannerModal" class="modal-overlay" style="display:none;z-index:1300;">
    <div class="modal" style="max-width:540px;width:95%;text-align:left;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
            <h3 style="margin:0;font-size:17px;display:flex;align-items:center;gap:8px;">
                <i class="fas fa-camera" style="color:var(--primary,#2F80ED);"></i>
                Live QR &amp; Barcode Scanner
            </h3>
            <button type="button" onclick="closeTsQrScanner()" style="border:none;background:transparent;font-size:20px;color:var(--secondary-text,#6b7280);cursor:pointer;">&times;</button>
        </div>

        <p style="font-size:12.5px;color:var(--secondary-text,#6b7280);margin:0 0 12px;">
            Point your device camera at a Tour-Sphere product QR code or 1D barcode, or use a USB barcode gun below.
        </p>

        <div id="tsQrReaderBox" style="width:100%;min-height:220px;border-radius:10px;overflow:hidden;border:1px solid var(--border,#e5e7eb);background:#0f172a;margin-bottom:12px;"></div>
        <div id="tsQrStatusMsg" style="font-size:12px;color:var(--secondary-text,#6b7280);margin-bottom:10px;"></div>

        <div style="display:flex;gap:8px;margin-bottom:14px;">
            <input type="text" id="tsQrManualInput" placeholder="Or scan with USB gun / type SKU or Barcode..." style="flex:1;padding:9px 12px;border:1.5px solid var(--border,#e5e7eb);border-radius:8px;background:var(--bg,#f8fafc);color:var(--text,#1f2937);font-size:13px;">
            <button type="button" class="btn btn-primary" onclick="tsLookupScannedCode(document.getElementById('tsQrManualInput').value)">
                <i class="fas fa-search"></i> Lookup
            </button>
        </div>

        <div id="tsQrResultCard" style="display:none;background:var(--bg,#f8fafc);border:1px solid var(--border,#e5e7eb);border-radius:10px;padding:14px;margin-bottom:12px;"></div>

        <div style="display:flex;justify-content:flex-end;gap:8px;">
            <button type="button" class="btn btn-outline" onclick="closeTsQrScanner()">Close</button>
        </div>
    </div>
</div>

<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js" defer></script>
<script>
(function() {
    var scannerInstance = null;
    var scannerMode = <?php echo json_encode($qrScannerMode); ?>;
    var lastScannedText = '';
    var lastScanTime = 0;

    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    window.openTsQrScanner = function(modeOverride) {
        if (modeOverride) scannerMode = modeOverride;
        var modal = document.getElementById('tsQrScannerModal');
        var statusEl = document.getElementById('tsQrStatusMsg');
        var resultCard = document.getElementById('tsQrResultCard');
        var manualInput = document.getElementById('tsQrManualInput');
        if (!modal) return;

        modal.style.display = 'flex';
        if (resultCard) { resultCard.style.display = 'none'; resultCard.innerHTML = ''; }
        if (manualInput) { manualInput.value = ''; setTimeout(function() { manualInput.focus(); }, 150); }
        if (statusEl) statusEl.textContent = 'Initializing camera...';

        if (typeof Html5Qrcode === 'undefined') {
            if (statusEl) statusEl.textContent = 'Camera library unavailable offline — use the manual / USB barcode input below.';
            return;
        }

        try {
            if (scannerInstance) {
                scannerInstance.stop().catch(function(){});
            }
            scannerInstance = new Html5Qrcode('tsQrReaderBox');
            scannerInstance.start(
                { facingMode: 'environment' },
                { fps: 10, qrbox: { width: 230, height: 230 } },
                function(decodedText) {
                    var now = Date.now();
                    if (decodedText === lastScannedText && (now - lastScanTime) < 2000) return;
                    lastScannedText = decodedText;
                    lastScanTime = now;
                    if (manualInput) manualInput.value = decodedText;
                    tsLookupScannedCode(decodedText);
                },
                function() {}
            ).then(function() {
                if (statusEl) statusEl.innerHTML = '<span style="color:#10B981;"><i class="fas fa-circle"></i> Camera active — hold QR or barcode steady in frame.</span>';
            }).catch(function(err) {
                if (statusEl) statusEl.textContent = 'Camera unavailable (' + (err && err.message ? err.message : 'permission denied or no webcam') + '). Use the manual / USB barcode input below.';
            });
        } catch (e) {
            if (statusEl) statusEl.textContent = 'Camera could not start — use manual / USB barcode input below.';
        }
    };

    window.closeTsQrScanner = function() {
        var modal = document.getElementById('tsQrScannerModal');
        if (modal) modal.style.display = 'none';
        if (scannerInstance) {
            scannerInstance.stop().then(function() {
                scannerInstance.clear();
            }).catch(function(){});
        }
    };

    window.tsLookupScannedCode = function(code) {
        code = (code || '').trim();
        var card = document.getElementById('tsQrResultCard');
        if (!code || !card) return;
        card.style.display = 'block';
        card.innerHTML = '<div style="font-size:12.5px;color:var(--secondary-text);"><i class="fas fa-spinner fa-spin"></i> Looking up scanned item...</div>';

        fetch('../api/qr-lookup.php?code=' + encodeURIComponent(code))
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (!data.success || !data.product) {
                    card.innerHTML = '<div style="color:#DC2626;font-size:12.5px;"><i class="fas fa-exclamation-triangle"></i> ' + esc(data.error || 'Product not found') + '</div>';
                    return;
                }
                var p = data.product;
                var whHtml = (data.warehouse_stocks || []).map(function(w) {
                    return esc(w.warehouse_name || ('WH #' + w.warehouse_id)) + ': <strong>' + Number(w.quantity || 0).toLocaleString() + '</strong>';
                }).join(' &bull; ') || 'No warehouse stock assigned';

                var actionsHtml = '';
                if (scannerMode === 'inventory') {
                    actionsHtml = '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;">'
                        + '<a class="btn btn-primary btn-sm" href="inventory.php?search=' + encodeURIComponent(p.sku) + '"><i class="fas fa-filter"></i> Filter in Inventory</a>'
                        + '<a class="btn btn-outline btn-sm" href="stock-movements.php?scan_product_id=' + p.id + '"><i class="fas fa-exchange-alt"></i> Receive / Dispatch</a>'
                        + '</div>';
                } else if (scannerMode === 'stock_movements') {
                    actionsHtml = '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;">'
                        + '<button type="button" class="btn btn-primary btn-sm" onclick="tsSelectScannedProductInMovement(' + p.id + ')"><i class="fas fa-check-circle"></i> Select for Intake / Dispatch</button>'
                        + '</div>';
                } else if (scannerMode === 'purchase_orders') {
                    var pos = data.open_pos || [];
                    if (pos.length > 0) {
                        actionsHtml = '<div style="margin-top:10px;border-top:1px solid var(--border);padding-top:8px;">'
                            + '<div style="font-size:11.5px;font-weight:600;margin-bottom:6px;color:var(--primary);">Matching Open Purchase Orders:</div>'
                            + pos.map(function(po) {
                                return '<div style="display:flex;justify-content:space-between;align-items:center;padding:6px 0;border-bottom:1px solid var(--border);font-size:12px;">'
                                    + '<span><strong>' + esc(po.po_number) + '</strong> (' + esc(po.supplier_name || 'Supplier') + ') — ' + po.received_quantity + '/' + po.quantity + ' recv</span>'
                                    + '<a class="btn btn-primary btn-sm" href="purchase-orders.php?action=view&amp;id=' + po.po_id + '">Open / Receive</a>'
                                    + '</div>';
                            }).join('')
                            + '</div>';
                    } else {
                        actionsHtml = '<div style="margin-top:8px;font-size:12px;color:var(--secondary-text);">No open/shipped Purchase Orders currently pending for this SKU. <a href="purchase-orders.php?action=create&amp;product_id=' + p.id + '" style="color:var(--primary);font-weight:600;">Create PO</a></div>';
                    }
                }

                card.innerHTML = '<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;">'
                    + '<div><div style="font-weight:700;font-size:14px;">' + esc(p.product_name) + '</div>'
                    + '<div style="font-size:12px;color:var(--primary);font-weight:600;">' + esc(p.sku) + ' &bull; ' + esc(p.barcode) + '</div></div>'
                    + '<span class="status-badge status-active">' + Number(p.current_stock).toLocaleString() + ' ' + esc(p.unit_measure) + '</span>'
                    + '</div>'
                    + '<div style="font-size:11.5px;color:var(--secondary-text);margin-top:6px;">Price: ₱' + esc(p.unit_price) + ' &bull; ' + whHtml + '</div>'
                    + actionsHtml;
            })
            .catch(function() {
                card.innerHTML = '<div style="color:#DC2626;font-size:12.5px;">Network error while looking up code.</div>';
            });
    };

    window.tsSelectScannedProductInMovement = function(productId) {
        var selects = document.querySelectorAll('select[name="product_id"]');
        var matched = false;
        selects.forEach(function(sel) {
            for (var i = 0; i < sel.options.length; i++) {
                if (String(sel.options[i].value) === String(productId)) {
                    sel.value = String(productId);
                    sel.dispatchEvent(new Event('change', { bubbles: true }));
                    matched = true;
                    break;
                }
            }
        });
        closeTsQrScanner();
        if (typeof openAdjustModal === 'function') {
            openAdjustModal();
        } else if (typeof openMovementModal === 'function') {
            openMovementModal();
        }
        if (!matched) {
            window.location.href = 'stock-movements.php?product_id=' + encodeURIComponent(productId);
        }
    };

    document.addEventListener('keydown', function(e) {
        var inp = document.getElementById('tsQrManualInput');
        if (inp && document.activeElement === inp && e.key === 'Enter') {
            e.preventDefault();
            tsLookupScannedCode(inp.value);
        }
    });
})();
</script>
