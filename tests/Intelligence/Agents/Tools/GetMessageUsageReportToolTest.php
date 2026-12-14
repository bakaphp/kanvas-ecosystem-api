<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Enums\OperationKindEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Messages\Models\Request;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\GetMessageUsageReportTool;
use Kanvas\Social\Messages\Enums\MessageSenderTypeEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use Tests\TestCase;

class GetMessageUsageReportToolTest extends TestCase
{
    private function seedUsage(Companies $company): void
    {
        $app = app(Apps::class);

        $sms = MessageType::factory()->create(['apps_id' => $app->getId(), 'verb' => 'twilio-sms']);
        $email = MessageType::factory()->create(['apps_id' => $app->getId(), 'verb' => 'mailgun-email']);

        $make = function (MessageType $type, array $payload, int $isLocked = 0) use ($app, $company): void {
            Message::factory()->create([
                'apps_id' => $app->getId(),
                'companies_id' => $company->getId(),
                'message_types_id' => $type->getId(),
                'message' => $payload,
                'is_locked' => $isLocked,
            ]);
        };

        // 2 human SMS, 1 AI SMS, 1 inbound SMS, 1 human email; the locked AI draft is pending approval
        // and was never sent, so it must not count.
        $make($sms, ['content' => 'hi', 'from_me' => true]);
        $make($sms, ['content' => 'hi', 'from_me' => true]);
        $make($sms, ['content' => 'hi', 'from_me' => true, 'from_ia' => true]);
        $make($sms, ['content' => 'hi', 'from_me' => true, 'from_ia' => true], isLocked: 1);
        $make($sms, ['content' => 'hi', 'from_me' => false]);
        $make($email, ['content' => 'hi', 'from_me' => true]);
    }

    private function tool(Companies $company): GetMessageUsageReportTool
    {
        return new GetMessageUsageReportTool()->withContext(app(Apps::class), $company, auth()->user());
    }

    /**
     * @param  array<int, array<string, mixed>>  $breakdown
     * @return array<string, int>
     */
    private function nameCountMap(array $breakdown): array
    {
        $map = [];
        foreach ($breakdown as $row) {
            $map[$row['name']] = $row['count'];
        }

        return $map;
    }

    public function testReportsTotalsAndHumanVsAiSplit(): void
    {
        $company = Companies::factory()->create();
        $this->seedUsage($company);

        $result = $this->tool($company)('last_7_days', 'all');

        $this->assertSame('success', $result['status']);
        $this->assertSame(5, $result['totals']['messages']);

        $bySender = $this->nameCountMap($result['totals']['by_sender']);
        $this->assertSame(3, $bySender[MessageSenderTypeEnum::USER->label()]);
        $this->assertSame(1, $bySender[MessageSenderTypeEnum::AGENT->label()]);
        $this->assertSame(1, $bySender[MessageSenderTypeEnum::CONTACT->label()]);
    }

    public function testChannelFilterNarrowsToSmsOrEmail(): void
    {
        $company = Companies::factory()->create();
        $this->seedUsage($company);

        $this->assertSame(4, $this->tool($company)('last_7_days', 'sms')['totals']['messages']);
        $this->assertSame(1, $this->tool($company)('last_7_days', 'email')['totals']['messages']);
    }

    public function testInvalidChannelReturnsError(): void
    {
        // Error path validates before any query — reuse the current company (no isolation needed).
        $result = $this->tool(auth()->user()->getCurrentCompany())('last_7_days', 'carrier-pigeon');

        $this->assertSame('error', $result['status']);
    }

    public function testAPersonsDeliveryOutcomesComeAloneWhenAskedFor(): void
    {
        $company = Companies::factory()->create();
        $app = app(Apps::class);
        $personId = 990000 + random_int(1, 9999);

        $request = Request::create([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'kind' => OperationKindEnum::SEND,
            'people_id' => $personId,
            'content' => ['text' => 'hi'],
            'channels' => ['email'],
        ]);
        Delivery::create([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'request_id' => $request->getId(),
            'channel' => ChannelTypeEnum::EMAIL,
            'status' => DeliveryStatusEnum::READ,
            'accepted_at' => now(),
            'delivered_at' => now(),
            'opened_at' => now(),
            'last_event_at' => now(),
        ]);

        $result = $this->tool($company)(timeframe: 'last_7_days', people_id: $personId);

        $this->assertSame('success', $result['status']);
        $this->assertArrayNotHasKey('totals', $result);
        $this->assertSame(1, $result['delivery_outcomes']['sent']);
        $this->assertSame(1, $result['delivery_outcomes']['opened']);
        $this->assertEquals(100.0, $result['delivery_outcomes']['open_rate']);
    }
}
