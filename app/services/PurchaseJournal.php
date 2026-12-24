<?php

require_once __DIR__ . '/ChartOfAccounts.php';
require_once __DIR__ . '/PostingService.php';

/**
 * Shadow posting for purchases, PO advances, freight, and packing.
 * Never changes cash, party, or stock balances. Failures go to posting_errors.
 */
class PurchaseJournal {

    public static function purchaseSaved(Database $db, int $purchaseId): void {
        self::run($db, 'purchase', $purchaseId, static function () use ($db, $purchaseId): void {
            $purchase = $db->fetchOne(
                'SELECT p.*, pt.coa_id AS party_coa_id, pt.type AS party_type
                 FROM purchases p
                 JOIN parties pt ON pt.id = p.party_id
                 WHERE p.id = ?',
                [$purchaseId]
            );
            if (!$purchase) {
                return;
            }
            if (($purchase['status'] ?? '') === 'cancelled') {
                PostingService::reverseSourceSafe($db, 'purchase', $purchaseId, self::userId(), 'Purchase cancelled');
                return;
            }

            $built = self::purchaseLines($db, $purchase);
            if ($built['lines'] === []) {
                PostingService::recordError($db, 'purchase', $purchaseId, $built['error'] ?? 'Purchase has no journal lines.');
                return;
            }
            PostingService::replaceSourceSafe($db, [
                'entry_date' => (string) $purchase['date'],
                'branch_id' => (int) $purchase['warehouse_id'],
                'source_type' => 'purchase',
                'source_id' => $purchaseId,
                'description' => 'Purchase ' . (string) $purchase['invoice_no'],
                'created_by' => self::userId(),
            ], $built['lines']);
        });
    }

    public static function purchaseCancelled(Database $db, int $purchaseId): void {
        self::run($db, 'purchase', $purchaseId, static function () use ($db, $purchaseId): void {
            PostingService::reverseSourceSafe($db, 'purchase', $purchaseId, self::userId(), 'Purchase cancelled');
            $pays = $db->fetchAll(
                "SELECT id FROM payments WHERE ref_type = 'purchase' AND ref_id = ? AND status = 'cancelled'",
                [$purchaseId]
            );
            foreach ($pays as $pay) {
                PostingService::reverseSourceSafe($db, 'payment', (int) $pay['id'], self::userId(), 'Purchase cancelled');
            }
        });
    }

    public static function purchasePaymentsSaved(Database $db, int $purchaseId): void {
        $pays = $db->fetchAll(
            "SELECT id FROM payments WHERE ref_type = 'purchase' AND ref_id = ? AND status = 'active'",
            [$purchaseId]
        );
        foreach ($pays as $pay) {
            self::paymentSaved($db, (int) $pay['id']);
        }
    }

    public static function poPaymentsSaved(Database $db, int $poId): void {
        $pays = $db->fetchAll(
            "SELECT id FROM payments WHERE ref_type = 'purchase_order' AND ref_id = ?",
            [$poId]
        );
        foreach ($pays as $pay) {
            self::paymentSaved($db, (int) $pay['id']);
        }
    }

    public static function shipmentReceived(Database $db, int $shipmentId): void {
        self::run($db, 'shipment', $shipmentId, static function () use ($db, $shipmentId): void {
            $rows = $db->fetchAll('SELECT purchase_id FROM shipment_purchases WHERE shipment_id = ?', [$shipmentId]);
            foreach ($rows as $row) {
                self::purchaseSaved($db, (int) $row['purchase_id']);
            }
        });
    }

    public static function paymentSaved(Database $db, int $paymentId): void {
        self::run($db, 'payment', $paymentId, static function () use ($db, $paymentId): void {
            $pay = $db->fetchOne(
                'SELECT py.*, p.coa_id AS party_coa_id, p.type AS party_type, a.coa_id AS money_coa_id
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
            $status = strtolower(trim((string) ($pay['status'] ?? 'active')));
            if ($status !== '' && $status !== 'active') {
                PostingService::reverseSourceSafe($db, 'payment', $paymentId, self::userId(), 'Payment cancelled');
                return;
            }
            if ((string) ($pay['payment_type'] ?? '') !== 'out') {
                return;
            }

            $ref = (string) ($pay['ref_type'] ?? '');
            $linkedLeg = self::linkedImportLeg($db, $paymentId);
            $amount = round((float) $pay['amount'], 3);
            $tt = round((float) ($pay['tt_charge_kwd'] ?? 0), 3);
            $moneyCoa = self::moneyCoaId($db, (int) ($pay['account_id'] ?? 0), $pay);
            if ($moneyCoa <= 0) {
                PostingService::recordError($db, 'payment', $paymentId, 'Payment Out is missing a cash chart account.');
                return;
            }

            $debitCoa = 0;
            $label = 'Payment ' . (string) ($pay['payment_no'] ?? $paymentId);
            if ($ref === 'purchase_order' || self::postedAsAdvance($db, $paymentId)) {
                $debitCoa = ChartOfAccounts::idByCode($db, '1500');
                $label = 'PO advance ' . (string) ($pay['payment_no'] ?? $paymentId);
            } elseif ($linkedLeg === 'freight' || in_array($ref, ['shipment_freight_hk', 'shipment_freight_dxb', 'shipment_cost'], true)) {
                $debitCoa = ChartOfAccounts::idByCode($db, '2110');
                $label = 'Freight payment ' . (string) ($pay['payment_no'] ?? $paymentId);
            } elseif ($linkedLeg === 'packing' || $ref === 'shipment_packing_dxb') {
                $debitCoa = ChartOfAccounts::idByCode($db, '2120');
                $label = 'Packing payment ' . (string) ($pay['payment_no'] ?? $paymentId);
            } elseif ($linkedLeg === 'partner' || $ref === 'shipment_partner') {
                $debitCoa = self::partyCoaId($db, (int) ($pay['party_id'] ?? 0), $pay);
                $label = 'Partner payment ' . (string) ($pay['payment_no'] ?? $paymentId);
            } elseif ($ref === 'discount') {
                $debitCoa = ChartOfAccounts::idByCode($db, '2120');
                $label = 'Packing discount ' . (string) ($pay['payment_no'] ?? $paymentId);
            } elseif ($ref === 'purchase' || $ref === '') {
                $debitCoa = self::partyCoaId($db, (int) ($pay['party_id'] ?? 0), $pay);
                $label = 'Supplier payment ' . (string) ($pay['payment_no'] ?? $paymentId);
            } else {
                return;
            }
            if ($debitCoa <= 0 || ($amount <= 0 && $tt <= 0)) {
                PostingService::recordError($db, 'payment', $paymentId, 'Payment Out is missing a chart account.');
                return;
            }

            $lines = [];
            if ($amount > 0) {
                $lines[] = [
                    'coa_id' => $debitCoa,
                    'debit' => $amount,
                    'credit' => 0,
                    'party_id' => (int) ($pay['party_id'] ?? 0),
                    'money_account_id' => (int) ($pay['account_id'] ?? 0),
                ];
                if ($ref === 'discount') {
                    $lines[] = ['coa_id' => ChartOfAccounts::idByCode($db, '6900'), 'debit' => 0, 'credit' => $amount];
                } else {
                    $lines[] = [
                        'coa_id' => $moneyCoa,
                        'debit' => 0,
                        'credit' => $amount,
                        'party_id' => (int) ($pay['party_id'] ?? 0),
                        'money_account_id' => (int) ($pay['account_id'] ?? 0),
                    ];
                }
            }
            if ($tt > 0 && $ref !== 'discount') {
                $feeCoa = ChartOfAccounts::idByCode($db, '6500');
                $lines[] = ['coa_id' => $feeCoa, 'debit' => $tt, 'credit' => 0, 'money_account_id' => (int) ($pay['account_id'] ?? 0)];
                $lines[] = ['coa_id' => $moneyCoa, 'debit' => 0, 'credit' => $tt, 'money_account_id' => (int) ($pay['account_id'] ?? 0)];
            }
            if (count($lines) < 2) {
                return;
            }

            PostingService::replaceSourceSafe($db, [
                'entry_date' => (string) $pay['date'],
                'branch_id' => (int) ($pay['warehouse_id'] ?: 1),
                'source_type' => 'payment',
                'source_id' => $paymentId,
                'description' => $label,
                'created_by' => self::userId(),
            ], $lines);
        });
    }

    public static function paymentDeleted(Database $db, int $paymentId): void {
        self::run($db, 'payment', $paymentId, static function () use ($db, $paymentId): void {
            PostingService::reverseSourceSafe($db, 'payment', $paymentId, self::userId(), 'Payment deleted');
        });
    }

    public static function returnSaved(Database $db, int $returnId): void {
        self::run($db, 'purchase_return', $returnId, static function () use ($db, $returnId): void {
            $ret = $db->fetchOne(
                'SELECT r.*, p.coa_id AS party_coa_id
                 FROM returns r
                 JOIN parties p ON p.id = r.party_id
                 WHERE r.id = ?',
                [$returnId]
            );
            if (!$ret || (string) ($ret['type'] ?? '') !== 'purchase_return') {
                return;
            }
            if (($ret['status'] ?? '') === 'cancelled') {
                PostingService::reverseSourceSafe($db, 'purchase_return', $returnId, self::userId(), 'Purchase return cancelled');
                return;
            }
            $amount = round((float) $ret['grand_total'], 3);
            $partyCoa = self::partyCoaId($db, (int) $ret['party_id'], $ret);
            if ($amount <= 0 || $partyCoa <= 0) {
                return;
            }
            $lines = [
                ['coa_id' => $partyCoa, 'debit' => $amount, 'credit' => 0, 'party_id' => (int) $ret['party_id']],
            ];
            $items = $db->fetchAll(
                'SELECT ri.quantity, ri.unit_price, ri.total, i.category_id, c.coa_id AS category_coa_id
                 FROM return_items ri
                 JOIN items i ON i.id = ri.item_id
                 LEFT JOIN categories c ON c.id = i.category_id
                 WHERE ri.return_id = ?',
                [$returnId]
            );
            $stock = [];
            $stockTotal = 0.0;
            foreach ($items as $item) {
                $line = round((float) ($item['total'] ?? ((float) $item['quantity'] * (float) $item['unit_price'])), 3);
                if ($line <= 0) {
                    continue;
                }
                $coa = (int) ($item['category_coa_id'] ?? 0);
                if ($coa <= 0) {
                    $coa = ChartOfAccounts::idByCode($db, '1410');
                }
                $stock[$coa] = round(($stock[$coa] ?? 0) + $line, 3);
                $stockTotal = round($stockTotal + $line, 3);
            }
            if ($stockTotal <= 0) {
                $stockTotal = $amount;
                $stock[ChartOfAccounts::idByCode($db, '1410')] = $amount;
            }
            foreach ($stock as $coa => $cost) {
                $lines[] = ['coa_id' => (int) $coa, 'debit' => 0, 'credit' => $cost];
            }
            if (abs($stockTotal - $amount) > 0.001) {
                $lines[0]['debit'] = $stockTotal;
            }
            PostingService::replaceSourceSafe($db, [
                'entry_date' => (string) $ret['date'],
                'branch_id' => (int) $ret['warehouse_id'],
                'source_type' => 'purchase_return',
                'source_id' => $returnId,
                'description' => 'Purchase return ' . (string) $ret['return_no'],
                'created_by' => self::userId(),
            ], $lines);
        });
    }

    public static function returnCancelled(Database $db, int $returnId): void {
        self::run($db, 'purchase_return', $returnId, static function () use ($db, $returnId): void {
            PostingService::reverseSourceSafe($db, 'purchase_return', $returnId, self::userId(), 'Purchase return cancelled');
        });
    }

    public static function paymentSavedByNo(Database $db, string $paymentNo): void {
        $row = $db->fetchOne('SELECT id FROM payments WHERE payment_no = ? ORDER BY id DESC LIMIT 1', [$paymentNo]);
        if ($row) {
            self::paymentSaved($db, (int) $row['id']);
        }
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
     * @param array<string,mixed> $purchase
     * @return array{lines:list<array<string,mixed>>,error?:string}
     */
    private static function purchaseLines(Database $db, array $purchase): array {
        $purchaseId = (int) $purchase['id'];
        $partyId = (int) $purchase['party_id'];
        $items = $db->fetchAll(
            'SELECT pi.quantity, pi.total, i.category_id, c.coa_id AS category_coa_id
             FROM purchase_items pi
             JOIN items i ON i.id = pi.item_id
             LEFT JOIN categories c ON c.id = i.category_id
             WHERE pi.purchase_id = ?',
            [$purchaseId]
        );
        $stock = [];
        $inventory = 0.0;
        foreach ($items as $item) {
            $line = round((float) $item['total'], 3);
            if ($line <= 0) {
                continue;
            }
            $coa = (int) ($item['category_coa_id'] ?? 0);
            if ($coa <= 0) {
                $catId = (int) ($item['category_id'] ?? 0);
                if ($catId > 0) {
                    ChartOfAccounts::mapItemCategory($db, $catId);
                    $cat = $db->fetchOne('SELECT coa_id FROM categories WHERE id = ?', [$catId]);
                    $coa = (int) ($cat['coa_id'] ?? 0);
                }
            }
            if ($coa <= 0) {
                $coa = ChartOfAccounts::idByCode($db, '1410');
            }
            $stock[$coa] = round(($stock[$coa] ?? 0) + $line, 3);
            $inventory = round($inventory + $line, 3);
        }
        if ($inventory <= 0) {
            return ['lines' => [], 'error' => 'Purchase inventory amount is zero.'];
        }

        $extras = self::landedExtras($db, $purchaseId);
        if ($extras['freight'] <= 0 && $extras['packing'] <= 0 && $extras['partner'] <= 0) {
            $legacy = round((float) ($purchase['landed_cost'] ?? 0), 3);
            if ($legacy > 0) {
                $extras['freight'] = $legacy;
            }
        }
        $supplierGoods = round($inventory - $extras['freight'] - $extras['packing'] - $extras['partner'], 3);
        if ($supplierGoods < 0) {
            $supplierGoods = 0.0;
        }

        $advance = self::journaledAdvance($db, $purchaseId, $supplierGoods);
        $payable = round($supplierGoods - $advance, 3);
        if ($payable < 0) {
            $payable = 0.0;
        }

        $lines = [];
        foreach ($stock as $coa => $cost) {
            $lines[] = ['coa_id' => (int) $coa, 'debit' => $cost, 'credit' => 0];
        }
        if ($advance > 0) {
            $lines[] = ['coa_id' => ChartOfAccounts::idByCode($db, '1500'), 'debit' => 0, 'credit' => $advance, 'party_id' => $partyId];
        }
        if ($payable > 0) {
            $lines[] = [
                'coa_id' => self::partyCoaId($db, $partyId, $purchase),
                'debit' => 0,
                'credit' => $payable,
                'party_id' => $partyId,
            ];
        }
        if ($extras['freight'] > 0) {
            $lines[] = ['coa_id' => ChartOfAccounts::idByCode($db, '2110'), 'debit' => 0, 'credit' => $extras['freight']];
        }
        if ($extras['packing'] > 0) {
            $lines[] = ['coa_id' => ChartOfAccounts::idByCode($db, '2120'), 'debit' => 0, 'credit' => $extras['packing']];
        }
        if ($extras['partner'] > 0) {
            $partnerCoa = $extras['partner_coa'] > 0 ? $extras['partner_coa'] : ChartOfAccounts::idByCode($db, '2130');
            $lines[] = ['coa_id' => $partnerCoa, 'debit' => 0, 'credit' => $extras['partner'], 'party_id' => $extras['partner_party']];
        }

        $credit = 0.0;
        foreach ($lines as $line) {
            $credit = round($credit + (float) $line['credit'], 3);
        }
        $gap = round($inventory - $credit, 3);
        if (abs($gap) >= 0.001) {
            $lines[] = [
                'coa_id' => self::partyCoaId($db, $partyId, $purchase),
                'debit' => $gap < 0 ? abs($gap) : 0,
                'credit' => $gap > 0 ? $gap : 0,
                'party_id' => $partyId,
            ];
        }

        return ['lines' => $lines];
    }

    /** @return array{freight:float,packing:float,partner:float,partner_coa:int,partner_party:int} */
    private static function landedExtras(Database $db, int $purchaseId): array {
        $out = ['freight' => 0.0, 'packing' => 0.0, 'partner' => 0.0, 'partner_coa' => 0, 'partner_party' => 0];
        $rows = $db->fetchAll(
            'SELECT sic.freight_hk_dxb, sic.packing_dxb, sic.freight_dxb_kwt, sic.partner_profit_per_pc,
                    sic.partner_party_id, pi.quantity
             FROM shipment_item_charges sic
             JOIN purchase_items pi ON pi.id = sic.purchase_item_id
             WHERE pi.purchase_id = ? AND sic.is_applied = 1',
            [$purchaseId]
        );
        foreach ($rows as $row) {
            $qty = max(1, (int) $row['quantity']);
            $out['freight'] = round($out['freight'] + (float) $row['freight_hk_dxb'] + (float) $row['freight_dxb_kwt'], 3);
            $out['packing'] = round($out['packing'] + (float) $row['packing_dxb'], 3);
            $out['partner'] = round($out['partner'] + ((float) $row['partner_profit_per_pc'] * $qty), 3);
            if ((int) ($row['partner_party_id'] ?? 0) > 0) {
                $out['partner_party'] = (int) $row['partner_party_id'];
            }
        }
        if ($out['partner_party'] > 0) {
            $party = ['party_coa_id' => 0];
            $out['partner_coa'] = self::partyCoaId($db, $out['partner_party'], $party);
        }
        return $out;
    }

    private static function journaledAdvance(Database $db, int $purchaseId, float $supplierGoods): float {
        $po = $db->fetchOne(
            "SELECT id FROM purchase_orders WHERE converted_to = ? AND status = 'converted' LIMIT 1",
            [$purchaseId]
        );
        $pays = $db->fetchAll(
            "SELECT id, amount FROM payments
             WHERE status = 'active' AND (
                (ref_type = 'purchase' AND ref_id = ?)
                OR (ref_type = 'purchase_order' AND ref_id = ?)
             )",
            [$purchaseId, (int) ($po['id'] ?? 0)]
        );
        $sum = 0.0;
        foreach ($pays as $pay) {
            if (self::postedAsAdvance($db, (int) $pay['id'])) {
                $sum = round($sum + (float) $pay['amount'], 3);
            }
        }
        return min($sum, $supplierGoods);
    }

    private static function linkedImportLeg(Database $db, int $paymentId): string {
        if ($paymentId <= 0) {
            return '';
        }
        $row = $db->fetchOne(
            'SELECT
                SUM(CASE WHEN freight_hk_payment_id = ? OR freight_dxb_payment_id = ? THEN 1 ELSE 0 END) AS freight_n,
                SUM(CASE WHEN packing_dxb_payment_id = ? THEN 1 ELSE 0 END) AS packing_n,
                SUM(CASE WHEN partner_payment_id = ? THEN 1 ELSE 0 END) AS partner_n
             FROM shipment_item_charges
             WHERE freight_hk_payment_id = ? OR freight_dxb_payment_id = ?
                OR packing_dxb_payment_id = ? OR partner_payment_id = ?',
            [$paymentId, $paymentId, $paymentId, $paymentId, $paymentId, $paymentId, $paymentId, $paymentId]
        );
        if ((int) ($row['freight_n'] ?? 0) > 0) {
            return 'freight';
        }
        if ((int) ($row['packing_n'] ?? 0) > 0) {
            return 'packing';
        }
        if ((int) ($row['partner_n'] ?? 0) > 0) {
            return 'partner';
        }
        return '';
    }

    private static function postedAsAdvance(Database $db, int $paymentId): bool {
        $entry = PostingService::findPostedSource($db, 'payment', $paymentId);
        if (!$entry) {
            return false;
        }
        $coa = ChartOfAccounts::idByCode($db, '1500');
        if ($coa <= 0) {
            return false;
        }
        $line = $db->fetchOne(
            'SELECT id FROM journal_lines WHERE entry_id = ? AND coa_id = ? AND debit > 0 LIMIT 1',
            [(int) $entry['id'], $coa]
        );
        return (bool) $line;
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
        return ChartOfAccounts::idByCode($db, '2100');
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
        return ChartOfAccounts::idByCode($db, '1120');
    }

    private static function userId(): ?int {
        if (!class_exists('Auth', false)) {
            return null;
        }
        $id = Auth::id();
        return $id !== null ? (int) $id : null;
    }
}
