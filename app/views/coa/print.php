<?php
$companyName = $companyName ?? PDF_COMPANY_NAME;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Chart of Accounts</title>
    <style>
        body { font-family: "Segoe UI", Arial, sans-serif; color:#111; margin:24px; }
        h1 { font-size:18px; margin:0 0 4px; }
        p { margin:0 0 16px; color:#444; font-size:12px; }
        table { width:100%; border-collapse:collapse; font-size:12px; }
        th, td { border:1px solid #ccc; padding:5px 7px; text-align:left; }
        th { background:#f3f4f6; }
        .muted { color:#666; }
        @media print { button { display:none; } }
    </style>
</head>
<body>
    <button onclick="window.print()">Print</button>
    <h1><?= htmlspecialchars($companyName) ?></h1>
    <p>Chart of Accounts · <?= date('d M Y') ?></p>
    <table>
        <thead>
            <tr>
                <th>Code</th>
                <th>Name</th>
                <th>Arabic</th>
                <th>Type</th>
                <th>Side</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($accounts as $row): ?>
            <tr>
                <td><?= htmlspecialchars((string) $row['code']) ?></td>
                <td><?= htmlspecialchars((string) $row['name_en']) ?></td>
                <td dir="rtl"><?= htmlspecialchars((string) ($row['name_ar'] ?? '')) ?></td>
                <td><?= htmlspecialchars((string) $row['type']) ?></td>
                <td><?= htmlspecialchars((string) $row['normal_side']) ?></td>
                <td class="muted"><?= !empty($row['is_active']) ? 'Active' : 'Inactive' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</body>
</html>
