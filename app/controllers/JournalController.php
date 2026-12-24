<?php

require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../services/ChartOfAccounts.php';
require_once __DIR__ . '/../services/PostingService.php';

class JournalController extends BaseController {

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

        $branchId = (int) Auth::warehouseId();
        $entries  = PostingService::listEntries($this->db, $branchId);
        $errors   = PostingService::openErrors($this->db);
        $mode     = PostingService::mode($this->db);

        $pageTitle = 'Journal';
        $page      = 'journal';

        ob_start();
        include __DIR__ . '/../views/journal/index.php';
        $content = ob_get_clean();
        include __DIR__ . '/../views/layout.php';
    }

    public function view(): void {
        $this->requireAdmin();
        if (!$this->ready()) {
            return;
        }

        $id = $this->inputInt('id', 0, 'get');
        $entry = $id > 0 ? PostingService::findEntry($this->db, $id) : null;
        if (!$entry || (int) $entry['branch_id'] !== (int) Auth::warehouseId()) {
            $this->flash('error', 'Journal entry not found.');
            $this->redirect('?page=journal');
        }

        $lines = PostingService::linesForEntry($this->db, $id);
        $pageTitle = 'Journal ' . $entry['entry_no'];
        $page      = 'journal';

        ob_start();
        include __DIR__ . '/../views/journal/view.php';
        $content = ob_get_clean();
        include __DIR__ . '/../views/layout.php';
    }

    public function reverse(): void {
        $this->requireAdmin();
        if (!$this->isPost() || !$this->ready()) {
            $this->redirect('?page=journal');
        }

        $id = $this->inputInt('id');
        $entry = $id > 0 ? PostingService::findEntry($this->db, $id) : null;
        if (!$entry || (int) $entry['branch_id'] !== (int) Auth::warehouseId()) {
            $this->flash('error', 'Journal entry not found.');
            $this->redirect('?page=journal');
        }

        $result = PostingService::reverse($this->db, $id, Auth::id(), 'Admin reverse');
        $this->flash(
            $result['ok'] ? 'success' : 'error',
            $result['ok']
                ? ('Reversed by ' . ($result['entry_no'] ?? 'a new entry') . '. The old lines were not edited.')
                : (string) ($result['error'] ?? 'Could not reverse.')
        );
        $this->redirect('?page=journal&action=view&id=' . $id);
    }

    public function check(): void {
        $this->requireAdmin();
        if (!$this->isPost() || !$this->ready()) {
            $this->redirect('?page=journal');
        }

        $result = PostingService::runEngineCheck($this->db, (int) Auth::warehouseId(), Auth::id());
        $this->flash($result['ok'] ? 'success' : 'error', $result['message']);
        $this->redirect('?page=journal');
    }

    public function resolveError(): void {
        $this->requireAdmin();
        if (!$this->isPost() || !$this->ready()) {
            $this->redirect('?page=journal');
        }

        $id = $this->inputInt('id');
        if ($id > 0) {
            PostingService::resolveError($this->db, $id);
            $this->flash('success', 'Posting error marked resolved.');
        }
        $this->redirect('?page=journal');
    }

    private function requireAdmin(): void {
        if (!Auth::isAdmin()) {
            $this->flash('error', 'Only an admin can open the journal.');
            $this->redirect('?page=dashboard');
        }
    }

    private function ready(): bool {
        if (PostingService::ensureReady($this->db)) {
            return true;
        }
        $this->flash('error', 'Could not prepare the journal. Check the database.');
        $this->redirect('?page=dashboard');
        return false;
    }
}
