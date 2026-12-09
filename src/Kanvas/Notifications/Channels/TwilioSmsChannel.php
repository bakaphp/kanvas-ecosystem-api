<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Channels;

use Baka\Contracts\AppInterface;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Twilio\Client;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum;
use Kanvas\Connectors\Twilio\Services\MessageErrorClassifierService;
use Kanvas\Connectors\Twilio\Services\NotificationSmsGuardService;
use Kanvas\Connectors\Twilio\TwilioInbound;
use Twilio\Exceptions\RestException;
use Twilio\Rest\Client as TwilioClient;

class TwilioSmsChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        $message = $notification->toSms($notifiable);
        if (empty($message)) {
            return;
        }

        $company = $message['company'];
        $cellphone = $message['phone'];
        $content = $message['content'];
        $fromPhone = $company->get(ConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value);

        if (empty($fromPhone) || empty($content) || empty($cellphone)) {
            return;
        }

        $client = $this->client($company);
        $refusal = $this->guard($client)->refusalFor($company, (string) $fromPhone, (string) $cellphone);

        // A skipped text must not throw: the notification's other channels still have to go out.
        if ($refusal !== null) {
            Log::channel('single')->warning('Twilio SMS notification skipped', [
                'companies_id' => $company->getId(),
                'notification' => $notification::class,
                'user_id' => $message['user_id'] ?? null,
                'reason' => $refusal,
                'phone_last4' => substr((string) $cellphone, -4),
            ]);

            return;
        }

        $app = $message['app'] ?? null;

        try {
            $client->messages->create(
                $cellphone,
                array_filter([
                    'from' => $fromPhone,
                    'body' => $content,
                    'statusCallback' => $app instanceof AppInterface
                        ? TwilioInbound::statusCallbackUrl($app, $company)
                        : null,
                ])
            );
        } catch (RestException $exception) {
            if (MessageErrorClassifierService::classify($exception) === 'opted_out') {
                NotificationSmsGuardService::blockOnCarrierFailure(
                    $company,
                    (string) $cellphone,
                    (string) $exception->getCode()
                );
            }

            if ($exception->getStatusCode() !== 400) {
                throw $exception;
            }

            Log::channel('single')->warning('Twilio SMS rejected with HTTP 400', [
                'companies_id' => $company->getId(),
                'notification' => $notification::class,
                'twilio_code' => $exception->getCode(),
                'message' => $exception->getMessage(),
            ]);
        }
    }

    protected function client(Companies $company): TwilioClient
    {
        return Client::getInstanceByCompany($company);
    }

    protected function guard(TwilioClient $client): NotificationSmsGuardService
    {
        return new NotificationSmsGuardService($client);
    }
}
