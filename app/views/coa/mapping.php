<?php
$unmapped = $mapping['unmapped'];
$sections = [
    'money' => ['title' => 'Cash and bank cards', 'rows' => $mapping['money'], 'kind' => 'money'],
    'expenses' => ['title' => 'Expense categories', 'rows' => $mapping['expenses'], 'kind' => 'expense'],
    'parties' => ['title' => 'Parties', 'rows' => $mapping['parties'], 'kind' => 'party'],
    'items' => ['title' => 'Item categories', 'rows' => $mapping['items'], 'kind' => 'item'],
];
?>
<style>
.coa-page { max-width: 1100px; }
.coa-toolbar { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap; margin-bottom:16px; }
.coa-table-wrap { background:var(--bg-card); border:1px solid var(--border-color); overflow:auto; margin-bottom:18px; }
.coa-table { width:100%; border-collapse:collapse; font-size:0.84rem; }
.coa-table th { text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.35px; padding:8px 10px; border-bottom:1px solid var(--border-color); background:var(--bg-main); }
.coa-table td { padding:7px 10px; border-bottom:1px solid var(--border-color); vertical-align:middle; }
.coa-table tr.unmapped td { background:rgba(245,158,11,0.08); }
.coa-warn { border:1px solid #f59e0b; background:rgba(245,158,11,0.08); padding:8px 10px; margin-bottom:14px; font-size:0.82rem; }
.coa-ok { border:1px solid #10b981; background:rgba(16,185,129,0.08); padding:8px 10px; margin-bottom:14px; font-size:0.82rem; }
.coa-map-form { display:flex; gap:6px; align-items:center; }
.coa-map-form select { min-width:220px; }
</style>

<div class="coa-page">
    <div class="coa-toolbar">
        <div>
            <a href="?page=coa" class="btn btn-sm btn-outline-secondary">Back</a>
            <h1 class="page-title" style="margin-top:10px;">Mapping check</h1>
            <p class="page-subtitle">Each cash card, expense category, party, and item category needs one chart account.</p>
        </div>
    </div>

    <?php if ((int) $unmapped['total'] === 0): ?>
    <div class="coa-ok">0 unmapped records.</div>
    <?php else: ?>
    <div class="coa-warn">
        Unmapped: <?= (int) $unmapped['money'] ?> cards,
        <?= (int) $unmapped['expenses'] ?> expense categories,
        <?= (int) $unmapped['parties'] ?> parties,
        <?= (int) $unmapped['items'] ?> item categories.
    </div>
    <?php endif; ?>

    <?php foreach ($sections as $section): ?>
    <h2 style="font-size:0.95rem;margin:0 0 8px;"><?= htmlspecialchars($section['title']) ?></h2>
    <div class="coa-table-wrap">
        <table class="coa-table">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Detail</th>
                    <th>Chart account</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($section['rows'])): ?>
                <tr><td colspan="4">None</td></tr>
            <?php endif; ?>
            <?php foreach ($section['rows'] as $row):
                $mapped = (int) ($row['coa_id'] ?? 0) > 0;
                $detail = '';
                if ($section['kind'] === 'money') {
                    $detail = (string) ($row['type'] ?? '');
                } elseif ($section['kind'] === 'party') {
                    $detail = trim((string) ($row['type'] ?? '') . ' ' . (string) ($row['party_code'] ?? ''));
                }
            ?>
                <tr class="<?= $mapped ? '' : 'unmapped' ?>">
                    <td><?= htmlspecialchars((string) $row['name']) ?></td>
                    <td><?= htmlspecialchars($detail) ?></td>
                    <td>
                        <?php if ($mapped): ?>
                            <?= htmlspecialchars((string) ($row['coa_code'] ?? '')) ?>
                            <?= htmlspecialchars((string) ($row['coa_name'] ?? '')) ?>
                        <?php else: ?>
                            Not mapped
                        <?php endif; ?>
                    </td>
                    <td>
                        <form method="POST" action="?page=coa&action=saveMapping" class="coa-map-form">
                            <?= Auth::csrfField() ?>
                            <input type="hidden" name="kind" value="<?= htmlspecialchars($section['kind']) ?>">
                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                            <select name="coa_id" class="form-select form-select-sm" required>
                                <option value="">Select</option>
                                <?php foreach ($coaChoices as $choice): ?>
                                <option value="<?= (int) $choice['id'] ?>" <?= ((int) ($row['coa_id'] ?? 0) === (int) $choice['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($choice['code'] . ' ' . $choice['name_en']) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-sm btn-outline-secondary">Save</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endforeach; ?>
</div>
