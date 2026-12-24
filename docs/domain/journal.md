# Journal (IFRS Phase 2)

## Decisions

- The journal is an **admin shadow book**. Daily sales, payments, cash cards, and party balances stay as they are.
- Step 2.1 added the empty journal. Step 2.2 writes new sales-side documents. Step 2.3 writes new purchases, PO advances, import receive, freight, packing, and supplier payments. Step 2.4 writes new expenses, cash-card transfers, and Adjust balance.
- `journal_mode` is `shadow` by default. `off` stops writing. `live` is reserved and is not offered yet.
- Partner profit is not a shop feature in this work. If landed stock already includes a partner slice, the journal credits 2130 only so the entry still balances. Daily partner screens stay as they are. Decision D5 stays open.
- Dump credit follows the current shop rule: credit the party, do not restock. Decision D12 stays open for the auditor.
- A customer receipt, including an unallocated receipt, credits 1200 so the journal can later match party Due. Account 2150 is not used yet.
- Printouts keep **Iqbal Electronics Co. LLC** until decision D7.

## Rules

- Only admin can open Journal, run Engine check, reverse, or resolve a posting error.
- Every posted entry must have debit = credit to 0.000 KWD. Unbalanced lines are refused.
- A posted line amount is never edited or deleted. A correction is a reversing entry.
- Reverse writes the opposite lines and marks the old entry `reversed`.
- If a shop hook fails to post, the shop save still succeeds and the failure goes to `posting_errors`.
- Journal rows use the document `warehouse_id` as `branch_id`. Main remains the only operational branch.
- Mapping and journal writing do not change cash, party, or stock balances.
- New Sale posts Dr party account / Cr 4100 wholesale or 4200 retail for `grand_total`, then Dr 5100 / Cr 1400 or 1410 for `sale_items.cost_price`.
- Payment In from a customer posts Dr cash/bank / Cr 1200.
- A discount voucher posts Dr 4400 / Cr 1200. No cash moves.
- A sale return posts Dr 4300 / Cr 1200, and stock back Dr inventory / Cr 5100.
- A dump credit posts Dr 4310 / Cr 1200. No stock line.
- A local purchase posts Dr inventory / Cr supplier for the purchase line totals. New Purchase stays unpaid; Payment Out comes later.
- A PO advance posts Dr 1500 / Cr cash or bank. The TT fee, if any, posts Dr 6500 / Cr the same account.
- Import receive posts Dr inventory for the landed line totals. Supplier credit follows the goods amount, not the logistics-inflated invoice total. A journaled PO advance clears 1500. Freight credits 2110. Packing credits 2120.
- Payment Out to a supplier posts Dr supplier / Cr cash or bank. Freight pay posts Dr 2110. Packing pay posts Dr 2120. A packing discount posts Dr 2120 / Cr 6900 and does not move the bank. Stock cost stays as the shop stored it.
- A purchase return posts Dr supplier / Cr inventory.
- Goods in transit (1420) and exchange difference (7100) wait. Stock appears on receive, and PO KWD is already the bank amount.
- Older documents stay out of the journal until they are edited, cancelled, or voided. An older paid PO received later may not clear 1500 until that advance is edited and journaled.
- An expense posts Dr the category expense account / Cr the cash or bank card.
- A transfer between cash cards posts Dr the receiving card / Cr the sending card. No profit or expense.
- This shop has no separate KNET settlement screen. A KNET receipt already posts to the KNET card. Moving that money to the bank is a transfer. A KNET commission saved as an expense posts to 6510.
- Adjust balance posts to 6800 Cash over / short. Add cash: Dr the card / Cr 6800. Subtract cash: Dr 6800 / Cr the card. The Accounts form stays as it is. Reason stays optional.
- Older expenses, transfers, and adjustments stay out until they are edited or deleted.
- Journal cash will not yet equal the Accounts screen. Opening balances and older cash movements are not in the journal. Step 2.5 is the later books-versus-operations check.

## Code map

| Piece | Location |
|-------|----------|
| Tables, balance check, post, reverse | `app/services/PostingService.php` |
| Sales-side hooks | `app/services/SalesJournal.php` |
| Purchase and import hooks | `app/services/PurchaseJournal.php` |
| Cash-book hooks | `app/services/CashJournal.php` |
| Shop saves | `SalesController`, `PaymentController`, `DiscountController`, `ReturnController`, `DumpController`, `PurchaseController`, `PurchaseOrderController`, `LandedCostController`, `ExpenseController`, `AccountController`, `api/v1/sales.php` |
| Admin screens | `JournalController`, `app/views/journal/` |
| Nav | Finance → **Journal** (`?page=journal`) |
| Mode | Settings → Journal mode (`journal_mode`, default `shadow`) |

## Verify

1. Admin opens `?page=journal`. Mode shows Shadow.
2. Cashier / salesman cannot open `?page=journal`.
3. Save a new sale. Journal shows a sale entry whose debit total equals credit total.
4. Open that entry. Customer or party account is on one side, sales on the other, plus cost and stock if the item has a cost.
5. New Sale, Accounts balances, and party Due stay the same as before the save.
6. Cancel or edit that sale. The old journal entry is reversed; a changed sale gets a new entry.
7. Save a new purchase or receive a shipment. Journal shows a purchase entry whose debit total equals credit total. Purchase screens, cash cards, stock, and party Due stay the same.
8. Pay a supplier or a PO. Journal shows Payment Out. Cash cards and party Due stay on the old screens.
9. Save a new expense, transfer, or Adjust balance. Journal shows that entry with debit equal to credit. Accounts balances stay the same.

## History

- **2026-12-23:** Step 2.1 journal tables, posting engine, and admin Journal screen. No sale posting yet.
- **2026-12-23:** Step 2.2 shadow posting for new sales, customer receipts, discounts, sale returns, and dump credits.
- **2026-12-24:** Step 2.3 shadow posting for purchases, PO advances, import receive, freight, packing, supplier payments, and purchase returns. Shop balances stay on the old screens.
- **2026-12-24:** Step 2.4 shadow posting for expenses, cash-card transfers, and Adjust balance. Accounts screens stay as they are.
