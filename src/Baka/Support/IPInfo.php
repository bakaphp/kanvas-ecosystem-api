<?php

declare(strict_types=1);

namespace Baka\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class IPInfo
{
    protected string $apiToken;

    public function __construct()
    {
        $this->apiToken = config('kanvas.ipinfo.token'); // Add token to config/services.php
    }

    public function getIpInfo(string $ipAddress): ?array
    {
        $url = "https://ipinfo.io/{$ipAddress}";

        $response = Http::withToken($this->apiToken)->get($url);

        if ($response->successful()) {
            return $response->json();
        }

        return null;
    }

    /**
     * Get the real client IP address behind proxies/load balancers.
     *
     * Laravel's $request->ip() returns the proxy IP when behind AWS ALB/ELB or Nginx,
     * even with TrustProxies configured. This method reads the X-Forwarded-For header
     * directly: the entry our outermost proxy wrote when `kanvas.trusted_proxy_hops` is set, the
     * first entry otherwise.
     */
    public static function getClientIp(?Request $request = null): string
    {
        $request = $request ?? request();

        $forwardedFor = $request->header('X-Forwarded-For', '');

        if (is_string($forwardedFor) && $forwardedFor !== '') {
            $chain = array_map('trim', explode(',', $forwardedFor));

            // Each of our proxies appends the address it saw, so the client is counted from the right.
            $hops = (int) config('kanvas.trusted_proxy_hops');

            return $chain[$hops > 0 ? max(0, count($chain) - $hops) : 0];
        }

        return (string) $request->ip();
    }
}
