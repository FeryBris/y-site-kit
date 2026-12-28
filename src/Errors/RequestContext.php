<?php

namespace YSiteKit\Errors;

use Illuminate\Auth\Events\Authenticated;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use YSiteKit\Modules;

/**
 * Laravel's Context for each request (the errors module): a request id, the
 * route and the user - added to every log line on its own, and carried into
 * the jobs the request queues, instead of each log call building its own.
 * Nothing personal beyond the user's id; no address, no input.
 */
final class RequestContext
{
    public static function routeMatched(RouteMatched $event): void
    {
        if (! Modules::enabled(Modules::ERRORS)) {
            return;
        }

        if (! Context::has('request_id')) {
            // A proxy's id is kept, cut to the column's 64 characters.
            Context::add('request_id', mb_substr((string) ($event->request->headers->get('X-Request-Id') ?: Str::uuid()), 0, 64));
        }
        Context::add('route', $event->route->getName() ?? $event->route->uri());
        Context::add('method', $event->request->method());
    }

    public static function authenticated(Authenticated $event): void
    {
        if (Modules::enabled(Modules::ERRORS)) {
            Context::add('user_id', $event->user->getAuthIdentifier());
        }
    }

    /** The current request's id, or null outside a request (a command, a test without one). */
    public static function id(): ?string
    {
        $id = Context::get('request_id');

        return is_string($id) ? $id : null;
    }
}
