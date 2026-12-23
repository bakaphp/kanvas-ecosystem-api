<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Routing\Controller as BaseController;
use Kanvas\Notifications\Actions\UnsubscribeFromMarketingAction;
use Kanvas\Notifications\Exceptions\SigningSecretNotConfigured;
use Kanvas\Notifications\Support\UnsubscribeToken;

class NotificationUnsubscribeController extends BaseController
{
    public function show(string $token): Response
    {
        try {
            $target = UnsubscribeToken::parse($token);
        } catch (SigningSecretNotConfigured) {
            return response('Unavailable', 503);
        }

        if ($target === null) {
            return response('Not found', 404);
        }

        return response(view('notifications.unsubscribe-confirm', ['action' => url()->current()])->render());
    }

    public function store(string $token): Response
    {
        try {
            $unsubscribed = new UnsubscribeFromMarketingAction($token)->execute();
        } catch (SigningSecretNotConfigured) {
            return response('Unavailable', 503);
        }

        if (! $unsubscribed) {
            return response('Not found', 404);
        }

        return response(view('notifications.unsubscribed')->render());
    }
}
