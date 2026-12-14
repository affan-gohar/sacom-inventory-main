<?php

namespace App\Domain;

use Carbon\CarbonInterface;

/** One row of the shop monthly profit report: the paid or the unpaid units of one invoice line. */
final readonly class ShopMonthlyReportRow
{
    /**
     * Money values are "12.34" strings. Cost fields are null when the product has no purchase cost.
     *
     * @param  'Paid'|'Unpaid'  $status
     */
    public function __construct(
        public CarbonInterface $date,
        public string $product,
        public int $qty,
        public string $unitPrice,
        public ?string $unitCost,
        public string $totalSelling,
        public ?string $totalCost,
        public string $profit,
        public string $invoice,
        public string $status,
    ) {}
}
