<?php

namespace App\Domain;

use App\Models\InvoiceLine;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Everything the Main Shop delivered to one shop in one calendar month (app time zone), with
 * selling value, cost, profit and payment status as at now.
 *
 * Each invoice line gives a "Paid" row for its paid units and an "Unpaid" row for the units still
 * owed; returned units are in no row and are totalled separately. Cost is the product's current
 * purchase cost (not frozen at delivery); a product with no cost counts as cost 0.
 */
final readonly class ShopMonthlyReport
{
    /**
     * @param  list<ShopMonthlyReportRow>  $rows
     */
    private function __construct(
        public Shop $shop,
        public CarbonImmutable $month,
        public array $rows,
        public string $goodsValue,
        public string $paid,
        public string $unpaid,
        public int $returnedQty,
        public string $returnedValue,
        public string $profit,
        public int $rowsWithoutCost,
    ) {}

    public static function for(Shop $shop, CarbonInterface $month): self
    {
        $start = CarbonImmutable::parse($month)->timezone(config('app.timezone'))->startOfMonth();

        $lines = InvoiceLine::query()
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->whereNull('invoices.deleted_at')
            ->where('invoices.shop_id', $shop->id)
            ->where('invoices.issued_at', '>=', $start)
            ->where('invoices.issued_at', '<', $start->addMonthNoOverflow())
            ->select('invoice_lines.*', 'invoices.number as invoice_number', 'invoices.issued_at as invoice_issued_at')
            ->with('product:id,name,purchase_cost')
            ->orderBy('invoices.issued_at')
            ->orderBy('invoices.number')
            ->orderBy('invoice_lines.id')
            ->get();

        $rows = [];
        $paid = $unpaid = $returnedValue = $profit = 0;
        $returnedQty = $withoutCost = 0;

        foreach ($lines as $line) {
            /** @var InvoiceLine $line */
            $price = Money::toSen($line->unit_price);
            $cost = $line->product->purchase_cost === null ? null : Money::toSen($line->product->purchase_cost);
            $date = CarbonImmutable::parse($line->getAttribute('invoice_issued_at'), config('app.timezone'));
            $invoice = (string) $line->getAttribute('invoice_number');

            foreach (['Paid' => $line->qty_paid, 'Unpaid' => $line->qtyUnpaid()] as $status => $qty) {
                if ($qty <= 0) {
                    continue;
                }
                $selling = $qty * $price;
                $rowProfit = $selling - $qty * ($cost ?? 0);

                $rows[] = new ShopMonthlyReportRow(
                    date: $date,
                    product: $line->product->name,
                    qty: $qty,
                    unitPrice: Money::fromSen($price),
                    unitCost: $cost === null ? null : Money::fromSen($cost),
                    totalSelling: Money::fromSen($selling),
                    totalCost: $cost === null ? null : Money::fromSen($qty * $cost),
                    profit: Money::fromSen($rowProfit),
                    invoice: $invoice,
                    status: $status,
                );

                if ($status === 'Paid') {
                    $paid += $selling;
                } else {
                    $unpaid += $selling;
                }
                $profit += $rowProfit;
                $withoutCost += $cost === null ? 1 : 0;
            }

            $returnedQty += $line->qty_returned;
            $returnedValue += $line->qty_returned * $price;
        }

        return new self(
            shop: $shop,
            month: $start,
            rows: $rows,
            goodsValue: Money::fromSen($paid + $unpaid),
            paid: Money::fromSen($paid),
            unpaid: Money::fromSen($unpaid),
            returnedQty: $returnedQty,
            returnedValue: Money::fromSen($returnedValue),
            profit: Money::fromSen($profit),
            rowsWithoutCost: $withoutCost,
        );
    }
}
