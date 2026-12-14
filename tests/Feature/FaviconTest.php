<?php

it('links the SACOM favicon on both panels', function (string $path) {
    $this->get($path)->assertOk()->assertSee('favicon.ico');
})->with(['/admin/login', '/shop/login']);

it('ships a real favicon file, not an empty placeholder', function () {
    $ico = file_get_contents(public_path('favicon.ico'));

    expect(strlen($ico))->toBeGreaterThan(1000)
        ->and(substr($ico, 0, 4))->toBe("\x00\x00\x01\x00"); // ICO header
});
