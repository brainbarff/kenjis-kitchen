<?php if (!empty($showTransactionDialog)): ?>
<style>
#transactionDialog {width:min(580px,94vw);max-height:86vh;border:0;border-top:4px solid #efb920;border-radius:16px;padding:22px;color:#30291d}
#transactionDialog::backdrop {background:#19150f99}
#transactionDialog header {display:flex;align-items:center;justify-content:space-between;gap:12px}
#transactionDialog dl {display:grid;grid-template-columns:auto 1fr;gap:6px 16px}
#transactionDialog dd {text-align:right;margin:0}
#transactionDialog table {width:100%;border-collapse:collapse}
#transactionDialog td,#transactionDialog th {padding:8px;text-align:left;border-bottom:1px solid #ece4d8}
#transactionDialog th {background:#fff6df}
#transactionDialog header {border-bottom:1px solid #ece4d8;padding-bottom:12px}
#transactionDialog h2 {font-size:1.15rem;margin:0}
#transactionDialog h4 {margin:16px 0 8px}
#transactionDialog .tx-summary {display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:16px}
.tx-summary h3 {margin:0;font-size:1.08rem}
.tx-summary span {background:#fff4ce;color:#70500a;border-radius:20px;padding:3px 10px;font-weight:650;font-size:.8rem}
#transactionBody p {font-size:.8rem;color:#685e50;margin:4px 0 12px}
#transactionBody dl {font-size:.88rem;line-height:1.45}
#transactionBody dt {color:#6a6053}
#transactionBody dd {overflow-wrap:anywhere}
#transactionBody td:last-child,#transactionBody th:last-child {padding-right:0;text-align:right;font-variant-numeric:tabular-nums}
#transactionBody td:nth-child(2),#transactionBody th:nth-child(2) {text-align:center}
#transactionBody .tx-timeline {grid-template-columns:minmax(5rem,1fr) minmax(0,2fr);align-items:baseline;background:#fbf8f1;border-radius:10px;padding:12px 0;margin:0}
#transactionBody .tx-timeline dd {text-align:right;font-variant-numeric:tabular-nums}
.tx-actions {display:flex;justify-content:flex-end;margin-top:14px}
.tx-receipt {display:inline-flex;align-items:center;gap:6px;border-radius:8px;padding:7px 12px;background:#f5c334;color:#302410;font-weight:650;font-size:.84rem;text-decoration:none}
.tx-receipt:hover {background:#eab526}
</style>
<dialog id="transactionDialog" aria-labelledby="transactionTitle">
<header><h2 id="transactionTitle">Transaction details</h2><button class="btn btn-secondary" onclick="this.closest('dialog').close()">Close</button></header>
<section id="transactionBody" aria-live="polite"></section></dialog>
<script>
document.querySelectorAll('[data-transaction]').forEach(row => {
    const open = async () => {
        const dialog = document.getElementById('transactionDialog');
        const body = dialog.querySelector('#transactionBody');
        const order = row.dataset.transaction;
        body.dataset.order = order;
        body.textContent = 'Loading transaction...';
        dialog.showModal();
        try {
            const response = await fetch(<?= json_encode(BASE_URL . '/modules/pos/receipt.php?view=details&order_no=') ?> + encodeURIComponent(order));
            if (!response.ok || response.headers.get('X-Kenji-View') !== 'transaction') throw new Error();
            const details = await response.text();
            if (body.dataset.order === order) body.innerHTML = details;
        } catch {
            if (body.dataset.order === order) body.textContent = 'Transaction details could not be loaded. Close and reopen to retry.';
        }
    };
    row.addEventListener('click', open);
    row.addEventListener('keydown', event => { if (event.key === 'Enter') open(); });
});
</script>
<?php endif; ?>
        </main>
    </div>
</div>
<script src="<?= BASE_URL ?>/assets/js/app.js?v=<?= (int)@filemtime(ROOT_PATH . '/assets/js/app.js') ?: '20261118' ?>"></script>
<?php if (!empty($orderSounds)): ?>
<script src="<?= BASE_URL ?>/assets/js/order-sounds.js?v=<?= (int)@filemtime(ROOT_PATH . '/assets/js/order-sounds.js') ?: '20261118' ?>"></script>
<?php endif; ?>
<?php if (!empty($script)): ?>
<script src="<?= BASE_URL ?>/assets/js/<?= e($script) ?>"></script>
<?php endif; ?>
</body>
</html>
