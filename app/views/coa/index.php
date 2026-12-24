<?php
$typeLabels = [
    'asset' => 'Asset',
    'liability' => 'Liability',
    'equity' => 'Equity',
    'income' => 'Income',
    'expense' => 'Expense',
];
$unmappedTotal = (int) ($mapping['unmapped']['total'] ?? 0);
?>
<style>
.coa-page { max-width: 1100px; }
.coa-toolbar { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap; margin-bottom:16px; }
.coa-actions { display:flex; gap:8px; flex-wrap:wrap; }
.coa-note { font-size:0.82rem; color:var(--text-muted); margin:0 0 14px; }
.coa-table-wrap { background:var(--bg-card); border:1px solid var(--border-color); overflow:auto; }
.coa-table { width:100%; border-collapse:collapse; font-size:0.84rem; }
.coa-table th { text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.35px; padding:8px 10px; border-bottom:1px solid var(--border-color); background:var(--bg-main); }
.coa-table td { padding:7px 10px; border-bottom:1px solid var(--border-color); vertical-align:middle; }
.coa-table tr.inactive td { color:var(--text-muted); }
.coa-code { font-family:monospace; font-weight:700; }
.coa-form { background:var(--bg-card); border:1px solid var(--border-color); padding:14px; margin-bottom:16px; }
.coa-form-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(180px,1fr)); gap:10px; }
.coa-form label { display:block; font-size:0.75rem; font-weight:700; margin-bottom:4px; }
.coa-pill { display:inline-block; padding:1px 6px; border:1px solid var(--border-color); font-size:0.7rem; }
.coa-warn { border:1px solid #f59e0b; background:rgba(245,158,11,0.08); padding:8px 10px; margin-bottom:14px; font-size:0.82rem; }
.coa-ok { border:1px solid #10b981; background:rgba(16,185,129,0.08); padding:8px 10px; margin-bottom:14px; font-size:0.82rem; }
</style>

<div class="coa-page">
    <div class="coa-toolbar">
        <div>
            <h1 class="page-title">Chart of Accounts</h1>
            <p class="page-subtitle">Admin list of IFRS accounts. Shop screens are unchanged.</p>
        </div>
        <div class="coa-actions">
            <a href="?page=coa&action=mapping" class="btn btn-sm btn-outline-secondary">Mapping check</a>
            <a href="?page=coa&action=print" target="_blank" class="btn btn-sm btn-outline-secondary">Print</a>
            <a href="?page=coa&new=1" class="btn btn-sm btn-primary">Add account</a>
        </div>
    </div>

    <?php if ($unmappedTotal > 0): ?>
    <div class="coa-warn">
        <?= $unmappedTotal ?> existing record<?= $unmappedTotal === 1 ? '' : 's' ?> still need a chart account.
        <a href="?page=coa&action=mapping">Open mapping check</a>
    </div>
    <?php else: ?>
    <div class="coa-ok">Every cash card, expense category, party, and item category is mapped.</div>
    <?php endif; ?>

    <?php if (!empty($showForm)): ?>
    <form method="POST" action="?page=coa&action=<?= $editing ? 'update' : 'store' ?>" class="coa-form">
        <?= Auth::csrfField() ?>
        <?php if ($editing): ?>
        <input type="hidden" name="id" value="<?= (int) $editing['id'] ?>">
        <?php endif; ?>
        <div class="coa-form-grid">
            <div>
                <label>Code</label>
                <input type="text" name="code" class="form-control form-control-sm" maxlength="10" required
                       value="<?= htmlspecialchars((string) ($editing['code'] ?? '')) ?>">
            </div>
            <div>
                <label>Name (English)</label>
                <input type="text" name="name_en" class="form-control form-control-sm" required
                       value="<?= htmlspecialchars((string) ($editing['name_en'] ?? '')) ?>">
            </div>
            <div>
                <label>Name (Arabic)</label>
                <input type="text" name="name_ar" class="form-control form-control-sm" dir="rtl" lang="ar"
                       value="<?= htmlspecialchars((string) ($editing['name_ar'] ?? '')) ?>">
            </div>
            <div>
                <label>Type</label>
                <select name="type" class="form-select form-select-sm" required>
                    <?php foreach ($typeLabels as $key => $label): ?>
                    <option value="<?= $key ?>" <?= (($editing['type'] ?? '') === $key) ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Subtype</label>
                <input type="text" name="subtype" class="form-control form-control-sm"
                       value="<?= htmlspecialchars((string) ($editing['subtype'] ?? '')) ?>"
                       placeholder="current_asset">
            </div>
            <div>
                <label>Normal side</label>
                <select name="normal_side" class="form-select form-select-sm">
                    <option value="D" <?= (($editing['normal_side'] ?? 'D') === 'D') ? 'selected' : '' ?>>Debit</option>
                    <option value="C" <?= (($editing['normal_side'] ?? '') === 'C') ? 'selected' : '' ?>>Credit</option>
                </select>
            </div>
            <div>
                <label>Control account</label>
                <select name="is_control" class="form-select form-select-sm">
                    <option value="0" <?= empty($editing['is_control']) ? 'selected' : '' ?>>No</option>
                    <option value="1" <?= !empty($editing['is_control']) ? 'selected' : '' ?>>Yes</option>
                </select>
            </div>
            <div>
                <label>Manual posting</label>
                <select name="allow_manual_posting" class="form-select form-select-sm">
                    <option value="1" <?= !isset($editing['allow_manual_posting']) || !empty($editing['allow_manual_posting']) ? 'selected' : '' ?>>Allowed</option>
                    <option value="0" <?= isset($editing['allow_manual_posting']) && empty($editing['allow_manual_posting']) ? 'selected' : '' ?>>Blocked</option>
                </select>
            </div>
        </div>
        <div style="margin-top:12px;display:flex;gap:8px;">
            <button type="submit" class="btn btn-sm btn-primary"><?= $editing ? 'Save' : 'Add' ?></button>
            <a href="?page=coa" class="btn btn-sm btn-outline-secondary">Cancel</a>
        </div>
    </form>
    <?php endif; ?>

    <div class="coa-table-wrap">
        <table class="coa-table">
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Name</th>
                    <th>Arabic</th>
                    <th>Type</th>
                    <th>Side</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($accounts as $row): ?>
                <tr class="<?= empty($row['is_active']) ? 'inactive' : '' ?>">
                    <td class="coa-code"><?= htmlspecialchars((string) $row['code']) ?></td>
                    <td>
                        <?= htmlspecialchars((string) $row['name_en']) ?>
                        <?php if (!empty($row['is_control'])): ?><span class="coa-pill">Control</span><?php endif; ?>
                        <?php if (empty($row['is_active'])): ?><span class="coa-pill">Inactive</span><?php endif; ?>
                    </td>
                    <td dir="rtl" lang="ar"><?= htmlspecialchars((string) ($row['name_ar'] ?? '')) ?></td>
                    <td><?= htmlspecialchars($typeLabels[$row['type']] ?? (string) $row['type']) ?></td>
                    <td><?= htmlspecialchars((string) $row['normal_side']) ?></td>
                    <td style="white-space:nowrap;">
                        <a href="?page=coa&edit=<?= (int) $row['id'] ?>">Edit</a>
                        <?php if (!empty($row['is_active'])): ?>
                        <form method="POST" action="?page=coa&action=deactivate" style="display:inline;"
                              onsubmit="return confirm('Deactivate this account? It will not be deleted.')">
                            <?= Auth::csrfField() ?>
                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                            <button type="submit" class="btn btn-link btn-sm p-0">Deactivate</button>
                        </form>
                        <?php else: ?>
                        <form method="POST" action="?page=coa&action=activate" style="display:inline;">
                            <?= Auth::csrfField() ?>
                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                            <button type="submit" class="btn btn-link btn-sm p-0">Activate</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
