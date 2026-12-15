<?php

use App\Domain\Actions\RecordLocalStockIn;
use App\Domain\Actions\RecordStockIn;
use App\Domain\Actions\TransferStock;
use App\Domain\InventoryException;
use App\Filament\Resources\Products\Pages\ManageProducts;
use App\Filament\Resources\Shops\Pages\ViewShop;
use App\Filament\Shop\Resources\OtherShopsStock\Pages\ListOtherShopsStock;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopStock;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

/** The stock row of a product (by name) at a shop. */
function stockRow(Shop $shop, string $product): ShopStock
{
    return ShopStock::query()->where('shop_id', $shop->id)
        ->whereHas('product', fn ($q) => $q->where('name', $product))->firstOrFail();
}

beforeEach(function () {
    $this->main = asAdmin();
    $this->zain = Shop::factory()->tier2()->create(['name' => 'Zain Shop']);
    $this->om = Shop::factory()->tier2()->create(['name' => 'Om Shop']);
    $this->ali = Shop::factory()->tier3()->create(['name' => 'Ali Shop']);

    $this->mouse = Product::factory()->create(['name' => 'Wireless Mouse', 'selling_price' => '35.00']);
    app(RecordStockIn::class)->handle([['product_id' => $this->mouse->id, 'qty' => 20, 'unit_cost' => '777.31']]);
    app(TransferStock::class)->handle($this->om, [['product_id' => $this->mouse->id, 'qty' => 2]]);
    app(TransferStock::class)->handle($this->ali, [['product_id' => $this->mouse->id, 'qty' => 3]]);

    // Created before staff prices existed: selling_price is a copy of the 4.37 cost.
    app(RecordLocalStockIn::class)->handle($this->om, [['product_name' => 'Om Cable', 'qty' => 5, 'unit_cost' => '4.37']]);
    app(RecordLocalStockIn::class)->handle($this->ali, [['product_name' => 'Ali Charger', 'qty' => 2, 'unit_cost' => '8.88']]);

    $this->viewer = User::factory()->viewerOf($this->zain)->create();
    $this->viewer->viewableShops()->sync([$this->main->id, $this->om->id, $this->ali->id]);
});

/** Act as the Zain Shop login, looking at other shops' stock. */
function asZainViewer(): void
{
    test()->actingAs(test()->viewer);
    Filament::setCurrentPanel('shop');
}

it('prices Main and Tier 2 rows, shows no price for Tier 3 rows or unpriced local items, and never shows cost', function () {
    asZainViewer();

    Livewire::test(ListOtherShopsStock::class)
        ->assertTableColumnStateSet('unit_price', 'RM 35.00', stockRow($this->main, 'Wireless Mouse'))
        ->assertTableColumnStateSet('unit_price', 'RM 35.00', stockRow($this->om, 'Wireless Mouse'))
        ->assertTableColumnStateSet('unit_price', null, stockRow($this->om, 'Om Cable'))
        ->assertTableColumnStateSet('unit_price', null, stockRow($this->ali, 'Wireless Mouse'))
        ->assertTableColumnStateSet('unit_price', null, stockRow($this->ali, 'Ali Charger'))
        ->assertDontSee('777.31')
        ->assertDontSee('4.37')
        ->assertDontSee('8.88');
});

it('sets a Tier 2 local item\'s staff price from local stock-in and shows it to other branches', function () {
    app(RecordLocalStockIn::class)->handle($this->om, [['product_name' => 'Om Cable', 'qty' => 1, 'unit_cost' => '4.37', 'unit_price' => '6.50']]);

    $cable = Product::query()->where('name', 'Om Cable')->firstOrFail();
    expect([$cable->selling_price, $cable->purchase_cost, $cable->has_staff_price])->toBe(['6.50', '4.37', true])
        ->and(AuditLog::query()->where('action', 'staff_price_set')->where('product_id', $cable->id)->value('after'))->toBe(['staff_price' => '6.50']);

    asZainViewer();
    Livewire::test(ListOtherShopsStock::class)
        ->assertTableColumnStateSet('unit_price', 'RM 6.50', stockRow($this->om, 'Om Cable'))
        ->assertDontSee('4.37');
});

it('gives a new Tier 2 local product its staff price straight away', function () {
    app(RecordLocalStockIn::class)->handle($this->om, [['product_name' => 'Om Earbuds', 'qty' => 2, 'unit_cost' => '10', 'unit_price' => '15']]);

    asZainViewer();
    Livewire::test(ListOtherShopsStock::class)
        ->assertTableColumnStateSet('unit_price', 'RM 15.00', stockRow($this->om, 'Om Earbuds'));
});

it('keeps the current staff price when a later stock-in leaves the price blank', function () {
    app(RecordLocalStockIn::class)->handle($this->om, [['product_name' => 'Om Cable', 'qty' => 1, 'unit_price' => '6.50']]);
    app(RecordLocalStockIn::class)->handle($this->om, [['product_name' => 'Om Cable', 'qty' => 1, 'unit_cost' => '4.00']]);

    $cable = Product::query()->where('name', 'Om Cable')->firstOrFail();
    expect([$cable->selling_price, $cable->has_staff_price])->toBe(['6.50', true]);
});

it('never reprices a Main catalogue product from a local stock-in, and changes nothing', function () {
    expect(fn () => app(RecordLocalStockIn::class)->handle($this->om, [['product_id' => $this->mouse->id, 'qty' => 1, 'unit_price' => '1.00']]))
        ->toThrow(InventoryException::class, "not Om Shop's own local product");

    expect($this->mouse->fresh()->selling_price)->toBe('35.00')
        ->and(stockOf($this->om, $this->mouse))->toBe([2, 0]);
});

it('refuses a staff price for a Tier 3 shop', function () {
    expect(fn () => app(RecordLocalStockIn::class)->handle($this->ali, [['product_name' => 'Ali Charger', 'qty' => 1, 'unit_price' => '9.00']]))
        ->toThrow(InventoryException::class, 'only be set for Tier 2 shops');

    expect(Product::query()->where('name', 'Ali Charger')->value('has_staff_price'))->toBeFalse();
});

it('has no staff price field on the Tier 3 local stock-in form, so a typed price is dropped', function () {
    Filament::setCurrentPanel('admin');
    $charger = Product::query()->where('name', 'Ali Charger')->firstOrFail();

    // With a price field the action would refuse the stock-in (Tier 3) and stock would not change.
    Livewire::test(ViewShop::class, ['record' => $this->ali->getRouteKey()])
        ->callAction('localStockIn', data: [
            'lines' => [['product_name' => 'Ali Charger', 'qty' => 1, 'unit_cost' => '8.88', 'unit_price' => '9.00']],
            'occurred_at' => now()->toDateTimeString(),
        ])
        ->assertHasNoActionErrors();

    expect(stockOf($this->ali, $charger))->toBe([0, 3])
        ->and($charger->fresh()->only(['selling_price', 'has_staff_price']))->toBe(['selling_price' => '8.88', 'has_staff_price' => false]);
});

it('sets the staff price through the Tier 2 local stock-in form', function () {
    Filament::setCurrentPanel('admin');

    Livewire::test(ViewShop::class, ['record' => $this->om->getRouteKey()])
        ->callAction('localStockIn', data: [
            'lines' => [['product_name' => 'Om Cable', 'qty' => 1, 'unit_cost' => '4.37', 'unit_price' => '7.25']],
            'occurred_at' => now()->toDateTimeString(),
        ])
        ->assertHasNoActionErrors();

    expect(Product::query()->where('name', 'Om Cable')->first()->only(['selling_price', 'has_staff_price']))
        ->toBe(['selling_price' => '7.25', 'has_staff_price' => true]);
});

it('marks a local product\'s price as a real staff price when edited on the Products page, but not when unchanged', function () {
    Filament::setCurrentPanel('admin');
    $cable = Product::query()->where('name', 'Om Cable')->firstOrFail();

    Livewire::test(ManageProducts::class)
        ->filterTable('local', true)
        ->callAction(TestAction::make('edit')->table($cable), data: ['name' => 'Om Cable'])
        ->assertHasNoActionErrors();
    expect($cable->fresh()->has_staff_price)->toBeFalse();

    Livewire::test(ManageProducts::class)
        ->filterTable('local', true)
        ->callAction(TestAction::make('edit')->table($cable), data: ['selling_price' => '5.90'])
        ->assertHasNoActionErrors();
    expect($cable->fresh()->only(['selling_price', 'has_staff_price']))->toBe(['selling_price' => '5.90', 'has_staff_price' => true]);
});
