<?php

/**
 * Chart of accounts and mapping of existing ERP records.
 * Does not post journals or change cash, party, or stock balances.
 */
class ChartOfAccounts {

    private static ?bool $ready = null;

    /** @var list<string> */
    public const TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];

    public static function ensureReady(Database $db): bool {
        if (self::$ready === true) {
            return true;
        }
        if (self::$ready === false) {
            return false;
        }

        try {
            self::ensureTable($db);
            self::seedIfEmpty($db);
            self::ensureMappingColumns($db);
            self::mapUnmapped($db);
            self::$ready = true;
            return true;
        } catch (Throwable $e) {
            error_log('[ERP] ChartOfAccounts ensureReady: ' . $e->getMessage());
            self::$ready = false;
            return false;
        }
    }

    public static function ensureTable(Database $db): void {
        $db->execute(
            "CREATE TABLE IF NOT EXISTS chart_of_accounts (
                id                    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                code                  VARCHAR(10)  NOT NULL,
                name_en               VARCHAR(150) NOT NULL,
                name_ar               VARCHAR(150) NULL,
                type                  ENUM('asset','liability','equity','income','expense') NOT NULL,
                subtype               VARCHAR(40)  NULL,
                parent_id             INT UNSIGNED NULL,
                normal_side           ENUM('D','C') NOT NULL,
                is_control            TINYINT(1)   NOT NULL DEFAULT 0,
                allow_manual_posting  TINYINT(1)   NOT NULL DEFAULT 1,
                qayd_tag              VARCHAR(120) NULL,
                is_active             TINYINT(1)   NOT NULL DEFAULT 1,
                created_at            TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at            TIMESTAMP    NULL ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_coa_code (code),
                INDEX idx_coa_type_active (type, is_active, code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    public static function seedIfEmpty(Database $db): void {
        $count = (int) ($db->fetchOne('SELECT COUNT(*) AS c FROM chart_of_accounts')['c'] ?? 0);
        if ($count > 0) {
            return;
        }
        foreach (self::seedRows() as $row) {
            $db->insert(
                'INSERT INTO chart_of_accounts
                    (code, name_en, name_ar, type, subtype, normal_side, is_control, allow_manual_posting, is_active)
                 VALUES (?,?,?,?,?,?,?,?,1)',
                [
                    $row['code'],
                    $row['name_en'],
                    $row['name_ar'],
                    $row['type'],
                    $row['subtype'],
                    $row['normal_side'],
                    $row['is_control'],
                    $row['allow_manual_posting'],
                ]
            );
        }
    }

    /** @return list<array<string,mixed>> */
    public static function listAll(Database $db, bool $activeOnly = false): array {
        $sql = 'SELECT * FROM chart_of_accounts';
        if ($activeOnly) {
            $sql .= ' WHERE is_active = 1';
        }
        $sql .= ' ORDER BY code ASC';
        return $db->fetchAll($sql);
    }

    public static function find(Database $db, int $id): ?array {
        if ($id <= 0) {
            return null;
        }
        $row = $db->fetchOne('SELECT * FROM chart_of_accounts WHERE id = ?', [$id]);
        return $row ?: null;
    }

    public static function findByCode(Database $db, string $code): ?array {
        $row = $db->fetchOne('SELECT * FROM chart_of_accounts WHERE code = ?', [$code]);
        return $row ?: null;
    }

    public static function idByCode(Database $db, string $code): int {
        $row = self::findByCode($db, $code);
        return $row ? (int) $row['id'] : 0;
    }

    /**
     * @param array<string,mixed> $data
     * @return array{ok:bool,error?:string,id?:int}
     */
    public static function save(Database $db, array $data, int $id = 0): array {
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        $nameEn = trim((string) ($data['name_en'] ?? ''));
        $nameAr = trim((string) ($data['name_ar'] ?? ''));
        $type = strtolower(trim((string) ($data['type'] ?? '')));
        $subtype = trim((string) ($data['subtype'] ?? ''));
        $side = strtoupper(trim((string) ($data['normal_side'] ?? '')));
        $isControl = !empty($data['is_control']) ? 1 : 0;
        $allowManual = array_key_exists('allow_manual_posting', $data)
            ? (!empty($data['allow_manual_posting']) ? 1 : 0)
            : 1;

        if ($code === '' || !preg_match('/^[0-9A-Z]{3,10}$/', $code)) {
            return ['ok' => false, 'error' => 'Account code must be 3–10 letters or numbers.'];
        }
        if ($nameEn === '') {
            return ['ok' => false, 'error' => 'English name is required.'];
        }
        if (!in_array($type, self::TYPES, true)) {
            return ['ok' => false, 'error' => 'Choose a valid account type.'];
        }
        if ($side !== 'D' && $side !== 'C') {
            $side = in_array($type, ['asset', 'expense'], true) ? 'D' : 'C';
        }

        $dup = $db->fetchOne(
            'SELECT id FROM chart_of_accounts WHERE code = ? AND id <> ? LIMIT 1',
            [$code, $id]
        );
        if ($dup) {
            return ['ok' => false, 'error' => 'That account code is already used.'];
        }

        if ($id > 0) {
            $existing = self::find($db, $id);
            if (!$existing) {
                return ['ok' => false, 'error' => 'Account not found.'];
            }
            $db->execute(
                'UPDATE chart_of_accounts
                 SET code=?, name_en=?, name_ar=?, type=?, subtype=?, normal_side=?,
                     is_control=?, allow_manual_posting=?
                 WHERE id=?',
                [$code, $nameEn, $nameAr !== '' ? $nameAr : null, $type, $subtype !== '' ? $subtype : null,
                    $side, $isControl, $allowManual, $id]
            );
            return ['ok' => true, 'id' => $id];
        }

        $newId = (int) $db->insert(
            'INSERT INTO chart_of_accounts
                (code, name_en, name_ar, type, subtype, normal_side, is_control, allow_manual_posting, is_active)
             VALUES (?,?,?,?,?,?,?,?,1)',
            [$code, $nameEn, $nameAr !== '' ? $nameAr : null, $type, $subtype !== '' ? $subtype : null,
                $side, $isControl, $allowManual]
        );
        return ['ok' => true, 'id' => $newId];
    }

    public static function setActive(Database $db, int $id, bool $active): array {
        $row = self::find($db, $id);
        if (!$row) {
            return ['ok' => false, 'error' => 'Account not found.'];
        }
        $db->execute('UPDATE chart_of_accounts SET is_active = ? WHERE id = ?', [$active ? 1 : 0, $id]);
        return ['ok' => true];
    }

    public static function isUsed(Database $db, int $id): bool {
        if ($id <= 0) {
            return false;
        }
        foreach (['accounts', 'expense_categories', 'parties', 'categories'] as $table) {
            if (!self::columnExists($db, $table, 'coa_id')) {
                continue;
            }
            $hit = $db->fetchOne("SELECT 1 FROM {$table} WHERE coa_id = ? LIMIT 1", [$id]);
            if ($hit) {
                return true;
            }
        }
        return false;
    }

    public static function mapUnmapped(Database $db): void {
        self::mapMoneyAccounts($db);
        self::mapExpenseCategories($db);
        self::mapParties($db);
        self::mapItemCategories($db);
    }

    public static function mapMoneyAccount(Database $db, int $accountId, ?int $coaId = null): void {
        if ($accountId <= 0 || !self::columnExists($db, 'accounts', 'coa_id')) {
            return;
        }
        $acc = $db->fetchOne('SELECT id, name, type FROM accounts WHERE id = ?', [$accountId]);
        if (!$acc) {
            return;
        }
        if ($coaId === null || $coaId <= 0) {
            $coaId = self::idByCode($db, self::defaultCodeForMoneyAccount($acc));
        }
        if ($coaId > 0) {
            $db->execute('UPDATE accounts SET coa_id = ? WHERE id = ?', [$coaId, $accountId]);
        }
    }

    public static function mapParty(Database $db, int $partyId, ?int $coaId = null): void {
        if ($partyId <= 0 || !self::columnExists($db, 'parties', 'coa_id')) {
            return;
        }
        $party = $db->fetchOne('SELECT id, name, type, party_code FROM parties WHERE id = ?', [$partyId]);
        if (!$party) {
            return;
        }
        if ($coaId === null || $coaId <= 0) {
            $coaId = self::idByCode($db, self::defaultCodeForParty($party));
        }
        if ($coaId > 0) {
            $db->execute('UPDATE parties SET coa_id = ? WHERE id = ?', [$coaId, $partyId]);
        }
    }

    public static function mapExpenseCategory(Database $db, int $categoryId, ?int $coaId = null): void {
        if ($categoryId <= 0 || !self::columnExists($db, 'expense_categories', 'coa_id')) {
            return;
        }
        $cat = $db->fetchOne('SELECT id, name FROM expense_categories WHERE id = ?', [$categoryId]);
        if (!$cat) {
            return;
        }
        if ($coaId === null || $coaId <= 0) {
            $coaId = self::idByCode($db, self::defaultCodeForExpenseCategory((string) $cat['name']));
        }
        if ($coaId > 0) {
            $db->execute('UPDATE expense_categories SET coa_id = ? WHERE id = ?', [$coaId, $categoryId]);
        }
    }

    public static function mapItemCategory(Database $db, int $categoryId, ?int $coaId = null): void {
        if ($categoryId <= 0 || !self::columnExists($db, 'categories', 'coa_id')) {
            return;
        }
        $cat = $db->fetchOne('SELECT id, name FROM categories WHERE id = ?', [$categoryId]);
        if (!$cat) {
            return;
        }
        if ($coaId === null || $coaId <= 0) {
            $coaId = self::idByCode($db, self::defaultCodeForItemCategory((string) $cat['name']));
        }
        if ($coaId > 0) {
            $db->execute('UPDATE categories SET coa_id = ? WHERE id = ?', [$coaId, $categoryId]);
        }
    }

    /**
     * @return array{
     *   money: list<array<string,mixed>>,
     *   expenses: list<array<string,mixed>>,
     *   parties: list<array<string,mixed>>,
     *   items: list<array<string,mixed>>,
     *   unmapped: array{money:int,expenses:int,parties:int,items:int,total:int}
     * }
     */
    public static function mappingCheck(Database $db): array {
        $money = self::columnExists($db, 'accounts', 'coa_id')
            ? $db->fetchAll(
                'SELECT a.id, a.name, a.type, a.coa_id, c.code AS coa_code, c.name_en AS coa_name
                 FROM accounts a
                 LEFT JOIN chart_of_accounts c ON c.id = a.coa_id
                 ORDER BY a.name ASC'
            )
            : [];
        $expenses = self::tableExists($db, 'expense_categories') && self::columnExists($db, 'expense_categories', 'coa_id')
            ? $db->fetchAll(
                'SELECT e.id, e.name, e.coa_id, c.code AS coa_code, c.name_en AS coa_name
                 FROM expense_categories e
                 LEFT JOIN chart_of_accounts c ON c.id = e.coa_id
                 ORDER BY e.name ASC'
            )
            : [];
        $parties = self::columnExists($db, 'parties', 'coa_id')
            ? $db->fetchAll(
                'SELECT p.id, p.name, p.type, p.party_code, p.coa_id, c.code AS coa_code, c.name_en AS coa_name
                 FROM parties p
                 LEFT JOIN chart_of_accounts c ON c.id = p.coa_id
                 ORDER BY p.name ASC'
            )
            : [];
        $items = self::columnExists($db, 'categories', 'coa_id')
            ? $db->fetchAll(
                'SELECT cat.id, cat.name, cat.coa_id, c.code AS coa_code, c.name_en AS coa_name
                 FROM categories cat
                 LEFT JOIN chart_of_accounts c ON c.id = cat.coa_id
                 ORDER BY cat.name ASC'
            )
            : [];

        $countUnmapped = static function (array $rows): int {
            $n = 0;
            foreach ($rows as $row) {
                if ((int) ($row['coa_id'] ?? 0) <= 0) {
                    $n++;
                }
            }
            return $n;
        };

        $unmapped = [
            'money'    => $countUnmapped($money),
            'expenses' => $countUnmapped($expenses),
            'parties'  => $countUnmapped($parties),
            'items'    => $countUnmapped($items),
        ];
        $unmapped['total'] = $unmapped['money'] + $unmapped['expenses'] + $unmapped['parties'] + $unmapped['items'];

        return [
            'money'    => $money,
            'expenses' => $expenses,
            'parties'  => $parties,
            'items'    => $items,
            'unmapped' => $unmapped,
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function moneyAccountChoices(Database $db): array {
        return $db->fetchAll(
            "SELECT id, code, name_en FROM chart_of_accounts
             WHERE is_active = 1 AND code LIKE '11%'
             ORDER BY code ASC"
        );
    }

    /** @return list<array<string,mixed>> */
    public static function expenseChoices(Database $db): array {
        return $db->fetchAll(
            "SELECT id, code, name_en FROM chart_of_accounts
             WHERE is_active = 1 AND type = 'expense'
             ORDER BY code ASC"
        );
    }

    private static function ensureMappingColumns(Database $db): void {
        self::addColumn($db, 'accounts', 'coa_id', 'INT UNSIGNED NULL');
        if (self::tableExists($db, 'expense_categories')) {
            self::addColumn($db, 'expense_categories', 'coa_id', 'INT UNSIGNED NULL');
        }
        self::addColumn($db, 'parties', 'coa_id', 'INT UNSIGNED NULL');
        self::addColumn($db, 'categories', 'coa_id', 'INT UNSIGNED NULL');
    }

    private static function mapMoneyAccounts(Database $db): void {
        if (!self::columnExists($db, 'accounts', 'coa_id')) {
            return;
        }
        $rows = $db->fetchAll('SELECT id, name, type FROM accounts WHERE coa_id IS NULL OR coa_id = 0');
        foreach ($rows as $row) {
            self::mapMoneyAccount($db, (int) $row['id']);
        }
    }

    private static function mapExpenseCategories(Database $db): void {
        if (!self::tableExists($db, 'expense_categories') || !self::columnExists($db, 'expense_categories', 'coa_id')) {
            return;
        }
        $rows = $db->fetchAll('SELECT id FROM expense_categories WHERE coa_id IS NULL OR coa_id = 0');
        foreach ($rows as $row) {
            self::mapExpenseCategory($db, (int) $row['id']);
        }
    }

    private static function mapParties(Database $db): void {
        if (!self::columnExists($db, 'parties', 'coa_id')) {
            return;
        }
        $rows = $db->fetchAll('SELECT id FROM parties WHERE coa_id IS NULL OR coa_id = 0');
        foreach ($rows as $row) {
            self::mapParty($db, (int) $row['id']);
        }
    }

    private static function mapItemCategories(Database $db): void {
        if (!self::columnExists($db, 'categories', 'coa_id')) {
            return;
        }
        $rows = $db->fetchAll('SELECT id FROM categories WHERE coa_id IS NULL OR coa_id = 0');
        foreach ($rows as $row) {
            self::mapItemCategory($db, (int) $row['id']);
        }
    }

    /** @param array<string,mixed> $acc */
    public static function defaultCodeForMoneyAccount(array $acc): string {
        $name = strtolower(trim((string) ($acc['name'] ?? '')));
        $type = strtolower(trim((string) ($acc['type'] ?? '')));

        if (str_contains($name, 'lite')) {
            return '1111';
        }
        if (str_contains($name, 'nbk')) {
            return '1120';
        }
        if (str_contains($name, 'cbk') || str_contains($name, 'tijari') || str_contains($name, 'al-tijari')) {
            return '1121';
        }
        if (str_contains($name, 'warba') || str_contains($name, 'knet')) {
            return str_contains($name, 'knet') && !str_contains($name, 'warba') ? '1140' : '1122';
        }
        if ($type === 'mobile_wallet' || str_contains($name, 'wallet')) {
            return '1130';
        }
        if ($type === 'bank') {
            return '1120';
        }
        return '1110';
    }

    /** @param array<string,mixed> $party */
    public static function defaultCodeForParty(array $party): string {
        $code = trim((string) ($party['party_code'] ?? ''));
        $name = strtolower(trim((string) ($party['name'] ?? '')));
        $type = strtolower(trim((string) ($party['type'] ?? '')));
        $partnerCode = defined('IMPORT_PARTNER_PARTY_CODE') ? (string) IMPORT_PARTNER_PARTY_CODE : '26058';

        if ($code === $partnerCode) {
            return '2130';
        }
        if (str_contains($name, 'union logistics')) {
            return '2120';
        }
        if ($type === 'freight_forwarder') {
            return '2110';
        }
        if ($type === 'supplier') {
            return '2100';
        }
        return '1200';
    }

    public static function defaultCodeForExpenseCategory(string $name): string {
        $n = strtolower($name);
        $rules = [
            '6100' => ['salary', 'salaries', 'wage', 'payroll', 'staff'],
            '6120' => ['visa', 'residen', 'moi', 'moh', 'moci', 'government', 'paci', 'municip'],
            '6200' => ['rent', 'lease'],
            '6300' => ['utilit', 'electric', 'water', 'telecom', 'internet', 'mobile bill', 'phone bill'],
            '6400' => ['market', 'advert', 'promo'],
            '6500' => ['bank charge', 'bank fee', 'tt fee', 'transfer fee'],
            '6510' => ['knet', 'commission', 'card fee'],
            '6600' => ['deliver', 'courier', 'local transport'],
            '6800' => ['over', 'short', 'shortage'],
        ];
        foreach ($rules as $code => $needles) {
            foreach ($needles as $needle) {
                if (str_contains($n, $needle)) {
                    return $code;
                }
            }
        }
        return '6900';
    }

    public static function defaultCodeForItemCategory(string $name): string {
        $n = strtolower($name);
        foreach (['phone', 'mobile', 'iphone', 'smartphone', 'handset'] as $needle) {
            if (str_contains($n, $needle)) {
                return '1400';
            }
        }
        return '1410';
    }

    private static function addColumn(Database $db, string $table, string $column, string $definition): void {
        if (!self::tableExists($db, $table) || self::columnExists($db, $table, $column)) {
            return;
        }
        $db->execute("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }

    private static function tableExists(Database $db, string $table): bool {
        $row = $db->fetchOne(
            'SELECT 1 FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$table]
        );
        return $row !== false;
    }

    private static function columnExists(Database $db, string $table, string $column): bool {
        $row = $db->fetchOne(
            'SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [$table, $column]
        );
        return $row !== false;
    }

    /**
     * @return list<array{code:string,name_en:string,name_ar:string,type:string,subtype:string,normal_side:string,is_control:int,allow_manual_posting:int}>
     */
    private static function seedRows(): array {
        $a = static function (
            string $code,
            string $en,
            string $ar,
            string $type,
            string $subtype,
            string $side,
            int $control = 0
        ): array {
            return [
                'code' => $code,
                'name_en' => $en,
                'name_ar' => $ar,
                'type' => $type,
                'subtype' => $subtype,
                'normal_side' => $side,
                'is_control' => $control,
                'allow_manual_posting' => $control ? 0 : 1,
            ];
        };

        return [
            $a('1110', 'Cash on hand – Main', 'نقد في الصندوق – الرئيسي', 'asset', 'current_asset', 'D'),
            $a('1111', 'Cash on hand – Lite', 'نقد في الصندوق – لايت', 'asset', 'current_asset', 'D'),
            $a('1120', 'Bank – NBK', 'بنك – الوطني', 'asset', 'current_asset', 'D'),
            $a('1121', 'Bank – CBK (Al-Tijari)', 'بنك – التجاري', 'asset', 'current_asset', 'D'),
            $a('1122', 'Bank – Warba', 'بنك – وربة', 'asset', 'current_asset', 'D'),
            $a('1130', 'Mobile wallets', 'محافظ إلكترونية', 'asset', 'current_asset', 'D'),
            $a('1140', 'KNET / card clearing', 'مقاصة كي نت / بطاقات', 'asset', 'current_asset', 'D'),
            $a('1200', 'Trade receivables – customers', 'ذمم مدينة – عملاء', 'asset', 'current_asset', 'D', 1),
            $a('1210', 'Allowance for doubtful receivables', 'مخصص ديون مشكوك فيها', 'asset', 'current_asset', 'C'),
            $a('1250', 'Employee advances', 'سلف موظفين', 'asset', 'current_asset', 'D'),
            $a('1300', 'Related-party receivables', 'ذمم أطراف ذات علاقة', 'asset', 'current_asset', 'D', 1),
            $a('1400', 'Inventory – phones', 'مخزون – هواتف', 'asset', 'current_asset', 'D', 1),
            $a('1410', 'Inventory – accessories', 'مخزون – إكسسوارات', 'asset', 'current_asset', 'D', 1),
            $a('1420', 'Goods in transit', 'بضاعة في الطريق', 'asset', 'current_asset', 'D'),
            $a('1430', 'Inventory write-down allowance', 'مخصص هبوط المخزون', 'asset', 'current_asset', 'C'),
            $a('1500', 'Supplier advances', 'دفعات مقدمة للموردين', 'asset', 'current_asset', 'D'),
            $a('1510', 'Prepayments and deposits', 'مصروفات مدفوعة مقدماً وتأمينات', 'asset', 'current_asset', 'D'),
            $a('1600', 'Furniture and shop fittings', 'أثاث وتجهيزات المحل', 'asset', 'noncurrent_asset', 'D'),
            $a('1610', 'Computers and equipment', 'أجهزة كمبيوتر ومعدات', 'asset', 'noncurrent_asset', 'D'),
            $a('1690', 'Accumulated depreciation', 'مجمع الإهلاك', 'asset', 'noncurrent_asset', 'C'),
            $a('1900', 'Inter-shop (Main ↔ Lite)', 'بين المحلين', 'asset', 'current_asset', 'D'),
            $a('2100', 'Trade payables – suppliers', 'ذمم دائنة – موردون', 'liability', 'current_liability', 'C', 1),
            $a('2110', 'Freight and customs payable', 'شحن وجمارك مستحقة', 'liability', 'current_liability', 'C'),
            $a('2120', 'Packing payable (Union)', 'تغليف مستحق (يونيون)', 'liability', 'current_liability', 'C'),
            $a('2130', 'Import partner profit payable', 'ربح شريك الاستيراد مستحق', 'liability', 'current_liability', 'C'),
            $a('2150', 'Customer advances / deposits', 'دفعات مقدمة من العملاء', 'liability', 'current_liability', 'C'),
            $a('2200', 'Related-party payables', 'ذمم أطراف ذات علاقة دائنة', 'liability', 'current_liability', 'C', 1),
            $a('2300', 'Salaries payable', 'رواتب مستحقة', 'liability', 'current_liability', 'C'),
            $a('2310', 'Social security (PIFSS) payable', 'تأمينات اجتماعية مستحقة', 'liability', 'current_liability', 'C'),
            $a('2400', 'End-of-service provision', 'مخصص مكافأة نهاية الخدمة', 'liability', 'noncurrent_liability', 'C'),
            $a('2500', 'Accrued expenses', 'مصروفات مستحقة', 'liability', 'current_liability', 'C'),
            $a('2600', 'Dividends payable', 'أرباح موزعة مستحقة', 'liability', 'current_liability', 'C'),
            $a('3100', 'Share capital', 'رأس المال', 'equity', 'equity', 'C'),
            $a('3150', 'Statutory reserve', 'احتياطي قانوني', 'equity', 'equity', 'C'),
            $a('3201', 'Partner current account 1', 'جاري الشريك 1', 'equity', 'equity', 'C'),
            $a('3202', 'Partner current account 2', 'جاري الشريك 2', 'equity', 'equity', 'C'),
            $a('3203', 'Partner current account 3', 'جاري الشريك 3', 'equity', 'equity', 'C'),
            $a('3204', 'Partner current account 4', 'جاري الشريك 4', 'equity', 'equity', 'C'),
            $a('3400', 'Retained earnings', 'أرباح محتجزة', 'equity', 'equity', 'C'),
            $a('3500', 'Current-year profit', 'ربح السنة الحالية', 'equity', 'equity', 'C'),
            $a('3900', 'Opening balance suspense', 'حساب وسيط للأرصدة الافتتاحية', 'equity', 'equity', 'C'),
            $a('4100', 'Sales – wholesale', 'مبيعات – جملة', 'income', 'operating_income', 'C'),
            $a('4200', 'Sales – retail', 'مبيعات – تجزئة', 'income', 'operating_income', 'C'),
            $a('4300', 'Sales returns', 'مردودات المبيعات', 'income', 'operating_income', 'D'),
            $a('4310', 'Dump credits', 'ائتمان الأجهزة التالفة', 'income', 'operating_income', 'D'),
            $a('4400', 'Sales discounts', 'خصومات المبيعات', 'income', 'operating_income', 'D'),
            $a('4900', 'Other income', 'إيرادات أخرى', 'income', 'other_income', 'C'),
            $a('5100', 'Cost of sales', 'تكلفة المبيعات', 'expense', 'cost_of_sales', 'D'),
            $a('5150', 'Import partner profit share', 'حصة ربح شريك الاستيراد', 'expense', 'cost_of_sales', 'D'),
            $a('5200', 'Stock count differences', 'فروقات جرد المخزون', 'expense', 'cost_of_sales', 'D'),
            $a('5210', 'Inventory write-down to NRV', 'هبوط المخزون إلى صافي القيمة البيعية', 'expense', 'cost_of_sales', 'D'),
            $a('5300', 'Warranty, damage and dump cost', 'ضمان وتلف وإعدام', 'expense', 'cost_of_sales', 'D'),
            $a('6100', 'Salaries and allowances', 'رواتب وبدلات', 'expense', 'operating_expense', 'D'),
            $a('6110', 'End-of-service expense', 'مصروف نهاية الخدمة', 'expense', 'operating_expense', 'D'),
            $a('6120', 'Visa, residency, government fees', 'رسوم إقامة وحكومة', 'expense', 'operating_expense', 'D'),
            $a('6200', 'Rent', 'إيجار', 'expense', 'operating_expense', 'D'),
            $a('6300', 'Utilities and telecom', 'كهرباء وماء واتصالات', 'expense', 'operating_expense', 'D'),
            $a('6400', 'Marketing', 'تسويق', 'expense', 'operating_expense', 'D'),
            $a('6500', 'Bank charges (incl. TT fees)', 'رسوم بنكية', 'expense', 'operating_expense', 'D'),
            $a('6510', 'Card / KNET commissions', 'عمولات بطاقات / كي نت', 'expense', 'operating_expense', 'D'),
            $a('6600', 'Local delivery and logistics', 'توصيل محلي', 'expense', 'operating_expense', 'D'),
            $a('6700', 'Depreciation', 'إهلاك', 'expense', 'operating_expense', 'D'),
            $a('6800', 'Cash over / short', 'زيادة / عجز الصندوق', 'expense', 'operating_expense', 'D'),
            $a('6810', 'Bad debts and customer write-offs', 'ديون معدومة', 'expense', 'operating_expense', 'D'),
            $a('6900', 'Other expenses', 'مصروفات أخرى', 'expense', 'operating_expense', 'D'),
            $a('7100', 'Exchange differences (gain / loss)', 'فروقات عملة', 'expense', 'finance', 'D'),
        ];
    }
}
