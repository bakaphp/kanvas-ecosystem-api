<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Intellicheck;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Kanvas\Connectors\Intellicheck\Jobs\IdVerificationReceiverJob;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\ReceiverWebhookCall;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Connectors\Integration\Intellicheck\Concerns\BuildsIdVerificationLead;
use Tests\TestCase;

/**
 * The receiver's only job of its own is the Intellicheck-specific parse, so that is what is pinned
 * here: the base64 body, the `private_data.result` unwrap, the pictures leaving the payload, and the
 * query-param gate. Everything past that point is the shared `generate-id-verification` path.
 */
final class IdVerificationReceiverJobTest extends TestCase
{
    use BuildsIdVerificationLead;

    public function testRejectsARequestMissingAnyOfTheThreeQueryParams(): void
    {
        $receiver = new ReceiverWebhook();

        $this->assertFalse(IdVerificationReceiverJob::authenticateRequest(new Request(), $receiver));

        $this->assertFalse(IdVerificationReceiverJob::authenticateRequest(
            Request::create('/v1/receiver/x?token=t&lead=l', 'POST'),
            $receiver
        ));

        $this->assertFalse(IdVerificationReceiverJob::authenticateRequest(
            Request::create('/v1/receiver/x?token=t&eid=9', 'POST'),
            $receiver
        ));
    }

    public function testAcceptsARequestCarryingTokenLeadAndEid(): void
    {
        $this->assertTrue(IdVerificationReceiverJob::authenticateRequest(
            Request::create('/v1/receiver/x?token=t&lead=l&eid=9', 'POST'),
            new ReceiverWebhook()
        ));
    }

    public function testUnwrapsThePayloadFromPrivateDataResult(): void
    {
        $decoded = $this->decodeBody([
            'private_data' => [
                'result' => [
                    'idcheck' => ['data' => ['firstName' => 'Keira']],
                    'facial' => ['data' => ['matched' => true]],
                ],
            ],
        ]);

        $this->assertArrayHasKey('idcheck', $decoded);
        $this->assertArrayNotHasKey('private_data', $decoded);
        $this->assertSame('Keira', $decoded['idcheck']['data']['firstName']);
    }

    /**
     * A body that is already unwrapped has to keep working: the legacy controller forwarded that shape
     * to Kanvas, so replayed payloads captured from it arrive without the envelope.
     */
    public function testAcceptsAnAlreadyUnwrappedPayload(): void
    {
        $decoded = $this->decodeBody(['idcheck' => ['data' => ['firstName' => 'Keira']]]);

        $this->assertSame('Keira', $decoded['idcheck']['data']['firstName']);
    }

    public function testReturnsNothingForABodyThatIsNotBase64EncodedJson(): void
    {
        $this->assertSame([], $this->invokeDecodeBody('not base64 at all'));
        $this->assertSame([], $this->invokeDecodeBody(base64_encode('{"broken":')));
        $this->assertSame([], $this->invokeDecodeBody(''));
    }

    /**
     * The selfie travels as a separate argument so it never lands inside the message payload. The
     * receiver reads it off `facial.data.photoFace` and drops the key.
     */
    public function testTheSelfieIsStrippedFromTheVerificationPayload(): void
    {
        $verificationData = [
            'facial' => ['data' => ['matched' => true, 'isLive' => true, 'photoFace' => 'BASE64SELFIE']],
        ];

        $images = $this->takeImages($verificationData, new Lead());

        $this->assertSame(['front' => null, 'back' => null, 'face' => 'BASE64SELFIE'], $images);
        $this->assertArrayNotHasKey('photoFace', $verificationData['facial']['data']);
        $this->assertTrue($verificationData['facial']['data']['matched'], 'the rest of facial survives');
    }

    /**
     * The workflow's params are saved whole in the integration history, so a license side has to leave
     * the receiver as a file's uuid, never as base64.
     */
    public function testTheReturnedLicenseSidesAreStoredAndHandedOnAsUuids(): void
    {
        // Whatever disk the app stores on, nothing leaves the test.
        $disk = Storage::fake('license-sides');
        Storage::partialMock()->shouldReceive('build', 'disk')->andReturn($disk);

        $lead = $this->makeLead();
        $image = base64_encode((string) UploadedFile::fake()->image('license.jpg')->getContent());
        $verificationData = [
            'idcheck' => ['data' => ['firstName' => 'Keira']],
            'images' => ['front' => $image, 'back' => $image, 'selfie' => 'BASE64SELFIE'],
        ];

        $images = $this->takeImages($verificationData, $lead);

        foreach (['front', 'back'] as $side) {
            $file = Filesystem::getByUuidFromCompanyApp((string) $images[$side], $lead->company, $lead->app);
            $this->assertStringStartsWith('drivers-license-' . $side, $file->name);
        }

        $this->assertNotSame($images['front'], $images['back']);
        $this->assertSame('BASE64SELFIE', $images['face'], 'the selfie falls back to the images object');
        $this->assertArrayNotHasKey('images', $verificationData);
        $this->assertSame('Keira', $verificationData['idcheck']['data']['firstName']);
    }

    /** Intellicheck sends `null` for a side it did not photograph, e.g. a back read as a barcode only. */
    public function testASideIntellicheckDidNotPhotographStaysUnset(): void
    {
        $verificationData = ['images' => ['front' => null, 'back' => '', 'selfie' => null]];

        $this->assertSame(
            ['front' => null, 'back' => null, 'face' => null],
            $this->takeImages($verificationData, new Lead())
        );
    }

    private function takeImages(array &$verificationData, Lead $lead): array
    {
        $job = new ReflectionClass(IdVerificationReceiverJob::class)->newInstanceWithoutConstructor();

        return new ReflectionMethod(IdVerificationReceiverJob::class, 'takeImages')
            ->invokeArgs($job, [&$verificationData, $lead]);
    }

    private function decodeBody(array $payload): array
    {
        return $this->invokeDecodeBody(base64_encode(json_encode($payload)));
    }

    private function invokeDecodeBody(string $rawPayload): array
    {
        $job = new ReflectionClass(IdVerificationReceiverJob::class)->newInstanceWithoutConstructor();

        $call = new ReceiverWebhookCall();
        $call->raw_payload = $rawPayload;

        $property = new ReflectionProperty(IdVerificationReceiverJob::class, 'webhookRequest');
        $property->setValue($job, $call);

        return new ReflectionMethod(IdVerificationReceiverJob::class, 'decodeBody')->invoke($job);
    }
}
