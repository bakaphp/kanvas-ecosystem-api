<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Support;

use Baka\Support\Str;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Users\Models\Users;

final class CampaignTemplateContext
{
    public static function forUser(Campaign $campaign, Users $user): array
    {
        $settings = $campaign->settings ?? [];
        $app = $campaign->app;

        return [
            'recipient' => [
                'firstname' => Str::trimToNull($user->firstname) ?? '',
                'lastname' => Str::trimToNull($user->lastname) ?? '',
                'email' => (string) $user->email,
            ],
            'campaign' => [
                'cta_url' => $settings['cta_url'] ?? null,
                'cta_label' => $settings['cta_label'] ?? null,
                'preheader' => $settings['preheader'] ?? null,
            ],
            'app' => [
                'name' => $app->name,
                'url' => $app->url,
            ],
        ];
    }
}
