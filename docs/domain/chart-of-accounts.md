# Chart of accounts (IFRS Phase 1)

## Decisions

- The chart is an **admin reporting list**. Daily sales, payments, cash cards, and party balances stay as they are.
- Codes follow `ifrs-build-plan.md` section 6. Qayd tags stay empty until the auditor or MOCI provides the official template.
- Printouts keep the current legal name **Iqbal Electronics Co. LLC** until the owner confirms decision D7.

## Rules

- Only admin can open Chart of Accounts, Mapping check, add, edit, or deactivate.
- A used account is deactivated, never deleted.
- Account codes are unique. Every account has a type: asset, liability, equity, income, or expense.
- `accounts.gl_code` stays on cash/bank cards and is deprecated. The live map is `coa_id`.
- New cash cards, parties, and item categories get a default `coa_id`. Admin can change the map on Mapping check.
- Default maps: Main cash → 1110; Lite cash → 1111; NBK → 1120; CBK → 1121; Warba → 1122; wallets → 1130; customers/`both` → 1200; suppliers → 2100; freight → 2110; Union Logistics → 2120; party 26058 → 2130; phone categories → 1400; other item categories → 1410; unmatched expenses → 6900.
- Related-party flags (1300 / 2200) wait for decision D8.
- Mapping does not change any balance.

## Code map

| Piece | Location |
|-------|----------|
| Schema, seed, auto-map | `app/services/ChartOfAccounts.php` |
| Admin screens | `ChartOfAccountsController`, `app/views/coa/` |
| Nav | Finance → **Chart of Accounts** (`?page=coa`) |
| Cash card map | Accounts → New Account → Chart account |
| Year start | Settings → Financial year start (`fiscal_year_start`, default `01-01`) |

## Verify

1. Admin opens `?page=coa`. Codes are unique and every row has a type. Print shows the same list.
2. Open Mapping check. Unmapped cards, expense categories, parties, and item categories should be 0 after the first open.
3. Cashier / salesman cannot open `?page=coa`.
4. New Sale, Accounts balances, and party Due are unchanged.

## History

- **2026-12-22:** Phase 1 chart of accounts and mapping added. No journal yet.
- **2026-12-23:** Step 2.1 journal added. Chart mapping still does not change balances.
- **2026-12-23:** Step 2.2 sales-side journal posting added. Shop balances stay on the old screens.
- **2026-12-24:** Step 2.3 purchase and import journal posting added. Chart mapping still does not change balances.
- **2026-12-24:** Step 2.4 cash-book journal posting added. Chart mapping still does not change balances.
