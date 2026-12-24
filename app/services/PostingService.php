<?php

/**
 * Shadow journal engine (IFRS Phase 2, Step 2.1).
 * Writes balanced debit/credit rows. Does not change cash, party, or stock balances.
 * Sales and purchase hooks start in later steps.
 */
class PostingService {

    private static ?bool $ready = null;

    public const MODES = ['off', 'shadow', 'live'];

    public static function ensureReady(Database $db): bool {
        if (self::$ready === true) {
            return true;
        }
        if (self::$ready === false) {
            return false;
        }

        try {
            require_once __DIR__ . '/ChartOfAccounts.php';
            if (!ChartOfAccounts::ensureReady($db)) {
                self::$ready = false;
                return false;
            }
            self::ensureTables($db);
            self::ensureModeSetting($db);
            self::$ready = true;
            return true;
        } catch (Throwable $e) {
            error_log('[ERP] PostingService ensureReady: ' . $e->getMessage());
            self::$ready = false;
            return false;
        }
    }

    public static function ensureTables(Database $db): void {
        $db->execute(
            "CREATE TABLE IF NOT EXISTS journal_entries (
                id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                entry_no         VARCHAR(20)  NOT NULL,
                entry_date       DATE         NOT NULL,
                branch_id        INT UNSIGNED NOT NULL,
                source_type      VARCHAR(40)  NOT NULL,
                source_id        INT UNSIGNED NOT NULL DEFAULT 0,
                source_version   INT UNSIGNED NOT NULL DEFAULT 1,
                description      VARCHAR(255) NOT NULL DEFAULT '',
                status           ENUM('posted','reversed') NOT NULL DEFAULT 'posted',
                reversal_of_id   INT UNSIGNED NULL,
                period_id        INT UNSIGNED NULL,
                created_by       INT UNSIGNED NULL,
                created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_journal_entry_no (entry_no),
                UNIQUE KEY uq_journal_source (source_type, source_id, source_version),
                INDEX idx_journal_date_branch (entry_date, branch_id, id),
                INDEX idx_journal_status (status, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $db->execute(
            "CREATE TABLE IF NOT EXISTS journal_lines (
                id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                entry_id           INT UNSIGNED NOT NULL,
                coa_id             INT UNSIGNED NOT NULL,
                debit              DECIMAL(15,3) NOT NULL DEFAULT 0.000,
                credit             DECIMAL(15,3) NOT NULL DEFAULT 0.000,
                party_id           INT UNSIGNED NULL,
                item_id            INT UNSIGNED NULL,
                money_account_id   INT UNSIGNED NULL,
                branch_id          INT UNSIGNED NOT NULL,
                fx_currency        VARCHAR(8) NULL,
                fx_amount          DECIMAL(15,3) NULL,
                fx_rate            DECIMAL(18,8) NULL,
                INDEX idx_journal_lines_entry (entry_id),
                INDEX idx_journal_lines_coa (coa_id, entry_id),
                INDEX idx_journal_lines_party (party_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $db->execute(
            "CREATE TABLE IF NOT EXISTS posting_errors (
                id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                source_type  VARCHAR(40)  NOT NULL,
                source_id    INT UNSIGNED NOT NULL DEFAULT 0,
                message      VARCHAR(500) NOT NULL,
                created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                resolved_at  TIMESTAMP    NULL,
                INDEX idx_posting_errors_open (resolved_at, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    public static function mode(Database $db): string {
        $row = $db->fetchOne("SELECT value FROM settings WHERE key_name = 'journal_mode'");
        $mode = strtolower(trim((string) ($row['value'] ?? 'shadow')));
        return in_array($mode, self::MODES, true) ? $mode : 'shadow';
    }

    /**
     * Check debit/credit lines without writing.
     *
     * @param list<array<string,mixed>> $lines
     * @return array{ok:bool,error?:string,debit:string,credit:string}
     */
    public static function validateLines(array $lines): array {
        if (count($lines) < 2) {
            return ['ok' => false, 'error' => 'A journal entry needs at least two lines.', 'debit' => '0.000', 'credit' => '0.000'];
        }

        $debitFils = 0;
        $creditFils = 0;
        foreach ($lines as $i => $line) {
            $coaId = (int) ($line['coa_id'] ?? 0);
            if ($coaId <= 0) {
                return ['ok' => false, 'error' => 'Line ' . ($i + 1) . ' has no chart account.', 'debit' => '0.000', 'credit' => '0.000'];
            }
            $debit = self::toFils($line['debit'] ?? 0);
            $credit = self::toFils($line['credit'] ?? 0);
            if ($debit < 0 || $credit < 0) {
                return ['ok' => false, 'error' => 'Line ' . ($i + 1) . ' cannot be negative.', 'debit' => '0.000', 'credit' => '0.000'];
            }
            if ($debit > 0 && $credit > 0) {
                return ['ok' => false, 'error' => 'Line ' . ($i + 1) . ' cannot be both debit and credit.', 'debit' => '0.000', 'credit' => '0.000'];
            }
            if ($debit === 0 && $credit === 0) {
                return ['ok' => false, 'error' => 'Line ' . ($i + 1) . ' has no amount.', 'debit' => '0.000', 'credit' => '0.000'];
            }
            $debitFils += $debit;
            $creditFils += $credit;
        }

        $debit = self::filsToKwd($debitFils);
        $credit = self::filsToKwd($creditFils);
        if ($debitFils !== $creditFils) {
            return ['ok' => false, 'error' => 'Debit ' . $debit . ' does not equal credit ' . $credit . '.', 'debit' => $debit, 'credit' => $credit];
        }
        if ($debitFils === 0) {
            return ['ok' => false, 'error' => 'A journal entry cannot be zero.', 'debit' => $debit, 'credit' => $credit];
        }

        return ['ok' => true, 'debit' => $debit, 'credit' => $credit];
    }

    /**
     * Write one balanced entry. Never updates line amounts.
     *
     * @param array<string,mixed> $header
     * @param list<array<string,mixed>> $lines
     * @return array{ok:bool,skipped?:bool,id?:int,entry_no?:string,error?:string}
     */
    public static function post(Database $db, array $header, array $lines): array {
        if (!self::ensureReady($db)) {
            return ['ok' => false, 'error' => 'Journal tables are not ready.'];
        }
        require_once __DIR__ . '/ChartOfAccounts.php';
        if (self::mode($db) === 'off') {
            return ['ok' => true, 'skipped' => true];
        }

        $check = self::validateLines($lines);
        if (!$check['ok']) {
            return ['ok' => false, 'error' => (string) $check['error']];
        }

        $sourceType = strtolower(trim((string) ($header['source_type'] ?? '')));
        $sourceId = (int) ($header['source_id'] ?? 0);
        $sourceVersion = max(1, (int) ($header['source_version'] ?? 1));
        $entryDate = trim((string) ($header['entry_date'] ?? date('Y-m-d')));
        $branchId = (int) ($header['branch_id'] ?? 0);
        $description = trim((string) ($header['description'] ?? ''));
        $createdBy = isset($header['created_by']) ? (int) $header['created_by'] : null;
        $reversalOf = isset($header['reversal_of_id']) ? (int) $header['reversal_of_id'] : null;

        if ($sourceType === '' || !preg_match('/^[a-z0-9_]{1,40}$/', $sourceType)) {
            return ['ok' => false, 'error' => 'Journal source type is missing.'];
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate)) {
            return ['ok' => false, 'error' => 'Journal date is invalid.'];
        }
        if ($branchId <= 0) {
            return ['ok' => false, 'error' => 'Journal branch is missing.'];
        }

        foreach ($lines as $i => $line) {
            $coa = ChartOfAccounts::find($db, (int) $line['coa_id']);
            if (!$coa || empty($coa['is_active'])) {
                return ['ok' => false, 'error' => 'Line ' . ($i + 1) . ' uses a missing or inactive chart account.'];
            }
        }

        $existing = $db->fetchOne(
            'SELECT id, entry_no FROM journal_entries
             WHERE source_type = ? AND source_id = ? AND source_version = ?',
            [$sourceType, $sourceId, $sourceVersion]
        );
        if ($existing) {
            return [
                'ok' => true,
                'id' => (int) $existing['id'],
                'entry_no' => (string) $existing['entry_no'],
            ];
        }

        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }

        try {
            $entryNo = self::nextEntryNo($db);
            $id = (int) $db->insert(
                'INSERT INTO journal_entries
                    (entry_no, entry_date, branch_id, source_type, source_id, source_version,
                     description, status, reversal_of_id, period_id, created_by)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [
                    $entryNo,
                    $entryDate,
                    $branchId,
                    $sourceType,
                    $sourceId,
                    $sourceVersion,
                    self::clip($description, 255),
                    'posted',
                    $reversalOf ?: null,
                    null,
                    $createdBy ?: null,
                ]
            );

            foreach ($lines as $line) {
                $db->insert(
                    'INSERT INTO journal_lines
                        (entry_id, coa_id, debit, credit, party_id, item_id, money_account_id,
                         branch_id, fx_currency, fx_amount, fx_rate)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                    [
                        $id,
                        (int) $line['coa_id'],
                        self::filsToKwd(self::toFils($line['debit'] ?? 0)),
                        self::filsToKwd(self::toFils($line['credit'] ?? 0)),
                        self::nullableId($line['party_id'] ?? null),
                        self::nullableId($line['item_id'] ?? null),
                        self::nullableId($line['money_account_id'] ?? null),
                        $branchId,
                        self::nullableText($line['fx_currency'] ?? null, 8),
                        isset($line['fx_amount']) && $line['fx_amount'] !== '' && $line['fx_amount'] !== null
                            ? self::filsToKwd(self::toFils($line['fx_amount']))
                            : null,
                        isset($line['fx_rate']) && $line['fx_rate'] !== '' && $line['fx_rate'] !== null
                            ? (string) $line['fx_rate']
                            : null,
                    ]
                );
            }

            if ($ownTx) {
                $db->commit();
            }

            return ['ok' => true, 'id' => $id, 'entry_no' => $entryNo];
        } catch (Throwable $e) {
            if ($ownTx) {
                $db->rollbackQuiet();
            }
            error_log('[ERP] PostingService post: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save the journal entry.'];
        }
    }

    /**
     * Shop saves call this later. A journal failure is stored and the shop save still succeeds.
     *
     * @param array<string,mixed> $header
     * @param list<array<string,mixed>> $lines
     * @return array{ok:bool,skipped?:bool,id?:int,entry_no?:string,error?:string}
     */
    public static function postSafe(Database $db, array $header, array $lines): array {
        try {
            $result = self::post($db, $header, $lines);
            if (!$result['ok']) {
                self::recordError(
                    $db,
                    (string) ($header['source_type'] ?? 'unknown'),
                    (int) ($header['source_id'] ?? 0),
                    (string) ($result['error'] ?? 'Posting failed.')
                );
            }
            return $result;
        } catch (Throwable $e) {
            self::recordError(
                $db,
                (string) ($header['source_type'] ?? 'unknown'),
                (int) ($header['source_id'] ?? 0),
                $e->getMessage()
            );
            return ['ok' => false, 'error' => 'Posting failed.'];
        }
    }

    /**
     * Reverse a posted entry by writing the opposite lines. Amounts on the old entry stay.
     *
     * @return array{ok:bool,id?:int,entry_no?:string,error?:string}
     */
    public static function reverse(Database $db, int $entryId, ?int $createdBy = null, string $reason = ''): array {
        if (!self::ensureReady($db)) {
            return ['ok' => false, 'error' => 'Journal tables are not ready.'];
        }
        if (self::mode($db) === 'off') {
            return ['ok' => false, 'error' => 'Journal mode is off.'];
        }

        $entry = self::findEntry($db, $entryId);
        if (!$entry) {
            return ['ok' => false, 'error' => 'Journal entry not found.'];
        }
        if (($entry['status'] ?? '') !== 'posted') {
            return ['ok' => false, 'error' => 'This entry is already reversed.'];
        }
        if (!empty($entry['reversal_of_id'])) {
            return ['ok' => false, 'error' => 'A reversing entry cannot be reversed again from this screen.'];
        }

        $lines = self::linesForEntry($db, $entryId);
        $flipped = [];
        foreach ($lines as $line) {
            $flipped[] = [
                'coa_id' => (int) $line['coa_id'],
                'debit' => $line['credit'],
                'credit' => $line['debit'],
                'party_id' => $line['party_id'],
                'item_id' => $line['item_id'],
                'money_account_id' => $line['money_account_id'],
                'fx_currency' => $line['fx_currency'],
                'fx_amount' => $line['fx_amount'],
                'fx_rate' => $line['fx_rate'],
            ];
        }

        $desc = 'Reversal of ' . $entry['entry_no'];
        if ($reason !== '') {
            $desc .= ' — ' . $reason;
        }

        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }

        try {
            $posted = self::post($db, [
                'entry_date' => date('Y-m-d'),
                'branch_id' => (int) $entry['branch_id'],
                'source_type' => 'reversal',
                'source_id' => $entryId,
                'source_version' => 1,
                'description' => $desc,
                'created_by' => $createdBy,
                'reversal_of_id' => $entryId,
            ], $flipped);

            if (!$posted['ok']) {
                if ($ownTx) {
                    $db->rollbackQuiet();
                }
                return $posted;
            }

            $db->execute(
                "UPDATE journal_entries SET status = 'reversed' WHERE id = ? AND status = 'posted'",
                [$entryId]
            );

            if ($ownTx) {
                $db->commit();
            }

            return $posted;
        } catch (Throwable $e) {
            if ($ownTx) {
                $db->rollbackQuiet();
            }
            error_log('[ERP] PostingService reverse: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not reverse the journal entry.'];
        }
    }

    public static function recordError(Database $db, string $sourceType, int $sourceId, string $message): void {
        try {
            if (!self::ensureReady($db)) {
                return;
            }
            $db->insert(
                'INSERT INTO posting_errors (source_type, source_id, message) VALUES (?,?,?)',
                [
                    self::clip($sourceType !== '' ? $sourceType : 'unknown', 40),
                    max(0, $sourceId),
                    self::clip($message, 500),
                ]
            );
        } catch (Throwable $e) {
            error_log('[ERP] PostingService recordError: ' . $e->getMessage());
        }
    }

    /** @return list<array<string,mixed>> */
    public static function listEntries(Database $db, int $branchId, int $limit = 50): array {
        $limit = max(1, min(100, $limit));
        return $db->fetchAll(
            "SELECT e.*,
                    (SELECT COALESCE(SUM(l.debit),0) FROM journal_lines l WHERE l.entry_id = e.id) AS debit_total,
                    (SELECT COALESCE(SUM(l.credit),0) FROM journal_lines l WHERE l.entry_id = e.id) AS credit_total
             FROM journal_entries e
             WHERE e.branch_id = ?
             ORDER BY e.entry_date DESC, e.id DESC
             LIMIT {$limit}",
            [$branchId]
        );
    }

    /** @return array<string,mixed>|null */
    public static function findEntry(Database $db, int $id): ?array {
        $row = $db->fetchOne('SELECT * FROM journal_entries WHERE id = ?', [$id]);
        return $row ?: null;
    }

    /** @return list<array<string,mixed>> */
    public static function linesForEntry(Database $db, int $entryId): array {
        return $db->fetchAll(
            'SELECT l.*, c.code, c.name_en
             FROM journal_lines l
             JOIN chart_of_accounts c ON c.id = l.coa_id
             WHERE l.entry_id = ?
             ORDER BY l.id',
            [$entryId]
        );
    }

    /** @return list<array<string,mixed>> */
    public static function openErrors(Database $db, int $limit = 50): array {
        $limit = max(1, min(100, $limit));
        return $db->fetchAll(
            "SELECT * FROM posting_errors
             WHERE resolved_at IS NULL
             ORDER BY id DESC
             LIMIT {$limit}"
        );
    }

    public static function resolveError(Database $db, int $id): void {
        $db->execute(
            'UPDATE posting_errors SET resolved_at = NOW() WHERE id = ? AND resolved_at IS NULL',
            [$id]
        );
    }

    /** @return array<string,mixed>|null */
    public static function findPostedSource(Database $db, string $sourceType, int $sourceId): ?array {
        if (!self::ensureReady($db) || $sourceId <= 0) {
            return null;
        }
        $row = $db->fetchOne(
            "SELECT * FROM journal_entries
             WHERE source_type = ? AND source_id = ? AND status = 'posted' AND reversal_of_id IS NULL
             ORDER BY id DESC LIMIT 1",
            [$sourceType, $sourceId]
        );
        return $row ?: null;
    }

    public static function nextSourceVersion(Database $db, string $sourceType, int $sourceId): int {
        $row = $db->fetchOne(
            'SELECT COALESCE(MAX(source_version), 0) AS v
             FROM journal_entries
             WHERE source_type = ? AND source_id = ?',
            [$sourceType, $sourceId]
        );
        return ((int) ($row['v'] ?? 0)) + 1;
    }

    /**
     * Reverse the current posted source, if any. Shop saves still succeed if this fails.
     *
     * @return array{ok:bool,skipped?:bool,id?:int,entry_no?:string,error?:string}
     */
    public static function reverseSourceSafe(Database $db, string $sourceType, int $sourceId, ?int $createdBy = null, string $reason = ''): array {
        try {
            $current = self::findPostedSource($db, $sourceType, $sourceId);
            if (!$current) {
                return ['ok' => true, 'skipped' => true];
            }
            $result = self::reverse($db, (int) $current['id'], $createdBy, $reason);
            if (!$result['ok']) {
                self::recordError($db, $sourceType, $sourceId, (string) ($result['error'] ?? 'Reverse failed.'));
            }
            return $result;
        } catch (Throwable $e) {
            self::recordError($db, $sourceType, $sourceId, $e->getMessage());
            return ['ok' => false, 'error' => 'Reverse failed.'];
        }
    }

    /**
     * Keep one live posted entry for a shop document. Edits reverse the old entry and post a new version.
     *
     * @param array<string,mixed> $header
     * @param list<array<string,mixed>> $lines
     * @return array{ok:bool,skipped?:bool,id?:int,entry_no?:string,error?:string}
     */
    public static function replaceSourceSafe(Database $db, array $header, array $lines): array {
        $sourceType = strtolower(trim((string) ($header['source_type'] ?? '')));
        $sourceId = (int) ($header['source_id'] ?? 0);
        $createdBy = isset($header['created_by']) ? (int) $header['created_by'] : null;

        try {
            if (!self::ensureReady($db)) {
                return ['ok' => false, 'error' => 'Journal tables are not ready.'];
            }
            if (self::mode($db) === 'off') {
                return ['ok' => true, 'skipped' => true];
            }

            $current = self::findPostedSource($db, $sourceType, $sourceId);
            if ($current && self::entryMatches($db, $current, $header, $lines)) {
                return [
                    'ok' => true,
                    'skipped' => true,
                    'id' => (int) $current['id'],
                    'entry_no' => (string) $current['entry_no'],
                ];
            }
            if ($current) {
                $reversed = self::reverse($db, (int) $current['id'], $createdBy, 'Document changed');
                if (!$reversed['ok']) {
                    self::recordError($db, $sourceType, $sourceId, (string) ($reversed['error'] ?? 'Could not reverse the old entry.'));
                    return $reversed;
                }
            }

            $header['source_version'] = self::nextSourceVersion($db, $sourceType, $sourceId);
            return self::postSafe($db, $header, $lines);
        } catch (Throwable $e) {
            self::recordError($db, $sourceType !== '' ? $sourceType : 'unknown', $sourceId, $e->getMessage());
            return ['ok' => false, 'error' => 'Posting failed.'];
        }
    }

    /**
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $header
     * @param list<array<string,mixed>> $lines
     */
    private static function entryMatches(Database $db, array $entry, array $header, array $lines): bool {
        if ((string) ($entry['entry_date'] ?? '') !== (string) ($header['entry_date'] ?? '')) {
            return false;
        }
        if ((string) ($entry['description'] ?? '') !== (string) ($header['description'] ?? '')) {
            return false;
        }
        $old = [];
        foreach (self::linesForEntry($db, (int) $entry['id']) as $line) {
            $old[] = (int) $line['coa_id'] . ':' . self::filsToKwd(self::toFils($line['debit'])) . ':' . self::filsToKwd(self::toFils($line['credit']));
        }
        $new = [];
        foreach ($lines as $line) {
            $new[] = (int) ($line['coa_id'] ?? 0) . ':' . self::filsToKwd(self::toFils($line['debit'] ?? 0)) . ':' . self::filsToKwd(self::toFils($line['credit'] ?? 0));
        }
        sort($old);
        sort($new);
        return $old === $new;
    }

    /**
     * Admin engine check: refuse an unbalanced entry, post a 0.001 test, then reverse it.
     *
     * @return array{ok:bool,message:string}
     */
    public static function runEngineCheck(Database $db, int $branchId, ?int $createdBy): array {
        if (!self::ensureReady($db)) {
            return ['ok' => false, 'message' => 'Journal tables are not ready.'];
        }

        $cash = ChartOfAccounts::findByCode($db, '1110');
        $equity = ChartOfAccounts::findByCode($db, '3900');
        if (!$cash || !$equity) {
            return ['ok' => false, 'message' => 'Chart accounts 1110 and 3900 are required for the check.'];
        }

        $bad = self::validateLines([
            ['coa_id' => (int) $cash['id'], 'debit' => '0.001', 'credit' => '0'],
            ['coa_id' => (int) $equity['id'], 'debit' => '0', 'credit' => '0.002'],
        ]);
        if ($bad['ok']) {
            return ['ok' => false, 'message' => 'Unbalanced entry was not refused.'];
        }

        $version = (int) ($db->fetchOne(
            "SELECT COALESCE(MAX(source_version),0) AS v FROM journal_entries WHERE source_type = 'engine_check'"
        )['v'] ?? 0) + 1;

        $posted = self::post($db, [
            'entry_date' => date('Y-m-d'),
            'branch_id' => $branchId,
            'source_type' => 'engine_check',
            'source_id' => 1,
            'source_version' => $version,
            'description' => 'Engine check — not a shop transaction',
            'created_by' => $createdBy,
        ], [
            ['coa_id' => (int) $cash['id'], 'debit' => '0.001', 'credit' => '0'],
            ['coa_id' => (int) $equity['id'], 'debit' => '0', 'credit' => '0.001'],
        ]);
        if (!$posted['ok'] || empty($posted['id'])) {
            return ['ok' => false, 'message' => (string) ($posted['error'] ?? 'Balanced test entry failed.')];
        }

        $reversed = self::reverse($db, (int) $posted['id'], $createdBy, 'Engine check');
        if (!$reversed['ok']) {
            return ['ok' => false, 'message' => (string) ($reversed['error'] ?? 'Reverse failed.')];
        }

        return [
            'ok' => true,
            'message' => 'Engine check passed. Unbalanced lines were refused. Test entry '
                . $posted['entry_no'] . ' was reversed by ' . ($reversed['entry_no'] ?? '') . '.',
        ];
    }

    private static function ensureModeSetting(Database $db): void {
        $row = $db->fetchOne("SELECT value FROM settings WHERE key_name = 'journal_mode'");
        if ($row) {
            return;
        }
        $db->execute(
            "INSERT INTO settings (key_name, value) VALUES ('journal_mode', 'shadow')"
        );
    }

    private static function nextEntryNo(Database $db): string {
        $row = $db->fetchOne('SELECT entry_no FROM journal_entries ORDER BY id DESC LIMIT 1');
        $n = 1;
        if ($row && preg_match('/(\d+)$/', (string) $row['entry_no'], $m)) {
            $n = ((int) $m[1]) + 1;
        }
        return 'JE-' . str_pad((string) $n, 6, '0', STR_PAD_LEFT);
    }

    private static function toFils(mixed $amount): int {
        return (int) round(((float) $amount) * 1000);
    }

    private static function filsToKwd(int $fils): string {
        return number_format($fils / 1000, 3, '.', '');
    }

    private static function nullableId(mixed $value): ?int {
        $id = (int) $value;
        return $id > 0 ? $id : null;
    }

    private static function clip(string $text, int $max): string {
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, $max);
        }
        return substr($text, 0, $max);
    }

    private static function nullableText(mixed $value, int $max): ?string {
        $text = trim((string) $value);
        return $text === '' ? null : self::clip($text, $max);
    }
}
