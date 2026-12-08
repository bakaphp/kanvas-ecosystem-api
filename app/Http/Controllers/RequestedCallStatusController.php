<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\RequestedCalls\Actions\RecordCallOutcomeAction;
use Kanvas\Intelligence\Agents\RequestedCalls\CallStatusUrl;

/**
 * The voice runtime's status posts for a requested call (`callbacks.status_url`). Only calls that
 * end without reaching anyone matter here (busy, no answer, failed): a call that was picked up
 * reports through its transcript, which also tells a voicemail from a conversation. Answering-machine
 * detection (`answered_machine`) is ignored: it fires as the line is answered, before any message is
 * left, and is wrong for a person with a long greeting. Twilio's own status (`twilio_status`) tells
 * busy from no-answer, which the runtime folds into `failed`.
 */
class RequestedCallStatusController extends Controller
{
    use KanvasJobsTrait;

    private const array TWILIO_OUTCOMES = [
        'busy' => RecordCallOutcomeAction::BUSY,
        'no-answer' => RecordCallOutcomeAction::NO_ANSWER,
    ];

    public function store(
        Request $request,
        int $people,
        string $ref,
        string $signature
    ): Response {
        if (! CallStatusUrl::isValid($people, $ref, $signature)) {
            return response('', 403);
        }

        if ((string) $request->input('status') !== 'failed') {
            return response('', 204);
        }
        $outcome = self::TWILIO_OUTCOMES[(string) $request->input('twilio_status')]
            ?? RecordCallOutcomeAction::FAILED;

        $person = People::query()->whereKey($people)->notDeleted()->first();
        if ($person !== null) {
            // The subject's note and the notification resolve the app from the container.
            $this->overwriteAppService($person->app);
            new RecordCallOutcomeAction(
                people: $person,
                requestRef: $ref,
                outcome: $outcome,
            )->execute();
        }

        return response('', 204);
    }
}
