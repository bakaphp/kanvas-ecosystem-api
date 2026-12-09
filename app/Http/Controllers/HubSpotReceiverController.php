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
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Enums\SyncStateEnum;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Kanvas\Connectors\HubSpot\Support\HubSpotCredentials;
use Kanvas\Connectors\HubSpot\Support\HubSpotSignature;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

/**
 * The one URL every HubSpot app Kanvas connects through posts its accounts' events to. Each event names
 * its account (`portalId`); an account's events are routed to its company only when the request is
 * signed with the secret of the HubSpot app that account connected through, so one app's secret can
 * never speak for another app's accounts.
 *
 * Unknown and disconnected accounts are acknowledged, not refused, when the shared app signed the
 * request: HubSpot retries any non-2xx for a day, and the reconciler catches a reconnected company up.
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
        $authentic = HubSpotSignature::fromRequest(
            $request,
            HubSpotCredentials::shared(ConfigurationEnum::CLIENT_SECRET)
        );

        foreach ($this->byAccount($request) as $hubId => $events) {
            $integrationCompany = HubSpotConnections::forHub($hubId);

            if ($integrationCompany === null) {
                continue;
            }

            $app = Apps::getById((int) $integrationCompany->apps_id);

            if (! HubSpotSignature::fromRequest($request, new HubSpotCredentials($app)->signingSecret())) {
                continue;
            }

            $authentic = true;
            $this->route($integrationCompany, $app, $events, $request);
        }

        return $authentic
            ? response()->json(['message' => 'Receiver processed'])
            : response()->json(['message' => 'Unauthorized'], 401);
    }

    /**
     * @return array<int, list<array<string, mixed>>> account id => its events
     */
    private function byAccount(Request $request): array
    {
        $events = json_decode($request->getContent(), true);

        if (! is_array($events) || ! array_is_list($events)) {
            return [];
        }

        $byAccount = [];

        foreach ($events as $event) {
            if (is_array($event) && isset($event['portalId'])) {
                $byAccount[(int) $event['portalId']][] = $event;
            }
        }

        return $byAccount;
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function route(
        IntegrationsCompany $integrationCompany,
        Apps $app,
        array $events,
        Request $request
    ): void {
        if (! in_array($integrationCompany->getSyncState(), self::ROUTED_STATES, true)) {
            return;
        }

        $this->overwriteAppService($app);

        $receiver = new EnsureHubSpotEventsReceiverAction($integrationCompany, $app)->find();

        if ($receiver !== null) {
            new StoreHubSpotEventsAction($receiver, $events, $request)->execute();
        }
    }
}
