<?php

require_once __DIR__ . '/ChartOfAccounts.php';
require_once __DIR__ . '/PostingService.php';

/**
 * Shadow posting for sales-side shop documents.
 * Never changes cash, party, or stock balances. Failures go to posting_errors.
 */
class SalesJournal {

    public static function saleSaved(Database $db, int $saleId): void {
        self::run($db, 'sale', $saleId, static function () use ($db, $saleId): void {
            $sale = $db->fetchOne(
                'SELECT s.*, p.customer_kind, p.type AS party_type, p.coa_id AS party_coa_id
                 FROM sales s
                 JOIN parties p ON p.id = s.party_id
                 WHERE s.id = ?',
                [$saleId]
            );
            if (!$sale) {
                PostingService::recordError($db, 'sale', $saleId, 'Sale not found for journal.');
                return;
            }
            if (($sale['status'] ?? '') === 'cancelled') {
                PostingService::reverseSourceSafe($db, 'sale', $saleId, self::userId(), 'Sale cancelled');
                return;
            }

            $built = self::saleLines($db, $sale);
            if ($built['lines'] === []) {
                PostingService::recordError($db, 'sale', $saleId, $built['error'] ?? 'Sale has no journal lines.');
                return;
            }
            PostingService::replaceSourceSafe($db, [
                'entry_date' => (string) $sale['date'],
                'branch_id' => (int) $sale['warehouse_id'],
                'source_type' => 'sale',
                'source_id' => $saleId,
                'description' => 'Sale ' . (string) $sale['invoice_no'],
                'created_by' => self::userId(),
            ], $built['lines']);
        });
    }

    public static function saleCancelled(Database $db, int $saleId): void {
        self::run($db, 'sale', $saleId, static function () use ($db, $saleId): void {
            PostingService::reverseSourceSafe($db, 'sale', $saleId, self::userId(), 'Sale cancelled');
        });
    }

    public static function paymentSaved(Database $db, int $paymentId): void {
        self::run($db, 'payment', $paymentId, static function () use ($db, $paymentId): void {
            $pay = $db->fetchOne(
                'SELECT py.*, p.type AS party_type, p.coa_id AS party_coa_id, a.coa_id AS money_coa_id, a.name AS account_name, a.type AS account_type
                 FROM payments py
                 LEFT JOIN parties p ON p.id = py.party_id
                 LEFT JOIN accounts a ON a.id = py.account_id
                 WHERE py.id = ?',
                [$paymentId]
            );
            if (!$pay) {
                PostingService::reverseSourceSafe($db, 'payment', $paymentId, self::userId(), 'Payment removed');
                return;
            }
            $payStatus = strtolower(trim((string) ($pay['status'] ?? 'active')));
            if ($payStatus !== '' && $payStatus !== 'active') {
                PostingService::reverseSourceSafe($db, 'payment', $paymentId, self::userId(), 'Payment cancelled');
                return;
            }
            if ((string) ($pay['payment_type'] ?? '') !== 'in') {
                require_once __DIR__ . '/PurchaseJournal.php';
                PurchaseJournal::paymentSaved($db, $paymentId);
                return;
            }
            $ref = (string) ($pay['ref_type'] ?? '');
            if ($ref === 'discount' || !in_array($ref, ['sale', ''], true)) {
                return;
            }
            $partyType = (string) ($pay['party_type'] ?? '');
            if (!in_array($partyType, ['customer', 'both'], true)) {
                return;
            }

            $amount = round((float) $pay['amount'], 3);
            if ($amount <= 0) {
                return;
            }
            $moneyCoa = self::moneyCoaId($db, (int) ($pay['account_id'] ?? 0), $pay);
            $partyCoa = self::partyCoaId($db, (int) ($pay['party_id'] ?? 0), $pay);
            if ($moneyCoa <= 0 || $partyCoa <= 0) {
                PostingService::recordError($db, 'payment', $paymentId, 'Receipt is missing a chart account.');
                return;
            }

            PostingService::replaceSourceSafe($db, [
                'entry_date' => (string) $pay['date'],
                'branch_id' => (int) ($pay['warehouse_id'] ?: 1),
                'source_type' => 'payment',
                'source_id' => $paymentId,
                'description' => 'Receipt ' . (string) ($pay['payment_no'] ?? $paymentId),
                'created_by' => self::userId(),
            ], [
                [
                    'coa_id' => $moneyCoa,
                    'debit' => $amount,
                    'credit' => 0,
                    'party_id' => (int) $pay['party_id'],
                    'money_account_id' => (int) $pay['account_id'],
                ],
                [
                    'coa_id' => $partyCoa,
                    'debit' => 0,
                    'credit' => $amount,
                    'party_id' => (int) $pay['party_id'],
                    'money_account_id' => (int) $pay['account_id'],
                ],
            ]);
        });
    }

    public static function paymentDeleted(Database $db, int $paymentId): void {
        self::run($db, 'payment', $paymentId, static function () use ($db, $paymentId): void {
            PostingService::reverseSourceSafe($db, 'payment', $paymentId, self::userId(), 'Payment deleted');
        });
    }

    public static function discountSaved(Database $db, int $discountId): void {
        self::run($db, 'discount', $discountId, static function () use ($db, $discountId): void {
            $row = $db->fetchOne(
                'SELECT d.*, p.coa_id AS party_coa_id, p.type AS party_type
                 FROM customer_discounts d
                 JOIN parties p ON p.id = d.party_id
                 WHERE d.id = ?',
                [$discountId]
            );
            if (!$row) {
                PostingService::reverseSourceSafe($db, 'discount', $discountId, self::userId(), 'Discount removed');
                return;
            }
            $amount = round((float) $row['amount'], 3);
            $partyCoa = self::partyCoaId($db, (int) $row['party_id'], $row);
            $discCoa = ChartOfAccounts::idByCode($db, '4400');
            if ($amount <= 0 || $partyCoa <= 0 || $discCoa <= 0) {
                PostingService::recordError($db, 'discount', $discountId, 'Discount is missing a chart account.');
                return;
            }
            $wh = (int) (Auth::warehouseId() ?? 1);
            $payId = (int) ($row['payment_id'] ?? 0);
            if ($payId > 0) {
                $pay = $db->fetchOne('SELECT warehouse_id, date FROM payments WHERE id = ?', [$payId]);
                if ($pay) {
                    $wh = (int) ($pay['warehouse_id'] ?: $wh);
                }
            }
            PostingService::replaceSourceSafe($db, [
                'entry_date' => (string) $row['date'],
                'branch_id' => $wh > 0 ? $wh : 1,
                'source_type' => 'discount',
                'source_id' => $discountId,
                'description' => 'Discount ' . (string) $row['discount_no'],
                'created_by' => self::userId(),
            ], [
                ['coa_id' => $discCoa, 'debit' => $amount, 'credit' => 0, 'party_id' => (int) $row['party_id']],
                ['coa_id' => $partyCoa, 'debit' => 0, 'credit' => $amount, 'party_id' => (int) $row['party_id']],
            ]);
        });
    }

    public static function discountDeleted(Database $db, int $discountId): void {
        self::run($db, 'discount', $discountId, static function () use ($db, $discountId): void {
            PostingService::reverseSourceSafe($db, 'discount', $discountId, self::userId(), 'Discount deleted');
        });
    }

    public static function returnSaved(Database $db, int $returnId): void {
        self::run($db, 'sale_return', $returnId, static function () use ($db, $returnId): void {
            $ret = $db->fetchOne(
                'SELECT r.*, p.coa_id AS party_coa_id, p.type AS party_type
                 FROM returns r
                 JOIN parties p ON p.id = r.party_id
                 WHERE r.id = ?',
                [$returnId]
            );
            if (!$ret || (string) ($ret['type'] ?? '') !== 'sale_return') {
                return;
            }
            if (($ret['status'] ?? '') === 'cancelled') {
                PostingService::reverseSourceSafe($db, 'sale_return', $returnId, self::userId(), 'Return cancelled');
                return;
            }
            $built = self::returnLines($db, $ret);
            if ($built['lines'] === []) {
                PostingService::recordError($db, 'sale_return', $returnId, $built['error'] ?? 'Return has no journal lines.');
                return;
            }
            PostingService::replaceSourceSafe($db, [
                'entry_date' => (string) $ret['date'],
                'branch_id' => (int) $ret['warehouse_id'],
                'source_type' => 'sale_return',
                'source_id' => $returnId,
                'description' => 'Sale return ' . (string) $ret['return_no'],
                'created_by' => self::userId(),
            ], $built['lines']);
        });
    }

    public static function returnCancelled(Database $db, int $returnId): void {
        self::run($db, 'sale_return', $returnId, static function () use ($db, $returnId): void {
            PostingService::reverseSourceSafe($db, 'sale_return', $returnId, self::userId(), 'Return cancelled');
        });
    }

    public static function dumpSaved(Database $db, int $dumpId): void {
        self::run($db, 'dump', $dumpId, static function () use ($db, $dumpId): void {
            $dump = $db->fetchOne(
                'SELECT d.*, p.coa_id AS party_coa_id, p.type AS party_type
                 FROM device_dumps d
                 JOIN parties p ON p.id = d.party_id
                 WHERE d.id = ?',
                [$dumpId]
            );
            if (!$dump) {
                return;
            }
            if (($dump['status'] ?? '') !== 'approved') {
                PostingService::reverseSourceSafe($db, 'dump', $dumpId, self::userId(), 'Dump voided');
                return;
            }
            $amount = round((float) $dump['grand_total'], 3);
            $partyCoa = self::partyCoaId($db, (int) $dump['party_id'], $dump);
            $dumpCoa = ChartOfAccounts::idByCode($db, '4310');
            if ($amount <= 0 || $partyCoa <= 0 || $dumpCoa <= 0) {
                PostingService::recordError($db, 'dump', $dumpId, 'Dump credit is missing a chart account.');
                return;
            }
            PostingService::replaceSourceSafe($db, [
                'entry_date' => (string) $dump['date'],
                'branch_id' => (int) $dump['warehouse_id'],
                'source_type' => 'dump',
                'source_id' => $dumpId,
                'description' => 'Dump credit ' . (string) $dump['dump_no'],
                'created_by' => self::userId(),
            ], [
                ['coa_id' => $dumpCoa, 'debit' => $amount, 'credit' => 0, 'party_id' => (int) $dump['party_id']],
                ['coa_id' => $partyCoa, 'debit' => 0, 'credit' => $amount, 'party_id' => (int) $dump['party_id']],
            ]);
        });
    }

    public static function dumpVoided(Database $db, int $dumpId): void {
        self::run($db, 'dump', $dumpId, static function () use ($db, $dumpId): void {
            PostingService::reverseSourceSafe($db, 'dump', $dumpId, self::userId(), 'Dump voided');
        });
    }

    /** @param callable():void $fn */
    private static function run(Database $db, string $sourceType, int $sourceId, callable $fn): void {
        try {
            if (!PostingService::ensureReady($db) || PostingService::mode($db) === 'off') {
                return;
            }
            $fn();
        } catch (Throwable $e) {
            PostingService::recordError($db, $sourceType, $sourceId, $e->getMessage());
        }
    }

    /**
     * @param array<string,mixed> $sale
     * @return array{lines:list<array<string,mixed>>,error?:string}
     */
    private static function saleLines(Database $db, array $sale): array {
        $saleId = (int) $sale['id'];
        $amount = round((float) $sale['grand_total'], 3);
        $partyId = (int) $sale['party_id'];
        $partyCoa = self::partyCoaId($db, $partyId, $sale);
        $kind = strtolower(trim((string) ($sale['customer_kind'] ?? 'wholesale')));
        $salesCoa = ChartOfAccounts::idByCode($db, $kind === 'retail' ? '4200' : '4100');
        $cogsCoa = ChartOfAccounts::idByCode($db, '5100');
        if ($partyCoa <= 0 || $salesCoa <= 0 || $cogsCoa <= 0) {
            return ['lines' => [], 'error' => 'Sale is missing a chart account.'];
        }

        $lines = [];
        if ($amount > 0) {
            $lines[] = ['coa_id' => $partyCoa, 'debit' => $amount, 'credit' => 0, 'party_id' => $partyId];
            $lines[] = ['coa_id' => $salesCoa, 'debit' => 0, 'credit' => $amount, 'party_id' => $partyId];
        }

        $items = $db->fetchAll(
            'SELECT si.item_id, si.quantity, si.cost_price, i.purchase_price, i.category_id, c.coa_id AS category_coa_id
             FROM sale_items si
             JOIN items i ON i.id = si.item_id
             LEFT JOIN categories c ON c.id = i.category_id
             WHERE si.sale_id = ?',
            [$saleId]
        );
        $stockByCoa = [];
        $cogs = 0.0;
        foreach ($items as $item) {
            $unitCost = (float) $item['cost_price'];
            if ($unitCost <= 0) {
                $unitCost = (float) ($item['purchase_price'] ?? 0);
            }
            $lineCost = round((float) $item['quantity'] * $unitCost, 3);
            if ($lineCost <= 0) {
                continue;
            }
            $invCoa = (int) ($item['category_coa_id'] ?? 0);
            if ($invCoa <= 0) {
                $catId = (int) ($item['category_id'] ?? 0);
                if ($catId > 0) {
                    ChartOfAccounts::mapItemCategory($db, $catId);
                    $cat = $db->fetchOne('SELECT coa_id FROM categories WHERE id = ?', [$catId]);
                    $invCoa = (int) ($cat['coa_id'] ?? 0);
                }
            }
            if ($invCoa <= 0) {
                $invCoa = ChartOfAccounts::idByCode($db, '1410');
            }
            $stockByCoa[$invCoa] = round(($stockByCoa[$invCoa] ?? 0) + $lineCost, 3);
            $cogs = round($cogs + $lineCost, 3);
        }
        if ($cogs > 0) {
            $lines[] = ['coa_id' => $cogsCoa, 'debit' => $cogs, 'credit' => 0];
            foreach ($stockByCoa as $coaId => $cost) {
                if ($cost > 0) {
                    $lines[] = ['coa_id' => (int) $coaId, 'debit' => 0, 'credit' => $cost];
                }
            }
        }

        return ['lines' => $lines];
    }

    /**
     * @param array<string,mixed> $ret
     * @return array{lines:list<array<string,mixed>>,error?:string}
     */
    private static function returnLines(Database $db, array $ret): array {
        $returnId = (int) $ret['id'];
        $amount = round((float) $ret['grand_total'], 3);
        $partyId = (int) $ret['party_id'];
        $partyCoa = self::partyCoaId($db, $partyId, $ret);
        $retCoa = ChartOfAccounts::idByCode($db, '4300');
        $cogsCoa = ChartOfAccounts::idByCode($db, '5100');
        if ($partyCoa <= 0 || $retCoa <= 0 || $cogsCoa <= 0) {
            return ['lines' => [], 'error' => 'Return is missing a chart account.'];
        }

        $lines = [];
        if ($amount > 0) {
            $lines[] = ['coa_id' => $retCoa, 'debit' => $amount, 'credit' => 0, 'party_id' => $partyId];
            $lines[] = ['coa_id' => $partyCoa, 'debit' => 0, 'credit' => $amount, 'party_id' => $partyId];
        }

        $saleId = (int) ($ret['ref_id'] ?? 0);
        $items = $db->fetchAll(
            'SELECT ri.item_id, ri.quantity, i.category_id, i.purchase_price, c.coa_id AS category_coa_id
             FROM return_items ri
             JOIN items i ON i.id = ri.item_id
             LEFT JOIN categories c ON c.id = i.category_id
             WHERE ri.return_id = ?',
            [$returnId]
        );
        $stockByCoa = [];
        $cogs = 0.0;
        foreach ($items as $item) {
            $cost = (float) $item['purchase_price'];
            if ($saleId > 0) {
                $sold = $db->fetchOne(
                    'SELECT cost_price FROM sale_items WHERE sale_id = ? AND item_id = ? ORDER BY id DESC LIMIT 1',
                    [$saleId, (int) $item['item_id']]
                );
                if ($sold && (float) $sold['cost_price'] > 0) {
                    $cost = (float) $sold['cost_price'];
                }
            }
            $lineCost = round((float) $item['quantity'] * $cost, 3);
            if ($lineCost <= 0) {
                continue;
            }
            $invCoa = (int) ($item['category_coa_id'] ?? 0);
            if ($invCoa <= 0) {
                $invCoa = ChartOfAccounts::idByCode($db, '1410');
            }
            $stockByCoa[$invCoa] = round(($stockByCoa[$invCoa] ?? 0) + $lineCost, 3);
            $cogs = round($cogs + $lineCost, 3);
        }
        if ($cogs > 0) {
            foreach ($stockByCoa as $coaId => $cost) {
                if ($cost > 0) {
                    $lines[] = ['coa_id' => (int) $coaId, 'debit' => $cost, 'credit' => 0];
                }
            }
            $lines[] = ['coa_id' => $cogsCoa, 'debit' => 0, 'credit' => $cogs];
        }

        return ['lines' => $lines];
    }

    /** @param array<string,mixed> $row */
    private static function partyCoaId(Database $db, int $partyId, array $row): int {
        $coaId = (int) ($row['party_coa_id'] ?? 0);
        if ($coaId > 0) {
            return $coaId;
        }
        if ($partyId > 0) {
            ChartOfAccounts::mapParty($db, $partyId);
            $party = $db->fetchOne('SELECT coa_id FROM parties WHERE id = ?', [$partyId]);
            return (int) ($party['coa_id'] ?? 0);
        }
        return ChartOfAccounts::idByCode($db, '1200');
    }

    /** @param array<string,mixed> $row */
    private static function moneyCoaId(Database $db, int $accountId, array $row): int {
        $coaId = (int) ($row['money_coa_id'] ?? 0);
        if ($coaId > 0) {
            return $coaId;
        }
        if ($accountId > 0) {
            ChartOfAccounts::mapMoneyAccount($db, $accountId);
            $acc = $db->fetchOne('SELECT coa_id FROM accounts WHERE id = ?', [$accountId]);
            return (int) ($acc['coa_id'] ?? 0);
        }
        return ChartOfAccounts::idByCode($db, '1110');
    }

    private static function userId(): ?int {
        if (!class_exists('Auth', false)) {
            return null;
        }
        $id = Auth::id();
        return $id !== null ? (int) $id : null;
    }
}
