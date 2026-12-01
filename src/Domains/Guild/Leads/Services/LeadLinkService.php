<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Services;

use Baka\Support\Url;
use Illuminate\Support\Facades\Cache;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * The links a company hands to its leads (an application form, a portal). The company sets each one
 * once as a URL template; a lead gets it filled in and shortened, so an agent copies a finished link
 * instead of assembling one around a uuid.
 */
class LeadLinkService
{
    private const int CACHE_TTL_SECONDS = 2_592_000;

    /**
     * @return array<string, string> link name => short URL, or the full URL when it could not be shortened
     */
    public static function linksFor(Lead $lead): array
    {
        $templates = $lead->company?->get(ConfigurationEnum::LEAD_LINKS->value);

        if (! is_array($templates)) {
            return [];
        }

        $links = [];
        foreach ($templates as $name => $template) {
            $url = is_string($template) ? self::fill($template, $lead) : null;

            if (is_string($name) && $url !== null) {
                $links[$name] = self::shorten($url, $lead);
            }
        }

        return $links;
    }

    private static function fill(string $template, Lead $lead): ?string
    {
        $url = strtr(trim($template), [
            '{lead_uuid}' => (string) $lead->uuid,
            '{lead_id}' => (string) $lead->getId(),
        ]);

        $isHttps = str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false;

        return $isHttps ? $url : null;
    }

    /**
     * Only a link that was shortened is kept, so one short.io outage does not pin the long URL on a lead.
     */
    private static function shorten(string $url, Lead $lead): string
    {
        $key = 'lead-link:' . $lead->apps_id . ':' . $lead->companies_id . ':' . sha1($url);
        $cached = Cache::get($key);

        if (is_string($cached)) {
            return $cached;
        }

        $short = Url::shortLink($url, $lead->app, $lead->company);

        if ($short !== $url) {
            Cache::put($key, $short, self::CACHE_TTL_SECONDS);
        }

        return $short;
    }
}
