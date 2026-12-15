<?php

use App\Models\Shop;
use App\Models\User;

it('links the favicon with a content hash on both panels, so CDN and browser caches cannot serve a stale icon', function (string $path) {
    $hash = substr(md5_file(public_path('favicon.ico')), 0, 8);

    $this->get($path)->assertOk()->assertSee('favicon.ico?v='.$hash, escape: false);
})->with(['/admin/login', '/shop/login']);

it('ships a real favicon file, not an empty placeholder', function () {
    $ico = file_get_contents(public_path('favicon.ico'));

    expect(strlen($ico))->toBeGreaterThan(1000)
        ->and(substr($ico, 0, 4))->toBe("\x00\x00\x01\x00"); // ICO header
});

it('shows the SACOM logo with the panel name in the admin sidebar header', function () {
    asAdmin();

    $this->get('/admin')->assertOk()
        ->assertSee('images/logo.png')
        ->assertSee('SACOM Inventory');
});

it('shows the SACOM logo with the shop\'s own name in the shop portal header', function () {
    $shop = Shop::factory()->tier2()->create(['name' => 'Om Shop']);
    $this->actingAs(User::factory()->viewerOf($shop)->create());

    $this->get('/shop')->assertOk()
        ->assertSee('images/logo.png')
        ->assertSee('SACOM — Om Shop');
});

it('ships the sidebar logo image', function () {
    expect(getimagesize(public_path('images/logo.png')))->toMatchArray([0 => 128, 1 => 128, 'mime' => 'image/png']);
});
