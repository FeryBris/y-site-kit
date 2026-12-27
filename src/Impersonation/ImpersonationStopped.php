<?php

namespace YSiteKit\Impersonation;

use Illuminate\Contracts\Auth\Authenticatable;

/** The superadmin is back (dispatched as the superadmin again); $target is who they were. */
final class ImpersonationStopped
{
    public function __construct(public readonly Authenticatable $actor, public readonly ?Authenticatable $target) {}
}
