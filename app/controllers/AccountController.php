<?php

require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../services/AccountBalanceService.php';

class AccountController extends BaseController {

    public function index(): void {
        Auth::authorizeAny(['settings', 'payments', 'rpt_account_stmt'], 'view');

        $db       = Database::getInstance();
        require_once __DIR__ . '/../services/AccountLedgerLoader.php';
        AccountLedgerLoader::ensureTable($db);
        AccountLedgerLoader::seedIfEmpty($db);
        AccountLedgerLoader::retireCashCustodyModule($db);
        AccountLedgerLoader::renameKnetWarbaAccount($db);
        self::clearAccountsCache();
        require_once __DIR__ . '/../services/ChartOfAccounts.php';
        $coaReady = ChartOfAccounts::ensureReady($db);
        $coaMoneyChoices = ($coaReady && Auth::isAdmin()) ? ChartOfAccounts::moneyAccountChoices($db) : [];
        $accountCards = self::getAccounts(true);
        $accounts = array_values(array_filter(
            $accountCards,
            static fn(array $row): bool => (int) ($row['is_active'] ?? 1) === 1
        ));

        $transferDefaultFromId = defined('TRANSFER_DEFAULT_FROM_ACCOUNT_ID')
            ? (int) TRANSFER_DEFAULT_FROM_ACCOUNT_ID : 0;
        $transferDefaultToId = defined('TRANSFER_DEFAULT_TO_ACCOUNT_ID')
            ? (int) TRANSFER_DEFAULT_TO_ACCOUNT_ID : 0;
        foreach ($accounts as $accDefaultRow) {
            $accName = trim((string) ($accDefaultRow['name'] ?? ''));
            if ($transferDefaultFromId <= 0 && strcasecmp($accName, 'Main Cash') === 0) {
                $transferDefaultFromId = (int) $accDefaultRow['id'];
            }
            if ($transferDefaultToId <= 0 && strcasecmp($accName, 'NBK Bank Account') === 0) {
                $transferDefaultToId = (int) $accDefaultRow['id'];
            }
        }

        // Transfer history — current month unless a month or date is chosen
        $trfWindow = $this->ledgerWindow('trf_date', 'trf_month');
        $trfDate = $trfWindow['date'];
        $trfMonth = $trfWindow['month'];
        $trfRangeLabel = $trfWindow['label'];
        $transfers = $db->fetchAll(
            "SELECT t.*,
                    fa.name as from_name, fa.type as from_type,
                    ta.name as to_name,   ta.type as to_type,
                    u.name  as created_by_name
             FROM account_transfers t
             JOIN accounts fa ON fa.id = t.from_account_id
             JOIN accounts ta ON ta.id = t.to_account_id
             LEFT JOIN users u ON u.id = t.created_by
             WHERE t.date >= ? AND t.date < ?
             ORDER BY t.date DESC, t.id DESC
             LIMIT 2000",
            [$trfWindow['start'], $trfWindow['end']]
        );

        // Account transaction ledger
        $selectedAccountId = (int)($this->input('account_id', 0, 'get'));
        $selectedAccount   = null;
        $accountTxns       = [];
        $txnWindow         = $this->ledgerWindow('txn_date', 'txn_month');
        $txnDate           = $txnWindow['date'];
        $txnMonth          = $txnWindow['month'];
        $txnRangeLabel     = $txnWindow['label'];
        $txnRangeStart     = $txnWindow['start'];
        $txnRangeEnd       = $txnWindow['end'];

        // One-time token to prevent double-submit transfers
        $_SESSION['account_transfer_nonce'] = bin2hex(random_bytes(16));
        $accountTransferNonce               = $_SESSION['account_transfer_nonce'];

        $editingTransfer = null;
        $editTransferId  = $this->inputInt('edit_transfer', 0, 'get');
        if ($editTransferId > 0) {
            if (!Auth::can('settings', 'edit')) {
                $this->flash('error', 'You do not have permission to edit transfers.');
                $this->redirect('?page=accounts');
            }
            $editingTransfer = $db->fetchOne(
                "SELECT t.*, fa.name as from_name, ta.name as to_name
                 FROM account_transfers t
                 JOIN accounts fa ON fa.id = t.from_account_id
                 JOIN accounts ta ON ta.id = t.to_account_id
                 WHERE t.id = ?",
                [$editTransferId]
            );
            if (!$editingTransfer) {
                $this->flash('error', 'Transfer not found.');
                $this->redirect('?page=accounts');
            }
        }

        $editingAdjustment = null;
        $editTxnType = strtolower(trim($this->input('edit_txn', '', 'get')));
        $editTxnId   = $this->inputInt('txn_id', 0, 'get');
        if ($editTxnType === 'adjustment' && $editTxnId > 0) {
            $adjReturn = $selectedAccountId > 0 ? '&account_id=' . $selectedAccountId : '';
            if (!Auth::isAdmin()) {
                $this->flash('error', 'Admin access required to edit transactions.');
                $this->redirect('?page=accounts' . $adjReturn);
            }
            $editingAdjustment = $db->fetchOne(
                "SELECT aba.*, a.name as account_name
                 FROM account_balance_adjustments aba
                 JOIN accounts a ON a.id = aba.account_id
                 WHERE aba.id = ?",
                [$editTxnId]
            );
            if (!$editingAdjustment) {
                $this->flash('error', 'Adjustment not found.');
                $this->redirect('?page=accounts' . $adjReturn);
            }
        }

        if ($selectedAccountId) {
            $selectedAccount = $db->fetchOne("SELECT * FROM accounts WHERE id = ?", [$selectedAccountId]);
            if ($selectedAccount) {
                AccountBalanceService::ensurePaymentCashColumns($db);
                $txnRange = [$txnRangeStart, $txnRangeEnd];
                // Payments linked to this account (same active/cancelled-ref rules as AccountBalanceService)
                $payLedgerWhere = AccountBalanceService::sqlPaymentLedgerWhere('p');
                $payments = $db->fetchAll(
                    "SELECT 'payment' as txn_type, p.id, p.payment_no as ref_no,
                            p.date,
                            CASE WHEN p.payment_type = 'out' THEN -p.amount ELSE p.amount END as amount,
                            CONCAT(UPPER(p.ref_type), ' / ', UPPER(p.payment_type)) as note,
                            COALESCE(pa.name, '—') as party,
                            po_adv.po_no as invoice_ref,
                            p.ref_type as pay_ref_type,
                            po_adv.status as po_status,
                            COALESCE(p.tt_charge_kwd, 0) as tt_charge
                     FROM payments p
                     LEFT JOIN parties pa ON pa.id = p.party_id
                     LEFT JOIN purchase_orders po_adv
                            ON po_adv.id = p.ref_id AND p.ref_type = 'purchase_order'
                     WHERE p.account_id = ? AND p.date >= ? AND p.date < ? AND {$payLedgerWhere}
                     ORDER BY p.date DESC, p.id DESC
                     LIMIT 2000",
                    array_merge([$selectedAccountId], $txnRange)
                );
                $paymentRows = [];
                foreach ($payments as $payRow) {
                    $fee = round((float) ($payRow['tt_charge'] ?? 0), 3);
                    unset($payRow['tt_charge']);
                    $payRow['line_order'] = '1';
                    $paymentRows[] = $payRow;
                    if ($fee <= 0.0005) {
                        continue;
                    }
                    $chargeRow = $payRow;
                    $chargeRow['txn_type'] = 'bank_charge';
                    $chargeRow['amount'] = -$fee;
                    $chargeRow['note'] = 'TT bank charge';
                    $chargeRow['line_order'] = '0';
                    $paymentRows[] = $chargeRow;
                }
                $payments = $paymentRows;

                // Expenses from this account
                $expenses = $db->fetchAll(
                    "SELECT 'expense' as txn_type, e.id, e.expense_no as ref_no,
                            e.date, -e.amount as amount, e.description as note,
                            COALESCE(ec.name, '—') as party,
                            NULL as invoice_ref,
                            NULL as pay_ref_type
                     FROM expenses e
                     LEFT JOIN expense_categories ec ON ec.id = e.category_id
                     WHERE e.account_id = ? AND e.date >= ? AND e.date < ?
                     ORDER BY e.date DESC, e.id DESC
                     LIMIT 2000",
                    array_merge([$selectedAccountId], $txnRange)
                );

                // Transfers involving this account
                $txnTransfers = $db->fetchAll(
                    "SELECT 'transfer' as txn_type, t.id,
                            t.transfer_no as ref_no, t.date,
                            CASE WHEN t.from_account_id = ? THEN -t.amount ELSE t.amount END as amount,
                            t.notes as note,
                            CASE WHEN t.from_account_id = ? THEN ta.name ELSE fa.name END as party,
                            NULL as invoice_ref,
                            NULL as pay_ref_type
                     FROM account_transfers t
                     JOIN accounts fa ON fa.id = t.from_account_id
                     JOIN accounts ta ON ta.id = t.to_account_id
                     WHERE (t.from_account_id = ? OR t.to_account_id = ?)
                       AND t.date >= ? AND t.date < ?
                     ORDER BY t.date DESC, t.id DESC
                     LIMIT 2000",
                    array_merge([$selectedAccountId, $selectedAccountId, $selectedAccountId, $selectedAccountId], $txnRange)
                );

                // PO payouts with no active payment row (orphan / legacy only — never double-count converted POs)
                $poLedgerWhere = AccountBalanceService::sqlUnlinkedPoLedgerWhere();
                $poPayments = $db->fetchAll(
                    "SELECT 'po_payment' as txn_type, po.id,
                            po.po_no as ref_no, po.date,
                            -po.paid_kwd as amount,
                            CONCAT(po.currency, ' @ ', po.exchange_rate) as note,
                            p.name as party,
                            NULL as invoice_ref,
                            NULL as pay_ref_type
                     FROM purchase_orders po
                     JOIN parties p ON p.id = po.party_id
                     WHERE po.account_id = ? AND po.date >= ? AND po.date < ? AND {$poLedgerWhere}
                     ORDER BY po.date DESC, po.id DESC
                     LIMIT 2000",
                    array_merge([$selectedAccountId], $txnRange)
                );

                $balanceAdjustments = $db->fetchAll(
                    "SELECT 'adjustment' as txn_type, aba.id,
                            CONCAT('ADJ-', LPAD(aba.id, 6, '0')) as ref_no,
                            aba.date,
                            CASE WHEN aba.direction = 'add' THEN aba.amount ELSE -aba.amount END as amount,
                            TRIM(CONCAT(UPPER(aba.direction), CASE WHEN aba.reason IS NOT NULL AND aba.reason != '' THEN CONCAT(' — ', aba.reason) ELSE '' END)) as note,
                            'Manual adjustment' as party,
                            NULL as invoice_ref,
                            NULL as pay_ref_type
                     FROM account_balance_adjustments aba
                     WHERE aba.account_id = ? AND aba.date >= ? AND aba.date < ?
                     ORDER BY aba.date DESC, aba.id DESC
                     LIMIT 2000",
                    array_merge([$selectedAccountId], $txnRange)
                );

                $accountTxns = array_merge($payments, $expenses, $txnTransfers, $poPayments, $balanceAdjustments);
                usort($accountTxns, function ($a, $b) {
                    $date = strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? ''));
                    if ($date !== 0) {
                        return $date;
                    }
                    $id = ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0));
                    if ($id !== 0) {
                        return $id;
                    }
                    return strcmp((string) ($a['line_order'] ?? '1'), (string) ($b['line_order'] ?? '1'));
                });
            }
        }

        $pageTitle = 'Accounts';
        $page      = 'accounts';

        ob_start();
        include __DIR__ . '/../views/settings/accounts.php';
        $content = ob_get_clean();
        include __DIR__ . '/../views/layout.php';
    }

    /**
     * Admin/authorized tool: rebuild accounts.current_balance from ledger tables.
     * Uses accounts.opening_balance as baseline, plus payments, expenses, transfers,
     * account_balance_adjustments, and PO paid_kwd booked on orders without matching payments rows.
     */
    public function balanceAudit(): void {
        Auth::authorize('settings', 'edit');

        $accountId = $this->inputInt('account_id', 0, 'get');
        if ($accountId <= 0) {
            $this->flash('error', 'Select an account first.');
            $this->redirect('?page=accounts');
            return;
        }

        $db     = Database::getInstance();
        $report = AccountBalanceService::buildAuditReport($db, $accountId);
        $acc    = $db->fetchOne("SELECT * FROM accounts WHERE id = ?", [$accountId]);

        $pageTitle = 'Balance audit: ' . ($acc['name'] ?? 'Account');
        $page      = 'accounts';

        ob_start();
        include __DIR__ . '/../views/settings/account_balance_audit.php';
        $content = ob_get_clean();
        include __DIR__ . '/../views/layout.php';
    }

    public function recalcBalance(): void {
        Auth::authorize('settings', 'edit');

        if (!$this->isPost()) {
            $this->redirect('?page=accounts');
            return;
        }

        $accountId = $this->inputInt('account_id');
        if ($accountId <= 0) {
            $this->flash('error', 'Invalid account.');
            $this->redirect('?page=accounts');
            return;
        }

        $db = Database::getInstance();
        $db->beginTransaction();
        try {
            $acc = $db->fetchOne("SELECT * FROM accounts WHERE id = ? FOR UPDATE", [$accountId]);
            if (!$acc) {
                throw new Exception('Account not found.');
            }

            $voided = AccountBalanceService::cleanupLedgerBeforeRecalc($db, $accountId);
            $ledger = AccountBalanceService::computeFromLedger($db, $accountId);
            $newBalance = $ledger['balance'];
            $oldBalance = (float) ($acc['current_balance'] ?? 0);

            $db->execute("UPDATE accounts SET current_balance = ? WHERE id = ?", [$newBalance, $accountId]);
            $db->commit();
            $this->refreshDashboardAccounts();

            $breakdown = sprintf(
                'opening=%s payments=%s out=%s expenses=%s transfers=%s adjustments=%s po_unlinked=%s voided=%d',
                number_format($ledger['opening'], 3),
                number_format($ledger['payments_net'], 3),
                number_format($ledger['payments_out'], 3),
                number_format($ledger['expenses'], 3),
                number_format($ledger['transfers_net'], 3),
                number_format($ledger['adjustments_net'], 3),
                number_format($ledger['po_unlinked_out'], 3),
                count($voided)
            );
            $this->logActivity(
                'recalc_account_balance',
                'accounts',
                $accountId,
                "Recalculated {$acc['name']}: old=" . number_format($oldBalance, 3)
                . " new=" . number_format($newBalance, 3) . " ({$breakdown})"
            );

            $msg = "Recalculated {$acc['name']}. Old: " . APP_CURRENCY . ' ' . number_format($oldBalance, 3)
                . ' → New: ' . APP_CURRENCY . ' ' . number_format($newBalance, 3)
                . ' | opening ' . number_format($ledger['opening'], 3)
                . ', payments net ' . number_format($ledger['payments_net'], 3)
                . ' (out ' . number_format($ledger['payments_out'], 3) . ')'
                . ', PO unlinked -' . number_format($ledger['po_unlinked_out'], 3);
            if (!empty($voided)) {
                $msg .= ' | cleanup: ' . implode('; ', array_slice($voided, 0, 3));
            }
            $this->flash('success', $msg);
        } catch (Exception $e) {
            $db->rollback();
            error_log('recalcBalance failed for account ' . $accountId . ': ' . $e->getMessage());
            $this->flash('error', 'Recalculate failed. Please try again or check server logs.');
        }

        $this->redirect('?page=accounts&account_id=' . $accountId);
    }

    public function store(): void {
        Auth::authorize('settings', 'add');
        if (!$this->isPost()) { $this->redirect('?page=accounts'); }

        $name = trim($this->input('name'));
        if ($name === '') {
            $this->flash('error', 'Account name is required.');
            $this->redirect('?page=accounts');
        }

        $typeAllowed = ['cash', 'bank', 'mobile_wallet', 'other'];
        $typeRaw     = strtolower(trim($this->input('type', 'cash')));
        $type        = in_array($typeRaw, $typeAllowed, true) ? $typeRaw : 'cash';

        $glRaw = trim($this->input('gl_code'));
        $gl    = $glRaw !== ''
            ? (function_exists('mb_substr') ? mb_substr($glRaw, 0, 10, 'UTF-8') : substr($glRaw, 0, 10))
            : null;

        $opening = round($this->inputFloat('opening_balance'), DECIMAL_PLACES);
        $coaId   = $this->inputInt('coa_id');

        $db = Database::getInstance();
        try {
            $newId = $this->insertAccountRow($db, $name, $type, $gl, $opening);
            require_once __DIR__ . '/../services/ChartOfAccounts.php';
            if (ChartOfAccounts::ensureReady($db) && $newId > 0) {
                ChartOfAccounts::mapMoneyAccount($db, $newId, $coaId > 0 ? $coaId : null);
            }
            $this->refreshDashboardAccounts();
            $this->flash('success', 'Account created.');
        } catch (Throwable $e) {
            error_log('[ERP] Account store: ' . $e->getMessage());
            $this->flash('error', 'Could not create account. Please check server logs or database migrations.');
        }
        $this->redirect('?page=accounts');
    }

    /**
     * Insert one account row; tries simpler SQL if optional columns are missing on older DBs.
     */
    private function insertAccountRow(Database $db, string $name, string $type, ?string $gl, float $opening): int {
        $attempts = [
            ['INSERT INTO accounts (name, type, gl_code, opening_balance, current_balance, is_active) VALUES (?,?,?,?,?,1)', [$name, $type, $gl, $opening, $opening]],
            ['INSERT INTO accounts (name, type, gl_code, opening_balance, current_balance) VALUES (?,?,?,?,?)', [$name, $type, $gl, $opening, $opening]],
            ['INSERT INTO accounts (name, type, opening_balance, current_balance, is_active) VALUES (?,?,?,?,1)', [$name, $type, $opening, $opening]],
            ['INSERT INTO accounts (name, type, opening_balance, current_balance) VALUES (?,?,?,?)', [$name, $type, $opening, $opening]],
            ['INSERT INTO accounts (name, type, current_balance, is_active) VALUES (?,?,?,1)', [$name, $type, $opening]],
            ['INSERT INTO accounts (name, type, current_balance) VALUES (?,?,?)', [$name, $type, $opening]],
        ];

        foreach ($attempts as [$sql, $params]) {
            try {
                $newId = (int) $db->insert($sql, $params);
                return $newId > 0 ? $newId : 0;
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1054) {
                    throw $e;
                }
            }
        }

        throw new RuntimeException('accounts table schema mismatch');
    }

    public function transfer(): void {
        Auth::authorize('settings', 'add');
        if (!$this->isPost()) { $this->redirect('?page=accounts'); }

        $db     = Database::getInstance();
        $postedNonce = isset($_POST['account_transfer_nonce']) ? trim((string)$_POST['account_transfer_nonce']) : '';
        $sessNonce   = $_SESSION['account_transfer_nonce'] ?? '';
        if ($sessNonce === '' || !hash_equals($sessNonce, $postedNonce)) {
            $this->flash('warning', 'This transfer was already submitted or expired. Please check transfer history before trying again.');
            $this->redirect('?page=accounts');
        }
        unset($_SESSION['account_transfer_nonce']);

        $fromId = $this->inputInt('from_account_id');
        $toId   = $this->inputInt('to_account_id');
        $amount = $this->inputFloat('amount');
        $date   = $this->input('date') ?: date('Y-m-d');
        $notes  = $this->input('notes');

        if ($fromId === $toId) {
            $this->flash('error', 'Cannot transfer to the same account.');
            $this->redirect('?page=accounts');
        }
        if ($amount <= 0) {
            $this->flash('error', 'Amount must be greater than zero.');
            $this->redirect('?page=accounts');
        }

        $db->beginTransaction();
        try {
            $from = $db->fetchOne("SELECT id, name, current_balance, COALESCE(is_active, 1) AS is_active FROM accounts WHERE id = ? FOR UPDATE", [$fromId]);
            $to   = $db->fetchOne("SELECT id, name, COALESCE(is_active, 1) AS is_active FROM accounts WHERE id = ? FOR UPDATE", [$toId]);

            if (!$from) {
                $db->rollback();
                $this->flash('error', 'Source account not found.');
                $this->redirect('?page=accounts');
            }
            if (!$to) {
                $db->rollback();
                $this->flash('error', 'Destination account not found.');
                $this->redirect('?page=accounts');
            }
            if ((int) ($from['is_active'] ?? 1) !== 1 || (int) ($to['is_active'] ?? 1) !== 1) {
                $db->rollback();
                $off = (int) ($from['is_active'] ?? 1) !== 1 ? (string) $from['name'] : (string) $to['name'];
                $this->flash('error', $off . ' is deactivated.');
                $this->redirect('?page=accounts');
            }
            if ((float) $from['current_balance'] < $amount) {
                $db->rollback();
                $this->flash('error', "Insufficient balance in {$from['name']}. Available: " . number_format($from['current_balance'], DECIMAL_PLACES));
                $this->redirect('?page=accounts');
            }

            // Generate transfer number (locked inside transaction)
            $row = $db->fetchOne(
                "SELECT COALESCE(MAX(CAST(SUBSTRING(transfer_no, 5) AS UNSIGNED)), 0) AS max_no
                 FROM account_transfers
                 WHERE transfer_no LIKE 'TRF-%'
                 FOR UPDATE"
            );
            $num  = (int)($row['max_no'] ?? 0);
            $transferNo = 'TRF-' . str_pad($num + 1, 6, '0', STR_PAD_LEFT);

            // Debit from source, credit to destination
            $db->execute("UPDATE accounts SET current_balance = current_balance - ? WHERE id = ?", [$amount, $fromId]);
            $db->execute("UPDATE accounts SET current_balance = current_balance + ? WHERE id = ?", [$amount, $toId]);

            // Record the transfer
            $db->insert(
                "INSERT INTO account_transfers (transfer_no, from_account_id, to_account_id, amount, date, notes, created_by)
                 VALUES (?,?,?,?,?,?,?)",
                [$transferNo, $fromId, $toId, $amount, $date, $notes, Auth::id()]
            );

            $db->commit();
            require_once __DIR__ . '/../services/CashJournal.php';
            CashJournal::transferSavedByNo($db, $transferNo);
            $this->refreshDashboardAccounts();
            $this->flash('success', "Transfer {$transferNo} done. " . number_format($amount, DECIMAL_PLACES) . " moved from {$from['name']} to {$to['name']}.");
        } catch (Exception $e) {
            $db->rollback();
            $this->flash('error', 'Transfer failed. Please try again.');
        }

        $this->redirect('?page=accounts');
    }

    /**
     * Edit an existing account transfer: reverse the old movement on balances, then apply the new one.
     * transfer_no is preserved.
     */
    public function updateTransfer(): void {
        Auth::authorize('settings', 'edit');
        if (!$this->isPost()) {
            $this->redirect('?page=accounts');
        }

        $id                = $this->inputInt('id');
        $fromId            = $this->inputInt('from_account_id');
        $toId              = $this->inputInt('to_account_id');
        $amount            = $this->inputFloat('amount');
        $date              = $this->input('date') ?: date('Y-m-d');
        $notes             = $this->input('notes');
        $returnAccountId   = $this->inputInt('return_account_id');

        $redirectSuffix = $returnAccountId > 0 ? '&account_id=' . $returnAccountId : '';

        if ($id <= 0 || $fromId === $toId || $amount <= 0) {
            $this->flash('error', 'Invalid transfer details.');
            $this->redirect('?page=accounts' . $redirectSuffix);
        }

        $db = Database::getInstance();
        $db->beginTransaction();
        try {
            $old = $db->fetchOne("SELECT * FROM account_transfers WHERE id = ? FOR UPDATE", [$id]);
            if (!$old) {
                $db->rollback();
                $this->flash('error', 'Transfer not found.');
                $this->redirect('?page=accounts' . $redirectSuffix);
            }

            $accIds = array_values(array_unique(array_filter([
                (int) $old['from_account_id'],
                (int) $old['to_account_id'],
                $fromId,
                $toId,
            ])));
            sort($accIds, SORT_NUMERIC);
            foreach ($accIds as $aid) {
                $db->fetchOne("SELECT id FROM accounts WHERE id = ? FOR UPDATE", [$aid]);
            }

            $oldAmtRounded = round((float) $old['amount'], DECIMAL_PLACES);
            $newAmtRounded = round($amount, DECIMAL_PLACES);
            $sameRoute       = (int) $old['from_account_id'] === $fromId && (int) $old['to_account_id'] === $toId;

            if ($sameRoute && $oldAmtRounded === $newAmtRounded) {
                $db->execute(
                    "UPDATE account_transfers SET date = ?, notes = ? WHERE id = ?",
                    [$date, $notes, $id]
                );
                $db->commit();
                require_once __DIR__ . '/../services/CashJournal.php';
                CashJournal::transferSaved($db, $id);
                $this->refreshDashboardAccounts();
                $this->logActivity(
                    'edit_account_transfer',
                    'account_transfers',
                    $id,
                    "Updated date/notes for {$old['transfer_no']}"
                );
                $this->flash('success', "Transfer {$old['transfer_no']} updated.");
                $this->redirect('?page=accounts' . $redirectSuffix);
            }

            // Reverse original posting
            $db->execute(
                "UPDATE accounts SET current_balance = current_balance + ? WHERE id = ?",
                [$old['amount'], $old['from_account_id']]
            );
            $db->execute(
                "UPDATE accounts SET current_balance = current_balance - ? WHERE id = ?",
                [$old['amount'], $old['to_account_id']]
            );

            $fromAcc = $db->fetchOne("SELECT id, name, current_balance FROM accounts WHERE id = ?", [$fromId]);
            if (!$fromAcc) {
                throw new Exception('Source account not found.');
            }
            if ((float) $fromAcc['current_balance'] < $newAmtRounded) {
                throw new Exception(
                    "Insufficient balance in {$fromAcc['name']}. Available: " .
                    number_format((float) $fromAcc['current_balance'], DECIMAL_PLACES)
                );
            }

            $db->execute("UPDATE accounts SET current_balance = current_balance - ? WHERE id = ?", [$amount, $fromId]);
            $db->execute("UPDATE accounts SET current_balance = current_balance + ? WHERE id = ?", [$amount, $toId]);

            $db->execute(
                "UPDATE account_transfers SET from_account_id = ?, to_account_id = ?, amount = ?, date = ?, notes = ? WHERE id = ?",
                [$fromId, $toId, $amount, $date, $notes, $id]
            );

            $db->commit();
            require_once __DIR__ . '/../services/CashJournal.php';
            CashJournal::transferSaved($db, $id);
            $this->refreshDashboardAccounts();
            $this->logActivity(
                'edit_account_transfer',
                'account_transfers',
                $id,
                "Updated {$old['transfer_no']} (accounts/amount/date)"
            );
            $this->flash('success', "Transfer {$old['transfer_no']} updated.");
        } catch (Exception $e) {
            $db->rollback();
            error_log('updateTransfer failed for transfer ' . $id . ': ' . $e->getMessage());
            $this->flash('error', 'Update failed. Please try again or check server logs.');
        }

        $this->redirect('?page=accounts' . $redirectSuffix);
    }

    /**
     * Admin-only: edit a manual balance adjustment (account, direction, amount, date, reason).
     * Reverses the old posting on current_balance, then applies the new one.
     */
    public function updateAdjustment(): void {
        if (!Auth::isAdmin()) {
            $this->flash('error', 'Admin access required.');
            $this->redirect('?page=accounts');
            return;
        }
        if (!$this->isPost()) {
            $this->redirect('?page=accounts');
            return;
        }

        $id              = $this->inputInt('id');
        $accountId       = $this->inputInt('account_id');
        $amount          = $this->inputFloat('amount');
        $type            = $this->input('adjust_type');
        $reason          = trim($this->input('reason'));
        $adjDateRaw      = trim($this->input('adj_date'));
        $returnAccountId = $this->inputInt('return_account_id');

        $redirectSuffix = $returnAccountId > 0
            ? '&account_id=' . $returnAccountId
            : ($accountId > 0 ? '&account_id=' . $accountId : '');

        if ($id <= 0 || $accountId <= 0 || $amount <= 0 || ($type !== 'add' && $type !== 'subtract')) {
            $this->flash('error', 'Invalid adjustment details.');
            $this->redirect('?page=accounts' . $redirectSuffix);
            return;
        }

        $adjDate    = preg_match('/^\d{4}-\d{2}-\d{2}$/', $adjDateRaw) ? $adjDateRaw : date('Y-m-d');
        $reasonTrim = $reason !== '' ? $reason : null;

        $db = Database::getInstance();
        $db->beginTransaction();
        try {
            $old = $db->fetchOne("SELECT * FROM account_balance_adjustments WHERE id = ? FOR UPDATE", [$id]);
            if (!$old) {
                throw new Exception('Adjustment not found.');
            }

            $accIds = array_values(array_unique(array_filter([
                (int) $old['account_id'],
                $accountId,
            ])));
            sort($accIds, SORT_NUMERIC);
            foreach ($accIds as $aid) {
                $locked = $db->fetchOne("SELECT id FROM accounts WHERE id = ? FOR UPDATE", [$aid]);
                if (!$locked) {
                    throw new Exception('Account not found.');
                }
            }

            $oldAmt = round((float) $old['amount'], DECIMAL_PLACES);
            $newAmt = round($amount, DECIMAL_PLACES);
            $oldDir = (string) $old['direction'];
            $oldAcc = (int) $old['account_id'];
            $same   = $oldAcc === $accountId && $oldDir === $type && $oldAmt === $newAmt;

            if ($same) {
                $db->execute(
                    "UPDATE account_balance_adjustments SET date = ?, reason = ? WHERE id = ?",
                    [$adjDate, $reasonTrim, $id]
                );
                $db->commit();
                $this->refreshDashboardAccounts();
                $this->logActivity(
                    'edit_account_adjustment',
                    'account_balance_adjustments',
                    $id,
                    "Updated date/reason for ADJ-" . str_pad((string) $id, 6, '0', STR_PAD_LEFT)
                );
                $this->flash('success', 'Adjustment updated.');
                $this->redirect('?page=accounts' . $redirectSuffix);
                return;
            }

            if ($oldDir === 'add') {
                $db->execute("UPDATE accounts SET current_balance = current_balance - ? WHERE id = ?", [$oldAmt, $oldAcc]);
            } else {
                $db->execute("UPDATE accounts SET current_balance = current_balance + ? WHERE id = ?", [$oldAmt, $oldAcc]);
            }

            $acc = $db->fetchOne("SELECT id, name, current_balance FROM accounts WHERE id = ?", [$accountId]);
            if (!$acc) {
                throw new Exception('Account not found.');
            }
            if ($type === 'subtract' && (float) $acc['current_balance'] < $newAmt) {
                throw new Exception(
                    "Insufficient balance in {$acc['name']}. Available: " .
                    number_format((float) $acc['current_balance'], DECIMAL_PLACES)
                );
            }

            if ($type === 'add') {
                $db->execute("UPDATE accounts SET current_balance = current_balance + ? WHERE id = ?", [$newAmt, $accountId]);
            } else {
                $db->execute("UPDATE accounts SET current_balance = current_balance - ? WHERE id = ?", [$newAmt, $accountId]);
            }

            $db->execute(
                "UPDATE account_balance_adjustments SET account_id = ?, direction = ?, amount = ?, reason = ?, date = ? WHERE id = ?",
                [$accountId, $type, $newAmt, $reasonTrim, $adjDate, $id]
            );

            $db->commit();
            require_once __DIR__ . '/../services/CashJournal.php';
            CashJournal::adjustmentSaved($db, $id);
            $this->refreshDashboardAccounts();
            $this->logActivity(
                'edit_account_adjustment',
                'account_balance_adjustments',
                $id,
                "Updated ADJ-" . str_pad((string) $id, 6, '0', STR_PAD_LEFT)
                . " ({$oldDir} {$oldAmt} → {$type} {$newAmt})"
            );
            $this->flash('success', 'Adjustment updated.');
        } catch (Exception $e) {
            $db->rollback();
            $msg = $e->getMessage();
            error_log('updateAdjustment failed for id ' . $id . ': ' . $msg);
            $known = ($msg === 'Adjustment not found.' || $msg === 'Account not found.' || str_starts_with($msg, 'Insufficient'));
            $this->flash('error', $known ? $msg : 'Update failed. Please try again or check server logs.');
        }

        $this->redirect('?page=accounts' . $redirectSuffix);
    }

    public function adjust(): void {
        Auth::authorize('settings', 'edit');
        if (!$this->isPost()) { $this->redirect('?page=accounts'); return; }

        $db        = Database::getInstance();
        $accountId = $this->inputInt('account_id');
        $amount    = $this->inputFloat('amount');
        $type      = $this->input('adjust_type'); // 'add' or 'subtract'
        $reason    = $this->input('reason');

        if ($amount <= 0) {
            $this->flash('error', 'Amount must be greater than zero.');
            $this->redirect('?page=accounts');
            return;
        }

        $account = $db->fetchOne("SELECT * FROM accounts WHERE id = ?", [$accountId]);
        if (!$account) {
            $this->flash('error', 'Account not found.');
            $this->redirect('?page=accounts');
            return;
        }
        if ((int) ($account['is_active'] ?? 1) !== 1) {
            $this->flash('error', $account['name'] . ' is deactivated.');
            $this->redirect('?page=accounts');
            return;
        }

        if ($type !== 'add' && $type !== 'subtract') {
            $this->flash('error', 'Invalid adjustment type.');
            $this->redirect('?page=accounts');
            return;
        }

        $adjDateRaw = trim((string)$this->input('adj_date'));
        $adjDate    = preg_match('/^\d{4}-\d{2}-\d{2}$/', $adjDateRaw) ? $adjDateRaw : date('Y-m-d');
        $reasonTrim = trim($reason) !== '' ? trim($reason) : null;

        $db->beginTransaction();
        try {
            $locked = $db->fetchOne("SELECT id, name, current_balance FROM accounts WHERE id = ? FOR UPDATE", [$accountId]);
            if (!$locked) {
                $db->rollback();
                $this->flash('error', 'Account not found.');
                $this->redirect('?page=accounts');
                return;
            }
            if ($type === 'subtract' && (float) $locked['current_balance'] < $amount) {
                $db->rollback();
                $this->flash('error', "Insufficient balance. Available: " . APP_CURRENCY . " " . number_format($locked['current_balance'], DECIMAL_PLACES));
                $this->redirect('?page=accounts');
                return;
            }

            if ($type === 'add') {
                $db->execute("UPDATE accounts SET current_balance = current_balance + ? WHERE id = ?", [$amount, $accountId]);
            } else {
                $db->execute("UPDATE accounts SET current_balance = current_balance - ? WHERE id = ?", [$amount, $accountId]);
            }

            $db->insert(
                "INSERT INTO account_balance_adjustments (account_id, direction, amount, reason, date, created_by)
                 VALUES (?,?,?,?,?,?)",
                [$accountId, $type, round($amount, DECIMAL_PLACES), $reasonTrim, $adjDate, Auth::id() ?: null]
            );

            $this->logActivity('adjust_account', 'accounts', $accountId,
                ($type === 'add' ? '+' : '-') . number_format($amount, DECIMAL_PLACES) . " on {$locked['name']}" . ($reasonTrim ? " — {$reasonTrim}" : ''));

            $db->commit();
            require_once __DIR__ . '/../services/CashJournal.php';
            CashJournal::adjustmentSavedLatest($db, $accountId);
            $this->refreshDashboardAccounts();
        } catch (Exception $e) {
            $db->rollback();
            $this->flash('error', 'Adjustment failed.');
            $this->redirect('?page=accounts');
            return;
        }

        $newBal = $db->fetchOne("SELECT current_balance FROM accounts WHERE id = ?", [$accountId]);
        $this->flash('success',
            "Balance adjusted: {$account['name']} " .
            ($type === 'add' ? '+' : '-') . " " . APP_CURRENCY . " " . number_format($amount, DECIMAL_PLACES) .
            ". New balance: " . APP_CURRENCY . " " . number_format($newBal['current_balance'], DECIMAL_PLACES)
        );
        $this->redirect('?page=accounts');
    }

    public function deactivate(): void {
        Auth::authorize('settings', 'edit');
        if (!$this->isPost()) {
            $this->flash('error', 'Invalid request method.');
            $this->redirect('?page=accounts');
            return;
        }

        $id = $this->inputInt('id');
        $db = Database::getInstance();
        $db->beginTransaction();
        try {
            $account = $db->fetchOne('SELECT * FROM accounts WHERE id = ? FOR UPDATE', [$id]);
            if (!$account) {
                $db->rollback();
                $this->flash('error', 'Account not found.');
                $this->redirect('?page=accounts');
                return;
            }
            if (!$this->isPausableAccount($account)) {
                $db->rollback();
                $this->flash('error', 'This account cannot be paused.');
                $this->redirect('?page=accounts');
                return;
            }
            if ((int) ($account['is_active'] ?? 1) !== 1) {
                $db->rollback();
                $this->flash('error', 'This account is already paused.');
                $this->redirect('?page=accounts');
                return;
            }

            $ledger = AccountBalanceService::computeFromLedger($db, $id);
            $ledgerBal = (float) ($ledger['balance'] ?? 0);
            $cacheBal = (float) ($account['current_balance'] ?? 0);
            if (abs($ledgerBal) > 0.0005 || abs($cacheBal) > 0.0005) {
                $db->rollback();
                $shown = abs($ledgerBal) > 0.0005 ? $ledgerBal : $cacheBal;
                $this->flash(
                    'error',
                    'Cannot deactivate "' . $account['name'] . '" — balance is '
                    . APP_CURRENCY . ' ' . number_format($shown, DECIMAL_PLACES) . '.'
                );
                $this->redirect('?page=accounts');
                return;
            }

            $db->execute('UPDATE accounts SET is_active = 0 WHERE id = ?', [$id]);
            $db->commit();
        } catch (Exception $e) {
            $db->rollback();
            error_log('Account deactivate failed for account ' . $id . ': ' . $e->getMessage());
            $this->flash('error', 'Could not pause that account.');
            $this->redirect('?page=accounts');
            return;
        }

        $this->refreshDashboardAccounts();
        $this->flash('success', '"' . $account['name'] . '" is paused. It is hidden from reports and the daily email.');
        $this->redirect('?page=accounts');
    }

    public function activate(): void {
        Auth::authorize('settings', 'edit');
        if (!$this->isPost()) {
            $this->flash('error', 'Invalid request method.');
            $this->redirect('?page=accounts');
            return;
        }

        $id = $this->inputInt('id');
        $db = Database::getInstance();
        $account = $db->fetchOne('SELECT * FROM accounts WHERE id = ?', [$id]);
        if (!$account || !$this->isPausableAccount($account)) {
            $this->flash('error', 'Account not found.');
            $this->redirect('?page=accounts');
            return;
        }
        if ((int) ($account['is_active'] ?? 1) === 1) {
            $this->flash('error', 'This account is already on.');
            $this->redirect('?page=accounts');
            return;
        }

        $db->execute('UPDATE accounts SET is_active = 1 WHERE id = ?', [$id]);
        $this->refreshDashboardAccounts();
        $this->flash('success', '"' . $account['name'] . '" is on again.');
        $this->redirect('?page=accounts');
    }

    /** @param array<string,mixed> $account */
    /**
     * Current month, unless a valid day or month was requested.
     * A day wins over the month.
     *
     * @return array{date:string,month:string,start:string,end:string,label:string}
     */
    private function ledgerWindow(string $dateKey, string $monthKey): array {
        $pickedDate = trim((string) $this->input($dateKey, '', 'get'));
        $pickedMonth = trim((string) $this->input($monthKey, '', 'get'));
        $dateOk = preg_match('/^\d{4}-\d{2}-\d{2}$/', $pickedDate) === 1
            && strtotime($pickedDate) !== false
            && date('Y-m-d', strtotime($pickedDate)) === $pickedDate;
        $monthOk = preg_match('/^\d{4}-\d{2}$/', $pickedMonth) === 1
            && strtotime($pickedMonth . '-01') !== false
            && date('Y-m', strtotime($pickedMonth . '-01')) === $pickedMonth;
        if ($dateOk) {
            $start = $pickedDate;
            return [
                'date'  => $pickedDate,
                'month' => substr($pickedDate, 0, 7),
                'start' => $start,
                'end'   => date('Y-m-d', strtotime($start . ' +1 day')),
                'label' => date('d M Y', strtotime($start)),
            ];
        }
        $month = $monthOk ? $pickedMonth : date('Y-m');
        $start = $month . '-01';
        return [
            'date'  => '',
            'month' => $month,
            'start' => $start,
            'end'   => date('Y-m-d', strtotime($start . ' +1 month')),
            'label' => date('F Y', strtotime($start)),
        ];
    }

    private function isPausableAccount(array $account): bool {
        $type = strtolower(trim((string) ($account['type'] ?? '')));
        $name = strtolower(trim((string) ($account['name'] ?? '')));
        if ($type === 'bank' || $name === 'wamd cbk' || str_contains($name, 'bank')) {
            return true;
        }
        $compact = preg_replace('/\s+/', '', $name) ?? '';
        return $compact === 'silver(forlater)' || $compact === 'homebag';
    }

    public function delete(): void {
        Auth::authorize('settings', 'delete');

        // AUDIT FIX S5: Require POST for destructive action
        if (!$this->isPost()) {
            $this->flash('error', 'Invalid request method.');
            $this->redirect('?page=accounts');
            return;
        }

        $id = $this->inputInt('id');
        $db = Database::getInstance();

        // Transaction + row lock so a payment/expense inserted between the
        // dependency checks and the DELETE cannot create an orphaned reference.
        $db->beginTransaction();
        try {
            $account = $db->fetchOne("SELECT * FROM accounts WHERE id = ? FOR UPDATE", [$id]);
            if (!$account) {
                $db->rollback();
                $this->flash('error', 'Account not found.');
                $this->redirect('?page=accounts');
                return;
            }

            // Check for linked transactions
            $payments = (int)($db->fetchOne(
                "SELECT COUNT(*) as c FROM payments WHERE account_id = ?", [$id]
            )['c'] ?? 0);

            $expenses = (int)($db->fetchOne(
                "SELECT COUNT(*) as c FROM expenses WHERE account_id = ?", [$id]
            )['c'] ?? 0);

            $transfersFrom = (int)($db->fetchOne(
                "SELECT COUNT(*) as c FROM account_transfers WHERE from_account_id = ?", [$id]
            )['c'] ?? 0);

            $transfersTo = (int)($db->fetchOne(
                "SELECT COUNT(*) as c FROM account_transfers WHERE to_account_id = ?", [$id]
            )['c'] ?? 0);

            $adjustments = (int)($db->fetchOne(
                "SELECT COUNT(*) as c FROM account_balance_adjustments WHERE account_id = ?", [$id]
            )['c'] ?? 0);

            $purchaseOrders = (int)($db->fetchOne(
                "SELECT COUNT(*) as c FROM purchase_orders WHERE account_id = ?", [$id]
            )['c'] ?? 0);

            $total = $payments + $expenses + $transfersFrom + $transfersTo + $adjustments;

            if ($total > 0 || $purchaseOrders > 0) {
                $db->rollback();
                $details = [];
                if ($payments)     $details[] = "{$payments} payment(s)";
                if ($expenses)     $details[] = "{$expenses} expense(s)";
                if ($transfersFrom + $transfersTo > 0) $details[] = ($transfersFrom + $transfersTo) . " transfer(s)";
                if ($adjustments)  $details[] = "{$adjustments} balance adjustment(s)";
                if ($purchaseOrders) $details[] = "{$purchaseOrders} purchase order(s) linked to this account";
                $this->flash('error', "Cannot delete \"{$account['name']}\" — it has " . implode(', ', $details) . " linked to it.");
                $this->redirect('?page=accounts');
                return;
            }

            $db->execute("DELETE FROM accounts WHERE id = ?", [$id]);
            $db->commit();
        } catch (Exception $e) {
            $db->rollback();
            error_log('Account delete failed for account ' . $id . ': ' . $e->getMessage());
            $this->flash('error', 'Delete failed. Please try again or check server logs.');
            $this->redirect('?page=accounts');
            return;
        }

        $this->refreshDashboardAccounts();
        $this->flash('success', "Account \"{$account['name']}\" deleted.");
        $this->redirect('?page=accounts');
    }

    /** Drop the dashboard Accounts card snapshot after a ledger change on this screen. */
    private function refreshDashboardAccounts(): void {
        self::clearAccountsCache();
        self::clearDashboardCache((int) Auth::warehouseId());
    }
}
