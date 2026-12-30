<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Services;

use Kanvas\Guild\Leads\Models\Lead;

final class HandoffSettingService
{
    /** Whether the handoff agent's verdict moves a handoff to action taken or resolved. Off unless set. */
    public const string AGENT_RESOLVES = 'handoff_agent_resolves';

    /** Whether the handoff agent's answer opens a handoff and notifies its people. Off unless set. */
    public const string AGENT_OPENS = 'handoff_agent_opens';

    /** The company's own value, else the app's. */
    public static function value(Lead $lead, string $setting): mixed
    {
        return $lead->company->get($setting) ?? $lead->app->get($setting);
    }

    /** The company's own switch, else the app's, else ours. */
    public static function isOn(Lead $lead, string $setting, bool $default): bool
    {
        $configured = self::value($lead, $setting);

        return $configured === null || $configured === '' ? $default : (bool) $configured;
    }
}
