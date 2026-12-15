# Tier 2 staff price & per-tier cross-shop visibility — Design Spec

Date: 2026-12-15 · Status: approved

## 1. Purpose

Let Tier 2 branch-local products carry a unit/staff price separate from their purchase cost (as Main
Shop products already do), and show other branches that price — never the cost. Tier 3 shops stay
as they are and show no price to other branches.

**Out of scope:** dual pricing for Tier 3, per-shop prices for Main catalogue products, showing
prices anywhere new other than Other Shops Stock.

## 2. Decisions

| Topic | Decision |
|---|---|
| Where the staff price lives | `products.selling_price` (as for Main products); `purchase_cost` stays private |
| Real price vs. old cost copy | New `products.has_staff_price` boolean, default `false`. Local products created so far have `selling_price` = cost, so they start unset |
| Why not a nullable price | `selling_price` feeds stock valuation and the ledger; a null would break those sums |
| Entering it | Optional "Unit / staff price (RM)" per line in the local stock-in form, **Tier 2 shops only**. Filled → sets the price of that shop's own local product and marks it set. Blank → no change. A product not local to that shop (e.g. a Main catalogue product) is never repriced from here |
| Tier 3 stock-in | Unchanged (cost only). The action refuses a staff price for a non-Tier 2 shop |
| Products page | Editing a local product's price marks it set; the field is labelled "Unit / staff price" for local products |

### Other Shops Stock price rule (one place: `Product::staffPriceAt(Shop)`)

| Shop holding the stock | Price shown |
|---|---|
| Main Shop | `selling_price` |
| Tier 2 | Catalogue product: `selling_price`. Local product: `selling_price` when `has_staff_price`, otherwise "—" |
| Tier 3 | "—" on every row |

The rule reads the shop's current tier. Purchase cost is never selected in the shop panel query.

## 3. Components

| Component | Change |
|---|---|
| migration `add_has_staff_price_to_products` | Add column; reverse drops it |
| `Product` | Fillable + boolean cast; `staffPriceAt(Shop): ?string` |
| `RecordLocalStockIn` | Apply a line's `unit_price` as staff price for Tier 2, before the ledger move; refuse it otherwise; audit `staff_price_set` |
| `InventoryForm::lines` | `staffPrice` flag adds the optional price input |
| `ViewShop` local stock-in | Passes `staffPrice` for Tier 2 shops |
| `ProductResource` | Label for local products; edit marks `has_staff_price` when the price changes |
| `OtherShopsStockResource` | Uses `staffPriceAt`; eager loads `shop.type` and `has_staff_price` |

## 4. Policy answers

- **Security.** The change exposes a price to other branches; cost is never selected, and old local
  products cannot leak their cost because they start unset. Only the admin records stock-ins and
  edits products. Price input validated as a non-negative number (`LineInput`).
- **Performance.** Two columns added to an existing eager load; no new queries.
- **Reliability.** Migration is additive with a stated reverse. Price update and stock move share
  the stock-in's DB transaction.
- **Observability.** Each staff price set by stock-in is written to the audit log.

## 5. Tests (Pest)

- Other Shops Stock: Main row priced; Tier 2 catalogue row priced; Tier 2 local row "—" until set,
  priced after; Tier 3 rows "—" (catalogue included); cost never visible.
- Stock-in: Tier 2 with price sets it and marks it; without price leaves it unchanged; never
  reprices a catalogue product; Tier 3 with price is refused; the Tier 3 form has no price field.
- Products page: editing a local product's price marks it set.

## Documentation Notes

- `has_staff_price` meaning → **code** `Product` docblock.
