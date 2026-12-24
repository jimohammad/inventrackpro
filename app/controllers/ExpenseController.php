<?php

require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../models/Expense.php';

class ExpenseController extends BaseController {
    private const RECEIPT_MAX_BYTES = 5242880; // 5 MB
    private const RECEIPT_MIME = [
        'application/pdf' => 'pdf',
        'image/jpeg'      => 'jpg',
        'image/jpg'       => 'jpg',
        'image/pjpeg'     => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
    ];

    private Expense $expenseModel;
    private bool $attachmentsReady = false;

    public function __construct() {
        parent::__construct();
        $this->expenseModel = new Expense();
        $this->attachmentsReady = Expense::ensureAttachmentColumns(Database::getInstance());
    }

    public function index(): void {
        Auth::authorize('expenses', 'view');

        $search     = $this->inputSearch('search', '', 'get');
        $categoryId = $this->inputInt('category_id', 0, 'get');
        $hasEntity  = ($search !== '') || ($categoryId > 0);

        $dateRange = ListPage::resolveDateFiltersFromGet();
        if ($hasEntity && !empty($dateRange['dates_defaulted'])) {
            $dateRange = [
                'from_date'       => '',
                'to_date'         => '',
                'all_dates'       => true,
                'dates_defaulted' => false,
            ];
        }

        $filters = [
            'search'      => $search,
            'category_id' => $categoryId,
            'from_date'   => $dateRange['from_date'],
            'to_date'     => $dateRange['to_date'],
            'all_dates'   => $dateRange['all_dates'],
        ];

        $listPage  = $this->expenseModel->getIndexPage($filters, Expense::INDEX_LIST_LIMIT);
        $expenses  = $listPage['items'];
        $categories = $this->expenseModel->getCategories();

        $thisMonthStart = date('Y-m-01');
        $thisMonthEnd   = date('Y-m-d');
        $lastMonthStart  = date('Y-m-01', strtotime('first day of last month'));
        $lastMonthEnd    = date('Y-m-t', strtotime('last month'));
        $monthTotals      = $this->expenseModel->sumThisAndLastMonth(
            $thisMonthStart, $thisMonthEnd, $lastMonthStart, $lastMonthEnd
        );
        $expenseThisMonth = $monthTotals['this_month'];
        $expenseLastMonth = $monthTotals['last_month'];
        $accounts   = self::getAccounts();
        $pageTitle  = 'Expenses';
        $page       = 'expenses';
        $skipListAssets = true;

        // One-time token to prevent double-submit bulk expense save
        $_SESSION['expense_form_nonce'] = bin2hex(random_bytes(16));
        $expenseFormNonce               = $_SESSION['expense_form_nonce'];

        ob_start();
        include __DIR__ . '/../views/expenses/index.php';
        $content = ob_get_clean();
        include __DIR__ . '/../views/layout.php';
    }

    public function store(): void {
        Auth::authorize('expenses', 'add');
        if (!$this->isPost()) { $this->redirect('?page=expenses'); }

        if ($this->postBodyDropped()) {
            $this->flash('error', 'The receipt is too large. Use a PDF or photo under 5 MB.');
            $this->redirect('?page=expenses&new=1');
            return;
        }

        $postedNonce = isset($_POST['expense_form_nonce']) ? trim((string)$_POST['expense_form_nonce']) : '';
        $sessNonce   = $_SESSION['expense_form_nonce'] ?? '';
        if ($sessNonce === '' || !hash_equals($sessNonce, $postedNonce)) {
            $this->flash('warning', 'This expense form was already submitted or expired. Please check Expenses list before trying again.');
            $this->redirect('?page=expenses');
        }
        unset($_SESSION['expense_form_nonce']);

        $when      = $this->resolveExpenseDateTime($this->input('date'), $this->input('time'));
        $date      = $when['date'];
        $createdAt = $when['created_at'];
        $accountId = $this->inputInt('account_id');
        $expenseAccount = Database::getInstance()->fetchOne(
            'SELECT name, COALESCE(is_active, 1) AS is_active FROM accounts WHERE id = ?',
            [$accountId]
        );
        if ($accountId > 0 && !$expenseAccount) {
            $this->flash('error', 'Account not found.');
            $this->redirect('?page=expenses&new=1');
            return;
        }
        if ($accountId > 0 && (int) ($expenseAccount['is_active'] ?? 1) !== 1) {
            $this->flash('error', trim((string) ($expenseAccount['name'] ?? 'That account')) . ' is deactivated.');
            $this->redirect('?page=expenses&new=1');
            return;
        }
        $rows      = $_POST['rows'] ?? [];

        if (empty($rows) || !$accountId) {
            $this->flash('error', 'Please add at least one expense row.');
            $this->redirect('?page=expenses&new=1');
        }

        $pending = [];
        $staged  = [];
        $fileError = null;
        foreach ($rows as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $amount = (float) ($row['amount'] ?? 0);
            $upload = $this->expenseUploadFromRequest($key);
            if ($amount <= 0) {
                if ($upload !== null) {
                    $fileError = 'Enter an amount on every row that has a file.';
                    break;
                }
                continue;
            }

            $stored = null;
            if ($upload !== null) {
                if (!$this->attachmentsReady) {
                    $fileError = 'Could not save the receipt. Try again in a moment.';
                    break;
                }
                [$stored, $err] = $this->storeExpenseUpload($upload);
                if ($err !== null) {
                    $fileError = $err;
                    break;
                }
                $staged[] = (string) $stored['path'];
            }

            $item = [
                'category_id' => (int) ($row['category_id'] ?? 0) ?: null,
                'account_id'  => $accountId,
                'amount'      => $amount,
                'date'        => $date,
                'created_at'  => $createdAt,
                'description' => trim((string) ($row['description'] ?? '')),
            ];
            if ($this->attachmentsReady) {
                $item['attachment_path'] = $stored['path'] ?? null;
                $item['attachment_name'] = $stored['name'] ?? null;
            }
            $pending[] = $item;
        }

        if ($fileError !== null) {
            foreach ($staged as $path) {
                Expense::deleteStoredFile($path);
            }
            $this->flash('error', $fileError);
            $this->redirect('?page=expenses&new=1');
            return;
        }

        if ($pending === []) {
            $this->flash('error', 'No expenses saved. Check amounts.');
            $this->redirect('?page=expenses');
            return;
        }

        // Single transaction for the whole batch: either every row (and its account
        // deduction) is saved, or none are. Previously each row committed on its own,
        // so a mid-batch failure left partial deductions applied.
        $db       = Database::getInstance();
        $saved    = 0;
        $savedIds = [];
        try {
            $db->beginTransaction();
            foreach ($pending as $item) {
                $id = $this->expenseModel->createInTransaction($item);
                if (!$id) {
                    throw new \RuntimeException('Expense insert returned no id');
                }
                $savedIds[] = (int) $id;
                $saved++;
            }
            $db->commit();
        } catch (\Exception $e) {
            $db->rollbackQuiet();
            foreach ($staged as $path) {
                Expense::deleteStoredFile($path);
            }
            error_log('Expense batch store failed: ' . $e->getMessage());
            $fail = $e->getMessage();
            $this->flash(
                'error',
                str_starts_with($fail, 'Not enough money')
                    ? $fail
                    : 'Save failed — no expenses were recorded. Please try again.'
            );
            $this->redirect('?page=expenses');
            return;
        }

        require_once __DIR__ . '/../services/CashJournal.php';
        foreach ($savedIds as $sid) {
            CashJournal::expenseSaved($db, (int) $sid);
            $this->logActivity('create_expense', 'expenses', $sid);
        }

        if ($saved > 0) {
            self::clearDashboardCache(Auth::warehouseId());
            $this->flash('success', "{$saved} expense(s) recorded successfully.");
        } else {
            $this->flash('error', 'No expenses saved. Check amounts.');
        }
        $this->redirect('?page=expenses');
    }

    public function delete(): void {
        Auth::authorize('expenses', 'delete');

        if (!$this->isPost()) {
            $this->flash('error', 'Invalid request method.');
            $this->redirect('?page=expenses');
            return;
        }

        $id = $this->inputInt('id');
        $result = $this->expenseModel->delete($id);
        if (!$result) {
            $this->flash('warning', 'Expense not found or already deleted.');
        } else {
            require_once __DIR__ . '/../services/CashJournal.php';
            CashJournal::expenseDeleted(Database::getInstance(), $id);
            $this->logActivity('delete_expense', 'expenses', $id);
            self::clearDashboardCache(Auth::warehouseId());
            $this->flash('success', 'Expense deleted.');
        }
        $this->redirect('?page=expenses');
    }

    /** Authenticated view of a stored expense receipt. */
    public function file(): void {
        Auth::authorize('expenses', 'view');

        $id = $this->inputInt('id', 0, 'get');
        if (!$this->attachmentsReady) {
            $this->flash('error', 'Receipt storage is not available.');
            $this->redirect('?page=expenses');
            return;
        }

        $row = Database::getInstance()->fetchOne(
            "SELECT id, attachment_path, attachment_name
             FROM expenses
             WHERE id = ? AND warehouse_id = ?",
            [$id, Auth::warehouseId()]
        );
        if (!$row) {
            $this->flash('error', 'No file on this expense.');
            $this->redirect('?page=expenses');
            return;
        }
        $rel = str_replace(['\\', '..'], ['/', ''], (string) ($row['attachment_path'] ?? ''));
        if ($rel === '' || !str_starts_with($rel, 'expenses/')) {
            $this->flash('error', 'No file on this expense.');
            $this->redirect('?page=expenses');
            return;
        }

        $abs      = rtrim(UPLOAD_PATH, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        $realBase = realpath(rtrim(UPLOAD_PATH, '/\\') . DIRECTORY_SEPARATOR . 'expenses');
        $realFile = realpath($abs);
        if ($realBase === false || $realFile === false || !is_file($realFile)
            || !str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)) {
            $this->flash('error', 'File is missing.');
            $this->redirect('?page=expenses');
            return;
        }

        $mime = $this->detectUploadedMime($realFile) ?? '';
        if (!isset(self::RECEIPT_MIME[$mime])) {
            $this->flash('error', 'File is missing.');
            $this->redirect('?page=expenses');
            return;
        }

        $downloadName = trim((string) ($row['attachment_name'] ?? ''));
        if ($downloadName === '') {
            $downloadName = basename($realFile);
        }
        $ascii = preg_replace('/[^a-zA-Z0-9._-]/', '_', $downloadName);
        if (!is_string($ascii) || $ascii === '' || $ascii === '_') {
            $ascii = 'receipt.' . self::RECEIPT_MIME[$mime];
        }

        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string) filesize($realFile));
        header('Content-Disposition: inline; filename="' . $ascii . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($realFile);
        exit;
    }

    public function edit(): void {
        if (!Auth::isAdmin()) { $this->flash('error', 'Admin only.'); $this->redirect('?page=expenses'); return; }

        $id = $this->inputInt('id', 0, 'get');
        $db = Database::getInstance();

        $expense = $db->fetchOne(
            "SELECT e.*, ec.name as category_name, a.name as account_name
             FROM expenses e
             LEFT JOIN expense_categories ec ON ec.id = e.category_id
             LEFT JOIN accounts a ON a.id = e.account_id
             WHERE e.id = ? AND e.warehouse_id = ?", [$id, Auth::warehouseId()]
        );
        if (!$expense) { $this->flash('error', 'Expense not found.'); $this->redirect('?page=expenses'); return; }

        $categories = $this->expenseModel->getCategories();
        $accounts   = self::getAccounts();
        $returnAccountId = $this->inputInt('return_account_id', 0, 'get');
        $accountsReturnUrl = $returnAccountId > 0 ? '?page=accounts&account_id=' . $returnAccountId : '';
        $pageTitle  = 'Edit Expense: ' . $expense['expense_no'];
        $page       = 'expenses';

        ob_start();
        include __DIR__ . '/../views/expenses/edit.php';
        $content = ob_get_clean();
        include __DIR__ . '/../views/layout.php';
    }

    public function update(): void {
        if (!Auth::isAdmin()) { $this->flash('error', 'Admin only.'); $this->redirect('?page=expenses'); return; }
        if (!$this->isPost()) { $this->redirect('?page=expenses'); return; }

        $id = $this->inputInt('id');
        $returnAccountId = $this->inputInt('return_account_id') ?: $this->inputInt('return_account_id', 0, 'get');
        $editReturnQs = $returnAccountId > 0 ? '&return_account_id=' . $returnAccountId : '';
        $db = Database::getInstance();

        if ($this->postBodyDropped()) {
            $this->flash('error', 'The receipt is too large. Use a PDF or photo under 5 MB.');
            $this->redirect('?page=expenses&action=edit&id=' . $id . $editReturnQs);
            return;
        }

        $newFile = null;
        $upload = $this->singleUpload('attachment');
        if ($upload !== null) {
            if (!$this->attachmentsReady) {
                $this->flash('error', 'Could not save the receipt. Try again in a moment.');
                $this->redirect('?page=expenses&action=edit&id=' . $id . $editReturnQs);
                return;
            }
            [$newFile, $fileError] = $this->storeExpenseUpload($upload);
            if ($fileError !== null) {
                $this->flash('error', $fileError);
                $this->redirect('?page=expenses&action=edit&id=' . $id . $editReturnQs);
                return;
            }
        }
        $removeFile = $newFile === null && !empty($_POST['remove_attachment']);

        // Zero/negative amounts would inflate the account balance in the diff math below.
        $newAmount = $this->inputFloat('amount');
        if ($newAmount <= 0) {
            if ($newFile !== null) {
                Expense::deleteStoredFile((string) ($newFile['path'] ?? ''));
            }
            $this->flash('error', 'Amount must be greater than zero.');
            $this->redirect('?page=expenses&action=edit&id=' . $id . $editReturnQs);
            return;
        }

        try {
            $db->beginTransaction();
            $old = $db->fetchOne(
                "SELECT * FROM expenses WHERE id = ? AND warehouse_id = ? FOR UPDATE",
                [$id, Auth::warehouseId()]
            );
            if (!$old) {
                $db->rollback();
                if ($newFile !== null) {
                    Expense::deleteStoredFile((string) ($newFile['path'] ?? ''));
                }
                $this->flash('error', 'Expense not found.');
                $this->redirect('?page=expenses');
                return;
            }

            $oldAmount    = (float)$old['amount'];
            $newAccountId = $this->inputInt('account_id') ?: (int)$old['account_id'];
            $oldAccountId = (int)$old['account_id'];

            $paymentModel = new Payment();
            if ($newAccountId !== $oldAccountId) {
                // Account changed: restore full amount to old account, deduct full amount from new account
                $db->execute(
                    "UPDATE accounts SET current_balance = current_balance + ? WHERE id = ?",
                    [$oldAmount, $oldAccountId]
                );
                $paymentModel->assertCanDebit($newAccountId, $newAmount);
                $db->execute(
                    "UPDATE accounts SET current_balance = current_balance - ? WHERE id = ?",
                    [$newAmount, $newAccountId]
                );
            } elseif (abs($newAmount - $oldAmount) > 0.001) {
                // Same account, amount changed: apply the diff
                $diff = round($newAmount - $oldAmount, 3);
                if ($diff > 0.0005) {
                    $paymentModel->assertCanDebit($oldAccountId, $diff, false);
                }
                $db->execute(
                    "UPDATE accounts SET current_balance = current_balance - ? WHERE id = ?",
                    [$diff, $oldAccountId]
                );
            }

            $when = $this->resolveExpenseDateTime(
                $this->input('date'),
                $this->input('time'),
                (string) ($old['date'] ?? ''),
                (string) ($old['created_at'] ?? '')
            );

            $db->execute(
                "UPDATE expenses SET category_id=?, account_id=?, amount=?, date=?, description=?, created_at=? WHERE id=?",
                [
                    $this->inputInt('category_id') ?: null,
                    $newAccountId,
                    $newAmount,
                    $when['date'],
                    $this->input('description'),
                    $when['created_at'],
                    $id,
                ]
            );

            $oldPath = (string) ($old['attachment_path'] ?? '');
            if ($this->attachmentsReady && ($newFile !== null || $removeFile)) {
                $db->execute(
                    "UPDATE expenses SET attachment_path = ?, attachment_name = ? WHERE id = ?",
                    [
                        $newFile['path'] ?? null,
                        $newFile['name'] ?? null,
                        $id,
                    ]
                );
            }

            $db->commit();
            if ($this->attachmentsReady && ($newFile !== null || $removeFile) && $oldPath !== '' && $oldPath !== (string) ($newFile['path'] ?? '')) {
                Expense::deleteStoredFile($oldPath);
            }
            require_once __DIR__ . '/../services/CashJournal.php';
            CashJournal::expenseSaved($db, $id);
            $this->logActivity('edit_expense', 'expenses', $id, "Edited {$old['expense_no']}");
            self::clearDashboardCache(Auth::warehouseId());
            $this->flash('success', "Expense {$old['expense_no']} updated.");
        } catch (\Exception $e) {
            $db->rollbackQuiet();
            if ($newFile !== null) {
                Expense::deleteStoredFile((string) ($newFile['path'] ?? ''));
            }
            error_log("Expense update failed (id={$id}): " . $e->getMessage());
            $fail = $e->getMessage();
            $this->flash(
                'error',
                str_starts_with($fail, 'Not enough money')
                    ? $fail
                    : 'Failed to update expense. Please try again or check server logs.'
            );
        }

        if ($returnAccountId > 0) {
            $this->redirect('?page=accounts&account_id=' . $returnAccountId);
            return;
        }

        $this->redirect('?page=expenses');
    }

    /**
     * Combine posted date + time into DATE + DATETIME for expenses.date / created_at.
     * @return array{date:string,created_at:string}
     */
    private function resolveExpenseDateTime(string $date, string $time, string $fallbackDate = '', string $fallbackDateTime = ''): array {
        $date = trim($date);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $fallbackDay = substr($fallbackDate, 0, 10);
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fallbackDay) ? $fallbackDay : date('Y-m-d');
        }

        $time = trim($time);
        if (preg_match('/^\d{1,2}:\d{2}$/', $time)) {
            $time .= ':00';
        }
        if (!preg_match('/^\d{1,2}:\d{2}:\d{2}$/', $time)) {
            $fromFallback = $fallbackDateTime !== '' ? strtotime($fallbackDateTime) : false;
            $time = $fromFallback ? date('H:i:s', $fromFallback) : date('H:i:s');
        }
        if (preg_match('/^(\d{1,2}):(\d{2}):(\d{2})$/', $time, $m)) {
            $hour = max(0, min(23, (int) $m[1]));
            $min  = max(0, min(59, (int) $m[2]));
            $sec  = max(0, min(59, (int) $m[3]));
            $time = sprintf('%02d:%02d:%02d', $hour, $min, $sec);
        }

        return [
            'date'       => $date,
            'created_at' => $date . ' ' . $time,
        ];
    }

    /** PHP drops $_POST when the body exceeds post_max_size. */
    private function postBodyDropped(): bool {
        if (!empty($_POST) || !empty($_FILES)) {
            return false;
        }
        return (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
    }

    /** @return array{name:string,tmp_name:string,error:int,size:int}|null */
    private function expenseUploadFromRequest(int|string $rowKey): ?array {
        $bag = $_FILES['files'] ?? null;
        if (!is_array($bag) || !isset($bag['error']) || !is_array($bag['error']) || !array_key_exists($rowKey, $bag['error'])) {
            return null;
        }
        $error = (int) $bag['error'][$rowKey];
        if ($error === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        return [
            'name'     => (string) ($bag['name'][$rowKey] ?? ''),
            'tmp_name' => (string) ($bag['tmp_name'][$rowKey] ?? ''),
            'error'    => $error,
            'size'     => (int) ($bag['size'][$rowKey] ?? 0),
        ];
    }

    /** @return array{name:string,tmp_name:string,error:int,size:int}|null */
    private function singleUpload(string $field): ?array {
        $file = $_FILES[$field] ?? null;
        if (!is_array($file)) {
            return null;
        }
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        return [
            'name'     => (string) ($file['name'] ?? ''),
            'tmp_name' => (string) ($file['tmp_name'] ?? ''),
            'error'    => $error,
            'size'     => (int) ($file['size'] ?? 0),
        ];
    }

    /**
     * @param array{name:string,tmp_name:string,error:int,size:int} $file
     * @return array{0:?array{path:string,name:string},1:?string}
     */
    private function storeExpenseUpload(array $file): array {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            $msg = $error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE
                ? 'Receipt must be a PDF or image under 5 MB.'
                : 'Receipt upload failed. Please try again.';
            return [null, $msg];
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > self::RECEIPT_MAX_BYTES) {
            return [null, 'Receipt must be a PDF or image under 5 MB.'];
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return [null, 'Receipt upload was invalid.'];
        }

        $mime = $this->detectUploadedMime($tmp);
        if ($mime === null || !isset(self::RECEIPT_MIME[$mime])) {
            return [null, 'Receipt must be PDF, JPG, PNG, or WEBP.'];
        }

        $dir = $this->expenseUploadDir();
        if ($dir === null) {
            return [null, 'Could not save the receipt. Try again in a moment.'];
        }

        $ext      = self::RECEIPT_MIME[$mime];
        $basename = 'exp_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $destAbs  = $dir . DIRECTORY_SEPARATOR . $basename;
        if (!move_uploaded_file($tmp, $destAbs)) {
            return [null, 'Could not save the receipt. Try again in a moment.'];
        }

        return [[
            'path' => 'expenses/' . $basename,
            'name' => $this->safeOriginalName((string) ($file['name'] ?? ''), $ext),
        ], null];
    }

    private function expenseUploadDir(): ?string {
        if (!defined('UPLOAD_PATH')) {
            return null;
        }
        $dir = rtrim(UPLOAD_PATH, '/\\') . DIRECTORY_SEPARATOR . 'expenses';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }
        $ht = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($ht)) {
            @file_put_contents(
                $ht,
                "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"
            );
        }
        return $dir;
    }

    private function detectUploadedMime(string $path): ?string {
        if (class_exists('finfo')) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime  = $finfo->file($path);
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }
        if (function_exists('mime_content_type')) {
            $mime = @mime_content_type($path);
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }
        return null;
    }

    private function safeOriginalName(string $name, string $ext): string {
        $base = basename(str_replace('\\', '/', $name));
        $base = preg_replace('/[^\p{L}\p{N}._ -]+/u', '', $base) ?? '';
        $base = trim($base, ". \t");
        $stem = pathinfo($base, PATHINFO_FILENAME);
        $stem = is_string($stem) ? trim($stem, ". \t") : '';
        if ($stem === '') {
            $stem = 'receipt';
        }
        $safe = $stem . '.' . $ext;
        if (strlen($safe) > 180) {
            $safe = substr($stem, 0, 160) . '.' . $ext;
        }
        return $safe;
    }
}
