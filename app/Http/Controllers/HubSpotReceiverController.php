<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\HubSpot\Actions\EnsureHubSpotEventsReceiverAction;
use Kanvas\Connectors\HubSpot\Actions\StoreHubSpotEventsAction;
use Kanvas\Connectors\HubSpot\Enums\SyncStateEnum;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Kanvas\Connectors\HubSpot\Support\HubSpotSignature;

/**
 * The one URL Kanvas's HubSpot app posts every account's events to. Each event names its account
 * (`portalId`); the account's company gets its share on its own receiver.
 *
 * Unknown and disconnected accounts are acknowledged, not refused: HubSpot retries any non-2xx for a
 * day, and the reconciler catches a reconnected company up anyway.
 */
class HubSpotReceiverController extends BaseController
{
    use KanvasJobsTrait;

    private const array ROUTED_STATES = [
        SyncStateEnum::SETTING_UP->value,
        SyncStateEnum::SYNCED->value,
    ];

    public function store(Request $request): JsonResponse
    {
        if (! HubSpotSignature::fromRequest($request)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $events = json_decode($request->getContent(), true);

        if (! is_array($events) || ! array_is_list($events)) {
            return response()->json(['message' => 'Receiver processed']);
        }

        $byAccount = [];

        foreach ($events as $event) {
            if (is_array($event) && isset($event['portalId'])) {
                $byAccount[(int) $event['portalId']][] = $event;
            }
        }

        foreach ($byAccount as $hubId => $accountEvents) {
            $this->route($hubId, $accountEvents, $request);
        }

        return response()->json(['message' => 'Receiver processed']);
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function route(int $hubId, array $events, Request $request): void
    {
        $integrationCompany = HubSpotConnections::forHub($hubId);

        $routed = $integrationCompany !== null
            && in_array($integrationCompany->getSyncState(), self::ROUTED_STATES, true);

        if (! $routed) {
            return;
        }

        $app = Apps::getById((int) $integrationCompany->apps_id);
        $this->overwriteAppService($app);

        $receiver = new EnsureHubSpotEventsReceiverAction($integrationCompany, $app)->find();

        if ($receiver !== null) {
            new StoreHubSpotEventsAction($receiver, $events, $request)->execute();
        }
    }
}
