<?php

namespace YSiteKit\Passwords;

use Illuminate\Http\RedirectResponse;
use YSiteKit\Admin\AdminAreas;

/**
 * Systém > Slabé heslá (the weak-passwords admin area, AdminAreas) -
 * passwords people pick too often: refused for admin accounts, advised
 * against for the others. The records are the site's model
 * (`y-site-kit.weak_passwords.model`, else App\Models\WeakPassword when the
 * site has one - e.g. for its audit log - else the kit's WeakPassword).
 */
class WeakPasswordsController
{
    public const RESOURCE = 'admin.weak-passwords';

    /** @return class-string<WeakPassword> */
    public static function model(): string
    {
        $model = config('y-site-kit.weak_passwords.model');

        return is_string($model) && $model !== '' ? $model
            : (class_exists('App\\Models\\WeakPassword') ? 'App\\Models\\WeakPassword' : WeakPassword::class);
    }

    public function index(): mixed
    {
        return AdminAreas::pages()->render(self::RESOURCE, 'index', [
            'items' => fn () => self::model()::query()->orderBy('password')->get()
                ->map(fn (WeakPassword $item) => [
                    'id' => $item->id,
                    'password' => $item->password,
                    'destroyUrl' => route('admin.weak-passwords.destroy', $item),
                ]),
        ]);
    }

    public function store(WeakPasswordRequest $request): RedirectResponse
    {
        self::model()::query()->create($request->validated());

        return AdminAreas::pages()->back(self::RESOURCE, 'created');
    }

    public function destroy(string $weakPassword): RedirectResponse
    {
        self::model()::query()->findOrFail($weakPassword)->delete();

        return AdminAreas::pages()->back(self::RESOURCE, 'deleted');
    }
}
