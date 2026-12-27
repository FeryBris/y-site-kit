<?php

use Illuminate\Support\Facades\Validator;
use YSiteKit\Passwords\NotWeakPassword;
use YSiteKit\Passwords\WeakPassword;

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    config(['y-site-kit.modules' => ['weak-passwords']]);
    app()->setLocale('sk');
});

function passes(string $password, bool $isEnforced = true): bool
{
    return Validator::make(['password' => $password], ['password' => [new NotWeakPassword($isEnforced)]])->passes();
}

it('fills the list with the kit\'s passwords when the table is made', function () {
    expect(WeakPassword::count())->toBe(count(WeakPassword::defaults()))
        ->and(WeakPassword::defaults())->toContain('heslo123', '12345678');
});

it('refuses a password from the list in any case, with a message', function () {
    expect(passes('Heslo123 '))->toBeFalse()
        ->and(passes('k7#Rt9pLq2'))->toBeTrue();

    $errors = Validator::make(['password' => 'heslo123'], ['password' => [new NotWeakPassword]])->errors();
    expect($errors->first('password'))->toBe('Toto heslo je príliš bežné, zvoľte iné.');
});

it('only advises when not enforced', function () {
    expect(passes('heslo123', isEnforced: false))->toBeTrue()
        ->and(NotWeakPassword::hint('heslo123'))->toBe('Toto heslo je veľmi bežné - odporúčame zvoliť silnejšie.')
        ->and(NotWeakPassword::hint('k7#Rt9pLq2'))->toBeNull();
});

it('does nothing without the module', function () {
    config(['y-site-kit.modules' => []]);

    expect(passes('heslo123'))->toBeTrue()->and(NotWeakPassword::hint('heslo123'))->toBeNull();
});

it('adds only the missing ones again, keeping the site\'s own', function () {
    WeakPassword::where('password', 'heslo123')->delete();
    WeakPassword::create(['password' => 'tjol2027']);

    expect(WeakPassword::seedDefaults())->toBe(1)
        ->and(WeakPassword::isWeak('tjol2027'))->toBeTrue()
        ->and(WeakPassword::count())->toBe(count(WeakPassword::defaults()) + 1);
});

it('uses the site\'s own text when it has one', function () {
    app('translator')->addLines(['messages.auth.weak_password' => 'Vlastný text.'], 'sk');

    $errors = Validator::make(['password' => 'heslo123'], ['password' => [new NotWeakPassword]])->errors();
    expect($errors->first('password'))->toBe('Vlastný text.');
});
