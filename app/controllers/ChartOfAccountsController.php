<?php

require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../services/ChartOfAccounts.php';

class ChartOfAccountsController extends BaseController {

    private Database $db;

    public function __construct() {
        parent::__construct();
        $this->db = Database::getInstance();
    }

    public function index(): void {
        $this->requireAdmin();
        if (!$this->ready()) {
            return;
        }

        $accounts = ChartOfAccounts::listAll($this->db);
        $editId   = $this->inputInt('edit', 0, 'get');
        $editing  = $editId > 0 ? ChartOfAccounts::find($this->db, $editId) : null;
        $showForm = $this->input('new', '', 'get') === '1' || $editing !== null;
        $mapping  = ChartOfAccounts::mappingCheck($this->db);

        $pageTitle = 'Chart of Accounts';
        $page      = 'coa';

        ob_start();
        include __DIR__ . '/../views/coa/index.php';
        $content = ob_get_clean();
        include __DIR__ . '/../views/layout.php';
    }

    public function store(): void {
        $this->requireAdmin();
        if (!$this->isPost() || !$this->ready()) {
            $this->redirect('?page=coa');
        }

        $result = ChartOfAccounts::save($this->db, $this->formData());
        $this->flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Account added.' : (string) $result['error']);
        $this->redirect('?page=coa');
    }

    public function update(): void {
        $this->requireAdmin();
        if (!$this->isPost() || !$this->ready()) {
            $this->redirect('?page=coa');
        }

        $id = $this->inputInt('id');
        $result = ChartOfAccounts::save($this->db, $this->formData(), $id);
        $this->flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Account updated.' : (string) $result['error']);
        $this->redirect('?page=coa');
    }

    public function deactivate(): void {
        $this->requireAdmin();
        if (!$this->isPost() || !$this->ready()) {
            $this->redirect('?page=coa');
        }

        $id = $this->inputInt('id');
        $result = ChartOfAccounts::setActive($this->db, $id, false);
        $this->flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Account deactivated.' : (string) $result['error']);
        $this->redirect('?page=coa');
    }

    public function activate(): void {
        $this->requireAdmin();
        if (!$this->isPost() || !$this->ready()) {
            $this->redirect('?page=coa');
        }

        $id = $this->inputInt('id');
        $result = ChartOfAccounts::setActive($this->db, $id, true);
        $this->flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Account activated.' : (string) $result['error']);
        $this->redirect('?page=coa');
    }

    public function mapping(): void {
        $this->requireAdmin();
        if (!$this->ready()) {
            return;
        }

        ChartOfAccounts::mapUnmapped($this->db);
        $mapping = ChartOfAccounts::mappingCheck($this->db);
        $coaChoices = ChartOfAccounts::listAll($this->db, true);

        $pageTitle = 'Mapping check';
        $page      = 'coa';

        ob_start();
        include __DIR__ . '/../views/coa/mapping.php';
        $content = ob_get_clean();
        include __DIR__ . '/../views/layout.php';
    }

    public function saveMapping(): void {
        $this->requireAdmin();
        if (!$this->isPost() || !$this->ready()) {
            $this->redirect('?page=coa&action=mapping');
        }

        $kind = strtolower(trim($this->input('kind')));
        $id   = $this->inputInt('id');
        $coa  = $this->inputInt('coa_id');
        if ($id <= 0 || $coa <= 0 || !ChartOfAccounts::find($this->db, $coa)) {
            $this->flash('error', 'Choose a chart account.');
            $this->redirect('?page=coa&action=mapping');
        }

        if ($kind === 'money') {
            ChartOfAccounts::mapMoneyAccount($this->db, $id, $coa);
        } elseif ($kind === 'expense') {
            ChartOfAccounts::mapExpenseCategory($this->db, $id, $coa);
        } elseif ($kind === 'party') {
            ChartOfAccounts::mapParty($this->db, $id, $coa);
        } elseif ($kind === 'item') {
            ChartOfAccounts::mapItemCategory($this->db, $id, $coa);
        } else {
            $this->flash('error', 'Unknown mapping type.');
            $this->redirect('?page=coa&action=mapping');
        }

        $this->flash('success', 'Mapping saved.');
        $this->redirect('?page=coa&action=mapping');
    }

    public function print(): void {
        $this->requireAdmin();
        if (!$this->ready()) {
            return;
        }

        $accounts = ChartOfAccounts::listAll($this->db);
        $settings = self::getSettings();
        $companyName = (string) ($settings['company_name'] ?? PDF_COMPANY_NAME);
        include __DIR__ . '/../views/coa/print.php';
    }

    private function requireAdmin(): void {
        if (!Auth::isAdmin()) {
            $this->flash('error', 'Only an admin can open the chart of accounts.');
            $this->redirect('?page=dashboard');
        }
    }

    private function ready(): bool {
        if (ChartOfAccounts::ensureReady($this->db)) {
            return true;
        }
        $this->flash('error', 'Could not prepare the chart of accounts. Check the database.');
        $this->redirect('?page=dashboard');
        return false;
    }

    /** @return array<string,mixed> */
    private function formData(): array {
        return [
            'code' => $this->input('code'),
            'name_en' => $this->input('name_en'),
            'name_ar' => $this->input('name_ar'),
            'type' => $this->input('type'),
            'subtype' => $this->input('subtype'),
            'normal_side' => $this->input('normal_side'),
            'is_control' => $this->input('is_control') === '1',
            'allow_manual_posting' => $this->input('allow_manual_posting') === '1',
        ];
    }
}
