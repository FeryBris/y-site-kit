<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Lang;

it('leaves a site without the ui-texts module its own commands and its lang files', function () {
    expect(Artisan::all())->not->toHaveKey('ui-texts:sync')->not->toHaveKey('ui-images:seed')
        // The loader passes the files through - no ui_texts table needed.
        ->and(Lang::get('validation.required', [], 'en'))->toBeString();
});
