# Other Shops Stock price & shop monthly profit export — Design Spec

Date: 2026-12-14 · Status: approved

## 1. Purpose

1. Let branch logins see the per-unit price of stock held at other shops they may view, so they
   know what an item costs them before asking for it — without ever seeing purchase cost.
2. Let the admin download, per shop and per month, every item delivered to that shop with its
   selling value, cost, profit and payment status, plus totals.

**Out of scope:** freezing cost at delivery (historical cost), exports in the shop panel, exports
across all shops, PDF output.

## 2. Decisions

| Topic | Decision |
|---|---|
| Price shown in Other Shops Stock | The product's `selling_price` (the default branch/staff price used for transfers) |
| Branch-local products | Price shown as "—". Their `selling_price` is set from the branch's own purchase cost on creation (`RecordLocalStockIn`), so showing it would leak that cost |
| Purchase cost in shop panel | Never selected, never rendered. Stays `#[Hidden]` on `Product` |
| Export location | Header action "Export monthly profit (Excel)" on the admin shop view page (`ViewShop`), with a month picker |
| Rows in scope | Invoice lines of non-deleted invoices of that shop whose `issued_at` falls in the chosen calendar month, Asia/Kuala_Lumpur (stored UTC) |
| Cost basis | The product's **current** `purchase_cost`. A note in the file says so. Re-exporting an old month after a stock-in changes the cost changes its profit |
| Missing cost | Cost cells left blank, cost counted as 0 in profit and totals; a note states how many rows had no cost |
| Payment status | As at export time |
| Part-paid lines | Split: a **Paid** row of `qty_paid` units and an **Unpaid** row of `qty − qty_returned − qty_paid` units. Zero-unit rows are omitted |
| Returned units | Excluded from item rows; summarised as a separate "Returned" line (units and RM at the line's price) |
| Money | Computed in integer sen through `App\Domain\Money`; written to the sheet as numbers |
| File | `.xlsx` via OpenSpout (already installed through Filament, as the product History export uses), named `{shop-slug}-profit-YYYY-MM.xlsx` |

## 3. Components

| Component | Kind | Change |
|---|---|---|
| `App\Filament\Shop\Resources\OtherShopsStock\OtherShopsStockResource` | edit | Add "Unit price" column; eager-load `product:id,name,selling_price,shop_id`; update docblock |
| `App\Filament\Shop\Resources\OtherShopsStock\Pages\ListOtherShopsStock` | edit | Subheading mentions the price |
| `App\Domain\ShopMonthlyReport` | new | Builds the rows and totals for one shop and month. No UI code. Same shape as `ShopFigures` |
| `App\Filament\Resources\Shops\Pages\ViewShop` | edit | New header action: month picker modal → `.xlsx` download |

### `ShopMonthlyReport`

```php
final readonly class ShopMonthlyReport
{
    public static function for(Shop $shop, CarbonInterface $month): self;
}
```

Each row is a `ShopMonthlyReportRow`: `date` (issued_at, app timezone), `product`, `qty`,
`unitPrice`, `unitCost` (nullable), `totalSelling`, `totalCost` (nullable), `profit`, `invoice`,
`status` (`Paid`|`Unpaid`). Money values are `"12.34"` strings, matching `Money::fromSen`.

Totals are properties of the report: `goodsValue` (paid + unpaid), `paid`, `unpaid`,
`returnedQty`, `returnedValue`, `profit`, `rowsWithoutCost`.

The sheet is written by `App\Filament\Support\ShopMonthlyReportExcel`.

Ordering: issued_at, invoice number, line id; Paid row before Unpaid row.

### Sheet layout

Header row: Date · Product Name · Quantity · Unit Selling Price (RM) · Unit Cost Price (RM) ·
Total Selling Amount (RM) · Total Cost (RM) · Net Profit (RM) · Invoice Number · Payment Status.

After the item rows, one blank row, then label/value rows: Total Goods Value Delivered, Total Paid,
Total Unpaid, Returned (N units), Total Net Profit, then the notes (current cost basis; rows
without cost, when any).

When the month has no deliveries the file still downloads with the header and zero totals.

## 4. Policy answers

- **Security.** The export exists only in the admin panel, which only the admin can enter; shop
  panel code is not changed to read cost. The month input is validated (`Y-m`, between 2020-01
  and next month) before use; all queries are parameterised by the query builder. No personal data
  is involved.
- **Performance.** One query for the month's lines joined to invoices and products (no N+1),
  bounded to one shop and one month and covered by the `invoices(shop_id, issued_at)` index. The
  Other Shops Stock change adds two columns to an existing eager load.
- **Reliability.** Read-only; no external calls; nothing to roll back. Errors surface through
  Laravel's normal handler, like the existing History export.
- **Observability.** No new endpoint or service; the action runs inside the existing Filament
  request. Nothing new to emit beyond the framework's error logging.
- **Cloud / monitoring.** Not applicable — no infrastructure change.
- **Maintainability.** Domain calculation in `App\Domain` like `ShopFigures`; Excel writing
  follows `MovementsRelationManager::exportExcel`; money through `Money`.

## 5. Tests (Pest, `./vendor/bin/sail test`)

`tests/Feature/Admin/ShopMonthlyReportTest.php`:
- a fully paid, an unpaid and a part-paid line give the right Paid/Unpaid rows, quantities and
  profit (e.g. 1.80 − 1.20 = 0.60 × qty);
- returned units are left out of rows and reported in the returned totals;
- month boundaries in Asia/Kuala_Lumpur: last second of the month included, first second of the
  next month and the previous month excluded;
- deleted invoices and other shops' invoices are excluded;
- a product with no purchase cost gives blank cost, profit = selling, counted in
  `rows_without_cost`;
- totals reconcile: goods value = paid + unpaid = sum of row selling totals; profit = sum of rows;
- the ViewShop action downloads an `.xlsx` whose header, rows and totals read back with OpenSpout;
- an invalid month is rejected.

`tests/Feature/Shop/OtherShopsStockTest.php` (extend):
- the Main catalogue product's selling price is visible and its purchase cost (`777.31`) is not;
- a branch-local product shows "—", not its price.

## Documentation Notes

- AGENTS.md holds only the Laravel Boost bootstrap text; the project's test command, spec location
  and branch/commit conventions live in `docs/DEVELOPMENT.md` and git history → **AGENTS.md**
  new: Testing, Plans & docs location, Commit format sections (nothing covers them now).
- Local products' `selling_price` is seeded from their purchase cost, so it must be treated as
  cost when shown to other shops → **code** `app/Domain/Actions/RecordLocalStockIn.php` and the
  `OtherShopsStockResource` docblock.
- Monthly export cost basis is current product cost, not cost at delivery → **decision** (this spec, §2).
