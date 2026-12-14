<?php

namespace App\Filament\Support;

use App\Domain\ShopMonthlyReport;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/** Writes a ShopMonthlyReport to .xlsx: item rows, then the summary totals and notes. Admin only. */
final class ShopMonthlyReportExcel
{
    public const HEADERS = [
        'Date', 'Product Name', 'Quantity', 'Unit Selling Price (RM)', 'Unit Cost Price (RM)',
        'Total Selling Amount (RM)', 'Total Cost (RM)', 'Net Profit (RM)', 'Invoice Number', 'Payment Status',
    ];

    public static function fileName(ShopMonthlyReport $report): string
    {
        return Str::slug($report->shop->name).'-profit-'.$report->month->format('Y-m').'.xlsx';
    }

    /** Write the report to a new temporary file and return its path. */
    public static function write(ShopMonthlyReport $report): string
    {
        // Write into the file tempnam() creates, so the download's deleteFileAfterSend leaves nothing behind.
        $path = tempnam(sys_get_temp_dir(), 'profit');
        $money = fn (?string $amount): ?float => $amount === null ? null : (float) $amount;

        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(self::HEADERS));

        foreach ($report->rows as $row) {
            $writer->addRow(Row::fromValues([
                $row->date->format('d M Y'),
                $row->product,
                $row->qty,
                $money($row->unitPrice),
                $money($row->unitCost),
                $money($row->totalSelling),
                $money($row->totalCost),
                $money($row->profit),
                $row->invoice,
                $row->status,
            ]));
        }

        $writer->addRow(Row::fromValues([]));
        foreach ([
            ['Summary — '.$report->shop->name.', '.$report->month->format('F Y')],
            ['Total Goods Value Delivered (RM)', $money($report->goodsValue)],
            ['Total Paid (RM)', $money($report->paid)],
            ['Total Unpaid (RM)', $money($report->unpaid)],
            ["Returned to Main ({$report->returnedQty} units) (RM)", $money($report->returnedValue)],
            ['Total Net Profit (RM)', $money($report->profit)],
            ['Note: cost prices are each product\'s current purchase cost; payment status is as at '.now()->format('d M Y, H:i').'.'],
        ] as $values) {
            $writer->addRow(Row::fromValues($values));
        }
        if ($report->rowsWithoutCost > 0) {
            $writer->addRow(Row::fromValues(["Note: {$report->rowsWithoutCost} row(s) have no purchase cost recorded; their cost is counted as RM 0.00."]));
        }

        $writer->close();

        return $path;
    }
}
