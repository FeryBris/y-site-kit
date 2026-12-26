<?php

namespace YSiteKit\Health;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Who may read GET /health/status: `Authorization: Bearer {HEALTH_STATUS_TOKEN}`
 * (config services.health_status.token), and only from HEALTH_STATUS_IPS
 * when it's set. Without a token set the endpoint doesn't exist (404); an IP
 * outside the list is a 404 too, so even a stolen token doesn't tell anyone
 * else the endpoint exists; a wrong token is a 401.
 */
final class StatusGate
{
    public static function authorize(Request $request): void
    {
        $token = (string) config('services.health_status.token');
        abort_if($token === '', 404);
        abort_unless(self::isAllowedIp($request), 404);
        abort_unless(hash_equals($token, (string) $request->bearerToken()), 401);
    }

    /** HEALTH_STATUS_IPS: comma-separated IPv4 / IPv6 addresses or ranges (CIDR); unset = any. */
    public static function isAllowedIp(Request $request): bool
    {
        $allowed = array_values(array_filter(array_map('trim', explode(',', (string) config('services.health_status.ips')))));

        return $allowed === [] || IpUtils::checkIp((string) $request->ip(), $allowed);
    }
}
