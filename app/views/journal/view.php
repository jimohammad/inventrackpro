<?php
$debitTotal = 0.0;
$creditTotal = 0.0;
foreach ($lines as $line) {
    $debitTotal += (float) $line['debit'];
    $creditTotal += (float) $line['credit'];
}
$canReverse = (($entry['status'] ?? '') === 'posted') && empty($entry['reversal_of_id']);
?>
<style>
.jnl-page { max-width: 900px; }
.jnl-toolbar { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap; margin-bottom:16px; }
.jnl-table-wrap { background:var(--bg-card); border:1px solid var(--border-color); overflow:auto; }
.jnl-table { width:100%; border-collapse:collapse; font-size:0.84rem; }
.jnl-table th { text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.35px; padding:8px 10px; border-bottom:1px solid var(--border-color); background:var(--bg-main); }
.jnl-table td { padding:7px 10px; border-bottom:1px solid var(--border-color); }
.jnl-table td.num { text-align:right; font-variant-numeric: tabular-nums; }
.jnl-meta { font-size:0.84rem; margin:0 0 14px; }
</style>

<div class="jnl-page">
    <div class="jnl-toolbar">
        <div>
            <h1 class="page-title"><?= htmlspecialchars((string) $entry['entry_no']) ?></h1>
            <p class="page-subtitle"><?= htmlspecialchars((string) $entry['description']) ?></p>
        </div>
        <div>
            <a href="?page=journal" class="btn btn-sm btn-outline-secondary">Back</a>
            <?php if ($canReverse): ?>
            <form method="POST" action="?page=journal&action=reverse" style="display:inline;"
                  onsubmit="return confirm('Reverse this entry? The old lines stay. A new opposite entry is written.')">
                <?= Auth::csrfField() ?>
                <input type="hidden" name="id" value="<?= (int) $entry['id'] ?>">
                <button type="submit" class="btn btn-sm btn-outline-secondary">Reverse</button>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <p class="jnl-meta">
        Date <?= htmlspecialchars((string) $entry['entry_date']) ?>
        · Status <?= htmlspecialchars((string) $entry['status']) ?>
        · Source <?= htmlspecialchars((string) $entry['source_type']) ?>
        <?php if (!empty($entry['reversal_of_id'])): ?>
        · Reverses entry #<?= (int) $entry['reversal_of_id'] ?>
        <?php endif; ?>
    </p>

    <div class="jnl-table-wrap">
        <table class="jnl-table">
            <thead>
                <tr>
                    <th>Account</th>
                    <th>Name</th>
                    <th class="num">Debit</th>
                    <th class="num">Credit</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($lines as $line): ?>
                <tr>
                    <td><?= htmlspecialchars((string) $line['code']) ?></td>
                    <td><?= htmlspecialchars((string) $line['name_en']) ?></td>
                    <td class="num"><?= (float) $line['debit'] > 0 ? number_format((float) $line['debit'], 3) : '' ?></td>
                    <td class="num"><?= (float) $line['credit'] > 0 ? number_format((float) $line['credit'], 3) : '' ?></td>
                </tr>
            <?php endforeach; ?>
                <tr>
                    <td></td>
                    <td><strong>Total</strong></td>
                    <td class="num"><strong><?= number_format($debitTotal, 3) ?></strong></td>
                    <td class="num"><strong><?= number_format($creditTotal, 3) ?></strong></td>
                </tr>
            </tbody>
        </table>
    </div>
</div>
