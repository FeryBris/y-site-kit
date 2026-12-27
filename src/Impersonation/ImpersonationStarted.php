<?php

namespace YSiteKit\Impersonation;

use Illuminate\Contracts\Auth\Authenticatable;

/** A superadmin starts seeing the site as $target (dispatched still as the superadmin). */
final class ImpersonationStarted
{
    public function __construct(public readonly Authenticatable $actor, public readonly Authenticatable $target) {}
}
