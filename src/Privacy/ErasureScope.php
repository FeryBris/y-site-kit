<?php

namespace YSiteKit\Privacy;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Whose data is erased: an account and/or every e-mail address they used (lower-cased). */
final class ErasureScope
{
    /** @param  list<string>  $emails */
    public function __construct(
        public readonly ?Model $user,
        public readonly array $emails,
    ) {}

    public static function of(?Model $user, ?string $email): self
    {
        return new self($user, array_values(array_unique(array_filter([
            $user?->getAttribute('email') ? mb_strtolower((string) $user->getAttribute('email')) : null,
            $email ? mb_strtolower(trim($email)) : null,
        ]))));
    }

    public function userId(): int|string|null
    {
        return $this->user?->getKey();
    }

    /**
     * A table's rows of this person: by $emailColumn (any case) and, when
     * $userColumn is given, by account. Nothing when there's neither.
     */
    public function rows(string $table, ?string $emailColumn = 'email', ?string $userColumn = 'user_id'): Builder
    {
        $byAccount = $userColumn && $this->userId() !== null;
        $byEmail = $emailColumn && $this->emails !== [];

        return DB::table($table)->where(fn (Builder $query) => $query
            ->when($byEmail, fn (Builder $query) => $query->orWhereIn(DB::raw("LOWER({$emailColumn})"), $this->emails))
            ->when($byAccount, fn (Builder $query) => $query->orWhere($userColumn, $this->userId()))
            ->when(! $byEmail && ! $byAccount, fn (Builder $query) => $query->whereRaw('1 = 0')));
    }
}
