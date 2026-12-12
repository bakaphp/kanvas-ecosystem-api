<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Channels;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Communication;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Companies\Models\Companies;
use Throwable;

/**
 * A notification's text. It leaves through the company's SMS connection like every other text, so
 * which vendor carries it, and what that vendor refuses, is not this channel's to know.
 */
class SmsChannel
{
    public const string TAG = 'notification';

    public function send(object $notifiable, Notification $notification): void
    {
        $message = $notification->toSms($notifiable);
        $app = $message['app'] ?? null;
        $company = $message['company'] ?? null;

        if (! $app instanceof Apps || ! $company instanceof Companies) {
            return;
        }

        if (empty($message['content']) || empty($message['phone'])) {
            return;
        }

        $communication = Communication::for($app, $company);

        // A company that texts nobody is not a text that failed: nothing to record or to log.
        if (! $communication->isReady(ChannelTypeEnum::SMS)) {
            return;
        }

        // Never thrown: the notification's other channels still have to go out, and a queued
        // notification retried after a send the provider took would text the same thing twice.
        try {
            $delivery = $communication
                ->sendToAddress(
                    (string) $message['phone'],
                    (string) $message['content'],
                    ChannelTypeEnum::SMS,
                    self::TAG
                )
                ->delivery(ChannelTypeEnum::SMS);
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        if ($delivery === null || $delivery->status->mayHaveReachedTheProvider()) {
            return;
        }

        Log::channel('single')->warning('SMS notification not sent', [
            'companies_id' => $company->getId(),
            'notification' => $notification::class,
            'user_id' => $message['user_id'] ?? null,
            'delivery_id' => $delivery->getId(),
            'reason' => $delivery->error_code,
            'phone_last4' => substr((string) $message['phone'], -4),
        ]);
    }
}
