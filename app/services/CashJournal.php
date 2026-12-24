<?php

require_once __DIR__ . '/ChartOfAccounts.php';
require_once __DIR__ . '/PostingService.php';

/**
 * Shadow posting for expenses, cash-card transfers, and balance adjustments.
 * Never changes cash, party, or stock balances. Failures go to posting_errors.
 */
class CashJournal {

    public static function expenseSaved(Database $db, int $expenseId): void {
        self::run($db, 'expense', $expenseId, static function () use ($db, $expenseId): void {
            $exp = $db->fetchOne(
                'SELECT e.*, a.coa_id AS money_coa_id, ec.coa_id AS category_coa_id, ec.name AS category_name
                 FROM expenses e
                 LEFT JOIN accounts a ON a.id = e.account_id
                 LEFT JOIN expense_categories ec ON ec.id = e.category_id
                 WHERE e.id = ?',
                [$expenseId]
            );
            if (!$exp) {
                PostingService::reverseSourceSafe($db, 'expense', $expenseId, self::userId(), 'Expense removed');
                return;
            }
            $amount = round((float) $exp['amount'], 3);
            $expenseCoa = self::expenseCoaId($db, $exp);
            $moneyCoa = self::moneyCoaId($db, (int) ($exp['account_id'] ?? 0), $exp);
            if ($amount <= 0 || $expenseCoa <= 0 || $moneyCoa <= 0) {
                PostingService::recordError($db, 'expense', $expenseId, 'Expense is missing a chart account.');
                return;
            }
            $label = trim((string) ($exp['expense_no'] ?? ''));
            if ($label === '') {
                $label = 'Expense #' . $expenseId;
            }
            PostingService::replaceSourceSafe($db, [
                'entry_date' => (string) $exp['date'],
                'branch_id' => (int) ($exp['warehouse_id'] ?: 1),
                'source_type' => 'expense',
                'source_id' => $expenseId,
                'description' => $label,
                'created_by' => self::userId(),
            ], [
                [
                    'coa_id' => $expenseCoa,
                    'debit' => $amount,
                    'credit' => 0,
                    'money_account_id' => (int) ($exp['account_id'] ?? 0),
                ],
                [
                    'coa_id' => $moneyCoa,
                    'debit' => 0,
                    'credit' => $amount,
                    'money_account_id' => (int) ($exp['account_id'] ?? 0),
                ],
            ]);
        });
    }

    public static function expenseDeleted(Database $db, int $expenseId): void {
        self::run($db, 'expense', $expenseId, static function () use ($db, $expenseId): void {
            PostingService::reverseSourceSafe($db, 'expense', $expenseId, self::userId(), 'Expense deleted');
        });
    }

    public static function transferSaved(Database $db, int $transferId): void {
        self::run($db, 'transfer', $transferId, static function () use ($db, $transferId): void {
            $tr = $db->fetchOne('SELECT * FROM account_transfers WHERE id = ?', [$transferId]);
            if (!$tr) {
                PostingService::reverseSourceSafe($db, 'transfer', $transferId, self::userId(), 'Transfer removed');
                return;
            }
            $amount = round((float) $tr['amount'], 3);
            $fromCoa = self::moneyCoaId($db, (int) $tr['from_account_id'], []);
            $toCoa = self::moneyCoaId($db, (int) $tr['to_account_id'], []);
            if ($amount <= 0 || $fromCoa <= 0 || $toCoa <= 0) {
                PostingService::recordError($db, 'transfer', $transferId, 'Transfer is missing a cash chart account.');
                return;
            }
            PostingService::replaceSourceSafe($db, [
                'entry_date' => (string) $tr['date'],
                'branch_id' => self::branchId(),
                'source_type' => 'transfer',
                'source_id' => $transferId,
                'description' => 'Transfer ' . (string) ($tr['transfer_no'] ?? $transferId),
                'created_by' => self::userId(),
            ], [
                [
                    'coa_id' => $toCoa,
                    'debit' => $amount,
                    'credit' => 0,
                    'money_account_id' => (int) $tr['to_account_id'],
                ],
                [
                    'coa_id' => $fromCoa,
                    'debit' => 0,
                    'credit' => $amount,
                    'money_account_id' => (int) $tr['from_account_id'],
                ],
            ]);
        });
    }

    public static function transferSavedByNo(Database $db, string $transferNo): void {
        $row = $db->fetchOne('SELECT id FROM account_transfers WHERE transfer_no = ? ORDER BY id DESC LIMIT 1', [$transferNo]);
        if ($row) {
            self::transferSaved($db, (int) $row['id']);
        }
    }

    public static function adjustmentSaved(Database $db, int $adjustmentId): void {
        self::run($db, 'adjustment', $adjustmentId, static function () use ($db, $adjustmentId): void {
            $adj = $db->fetchOne('SELECT * FROM account_balance_adjustments WHERE id = ?', [$adjustmentId]);
            if (!$adj) {
                PostingService::reverseSourceSafe($db, 'adjustment', $adjustmentId, self::userId(), 'Adjustment removed');
                return;
            }
            $amount = round((float) $adj['amount'], 3);
            $moneyCoa = self::moneyCoaId($db, (int) $adj['account_id'], []);
            $counterCoa = ChartOfAccounts::idByCode($db, '6800');
            if ($amount <= 0 || $moneyCoa <= 0 || $counterCoa <= 0) {
                PostingService::recordError($db, 'adjustment', $adjustmentId, 'Adjustment is missing a chart account.');
                return;
            }
            $add = ((string) ($adj['direction'] ?? '')) === 'add';
            $reason = trim((string) ($adj['reason'] ?? ''));
            $label = 'Adjust ADJ-' . str_pad((string) $adjustmentId, 6, '0', STR_PAD_LEFT);
            if ($reason !== '') {
                $label .= ' — ' . $reason;
            }
            $lines = $add
                ? [
                    ['coa_id' => $moneyCoa, 'debit' => $amount, 'credit' => 0, 'money_account_id' => (int) $adj['account_id']],
                    ['coa_id' => $counterCoa, 'debit' => 0, 'credit' => $amount, 'money_account_id' => (int) $adj['account_id']],
                ]
                : [
                    ['coa_id' => $counterCoa, 'debit' => $amount, 'credit' => 0, 'money_account_id' => (int) $adj['account_id']],
                    ['coa_id' => $moneyCoa, 'debit' => 0, 'credit' => $amount, 'money_account_id' => (int) $adj['account_id']],
                ];
            PostingService::replaceSourceSafe($db, [
                'entry_date' => (string) ($adj['date'] ?: date('Y-m-d')),
                'branch_id' => self::branchId(),
                'source_type' => 'adjustment',
                'source_id' => $adjustmentId,
                'description' => $label,
                'created_by' => self::userId(),
            ], $lines);
        });
    }

    public static function adjustmentSavedLatest(Database $db, int $accountId): void {
        $row = $db->fetchOne(
            'SELECT id FROM account_balance_adjustments WHERE account_id = ? ORDER BY id DESC LIMIT 1',
            [$accountId]
        );
        if ($row) {
            self::adjustmentSaved($db, (int) $row['id']);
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

    /** @param array<string,mixed> $exp */
    private static function expenseCoaId(Database $db, array $exp): int {
        $coaId = (int) ($exp['category_coa_id'] ?? 0);
        if ($coaId > 0) {
            return $coaId;
        }
        $categoryId = (int) ($exp['category_id'] ?? 0);
        if ($categoryId > 0) {
            ChartOfAccounts::mapExpenseCategory($db, $categoryId);
            $cat = $db->fetchOne('SELECT coa_id FROM expense_categories WHERE id = ?', [$categoryId]);
            $coaId = (int) ($cat['coa_id'] ?? 0);
            if ($coaId > 0) {
                return $coaId;
            }
        }
        return ChartOfAccounts::idByCode($db, '6900');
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

    private static function branchId(): int {
        if (class_exists('Auth', false)) {
            $id = (int) Auth::warehouseId();
            if ($id > 0) {
                return $id;
            }
        }
        return 1;
    }

    private static function userId(): ?int {
        if (!class_exists('Auth', false)) {
            return null;
        }
        $id = Auth::id();
        return $id !== null ? (int) $id : null;
    }
}
