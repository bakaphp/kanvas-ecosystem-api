<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Twilio\Services;

use Baka\Contracts\AppInterface;
use Kanvas\Auth\Contracts\PhoneVerificationProvider;
use Kanvas\Connectors\Twilio\Client;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;
use Override;
use Twilio\Exceptions\RestException;
use Twilio\Exceptions\TwilioException;
use Twilio\Rest\Client as TwilioClient;
use Twilio\Rest\Verify\V2\ServiceContext;

class TwilioPhoneVerificationProvider implements PhoneVerificationProvider
{
    #[Override]
    public function send(AppInterface $app, string $phone): string
    {
        try {
            return (string) $this->service($app)->verifications->create($phone, 'sms')->sid;
        } catch (TwilioException $e) {
            throw $this->withoutDetails($e);
        }
    }

    #[Override]
    public function check(AppInterface $app, string $verificationId, string $code): bool
    {
        try {
            return $this->service($app)->verificationChecks->create([
                'verificationSid' => $verificationId,
                'code' => $code,
            ])->valid === true;
        } catch (TwilioException $e) {
            if ($this->isGone($e)) {
                return false;
            }

            throw $this->withoutDetails($e);
        }
    }

    #[Override]
    public function cancel(AppInterface $app, string $verificationId): void
    {
        try {
            $this->service($app)->verifications($verificationId)->update('canceled');
        } catch (TwilioException $e) {
            if (! $this->isGone($e)) {
                throw $this->withoutDetails($e);
            }
        }
    }

    protected function client(AppInterface $app): TwilioClient
    {
        return Client::getInstance($app);
    }

    private function service(AppInterface $app): ServiceContext
    {
        $serviceSid = $app->get(ConfigurationEnum::TWILIO_VERIFICATION_SID->value);

        if (empty($serviceSid)) {
            throw new ValidationException('Twilio Verify is not set for app (ID: ' . $app->getId() . ')');
        }

        return $this->client($app)->verify->v2->services((string) $serviceSid);
    }

    /**
     * Twilio answers 404 for a verification that was approved, expired or canceled.
     */
    private function isGone(TwilioException $e): bool
    {
        return $e instanceof RestException && $e->getStatusCode() === 404;
    }

    /**
     * Twilio's message can quote the phone number, and this one ends up in Sentry.
     */
    private function withoutDetails(TwilioException $e): ValidationException
    {
        return new ValidationException('Twilio Verify failed with error ' . $e->getCode());
    }
}
