<?php
$modeLabel = [
    'off' => 'Off — journal is not written',
    'shadow' => 'Shadow — journal is written, old reports stay',
    'live' => 'Live — reserved for later',
];
?>
<style>
.jnl-page { max-width: 1100px; }
.jnl-toolbar { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap; margin-bottom:16px; }
.jnl-note { font-size:0.82rem; color:var(--text-muted); margin:0 0 14px; }
.jnl-table-wrap { background:var(--bg-card); border:1px solid var(--border-color); overflow:auto; margin-bottom:16px; }
.jnl-table { width:100%; border-collapse:collapse; font-size:0.84rem; }
.jnl-table th { text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.35px; padding:8px 10px; border-bottom:1px solid var(--border-color); background:var(--bg-main); }
.jnl-table td { padding:7px 10px; border-bottom:1px solid var(--border-color); vertical-align:middle; }
.jnl-table td.num { text-align:right; font-variant-numeric: tabular-nums; }
.jnl-ok { border:1px solid #10b981; background:rgba(16,185,129,0.08); padding:8px 10px; margin-bottom:14px; font-size:0.82rem; }
.jnl-warn { border:1px solid #f59e0b; background:rgba(245,158,11,0.08); padding:8px 10px; margin-bottom:14px; font-size:0.82rem; }
.jnl-empty { padding:16px 10px; color:var(--text-muted); }
</style>

<div class="jnl-page">
    <div class="jnl-toolbar">
        <div>
            <h1 class="page-title">Journal</h1>
            <p class="page-subtitle">Hidden debit and credit book. Shop screens are unchanged.</p>
        </div>
        <form method="POST" action="?page=journal&action=check"
              onsubmit="return confirm('Run the engine check? It writes 0.001 KWD, then reverses it. This is not a shop sale.')">
            <?= Auth::csrfField() ?>
            <button type="submit" class="btn btn-sm btn-outline-secondary">Engine check</button>
        </form>
    </div>

    <div class="jnl-ok">
        Mode: <?= htmlspecialchars($modeLabel[$mode] ?? $mode) ?>.
        New sales, receipts, purchases, supplier payments, expenses, transfers, discounts, returns, and dump credits write here. Old reports stay.
    </div>

    <p class="jnl-note">
        Each entry has two equal sides. Debit is the left side. Credit is the right side.
        A saved entry is never edited. A correction is a reverse entry.
        Step 2.4 writes new sales, purchase, and cash-book documents. Older invoices stay out until they are edited. Daily work stays on the old screens.
    </p>

    <?php if (!empty($errors)): ?>
    <div class="jnl-warn"><?= count($errors) ?> posting error<?= count($errors) === 1 ? '' : 's' ?> need a look. Shop saves still succeeded.</div>
    <div class="jnl-table-wrap">
        <table class="jnl-table">
            <thead>
                <tr>
                    <th>When</th>
                    <th>Source</th>
                    <th>Message</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($errors as $err): ?>
                <tr>
                    <td><?= htmlspecialchars((string) $err['created_at']) ?></td>
                    <td><?= htmlspecialchars((string) $err['source_type']) ?> #<?= (int) $err['source_id'] ?></td>
                    <td><?= htmlspecialchars((string) $err['message']) ?></td>
                    <td>
                        <form method="POST" action="?page=journal&action=resolveError">
                            <?= Auth::csrfField() ?>
                            <input type="hidden" name="id" value="<?= (int) $err['id'] ?>">
                            <button type="submit" class="btn btn-link btn-sm p-0">Mark resolved</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <div class="jnl-table-wrap">
        <table class="jnl-table">
            <thead>
                <tr>
                    <th>No.</th>
                    <th>Date</th>
                    <th>Description</th>
                    <th>Status</th>
                    <th class="num">Debit</th>
                    <th class="num">Credit</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($entries)): ?>
                <tr><td colspan="6" class="jnl-empty">No journal entries yet. Save a new sale to see the first shop entry.</td></tr>
            <?php else: ?>
                <?php foreach ($entries as $row): ?>
                <tr>
                    <td><a href="?page=journal&action=view&id=<?= (int) $row['id'] ?>"><?= htmlspecialchars((string) $row['entry_no']) ?></a></td>
                    <td><?= htmlspecialchars((string) $row['entry_date']) ?></td>
                    <td><?= htmlspecialchars((string) $row['description']) ?></td>
                    <td><?= htmlspecialchars((string) $row['status']) ?></td>
                    <td class="num"><?= number_format((float) $row['debit_total'], 3) ?></td>
                    <td class="num"><?= number_format((float) $row['credit_total'], 3) ?></td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
