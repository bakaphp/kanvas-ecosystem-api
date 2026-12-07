<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\RequestedCalls\Actions\RecordCallOutcomeAction;
use Kanvas\Intelligence\Agents\RequestedCalls\CallStatusUrl;

/**
 * The voice runtime's status posts for a requested call (`callbacks.status_url`). Only calls that
 * end without reaching anyone matter here: an answered call reports through its transcript. Twilio's
 * own status (`twilio_status`) tells busy from no-answer, which the runtime folds into `failed`.
 */
class RequestedCallStatusController extends Controller
{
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

        $outcome = match ((string) $request->input('status')) {
            'answered_machine' => RecordCallOutcomeAction::VOICEMAIL,
            'failed' => self::TWILIO_OUTCOMES[(string) $request->input('twilio_status')] ?? RecordCallOutcomeAction::FAILED,
            default => null,
        };

        if ($outcome === null) {
            return response('', 204);
        }

        $person = People::query()->whereKey($people)->notDeleted()->first();
        if ($person !== null) {
            new RecordCallOutcomeAction(
                people: $person,
                requestRef: $ref,
                outcome: $outcome,
            )->execute();
        }

        return response('', 204);
    }
}
