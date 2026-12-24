<?php

require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../models/Payment.php';
require_once __DIR__ . '/../models/PaymentCollection.php';
require_once __DIR__ . '/../models/Party.php';

class PaymentController extends BaseController {
    private Payment $paymentModel;
    private Party   $partyModel;

    public function __construct() {
        parent::__construct();
        $this->paymentModel = new Payment();
        $this->partyModel   = new Party();
    }

    /** @return array<string,int> */
    private static function paymentFormNonceBag(): array {
        if (!isset($_SESSION['payment_form_nonces']) || !is_array($_SESSION['payment_form_nonces'])) {
            $_SESSION['payment_form_nonces'] = [];
        }
        return $_SESSION['payment_form_nonces'];
    }

    /** Issue a one-time token (supports multiple open payment tabs). */
    private function issuePaymentFormNonce(): string {
        unset($_SESSION['payment_form_nonce']); // legacy single-nonce key
        $nonce = bin2hex(random_bytes(16));
        $bag   = self::paymentFormNonceBag();
        $bag[$nonce] = time();
        $cutoff = time() - 7200;
        foreach ($bag as $k => $ts) {
            if ($ts < $cutoff) {
                unset($bag[$k]);
            }
        }
        if (count($bag) > 20) {
            asort($bag);
            while (count($bag) > 20) {
                unset($bag[array_key_first($bag)]);
            }
        }
        $_SESSION['payment_form_nonces'] = $bag;
        return $nonce;
    }

    /** Consume a posted token; returns false if missing, expired, or already used. */
    private function consumePaymentFormNonce(string $postedNonce): bool {
        if ($postedNonce === '') {
            return false;
        }
        $legacy = $_SESSION['payment_form_nonce'] ?? '';
        if ($legacy !== '' && hash_equals($legacy, $postedNonce)) {
            unset($_SESSION['payment_form_nonce']);
            return true;
        }
        $bag = self::paymentFormNonceBag();
        if (!isset($bag[$postedNonce])) {
            return false;
        }
        unset($bag[$postedNonce]);
        $_SESSION['payment_form_nonces'] = $bag;
        return true;
    }

    private function paymentFormReturnAction(string $paymentType = ''): string {
        return ($paymentType === 'out') ? 'pay' : 'receive';
    }

    /**
     * Derive payment_method from account.type. Cheque overrides if cheque_no provided.
     * Note: payments.payment_method enum expects bank_transfer/card, while accounts.type can be bank/other.
     */
    private function derivePaymentMethod(int $accountId, string $chequeNo): string {
        if ($chequeNo !== '') return 'cheque';
        if (!$accountId)      return 'cash';
        $row = Database::getInstance()->fetchOne("SELECT type, name FROM accounts WHERE id = ?", [$accountId]);
        $type = self::normalizeAccountType(
            (string)($row['type'] ?? ''),
            (string)($row['name'] ?? '')
        );
        // Map account.type -> payments.payment_method enum values
        $map = [
            'cash'          => 'cash',
            'bank'          => 'bank_transfer',
            'bank_transfer' => 'bank_transfer',
            'mobile_wallet' => 'mobile_wallet',
            'card'          => 'card',
            'other'         => 'cash', // safe fallback for legacy account types
        ];
        return $map[$type] ?? 'cash';
    }

    public function index(): void {
        $this->renderPaymentList('in');
    }

    /** Payment Out list — same engine, filtered to payment_type=out (managers/admins). */
    public function out(): void {
        $this->renderPaymentList('out');
    }

    /**
     * Shared list for Payment In / Payment Out pages (one payments table, filtered).
     *
     * @param 'in'|'out' $direction
     */
    private function renderPaymentList(string $direction): void {
        $isOut = $direction === 'out';
        Auth::authorize($isOut ? 'payments_out' : 'payments', 'view');

        $dateRange = $isOut
            ? ListPage::resolveDateFiltersFromGet()
            : ListPage::resolveDateFiltersFromGet(1, 7);

        $filters = [
            'search'       => $this->inputSearch('search', '', 'get'),
            'party_id'     => $this->inputInt('party_id', 0, 'get'),
            'account_id'   => $this->inputInt('account_id', 0, 'get'),
            'created_by'   => $this->inputInt('created_by', 0, 'get'),
            'ref_type'     => $this->input('ref_type', '', 'get'),
            'payment_type' => $isOut ? 'out' : 'in',
            'from_date'    => $dateRange['from_date'],
            'to_date'      => $dateRange['to_date'],
            'all_dates'    => $dateRange['all_dates'],
        ];

        $filterParty = null;
        $partyId = (int) ($filters['party_id'] ?? 0);
        if ($partyId > 0) {
            $partyRow = $this->partyModel->find($partyId);
            $partyType = (string) ($partyRow['type'] ?? '');
            if (!$partyRow || (Auth::isSalesFloor() && Auth::isSupplierHiddenType($partyType))) {
                $filters['party_id'] = 0;
            } else {
                $filterParty = [
                    'id'   => (int) $partyRow['id'],
                    'name' => (string) ($partyRow['name'] ?? ''),
                ];
            }
        }

        $accounts       = self::getAccounts();
        $users          = Database::getInstance()->fetchAll(
            'SELECT id, name FROM users WHERE is_active = 1 ORDER BY name ASC'
        );
        $listPage       = $this->paymentModel->getIndexPage($filters, Payment::INDEX_LIST_LIMIT);
        $payments       = $listPage['items'];
        $listTruncated  = $listPage['truncated'];
        $listLimit      = $listPage['limit'];
        $datesDefaulted = $dateRange['dates_defaulted'];


        $heldForAdmin = ['cash' => 0.0, 'bank' => 0.0];
        $collectWaiting = 0;
        $lockedPaymentIds = [];
        if (!$isOut) {
            $db = Database::getInstance();
            $wh = (int) (Auth::warehouseId() ?? 0);
            if (in_array(Auth::role(), PaymentCollection::HOLDER_ROLES, true)) {
                $heldForAdmin = PaymentCollection::heldTotals($db, $wh, (int) Auth::id());
            }
            if (Auth::isAdmin()) {
                $collectWaiting = PaymentCollection::openCount($db, $wh);
            }
            $idList = [];
            foreach ($payments as $p) {
                $idList[] = (int) ($p['id'] ?? 0);
            }
            $lockedPaymentIds = PaymentCollection::lockedIdSet($db, $idList);
        }

        $pageTitle = $isOut ? 'Payment Out' : 'Payment In';
        $page      = 'payments';
        $paymentsListMode = $isOut ? 'out' : 'in';
        $paymentsListBase = $isOut ? '?page=payments&action=out' : '?page=payments';
        $paymentsPermModule = $isOut ? 'payments_out' : 'payments';

        ob_start();
        include __DIR__ . '/../views/payments/index.php';
        $content = ob_get_clean();
        include __DIR__ . '/../views/layout.php';
    }

    /** @return 'payments'|'payments_out' */
    private function paymentPermModule(array $payment): string {
        return (($payment['payment_type'] ?? 'in') === 'out') ? 'payments_out' : 'payments';
    }

    /** Resolve list URL for a payment row (IN vs OUT). */
    private function paymentsListUrlFor(array $payment): string {
        return (($payment['payment_type'] ?? 'in') === 'out')
            ? '?page=payments&action=out'
            : '?page=payments';
    }

    /**
     * Ensure payment belongs to the active branch (legacy NULL warehouse = Main / id 1).
     * Redirects away on mismatch.
     */
    private function assertPaymentBranch(array $payment): void {
        $sessionWh = (int) (Auth::warehouseId() ?? 0);
        $payWh = $payment['warehouse_id'];
        $effective = ($payWh === null || $payWh === '') ? 1 : (int) $payWh;
        if ($sessionWh > 0 && $effective !== $sessionWh) {
            $this->flash('error', 'Payment not found in this branch.');
            $this->redirect($this->paymentsListUrlFor($payment));
        }
    }

    /**
     * @param 'in'|'out' $mode
     * @return list<string>
     */
    private function allowedPaymentPartyTypes(string $mode): array {
        if ($mode === 'out') {
            return Auth::isSalesFloor()
                ? ['customer', 'both']
                : ['customer', 'supplier', 'both', 'freight_forwarder'];
        }
        return Auth::canReceiveFromSupplier()
            ? ['customer', 'supplier', 'both', 'freight_forwarder']
            : ['customer', 'both'];
    }

    /** Salesman never opens a voucher whose party is supplier/freight. */
    private function assertSalesFloorMaySeePayment(array $payment): void {
        if (!Auth::isSalesFloor()) {
            return;
        }
        $type = (string) ($payment['party_type'] ?? '');
        if ($type === '' && (int) ($payment['party_id'] ?? 0) > 0) {
            $row = $this->partyModel->find((int) $payment['party_id']);
            $type = (string) ($row['type'] ?? '');
        }
        if (Auth::isSupplierHiddenType($type)) {
            $this->flash('error', 'Payment not found.');
            $this->redirect('?page=payments');
        }
    }

    // Back-compat: route /create (and old ?type=in/out links) to receive/pay forms
    public function create(): void {
        $type = $this->input('type', '', 'get');
        $qs   = '';
        if ($this->input('party_id', '', 'get')) $qs .= '&party_id=' . urlencode($this->input('party_id', '', 'get'));
        if ($this->input('ref_type', '', 'get')) $qs .= '&ref_type=' . urlencode($this->input('ref_type', '', 'get'));
        if ($this->input('ref_id',   '', 'get')) $qs .= '&ref_id='   . urlencode($this->input('ref_id', '', 'get'));
        $action = ($type === 'out') ? 'pay' : 'receive';
        $this->redirect("?page=payments&action={$action}{$qs}");
    }

    /** Payment IN — receive money from customer (admin may also receive from a supplier) */
    public function receive(): void {
        $this->renderForm('in');
    }

    /** Payment OUT — pay supplier, freight forwarder, or customer (e.g. buy-back) */
    public function pay(): void {
        $this->renderForm('out');
    }

    /**
     * Shared form renderer. $mode = 'in' (receive) or 'out' (pay).
     * Filters party list by type, picks color theme, sets next payment no, etc.
     */
    private function renderForm(string $mode): void {
        Auth::authorize($mode === 'out' ? 'payments_out' : 'payments', 'add');

        $db = Database::getInstance();

        $importPayable = $mode === 'out' && $this->input('import_payable', '', 'get') === '1';
        $partySearchType = $mode === 'in'
            ? (Auth::canReceiveFromSupplier() ? 'payment_in' : 'customer')
            : ($importPayable ? 'all' : 'payment_out');

        $accounts = self::getAccounts();

        // Pre-fill from ref (sale/purchase invoice, or import shipment charge)
        $refType = $this->input('ref_type', '', 'get');
        $refId   = $this->inputInt('ref_id', 0, 'get');
        $refData = null;
        $importPayableContext = null;

        $shipmentRefTypes = [
            'shipment_freight_hk',
            'shipment_packing_dxb',
            'shipment_freight_dxb',
            'shipment_partner',
        ];

        if ($refId > 0 && in_array($refType, $shipmentRefTypes, true)) {
            $importPayable = true;
            $importPayableContext = $this->loadImportPayableContext($db, $refType, $refId);
        } elseif ($refId > 0) {
            $defaultRef = ($mode === 'in') ? 'sale' : 'purchase';
            $refType    = $refType ?: $defaultRef;
            $refTableMap = ['sale' => 'sales', 'purchase' => 'purchases'];
            if (isset($refTableMap[$refType])) {
                $table   = $refTableMap[$refType];
                $refData = $db->fetchOne(
                    "SELECT t.*, p.name as party_name FROM {$table} t
                     JOIN parties p ON p.id = t.party_id
                     WHERE t.id = ? AND t.warehouse_id = ?",
                    [$refId, Auth::warehouseId()]
                );
            }
        } else {
            $refType = ($mode === 'in') ? 'sale' : 'purchase';
        }

        // Optional party preselect via ?party_id=
        $preselectPartyId = $this->inputInt('party_id', 0, 'get');
        $preselectAmount  = $this->inputFloat('amount', 0, 'get');
        $preselectNotes   = trim($this->input('notes', '', 'get'));

        $preselectParty   = null;
        $preselectBalance = null;
        if ($importPayableContext) {
            $preselectParty = [
                'id'    => (int) ($importPayableContext['party_id'] ?? $preselectPartyId),
                'name'  => (string) ($importPayableContext['partner_name'] ?? ''),
            ];
        } elseif ($refData) {
            $preselectParty = [
                'id'    => (int) $refData['party_id'],
                'name'  => (string) $refData['party_name'],
            ];
        } elseif ($preselectPartyId > 0) {
            $preselectParty = $db->fetchOne(
                "SELECT id, name, type FROM parties WHERE id = ?",
                [$preselectPartyId]
            ) ?: null;
            if ($preselectParty) {
                $preType = (string) ($preselectParty['type'] ?? '');
                if (!in_array($preType, $this->allowedPaymentPartyTypes($mode), true)) {
                    $preselectParty = null;
                }
            }
        }

        if ($preselectParty && (int) ($preselectParty['id'] ?? 0) > 0) {
            $withBal = $this->partyModel->findWithBalance((int) $preselectParty['id']);
            if ($withBal) {
                $net = (float) ($withBal['net_balance'] ?? 0);
                $preselectBalance = ($mode === 'out') ? (-1 * $net) : $net;
            }
        }

        $pageTitle = ($mode === 'in') ? 'Receive Payment' : 'Make Payment';
        $page      = 'payments';
        $skipListAssets = true; // create uses neither DataTables nor Select2
        $allocatePos = $mode === 'out' && !$importPayable && !$refData && !$importPayableContext;

        // One-time token per form load — CSRF alone stays valid across submits, so double-click could create duplicate PAY rows
        $paymentFormNonce = $this->issuePaymentFormNonce();

        ob_start();
        include __DIR__ . '/../views/payments/create.php';
        $content = ob_get_clean();
        include __DIR__ . '/../views/layout.php';
    }

    /** @return array<string, mixed>|null */
    private function loadImportPayableContext(Database $db, string $refType, int $chargeId): ?array {
        if ($chargeId <= 0) {
            return null;
        }

        $legMap = [
            'shipment_freight_hk'  => 'freight_hk',
            'shipment_packing_dxb' => 'packing_dxb',
            'shipment_freight_dxb' => 'freight_dxb',
            'shipment_partner'     => 'partner',
        ];
        $leg = $legMap[$refType] ?? null;

        $row = $db->fetchOne(
            "SELECT s.shipment_no, po.po_no, i.name as item_name,
                    COALESCE(ipa.party_id, sic.partner_party_id, sic.freight_hk_dxb_party_id,
                             sic.packing_dxb_party_id, sic.freight_dxb_kwt_party_id) as party_id,
                    COALESCE(p.name, phk.name, ppack.name, pkwt.name, pp.name) as partner_name,
                    COALESCE(ipa.amount, 0) as amount
             FROM shipment_item_charges sic
             JOIN shipments s ON s.id = sic.shipment_id
             JOIN purchase_order_items poi ON poi.id = sic.po_item_id
             JOIN purchase_orders po ON po.id = poi.po_id
             JOIN items i ON i.id = sic.item_id
             LEFT JOIN import_payable_accruals ipa ON ipa.shipment_item_charge_id = sic.id
                 AND ipa.leg = ?
             LEFT JOIN parties p ON p.id = ipa.party_id
             LEFT JOIN parties phk ON phk.id = sic.freight_hk_dxb_party_id
             LEFT JOIN parties ppack ON ppack.id = sic.packing_dxb_party_id
             LEFT JOIN parties pkwt ON pkwt.id = sic.freight_dxb_kwt_party_id
             LEFT JOIN parties pp ON pp.id = sic.partner_party_id
             WHERE sic.id = ?",
            [$leg ?? 'partner', $chargeId]
        );

        if (!$row) {
            return null;
        }

        require_once __DIR__ . '/../services/ImportPayableAccrualService.php';
        $row['charge_label'] = $leg ? ImportPayableAccrualService::legLabel($leg) : 'Import payable';

        return $row;
    }

    // AJAX: Get party balance (scoped to current warehouse)
    // mode=out → payable perspective (positive = we owe), matching Payment Out search/labels.
    public function partyBalance(): void {
        header('Content-Type: application/json');
        $mode = strtolower(trim((string) ($_GET['mode'] ?? 'in')));
        $needModule = ($mode === 'out') ? 'payments_out' : 'payments';
        if (!Auth::can($needModule, 'view') && !Auth::can($needModule, 'add')) {
            http_response_code(403);
            echo json_encode(['error' => 'Forbidden', 'balance' => 0, 'perspective' => 'receivable']);
            return;
        }

        $id = (int)($_GET['id'] ?? 0);
        if (!$id) { echo json_encode(['balance' => 0, 'perspective' => 'receivable']); return; }

        // One party row + branch-scoped union. Skip the extra 4× EXISTS visibility query
        // (search already uses home-branch / unassigned; store() still enforces full visibility).
        $party = $this->partyModel->findWithBalance($id);
        if (!$party) {
            echo json_encode(['balance' => 0, 'perspective' => 'receivable']);
            return;
        }
        if (Auth::isSalesFloor() && Auth::isSupplierHiddenType((string) ($party['type'] ?? ''))) {
            echo json_encode(['error' => 'Forbidden', 'balance' => 0, 'perspective' => 'receivable']);
            return;
        }
        $wid  = (int) (Auth::warehouseId() ?? 0);
        $home = $party['warehouse_id'] ?? null;
        if ($wid > 0 && $home !== null && $home !== '' && (int) $home !== $wid) {
            echo json_encode(['balance' => 0, 'perspective' => 'receivable']);
            return;
        }

        $net = (float) ($party['net_balance'] ?? 0);
        if ($mode === 'out') {
            // Payable: positive = we owe (works for suppliers and customer-only buy-backs).
            echo json_encode([
                'balance'     => -1 * $net,
                'perspective' => 'payable',
            ]);
            return;
        }

        echo json_encode(['balance' => $net, 'perspective' => 'receivable']);
    }

    /**
     * AJAX: unpaid open POs for the selected supplier (Make Payment).
     * Branch-scoped. Does not run the party-balance UNION.
     */
    public function supplierOpenPos(): void {
        header('Content-Type: application/json');
        if (!Auth::can('payments_out', 'view') && !Auth::can('payments_out', 'add')) {
            http_response_code(403);
            echo json_encode(['error' => 'Forbidden', 'orders' => []]);
            return;
        }

        $partyId = (int) ($_GET['id'] ?? 0);
        $whId    = (int) (Auth::warehouseId() ?? 0);
        if ($partyId <= 0 || $whId <= 0) {
            echo json_encode(['orders' => []]);
            return;
        }

        if (Auth::isSalesFloor()) {
            echo json_encode(['error' => 'Forbidden', 'orders' => []]);
            return;
        }

        $party = $this->partyModel->find($partyId);
        if (!$party || (int) ($party['is_active'] ?? 0) !== 1) {
            echo json_encode(['orders' => []]);
            return;
        }
        if (!$this->partyModel->isVisibleInCurrentWarehouse($partyId)) {
            echo json_encode(['orders' => []]);
            return;
        }

        echo json_encode([
            'orders' => $this->paymentModel->listOpenPurchaseOrdersForParty($partyId, $whId),
        ]);
    }

    /**
     * PO allocation lines from Make Payment (amount + signed bank adj).
     *
     * @return list<array{po_id:int, amount:float, adjustment:float}>
     */
    private function postedPoPaymentLines(): array {
        $raw = $_POST['po_pay'] ?? null;
        if (!is_array($raw)) {
            return [];
        }

        $byId = [];
        foreach ($raw as $poId => $row) {
            $id = (int) $poId;
            if ($id <= 0 || !is_array($row)) {
                continue;
            }
            $amount = round((float) ($row['amount'] ?? 0), 3);
            $adj    = round((float) ($row['adjustment'] ?? 0), 3);
            if ($amount <= 0.001) {
                continue;
            }
            $byId[$id] = [
                'po_id'       => $id,
                'amount'      => $amount,
                'adjustment'  => $adj,
            ];
        }

        return array_values($byId);
    }

    public function store(): void {
        $payType = $this->input('payment_type') ?: 'in';
        Auth::authorize($payType === 'out' ? 'payments_out' : 'payments', 'add');

        $returnAction = $this->paymentFormReturnAction($payType);
        $listUrl = $payType === 'out' ? '?page=payments&action=out' : '?page=payments';

        if (!$this->isPost()) {
            $this->redirect('?page=payments&action=' . $returnAction);
            return;
        }

        $poPayLines = ($payType === 'out') ? $this->postedPoPaymentLines() : [];
        $poPayTotal = 0.0;
        foreach ($poPayLines as $poLine) {
            $poPayTotal = round($poPayTotal + (float) $poLine['amount'], 3);
        }

        $errors = $this->validate([
            'party_id'   => 'required',
            'account_id' => 'required',
            'date'       => 'required',
        ]);
        if ($poPayLines === []) {
            $amtErr = $this->validate(['amount' => 'required']);
            $errors = array_merge($errors, $amtErr);
        }

        $partyLabel = $payType === 'out' || Auth::canReceiveFromSupplier()
            ? 'Party'
            : 'Customer';

        if (!empty($errors) || $this->inputInt('party_id') <= 0) {
            if ($this->inputInt('party_id') <= 0 && empty($errors)) {
                $errors[] = $partyLabel . ' is required.';
            }
            $this->flash('error', implode(' ', $errors));
            $this->redirect('?page=payments&action=' . $returnAction);
            return;
        }

        $payAmount = $poPayLines !== [] ? $poPayTotal : $this->inputFloat('amount');
        $ttCharge = $payType === 'out' ? round(max(0, $this->inputFloat('tt_charge_kwd')), 3) : 0.0;
        // Validate positive amount
        if ($payAmount <= 0) {
            $this->flash('error', 'Amount must be greater than zero.');
            $this->redirect('?page=payments&action=' . $returnAction);
            return;
        }

        $partyId = $this->inputInt('party_id');
        $partyRow = $this->partyModel->find($partyId);
        if (!$partyRow) {
            $this->flash('error', $partyLabel . ' not found.');
            $this->redirect('?page=payments&action=' . $returnAction);
            return;
        }
        if (!$this->partyModel->isOnCurrentBranch($partyId)) {
            $this->flash('error', $partyLabel . ' is not available on this branch.');
            $this->redirect('?page=payments&action=' . $returnAction);
            return;
        }
        $partyType = (string) ($partyRow['type'] ?? '');
        $allowedTypes = $this->allowedPaymentPartyTypes($payType === 'out' ? 'out' : 'in');
        if (!in_array($partyType, $allowedTypes, true)) {
            $this->flash('error', 'This party type cannot be used for this payment.');
            $this->redirect('?page=payments&action=' . $returnAction);
            return;
        }

        $postedRefType = trim((string) ($this->input('ref_type') ?: ''));
        $defaultRef = $payType === 'out' ? 'purchase' : 'sale';
        $allowedRefs = $payType === 'out'
            ? [
                'purchase',
                'shipment_freight_hk',
                'shipment_packing_dxb',
                'shipment_freight_dxb',
                'shipment_partner',
                'shipment_cost',
            ]
            : ['sale'];
        $refType = $postedRefType !== '' ? $postedRefType : $defaultRef;
        if (!in_array($refType, $allowedRefs, true)) {
            $this->flash('error', 'Invalid payment reference type.');
            $this->redirect('?page=payments&action=' . $returnAction);
            return;
        }
        // Never allow discount/expense/purchase_order as a freeform POST ref.
        // PO advances are posted only from validated po_pay[] lines below.
        if (in_array($refType, ['discount', 'expense', 'purchase_order'], true)) {
            $this->flash('error', 'Use Discounts or Expenses modules for that transaction type.');
            $this->redirect('?page=payments&action=' . $returnAction);
            return;
        }
        if ($poPayLines !== [] && $refType !== 'purchase') {
            $this->flash('error', 'Purchase order payments cannot be mixed with import payable references.');
            $this->redirect('?page=payments&action=' . $returnAction);
            return;
        }

        $postedNonce = isset($_POST['payment_form_nonce']) ? trim((string) $_POST['payment_form_nonce']) : '';
        if (!$this->consumePaymentFormNonce($postedNonce)) {
            $retryAction = $payType === 'out' ? 'Make Payment' : 'Receive Payment';
            $this->flash(
                'warning',
                'This payment form expired or was already used. Check Payments list first — if it is not there, open '
                . $retryAction . ' again and retry.'
            );
            $this->redirect('?page=payments&action=' . $returnAction);
            return;
        }

        // Derive payment_method from account.type unless cheque_no provided
        $accountId = $this->inputInt('account_id');
        $payAccount = Database::getInstance()->fetchOne(
            'SELECT name, COALESCE(is_active, 1) AS is_active FROM accounts WHERE id = ?',
            [$accountId]
        );
        if (!$payAccount) {
            $this->flash('error', 'Account not found.');
            $this->redirect('?page=payments&action=' . $returnAction);
            return;
        }
        if ((int) ($payAccount['is_active'] ?? 1) !== 1) {
            $this->flash('error', trim((string) ($payAccount['name'] ?? 'That account')) . ' is deactivated.');
            $this->redirect('?page=payments&action=' . $returnAction);
            return;
        }
        $chequeNo  = trim($this->input('cheque_no'));
        $method    = $this->derivePaymentMethod($accountId, $chequeNo);

        $poAdvanceResult = null;
        if ($poPayLines !== []) {
            $poAdvanceResult = $this->paymentModel->createPurchaseOrderAdvances(
                [
                    'party_id'       => $partyId,
                    'account_id'     => $accountId,
                    'date'           => $this->input('date'),
                    'payment_method' => $method,
                    'cheque_no'      => $chequeNo !== '' ? $chequeNo : null,
                    'notes'          => $this->input('notes'),
                    'tt_charge_kwd'  => $ttCharge,
                ],
                $poPayLines
            );
            $id = $poAdvanceResult ? (int) $poAdvanceResult['id'] : false;
        } else {
            $id = $this->paymentModel->createStandalone([
                'party_id'       => $partyId,
                'phone_no'       => null, // create form does not collect phone
                'payment_type'   => $payType === 'out' ? 'out' : 'in',
                'account_id'     => $accountId,
                'ref_type'       => $refType,
                'ref_id'         => $this->inputInt('ref_id'),
                'amount'         => $payAmount,
                'tt_charge_kwd'  => $ttCharge,
                'payment_method' => $method,
                'cheque_no'      => $chequeNo ?: null,
                'date'           => $this->input('date'),
                'notes'          => $this->input('notes'),
            ]);
        }

        if ($id) {
            require_once __DIR__ . '/../services/SalesJournal.php';
            SalesJournal::paymentSaved(Database::getInstance(), (int) $id);
            if ($poAdvanceResult !== null) {
                require_once __DIR__ . '/../services/PurchaseJournal.php';
                foreach (($poAdvanceResult['payment_nos'] ?? []) as $payNoPosted) {
                    PurchaseJournal::paymentSavedByNo(Database::getInstance(), (string) $payNoPosted);
                }
            }
            if ($poAdvanceResult === null) {
                require_once __DIR__ . '/../services/LandedCostPaymentLinker.php';
                LandedCostPaymentLinker::linkItemChargePayment(
                    Database::getInstance(),
                    $refType,
                    $this->inputInt('ref_id'),
                    (int) $id
                );
            }
            $this->logActivity('create_payment', 'payments', (int)$id);
            self::clearDashboardCache(Auth::warehouseId());

            $saved = $this->paymentModel->find((int) $id);
            $payNo = (string) ($saved['payment_no'] ?? ('#' . $id));
            if ($poAdvanceResult) {
                $payNos = $poAdvanceResult['payment_nos'] ?? [];
                $poNos  = $poAdvanceResult['po_nos'] ?? [];
                if (count($payNos) > 1) {
                    $payNo = implode(', ', $payNos);
                }
                if ($poNos !== []) {
                    $payNo .= ' · ' . implode(', ', $poNos);
                }
            }
            $partyIdForNext = $partyId;
            $balNote = '';
            if ($partyIdForNext > 0) {
                $partyRow = $this->partyModel->findWithBalance($partyIdForNext);
                if ($partyRow) {
                    $net = (float) ($partyRow['net_balance'] ?? 0);
                    if ($payType === 'out') {
                        $amt = -1 * $net; // payable: positive = we still owe
                        if ($amt > 0.001) {
                            $balNote = ' · You still owe ' . APP_CURRENCY . ' ' . number_format($amt, DECIMAL_PLACES);
                        } elseif ($amt < -0.001) {
                            $balNote = ' · Credit ' . APP_CURRENCY . ' ' . number_format(abs($amt), DECIMAL_PLACES);
                        } else {
                            $balNote = ' · Account clear';
                        }
                    } else {
                        if ($net > 0.001) {
                            $balNote = ' · Still due ' . APP_CURRENCY . ' ' . number_format($net, DECIMAL_PLACES);
                        } elseif ($net < -0.001) {
                            $balNote = ' · Advance ' . APP_CURRENCY . ' ' . number_format(abs($net), DECIMAL_PLACES);
                        } else {
                            $balNote = ' · Account clear';
                        }
                    }
                }
            }
            $chargeNote = ($payType === 'out' && $ttCharge > 0.0005)
                ? (' Bank charge ' . APP_CURRENCY . ' ' . number_format($ttCharge, DECIMAL_PLACES) . ' left the account.')
                : '';
            $this->flash('success', $payNo . ' recorded' . $balNote . '.' . $chargeNote);

            $afterSave = (string) ($this->input('after_save') ?? '');
            $nextQs = '';
            if ($afterSave === 'new' && $partyIdForNext > 0) {
                $nextQs = '&next=' . rawurlencode($returnAction) . '&party_id=' . $partyIdForNext;
            }

            $printMode = (string)($this->input('print_mode') ?? '');
            if ($printMode === '1') {
                $tpl = Auth::printTemplate();
                if ($tpl === 'thermal') {
                    $this->redirect("?page=payments&action=thermalPrint&id={$id}&thermal=1&autoprint=1{$nextQs}");
                }
                $this->redirect("?page=payments&action=print&id={$id}&autoprint=1{$nextQs}");
            }
            if ($printMode === '2') {
                $this->redirect("?page=payments&action=thermalPrint&id={$id}&thermal=1&autoprint=1{$nextQs}");
            }

            if ($afterSave === 'new' && $partyIdForNext > 0) {
                $this->redirect('?page=payments&action=' . $returnAction . '&party_id=' . $partyIdForNext);
                return;
            }
        } else {
            $err = trim($this->paymentModel->getLastError());
            $this->flash('error', $err !== '' ? ('Failed to save payment: ' . $err) : 'Failed to save payment.');
            $retryQs = '';
            $partyId = $this->inputInt('party_id');
            if ($partyId > 0) {
                $retryQs .= '&party_id=' . $partyId;
            }
            $retryAmount = $payAmount;
            if ($retryAmount > 0) {
                $retryQs .= '&amount=' . urlencode(number_format($retryAmount, 3, '.', ''));
            }
            $this->redirect('?page=payments&action=' . $returnAction . $retryQs);
            return;
        }

        $this->redirect($listUrl);
    }

    public function print(): void {
        $this->renderPaymentPrint(isset($_GET['thermal']));
    }

    /** Dedicated thermal receipt route (does not rely on query flag parsing). */
    public function thermalPrint(): void {
        $this->renderPaymentPrint(true);
    }

    private function renderPaymentPrint(bool $isThermal): void {
        $id      = $this->inputInt('id', 0, 'get');
        $payment = $this->paymentModel->findFull($id);
        if (!$payment) die('Payment not found.');
        Auth::authorize($this->paymentPermModule($payment), 'view');
        $this->assertPaymentBranch($payment);
        $this->assertSalesFloorMaySeePayment($payment);

        $settings = self::getSettings();
        $paymentsListBase = $this->paymentsListUrlFor($payment);
        $canEditPayment = Auth::isAdmin()
            && (string) ($payment['ref_type'] ?? '') !== 'discount'
            && !Payment::poAdvanceEditLocked($payment);
        $paymentPrintThermal = $isThermal;

        // Party balance — only fetch if a party is linked (PO/expense payments may have null party)
        $currentBalance  = 0.0;
        $previousBalance = 0.0;
        $partyId = (int)($payment['party_id'] ?? 0);
        if ($partyId > 0) {
            $partyBalance   = $this->partyModel->findWithBalance($partyId);
            $currentBalance = is_array($partyBalance) ? (float)($partyBalance['net_balance'] ?? 0) : 0.0;
            // Reverse this payment to get prior balance: IN reduces party balance, OUT increases it
            $isIn = ($payment['payment_type'] ?? 'in') === 'in';
            $previousBalance = $isIn
                ? $currentBalance + (float)$payment['amount']
                : $currentBalance - (float)$payment['amount'];
        }

        include __DIR__ . '/../views/payments/print.php';
    }

    public function detail(): void {
        $id      = $this->inputInt('id', 0, 'get');
        $payment = $this->paymentModel->findFull($id);

        if (!$payment) {
            $this->flash('error', 'Payment not found.');
            $this->redirect('?page=payments');
        }

        Auth::authorize($this->paymentPermModule($payment), 'view');
        $this->assertPaymentBranch($payment);
        $this->assertSalesFloorMaySeePayment($payment);
        $activeCollection = PaymentCollection::activeForPayment(Database::getInstance(), $id);

        $pageTitle = 'Payment: ' . $payment['payment_no'];
        $page      = 'payments';
        $skipListAssets = true;
        $paymentsListBase = $this->paymentsListUrlFor($payment);
        $paymentsPermModule = $this->paymentPermModule($payment);

        ob_start();
        include __DIR__ . '/../views/payments/view.php';
        $content = ob_get_clean();
        include __DIR__ . '/../views/layout.php';
    }

    /** Admin counts cash and bank slips the salesman is still holding. */
    public function collect(): void {
        if (!Auth::isAdmin()) {
            $this->flash('error', 'Admin access required.');
            $this->redirect('?page=payments');
            return;
        }
        $db = Database::getInstance();
        $wh = (int) (Auth::warehouseId() ?? 0);
        $holders = PaymentCollection::openByHolder($db, $wh);
        $history = PaymentCollection::recent($db, $wh, 30);
        $cashWaiting = 0.0;
        $bankWaiting = 0.0;
        foreach ($holders as $holder) {
            $cashWaiting = round($cashWaiting + (float) $holder['cash_total'], 3);
            $bankWaiting = round($bankWaiting + (float) $holder['bank_total'], 3);
        }

        $pageTitle = 'Collect from salesman';
        $page = 'payments';
        $skipListAssets = true;

        ob_start();
        include __DIR__ . '/../views/payments/collect.php';
        $content = ob_get_clean();
        include __DIR__ . '/../views/layout.php';
    }

    public function collectStore(): void {
        if (!Auth::isAdmin()) {
            $this->flash('error', 'Admin access required.');
            $this->redirect('?page=payments');
            return;
        }
        if (!$this->isPost()) {
            $this->redirect('?page=payments&action=collect');
            return;
        }
        $holderId = $this->inputInt('holder_user_id');
        $rawIds = $_POST['payment_ids'] ?? [];
        if (!is_array($rawIds)) {
            $rawIds = [];
        }
        $note = $this->input('note', '', 'post', 255);
        $model = new PaymentCollection();
        $id = $model->collect(
            (int) (Auth::warehouseId() ?? 0),
            (int) Auth::id(),
            $holderId,
            $rawIds,
            $note
        );
        if ($id === false) {
            $err = trim($model->getLastError());
            $this->flash('error', $err !== '' ? $err : 'Could not save the collection.');
        } else {
            $this->logActivity('collect_payments', 'payments', $id, 'Collected receipts from user ' . $holderId);
            $this->flash('success', 'Saved. These receipts are with you.');
        }
        $this->redirect('?page=payments&action=collect');
    }

    public function collectUndo(): void {
        if (!Auth::isAdmin()) {
            $this->flash('error', 'Admin access required.');
            $this->redirect('?page=payments');
            return;
        }
        if (!$this->isPost()) {
            $this->redirect('?page=payments&action=collect');
            return;
        }
        $id = $this->inputInt('id');
        $model = new PaymentCollection();
        $ok = $model->undo($id, (int) Auth::id(), (int) (Auth::warehouseId() ?? 0));
        if ($ok) {
            $this->logActivity('undo_payment_collection', 'payments', $id, 'Undid collection ' . $id);
            $this->flash('success', 'Undone. Those receipts are back with the salesman.');
        } else {
            $err = trim($model->getLastError());
            $this->flash('error', $err !== '' ? $err : 'Could not undo the collection.');
        }
        $this->redirect('?page=payments&action=collect');
    }

    // Edit payment form (admin only — financial fields)
    public function edit(): void {
        Payment::ensureTtChargeSchema(Database::getInstance());
        $id          = $this->inputInt('id', 0, 'get');
        $editPayment = $this->paymentModel->findFull($id);
        $listUrl     = $editPayment ? $this->paymentsListUrlFor($editPayment) : '?page=payments';

        if (!Auth::isAdmin()) {
            $this->flash('error', 'Admin access required.');
            $this->redirect($listUrl);
            return;
        }

        if (!$editPayment) {
            $this->flash('error', 'Payment not found.');
            $this->redirect('?page=payments');
            return;
        }
        $this->assertPaymentBranch($editPayment);
        if (PaymentCollection::isActivelyCollected(Database::getInstance(), $id)) {
            $this->flash('error', 'This receipt was given to admin. Undo today\'s collection first, then edit.');
            $this->redirect('?page=payments&action=detail&id=' . $id);
            return;
        }

        if ((string) ($editPayment['ref_type'] ?? '') === 'discount') {
            $this->flash('error', 'Discount payments can only be edited from Discounts settings.');
            $this->redirect($this->paymentsListUrlFor($editPayment));
            return;
        }
        if (Payment::poAdvanceEditLocked($editPayment)) {
            $this->flash('error', $this->poAdvanceLockMessage($editPayment));
            $this->redirect('?page=payments&action=detail&id=' . $id);
            return;
        }
        if ((string) ($editPayment['ref_type'] ?? '') === 'purchase_order') {
            $block = $this->openPoAdvanceEditBlock(Database::getInstance(), $editPayment);
            if ($block !== null) {
                $this->flash('error', $block);
                $this->redirect('?page=payments&action=detail&id=' . $id);
                return;
            }
        }

        $accounts = self::getAccounts();
        $paymentsListBase = $listUrl;
        $returnAccountId = $this->inputInt('return_account_id', 0, 'get');
        $accountsReturnUrl = $returnAccountId > 0 ? '?page=accounts&account_id=' . $returnAccountId : '';
        $returnPoId = $this->inputInt('return_po', 0, 'get');
        if ($returnPoId <= 0
            || (string) ($editPayment['ref_type'] ?? '') !== 'purchase_order'
            || (int) ($editPayment['ref_id'] ?? 0) !== $returnPoId
        ) {
            $returnPoId = 0;
        }
        $poReturnUrl = $returnPoId > 0 ? '?page=purchaseorders&action=show&id=' . $returnPoId : '';

        $pageTitle = 'Edit Payment: ' . $editPayment['payment_no'];
        $page      = 'payments';
        $skipListAssets = true;

        ob_start();
        include __DIR__ . '/../views/payments/edit.php';
        $content = ob_get_clean();
        include __DIR__ . '/../views/layout.php';
    }

    // Update payment (admin only — amount/party/account; rebuilds FIFO after financial changes)
    public function update(): void {
        $id = $this->inputInt('id', 0, 'get') ?: $this->inputInt('id');
        $payment = $this->paymentModel->findFull($id);
        $listUrl = $payment ? $this->paymentsListUrlFor($payment) : '?page=payments';

        if (!Auth::isAdmin()) {
            $this->flash('error', 'Admin access required.');
            $this->redirect($listUrl);
            return;
        }

        if (!$this->isPost()) {
            $this->redirect($listUrl);
            return;
        }

        if (!$payment) {
            $this->flash('error', 'Payment not found.');
            $this->redirect('?page=payments');
            return;
        }
        $this->assertPaymentBranch($payment);
        if (PaymentCollection::isActivelyCollected(Database::getInstance(), $id)) {
            $this->flash('error', 'This receipt was given to admin. Undo today\'s collection first, then edit.');
            $this->redirect('?page=payments&action=detail&id=' . $id);
            return;
        }

        // Discount PAY rows must only be changed via Discounts module (no cash side-effects).
        if ((string) ($payment['ref_type'] ?? '') === 'discount') {
            $this->flash('error', 'Discount payments can only be edited from Discounts settings.');
            $this->redirect($listUrl);
            return;
        }
        $unlockedPoAdvance = (string) ($payment['ref_type'] ?? '') === 'purchase_order';
        if (Payment::poAdvanceEditLocked($payment)) {
            $this->flash('error', $this->poAdvanceLockMessage($payment));
            $this->redirect('?page=payments&action=detail&id=' . $id);
            return;
        }
        if ($unlockedPoAdvance) {
            $block = $this->openPoAdvanceEditBlock(Database::getInstance(), $payment);
            if ($block !== null) {
                $this->flash('error', $block);
                $this->redirect('?page=payments&action=detail&id=' . $id);
                return;
            }
        }

        $ledgerIds = [];
        foreach (self::getAccounts() as $accRow) {
            $ledgerIds[] = (int) ($accRow['id'] ?? 0);
        }

        $db = Database::getInstance();
        Payment::ensureTtChargeSchema($db);
        $paymentSaved = false;
        $db->beginTransaction();

        try {
            $lockedPay = $db->fetchOne('SELECT * FROM payments WHERE id = ? FOR UPDATE', [$id]);
            if (!$lockedPay || (string) ($lockedPay['status'] ?? '') !== Payment::STATUS_ACTIVE) {
                throw new \Exception('This payment is no longer active.');
            }
            if ((string) ($lockedPay['ref_type'] ?? '') !== (string) ($payment['ref_type'] ?? '')
                || (int) ($lockedPay['ref_id'] ?? 0) !== (int) ($payment['ref_id'] ?? 0)
            ) {
                throw new \Exception('This payment was linked to a different document. Open it again.');
            }
            $payment['amount'] = $lockedPay['amount'];
            $payment['account_id'] = $lockedPay['account_id'];
            $payment['party_id'] = $lockedPay['party_id'];
            $payment['warehouse_id'] = $lockedPay['warehouse_id'];
            $payment['payment_type'] = $lockedPay['payment_type'];
            $payment['date'] = $lockedPay['date'];
            $unlockedPoAdvance = (string) ($lockedPay['ref_type'] ?? '') === 'purchase_order';

            $newPartyId = $this->inputInt('party_id');
            $newAmount  = round($this->inputFloat('amount'), 3);
            $oldAmount  = round((float) $payment['amount'], 3);
            $oldPartyId = (int) ($payment['party_id'] ?? 0);
            if ($unlockedPoAdvance && $newPartyId > 0 && $newPartyId !== $oldPartyId) {
                throw new \Exception('The supplier on a purchase-order advance cannot be changed here.');
            }
            $finalPartyId = $unlockedPoAdvance ? $oldPartyId : ($newPartyId > 0 ? $newPartyId : $oldPartyId);
            $partyChanged  = $finalPartyId !== $oldPartyId;
            $amountChanged = abs($newAmount - $oldAmount) > 0.001;

            // Validate positive amount
            if ($newAmount <= 0) {
                throw new \Exception('Amount must be greater than zero.');
            }

            $newDate = $this->input('date');
            $parsedDate = \DateTime::createFromFormat('Y-m-d', $newDate);
            if (!$parsedDate || $parsedDate->format('Y-m-d') !== $newDate) {
                throw new \Exception('Enter a valid payment date.');
            }

            if ($partyChanged) {
                $newParty = $this->partyModel->find($finalPartyId);
                if (!$newParty) {
                    throw new \Exception('Selected party not found.');
                }
                if (!$this->partyModel->isOnCurrentBranch($finalPartyId)) {
                    throw new \Exception('Selected party is not available on this branch.');
                }
                $payMode = (($payment['payment_type'] ?? 'in') === 'out') ? 'out' : 'in';
                $allowed = $this->allowedPaymentPartyTypes($payMode);
                if (!in_array((string) ($newParty['type'] ?? ''), $allowed, true)) {
                    throw new \Exception('This party type cannot be used for this payment.');
                }
            }

            $newAccountId = $this->inputInt('account_id') ?: (int) $payment['account_id'];
            $oldAcc = (int) $payment['account_id'];
            $newAcc = (int) $newAccountId;
            if ($newAcc !== $oldAcc && !in_array($newAcc, $ledgerIds, true)) {
                throw new \Exception('That account is not on this branch ledger.');
            }
            $newNotes = $this->input('notes');
            $newNotes = $newNotes === '' ? null : $newNotes;
            $oldCharge = round((float) ($lockedPay['tt_charge_kwd'] ?? 0), 3);
            $newCharge = ($payment['payment_type'] === 'out')
                ? round(max(0, $this->inputFloat('tt_charge_kwd')), 3)
                : 0.0;
            $oldCash = round($oldAmount + (($payment['payment_type'] === 'out') ? $oldCharge : 0), 3);
            $newCash = round($newAmount + (($payment['payment_type'] === 'out') ? $newCharge : 0), 3);

            // Fix account balances: fully reverse old, then apply new
            if ($payment['ref_type'] !== 'discount') {
                // Same till may stay if it was later deactivated (amount correction).
                // A different till must exist and be active, or the cash leaves the books.
                if ($oldAcc > 0) {
                    $this->paymentModel->lockAccountForPosting($oldAcc, false);
                }
                $this->paymentModel->lockAccountForPosting($newAcc, $newAcc !== $oldAcc);
                $isInPayment = ($payment['payment_type'] === 'in');
                if ($isInPayment) {
                    $takeBack = $newAcc === $oldAcc
                        ? round($oldAmount - $newAmount, 3)
                        : $oldAmount;
                    if ($takeBack > 0.0005) {
                        $this->paymentModel->assertCanDebit($oldAcc, $takeBack, false);
                    }
                }
                // Step 1: Reverse old cash from old account (transfer plus TT bank charge)
                if ($isInPayment) {
                    $db->execute("UPDATE accounts SET current_balance = current_balance - ? WHERE id = ?", [$oldAmount, $payment['account_id']]);
                } else {
                    $db->execute("UPDATE accounts SET current_balance = current_balance + ? WHERE id = ?", [$oldCash, $payment['account_id']]);
                    $this->paymentModel->assertCanDebit($newAcc, $newCash, $newAcc !== $oldAcc);
                }
                // Step 2: Apply new cash to new (or same) account
                if ($isInPayment) {
                    $db->execute("UPDATE accounts SET current_balance = current_balance + ? WHERE id = ?", [$newAmount, $newAccountId]);
                } else {
                    $db->execute("UPDATE accounts SET current_balance = current_balance - ? WHERE id = ?", [$newCash, $newAccountId]);
                }
            }

            // Party change must not keep a stale invoice link (wrong AR/AP allocation).
            // A PO advance keeps its receipt number, PO link, supplier, and branch.
            $clearRef = $partyChanged && (int) ($payment['ref_id'] ?? 0) > 0 && !$unlockedPoAdvance;
            $payWh = (int) ($payment['warehouse_id'] ?? 0);
            if ($payWh <= 0) {
                $payWh = 1;
            }
            if ($clearRef) {
                $db->execute(
                    "UPDATE payments SET amount=?, tt_charge_kwd=?, date=?, account_id=?, notes=?, party_id=?, ref_id=0
                     WHERE id=? AND COALESCE(warehouse_id, 1) = ?",
                    [
                        $newAmount,
                        $newCharge,
                        $newDate,
                        $newAccountId,
                        $newNotes,
                        $finalPartyId,
                        $id,
                        $payWh,
                    ]
                );
            } elseif ($unlockedPoAdvance) {
                $db->execute(
                    "UPDATE payments
                     SET amount=?, tt_charge_kwd=?, date=?, account_id=?, notes=?, party_id=?
                     WHERE id=? AND ref_type='purchase_order'",
                    [
                        $newAmount,
                        $newCharge,
                        $newDate,
                        $newAccountId,
                        $newNotes,
                        $finalPartyId,
                        $id,
                    ]
                );
            } else {
                $db->execute(
                    "UPDATE payments SET amount=?, tt_charge_kwd=?, date=?, account_id=?, notes=?, party_id=?
                     WHERE id=? AND COALESCE(warehouse_id, 1) = ?",
                    [
                        $newAmount,
                        $newCharge,
                        $newDate,
                        $newAccountId,
                        $newNotes,
                        $finalPartyId,
                        $id,
                        $payWh,
                    ]
                );
            }

            // Update linked sale/purchase balances when amount changes (warehouse-scoped)
            // Skip invoice SUM path when ref was cleared (FIFO rebuild handles allocation).
            if ($amountChanged && (int) ($payment['ref_id'] ?? 0) > 0 && !$clearRef) {
                $whId = Auth::warehouseId();
                if ($payment['ref_type'] === 'sale') {
                    $sale = $db->fetchOne("SELECT grand_total FROM sales WHERE id = ? AND warehouse_id = ?", [$payment['ref_id'], $whId]);
                    if ($sale) {
                        $totalPaid = (float)($db->fetchOne("SELECT SUM(amount) as tot FROM payments WHERE ref_type = 'sale' AND ref_id = ? AND status = 'active'", [$payment['ref_id']])['tot'] ?? 0);
                        // Invoice AR = grand − paid (returns are party ledger credits only)
                        $newBalance = max(0, (float)$sale['grand_total'] - $totalPaid);
                        $newStatus  = $newBalance < 0.001 ? 'paid' : ($totalPaid > 0 ? 'partial' : 'confirmed');
                        
                        $db->execute(
                            "UPDATE sales SET paid_amount = ?, balance = ?, status = ? WHERE id = ? AND warehouse_id = ?",
                            [$totalPaid, $newBalance, $newStatus, $payment['ref_id'], $whId]
                        );
                    }
                } elseif ($payment['ref_type'] === 'purchase') {
                    $purch = $db->fetchOne("SELECT grand_total FROM purchases WHERE id = ? AND warehouse_id = ?", [$payment['ref_id'], $whId]);
                    if ($purch) {
                        $totalPaid = (float)($db->fetchOne("SELECT SUM(amount) as tot FROM payments WHERE ref_type = 'purchase' AND ref_id = ? AND status = 'active'", [$payment['ref_id']])['tot'] ?? 0);
                        $returnsTot = (float)($db->fetchOne("SELECT SUM(grand_total) as tot FROM `returns` WHERE ref_id = ? AND type = 'purchase_return' AND status = 'approved'", [$payment['ref_id']])['tot'] ?? 0);
                        
                        $newBalance = max(0, (float)$purch['grand_total'] - $totalPaid - $returnsTot);
                        $newStatus  = $newBalance < 0.001 ? 'paid' : ($totalPaid > 0 ? 'partial' : 'confirmed');
                        
                        $db->execute(
                            "UPDATE purchases SET paid_amount = ?, balance = ?, status = ? WHERE id = ? AND warehouse_id = ?",
                            [$totalPaid, $newBalance, $newStatus, $payment['ref_id'], $whId]
                        );
                    }
                }
            }

            if ($unlockedPoAdvance) {
                $this->syncUnlockedPoAdvance(
                    $db,
                    (int) ($payment['ref_id'] ?? 0),
                    $finalPartyId,
                    (int) $newAccountId,
                    $payWh
                );
                $db->execute(
                    "UPDATE payments SET amount = ? WHERE id = ? AND ref_type = 'purchase_order'",
                    [$newAmount, $id]
                );
                $storedPay = $db->fetchOne('SELECT amount FROM payments WHERE id = ?', [$id]);
                $storedAmount = round((float) ($storedPay['amount'] ?? 0), 3);
                if (abs($storedAmount - $newAmount) > 0.001) {
                    throw new \Exception('The payment amount did not save. Open the receipt and try again.');
                }
            }

            $db->commit();
            $paymentSaved = true;

            $rebuildWarned = false;
            // Rebuild FIFO invoice allocation for affected parties (standalone receipts use party FIFO, not ref_id alone)
            if (($amountChanged || $partyChanged) && !$unlockedPoAdvance) {
                $whId = (int) ($payment['warehouse_id'] ?? 0);
                if ($whId <= 0) {
                    $whId = (int) (Auth::warehouseId() ?? 0);
                }
                $rebuildErr = '';
                if ($oldPartyId > 0 && $whId > 0) {
                    $r = $this->paymentModel->rebuildFifoAllocationForParty($oldPartyId, $whId);
                    if ($r === false) {
                        $rebuildWarned = true;
                        $rebuildErr = $this->paymentModel->getLastError();
                    }
                }
                if ($partyChanged && $finalPartyId > 0 && $finalPartyId !== $oldPartyId && $whId > 0) {
                    $r = $this->paymentModel->rebuildFifoAllocationForParty($finalPartyId, $whId);
                    if ($r === false) {
                        $rebuildWarned = true;
                        $rebuildErr = $this->paymentModel->getLastError();
                    }
                }
                if ($rebuildWarned) {
                    error_log('Payment edit FIFO rebuild failed: ' . $rebuildErr);
                }
            }

            $logMsg = "Edited {$payment['payment_no']}";
            if ($amountChanged) {
                $logMsg .= " — Amount changed from " . number_format($oldAmount, 3) . " to " . number_format($newAmount, 3);
            }
            if ($partyChanged) {
                $newParty = $db->fetchOne("SELECT name FROM parties WHERE id = ?", [$finalPartyId]);
                $logMsg .= " — Party changed from {$payment['party_name']} to " . ($newParty['name'] ?? 'Unknown');
                if ($clearRef) {
                    $logMsg .= ' (cleared stale ref_id)';
                }
            }
            if ($rebuildWarned) {
                $logMsg .= ' [FIFO rebuild failed]';
            }
            $this->logActivity('edit_payment', 'payments', $id, $logMsg);
            self::clearDashboardCache((int) ($payment['warehouse_id'] ?? 0));
            require_once __DIR__ . '/../services/SalesJournal.php';
            SalesJournal::paymentSaved($db, $id);
            if ($rebuildWarned) {
                $this->flash(
                    'warning',
                    "Payment {$payment['payment_no']} updated, but invoice allocation rebuild failed"
                    . ($rebuildErr !== '' ? (': ' . $rebuildErr) : '.')
                    . ' Use Party Master → Admin: rebuild invoice allocation.'
                );
            } else {
                $amountNote = ($unlockedPoAdvance && $amountChanged)
                    ? (' Amount is now ' . number_format($newAmount, 3) . '.')
                    : '';
                $this->flash('success', "Payment {$payment['payment_no']} updated." . $amountNote);
            }

        } catch (\Exception $e) {
            $db->rollBack();
            $this->flash('error', 'Failed to update: ' . $e->getMessage());
        }

        $returnAccountId = $this->inputInt('return_account_id') ?: $this->inputInt('return_account_id', 0, 'get');

        // Redirect to print if requested (uses Default Print: A5 or Thermal)
        if ($paymentSaved && $this->input('print_after_save') === '1') {
            if (Auth::printTemplate() === 'thermal') {
                $this->redirect("?page=payments&action=thermalPrint&id={$id}&thermal=1&autoprint=1");
                return;
            }
            $this->redirect("?page=payments&action=print&id={$id}&autoprint=1");
            return;
        }

        if ($returnAccountId > 0) {
            $this->redirect('?page=accounts&account_id=' . $returnAccountId);
            return;
        }

        $returnPoId = $this->inputInt('return_po');
        $returnPoMatches = $returnPoId > 0
            && (string) ($payment['ref_type'] ?? '') === 'purchase_order'
            && (int) ($payment['ref_id'] ?? 0) === $returnPoId;
        if ($returnPoMatches && $paymentSaved) {
            $this->redirect('?page=purchaseorders&action=show&id=' . $returnPoId);
            return;
        }
        if ($returnPoMatches && !$paymentSaved) {
            $this->redirect('?page=payments&action=edit&id=' . $id . '&return_po=' . $returnPoId);
            return;
        }

        $this->redirect("?page=payments&action=detail&id={$id}");
    }

    /** Why a PO advance row cannot be opened for edit. Empty status means the PO join missed. */
    private function poAdvanceLockMessage(array $payment): string {
        $poNo = trim((string) ($payment['po_no'] ?? ''));
        $label = $poNo !== '' ? $poNo : 'This purchase order';
        $status = (string) ($payment['po_status'] ?? '');
        if ($status === 'converted') {
            return $label . ' is already a purchase invoice. Editing this advance would change the supplier bill and stock cost.';
        }
        if ($status === 'cancelled') {
            return $label . ' is cancelled. This amount is supplier credit, not an open advance.';
        }
        if ($status === '') {
            return 'This payment is not linked to an open purchase order.';
        }
        return $label . ' is not an open purchase order, so this advance cannot be edited.';
    }

    /**
     * Extra block for a draft/paid PO whose cash is already in stock or on a live invoice.
     * Returns null when the advance is still only a posted PO payment.
     */
    private function openPoAdvanceEditBlock($db, array $payment): ?string {
        $poId = (int) ($payment['ref_id'] ?? 0);
        $poNo = trim((string) ($payment['po_no'] ?? ''));
        $label = $poNo !== '' ? $poNo : 'This purchase order';
        if ($poId <= 0) {
            return 'This payment is not linked to an open purchase order.';
        }
        $applied = $db->fetchOne(
            "SELECT s.shipment_no
             FROM shipment_purchase_orders spo
             JOIN shipments s ON s.id = spo.shipment_id
             WHERE spo.po_id = ? AND s.status = 'applied'
             LIMIT 1",
            [$poId]
        );
        if ($applied) {
            $shipNo = trim((string) ($applied['shipment_no'] ?? ''));
            $where = $shipNo !== '' ? ' (' . $shipNo . ')' : '';
            return 'Goods on ' . $label . ' were received' . $where . '. Landed cost is already on stock, so this advance cannot be edited.';
        }
        $po = $db->fetchOne(
            'SELECT converted_to FROM purchase_orders WHERE id = ?',
            [$poId]
        );
        $convertedTo = (int) ($po['converted_to'] ?? 0);
        if ($convertedTo > 0) {
            $purchase = $db->fetchOne(
                'SELECT invoice_no, status FROM purchases WHERE id = ?',
                [$convertedTo]
            );
            if ($purchase && (string) ($purchase['status'] ?? '') !== 'cancelled') {
                $inv = trim((string) ($purchase['invoice_no'] ?? ''));
                return $label . ' is linked to purchase invoice' . ($inv !== '' ? ' ' . $inv : '') . '. Edit that invoice instead of this advance.';
            }
        }
        return null;
    }

    /**
     * Keep an open PO's paid amount, KWD total, account, and status aligned with its Payment Out rows.
     * Supplier and warehouse stay. A foreign order's line KWD follows the bank amount.
     *
     * @throws \Exception
     */
    private function syncUnlockedPoAdvance($db, int $poId, int $partyId, int $accountId, int $paymentWarehouseId): void {
        if ($poId <= 0) {
            throw new \Exception('This payment is not linked to an open purchase order.');
        }
        $po = $db->fetchOne(
            "SELECT id, po_no, status, subtotal_kwd, other_charges_kwd, adjustment_kwd,
                    party_id, warehouse_id, converted_to
             FROM purchase_orders WHERE id = ? FOR UPDATE",
            [$poId]
        );
        if (!$po) {
            throw new \Exception('This payment is not linked to an open purchase order.');
        }
        $poNo = trim((string) ($po['po_no'] ?? ''));
        $label = $poNo !== '' ? $poNo : 'This purchase order';
        $status = (string) ($po['status'] ?? '');
        if ($status === 'converted') {
            throw new \Exception($label . ' is already a purchase invoice. Editing this advance would change the supplier bill and stock cost.');
        }
        if ($status === 'cancelled') {
            throw new \Exception($label . ' is cancelled. This amount is supplier credit, not an open advance.');
        }
        if (!in_array($status, ['draft', 'paid'], true)) {
            throw new \Exception($label . ' is not an open purchase order, so this advance cannot be edited.');
        }
        $poWh = (int) ($po['warehouse_id'] ?? 0);
        if ($poWh <= 0) {
            throw new \Exception($label . ' has no branch.');
        }
        $sessionWh = (int) (Auth::warehouseId() ?? 0);
        if ($poWh > 0 && $sessionWh > 0 && $poWh !== $sessionWh) {
            throw new \Exception($label . ' is on a different branch.');
        }
        if ($paymentWarehouseId > 0 && $poWh > 0 && $paymentWarehouseId !== $poWh) {
            throw new \Exception('This payment is on a different branch from ' . $label . '.');
        }
        if ((int) ($po['party_id'] ?? 0) !== $partyId) {
            throw new \Exception('This advance stays with the supplier on ' . $label . '.');
        }
        $applied = $db->fetchOne(
            "SELECT s.shipment_no
             FROM shipment_purchase_orders spo
             JOIN shipments s ON s.id = spo.shipment_id
             WHERE spo.po_id = ? AND s.status = 'applied'
             LIMIT 1",
            [$poId]
        );
        if ($applied) {
            throw new \Exception('Goods on ' . $label . ' were received. Landed cost is already on stock, so this advance cannot be edited.');
        }
        $convertedTo = (int) ($po['converted_to'] ?? 0);
        if ($convertedTo > 0) {
            $purchase = $db->fetchOne(
                'SELECT invoice_no, status FROM purchases WHERE id = ?',
                [$convertedTo]
            );
            if ($purchase && (string) ($purchase['status'] ?? '') !== 'cancelled') {
                throw new \Exception($label . ' is linked to a purchase invoice. Edit that invoice instead of this advance.');
            }
        }

        $sum = round((float) ($db->fetchOne(
            "SELECT COALESCE(SUM(amount), 0) AS tot
             FROM payments
             WHERE ref_type = 'purchase_order' AND ref_id = ? AND status = 'active'
               AND COALESCE(warehouse_id, 1) = ?",
            [$poId, $poWh > 0 ? $poWh : $paymentWarehouseId]
        )['tot'] ?? 0), 3);
        $this->paymentModel->syncOpenPoCash($poId, $sum, $accountId, $poWh);
    }

    /**
     * Delete a mistaken payment row and reverse account + FIFO invoice effects.
     * Requires Payments → Delete permission (admins have all actions).
     */
    public function delete(): void {
        if (!$this->isPost()) {
            $this->redirect('?page=payments');
            return;
        }

        $id = $this->inputInt('id');
        if ($id <= 0) {
            $this->flash('error', 'Invalid payment.');
            $this->redirect('?page=payments');
            return;
        }

        $payment = $this->paymentModel->findFull($id);
        if (!$payment) {
            $this->flash('error', 'Payment not found.');
            $this->redirect('?page=payments');
            return;
        }

        $listUrl = $this->paymentsListUrlFor($payment);
        Auth::authorize($this->paymentPermModule($payment), 'delete');
        $this->assertPaymentBranch($payment);
        if (PaymentCollection::isActivelyCollected(Database::getInstance(), $id)) {
            $this->flash(
                'error',
                Auth::isAdmin()
                    ? 'Undo today\'s collection from Collect from salesman, then delete.'
                    : 'This receipt was already given to admin.'
            );
            $this->redirect($listUrl);
            return;
        }

        if (($payment['ref_type'] ?? '') === 'discount') {
            $this->flash('error', 'Remove discount-linked payments from the Discounts module.');
            $this->redirect($listUrl);
            return;
        }

        $ok = $this->paymentModel->deleteWithReversal($id);
        if ($ok) {
            require_once __DIR__ . '/../services/SalesJournal.php';
            SalesJournal::paymentDeleted(Database::getInstance(), $id);
            $this->logActivity('delete_payment', 'payments', $id, 'Deleted ' . ($payment['payment_no'] ?? ''));
            self::clearDashboardCache((int) ($payment['warehouse_id'] ?? 0));
            $this->flash('success', 'Payment ' . ($payment['payment_no'] ?? '') . ' deleted; balances reversed.');
        } else {
            $err = trim($this->paymentModel->getLastError());
            $this->flash('error', $err !== '' ? ('Could not delete: ' . $err) : 'Could not delete payment.');
        }

        $this->redirect($listUrl);
    }
}
