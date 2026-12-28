<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Slack\Actions;

use Kanvas\Connectors\Slack\Services\SlackReceiverService;
use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * Builds the Slack app manifest for an agent, plus the link the customer clicks to create it.
 *
 * We do NOT call apps.manifest.create. That would put the app in Kanvas's Slack org, and installing
 * it into the customer's workspace would then require Public Distribution — a toggle with no API,
 * flipped by a human on api.slack.com, once per app. 200 agents would be 200 manual toggles.
 *
 * So the customer creates the app in THEIR OWN workspace from this manifest. App and workspace are
 * then the same org, distribution never enters the picture, and they only have to paste the tokens
 * back. Requires a Slack admin (or app-install permission) on their side — that's the accepted cost.
 */
class GenerateSlackManifestAction
{
    private const int MAX_APP_NAME = 35;
    private const int MAX_BOT_NAME = 80;

    public const array BOT_SCOPES = [
        'chat:write',
        'app_mentions:read',
        'im:history',
        'im:read',
        'im:write',
        'mpim:history',
        'mpim:read',
        'mpim:write',
        'channels:history',
        'channels:read',
        'groups:history',
        'groups:read',
        'files:read',
        'remote_files:read',
        'files:write',
        'reactions:read',
        'reactions:write',
        'users:read',
        'users:read.email',
        'users.profile:read',
    ];

    /**
     * `message.channels` / `message.groups` deliver every message in a room the bot was invited to,
     * so it has the conversation in view when it is finally tagged; the webhook stores them all and
     * answers only the tagged ones. `app_mention` stays for the room it is NOT in yet (the "invite
     * me" reply) — once a member, the same mention also arrives as a plain message and the webhook
     * dedupes on the message timestamp. `member_joined_channel` is the invite itself, which starts
     * the history backfill.
     */
    private const array BOT_EVENTS = [
        'app_mention',
        'message.im',
        'message.mpim',
        'message.channels',
        'message.groups',
        'member_joined_channel',
        'app_uninstalled',
        'tokens_revoked',
    ];

    /**
     * A scope added to the manifest after an app was installed is not granted until the app is
     * reinstalled, so an old install connects fine and then fails on the first call that needs it.
     *
     * @param list<string>|null $granted
     *
     * @return list<string>|null null when Slack did not say what it granted
     */
    public static function missingScopes(?array $granted): ?array
    {
        return $granted === null ? null : array_values(array_diff(self::BOT_SCOPES, $granted));
    }

    public function __construct(
        private readonly Agent $agent,
    ) {
    }

    /**
     * @return array{manifest_json: string, install_url: string, request_url: string}
     */
    public function execute(): array
    {
        $receiver = new SlackReceiverService()->forAgent($this->agent);

        $requestUrl = $receiver->getUrl();
        $manifest = (string) json_encode($this->manifest($requestUrl), JSON_UNESCAPED_SLASHES);

        return [
            'manifest_json' => $manifest,
            'install_url' => 'https://api.slack.com/apps?new_app=1&manifest_json=' . urlencode($manifest),
            'request_url' => $requestUrl,
        ];
    }

    private function manifest(string $requestUrl): array
    {
        // Slack rejects a manifest with an empty app name or bot display_name, and an agent's name
        // is nullable in practice — fall back to something stable and unique so provisioning never
        // dead-ends.
        $name = trim($this->agent->name ?? '') ?: 'Kanvas Agent ' . (int) $this->agent->getId();

        return [
            'display_information' => [
                'name' => mb_substr($name, 0, self::MAX_APP_NAME),
                'description' => mb_substr('Kanvas agent: ' . $name, 0, self::MAX_APP_NAME * 2),
            ],
            'features' => [
                'bot_user' => [
                    'display_name' => mb_substr($name, 0, self::MAX_BOT_NAME),
                    'always_online' => true,
                ],
                // The Messages tab IS the DM surface. Off, clicking the agent gives no place to
                // type — and DM is half of how you talk to the agent.
                'app_home' => [
                    'messages_tab_enabled' => true,
                    'messages_tab_read_only_enabled' => false,
                ],
            ],
            'oauth_config' => [
                'scopes' => ['bot' => self::BOT_SCOPES],
            ],
            'settings' => [
                'event_subscriptions' => [
                    'request_url' => $requestUrl,
                    'bot_events' => self::BOT_EVENTS,
                ],
                'org_deploy_enabled' => false,
                // Socket Mode is the container runtimes' path (Hermes/OpenClaw open their own
                // socket). This app talks to us over the Events API.
                'socket_mode_enabled' => false,
                'token_rotation_enabled' => false,
            ],
        ];
    }
}
