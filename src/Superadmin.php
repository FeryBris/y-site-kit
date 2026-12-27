<?php

namespace YSiteKit;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\MissingAttributeException;

/** Whether a user is a superadmin (users.is_superadmin) - a site without the column has none. */
final class Superadmin
{
    public static function is(?Authenticatable $user): bool
    {
        try {
            return (bool) $user?->is_superadmin;
        } catch (MissingAttributeException) {
            // Eloquent's strict mode (preventAccessingMissingAttributes).
            return false;
        }
    }
}
