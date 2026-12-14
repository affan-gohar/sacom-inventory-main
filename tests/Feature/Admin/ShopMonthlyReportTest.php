<?php

use App\Domain\Actions\DeleteTransaction;
use App\Domain\Actions\RecordPayment;
use App\Domain\Actions\RecordStockIn;
use App\Domain\Actions\ReturnToMain;
use App\Domain\Actions\TransferStock;
use App\Domain\ShopMonthlyReport;
use App\Domain\ShopMonthlyReportRow;
use App\Filament\Resources\Shops\Pages\ViewShop;
use App\Filament\Support\ShopMonthlyReportExcel;
use App\Models\Product;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

/** Times in the app zone (Asia/Kuala_Lumpur). */
function kl(string $time): CarbonImmutable
{
    return CarbonImmutable::parse($time, 'Asia/Kuala_Lumpur');
}

/** @return list<list<mixed>> every row of the first sheet */
function readXlsx(string $path): array
{
    $reader = new Reader;
    $reader->open($path);
    $rows = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
        break;
    }
    $reader->close();

    return $rows;
}

beforeEach(function () {
    Carbon::setTestNow(kl('2026-12-15 10:00:00'));
    $this->main = asAdmin();
    Filament::setCurrentPanel('admin');

    $this->om = Shop::factory()->tier3()->create(['name' => 'Om Shop']);
    $this->glass = Product::factory()->create(['name' => 'Y20 ESD Glass', 'selling_price' => '1.80']);
    $this->cable = Product::factory()->create(['name' => 'USB Cable', 'selling_price' => '5.00']);
    app(RecordStockIn::class)->handle([
        ['product_id' => $this->glass->id, 'qty' => 100, 'unit_cost' => '1.20'],
        ['product_id' => $this->cable->id, 'qty' => 100], // no cost recorded
    ]);

    // December: 10 glass, 4 paid, 1 returned → 4 paid + 5 unpaid. 2 cables on the month's last second.
    $line = app(TransferStock::class)->handle($this->om, [['product_id' => $this->glass->id, 'qty' => 10]], occurredAt: kl('2026-12-05 09:00:00'))->lines->first();
    app(RecordPayment::class)->handle($this->om, [$line->id => 4], occurredAt: kl('2026-12-10 09:00:00'));
    app(ReturnToMain::class)->handle($this->om, [['product_id' => $this->glass->id, 'qty' => 1]], occurredAt: kl('2026-12-11 09:00:00'));
    app(TransferStock::class)->handle($this->om, [['product_id' => $this->cable->id, 'qty' => 2]], occurredAt: kl('2026-12-31 23:59:59'));
});

afterEach(fn () => Carbon::setTestNow());

it('splits each line into paid and unpaid rows with per-row profit', function () {
    $report = ShopMonthlyReport::for($this->om, kl('2026-12-01'));

    expect(array_map(fn (ShopMonthlyReportRow $r) => [$r->product, $r->qty, $r->unitPrice, $r->unitCost, $r->totalSelling, $r->totalCost, $r->profit, $r->status], $report->rows))
        ->toBe([
            ['Y20 ESD Glass', 4, '1.80', '1.20', '7.20', '4.80', '2.40', 'Paid'],
            ['Y20 ESD Glass', 5, '1.80', '1.20', '9.00', '6.00', '3.00', 'Unpaid'],
            ['USB Cable', 2, '5.00', null, '10.00', null, '10.00', 'Unpaid'],
        ])
        ->and($report->rows[0]->invoice)->toBe($report->rows[1]->invoice)
        ->and($report->rows[0]->date->format('Y-m-d'))->toBe('2026-12-05');
});

it('totals goods value, paid, unpaid, returns and profit so they reconcile with the rows', function () {
    $report = ShopMonthlyReport::for($this->om, kl('2026-12-20'));

    expect([$report->goodsValue, $report->paid, $report->unpaid, $report->returnedQty, $report->returnedValue, $report->profit, $report->rowsWithoutCost])
        ->toBe(['26.20', '7.20', '19.00', 1, '1.80', '15.40', 1]);
});

it('keeps only invoices issued inside the month, in the app time zone', function () {
    app(TransferStock::class)->handle($this->om, [['product_id' => $this->glass->id, 'qty' => 3]], occurredAt: kl('2026-11-30 23:59:59'));
    app(TransferStock::class)->handle($this->om, [['product_id' => $this->glass->id, 'qty' => 7]], occurredAt: kl('2027-01-01 00:00:00'));

    expect(array_map(fn ($r) => $r->qty, ShopMonthlyReport::for($this->om, kl('2026-12-01'))->rows))->toBe([4, 5, 2])
        ->and(array_map(fn ($r) => $r->qty, ShopMonthlyReport::for($this->om, kl('2026-11-01'))->rows))->toBe([3])
        ->and(array_map(fn ($r) => $r->qty, ShopMonthlyReport::for($this->om, kl('2027-01-01'))->rows))->toBe([7]);
});

it('leaves out deleted invoices and other shops\' invoices', function () {
    $zain = Shop::factory()->tier3()->create(['name' => 'Zain Shop']);
    app(TransferStock::class)->handle($zain, [['product_id' => $this->glass->id, 'qty' => 6]], occurredAt: kl('2026-12-06 09:00:00'));
    $deleted = app(TransferStock::class)->handle($this->om, [['product_id' => $this->glass->id, 'qty' => 9]], occurredAt: kl('2026-12-07 09:00:00'));
    app(DeleteTransaction::class)->handle($deleted->transaction);

    expect(array_map(fn ($r) => $r->qty, ShopMonthlyReport::for($this->om, kl('2026-12-01'))->rows))->toBe([4, 5, 2])
        ->and(array_map(fn ($r) => $r->qty, ShopMonthlyReport::for($zain, kl('2026-12-01'))->rows))->toBe([6]);
});

it('returns an empty report with zero totals for a month with no deliveries', function () {
    $report = ShopMonthlyReport::for($this->om, kl('2026-10-01'));

    expect($report->rows)->toBe([])
        ->and([$report->goodsValue, $report->paid, $report->unpaid, $report->profit])->toBe(['0.00', '0.00', '0.00', '0.00']);
});

it('writes the rows and summary totals to an xlsx sheet', function () {
    $report = ShopMonthlyReport::for($this->om, kl('2026-12-01'));
    $path = ShopMonthlyReportExcel::write($report);
    $rows = readXlsx($path);
    unlink($path);

    expect(ShopMonthlyReportExcel::fileName($report))->toBe('om-shop-profit-2026-12.xlsx')
        ->and($rows[0])->toBe(ShopMonthlyReportExcel::HEADERS)
        ->and($rows[1])->toBe(['05 Dec 2026', 'Y20 ESD Glass', 4, 1.8, 1.2, 7.2, 4.8, 2.4, $report->rows[0]->invoice, 'Paid'])
        ->and($rows[3][1])->toBe('USB Cable')
        ->and($rows[3][9])->toBe('Unpaid');

    $summary = collect($rows)->filter(fn ($r) => count($r) === 2)->mapWithKeys(fn ($r) => [$r[0] => $r[1]])->all();
    expect($summary)->toMatchArray([
        'Total Goods Value Delivered (RM)' => 26.2,
        'Total Paid (RM)' => 7.2,
        'Total Unpaid (RM)' => 19.0,
        'Returned to Main (1 units) (RM)' => 1.8,
        'Total Net Profit (RM)' => 15.4,
    ]);
    expect(collect($rows)->flatten()->filter(fn ($v) => is_string($v) && str_contains($v, '1 row(s) have no purchase cost')))->toHaveCount(1);
});

it('downloads the report from the admin shop page for the chosen month', function () {
    Livewire::test(ViewShop::class, ['record' => $this->om->getRouteKey()])
        ->callAction('exportProfit', data: ['month' => '2026-12'])
        ->assertHasNoActionErrors()
        ->assertFileDownloaded('om-shop-profit-2026-12.xlsx');
});

it('offers months from January 2020 up to next month, and rejects any other value', function () {
    $options = ViewShop::monthOptions();

    expect(array_key_first($options))->toBe('2027-01')
        ->and(array_key_last($options))->toBe('2020-01')
        ->and($options['2026-12'])->toBe('December 2026');

    Livewire::test(ViewShop::class, ['record' => $this->om->getRouteKey()])
        ->callAction('exportProfit', data: ['month' => '2019-12'])
        ->assertHasActionErrors(['month']);
});
