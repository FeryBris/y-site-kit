<?php

namespace YSiteKit\Passwords;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A password too common to allow (Systém > Slabé heslá) - stored in small
 * letters, any case matches. Refused for accounts with admin access, only
 * advised against for the others (NotWeakPassword).
 */
class WeakPassword extends Model
{
    protected $table = 'weak_passwords';

    protected $fillable = ['password'];

    public static function isWeak(?string $password): bool
    {
        return filled($password) && self::query()->where('password', self::normalize($password))->exists();
    }

    public static function normalize(string $password): string
    {
        return mb_strtolower(trim($password));
    }

    /** @return list<string> the kit's list (data/weak_passwords.json) */
    public static function defaults(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../../data/weak_passwords.json'), true);
    }

    /** Adds the kit's list; ones already there (or deleted by hand and re-added) stay as they are. Returns how many were new. */
    public static function seedDefaults(): int
    {
        $now = now();

        return DB::table('weak_passwords')->insertOrIgnore(array_map(
            fn (string $password) => ['password' => $password, 'created_at' => $now, 'updated_at' => $now],
            self::defaults(),
        ));
    }
}
