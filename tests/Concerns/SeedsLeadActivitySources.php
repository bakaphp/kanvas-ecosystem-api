<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityDefinition;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityKindEnum;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadHandOffNotification;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use Kanvas\Users\Models\Users;

/**
 * What the Sales AI Performance dashboard counts, written the way production writes it: leads,
 * AI sends, customer replies, rep messages, delivery outcomes, handoffs and AI bookings.
 *
 * Times are UTC strings; the dealer is in New York (UTC-5 in December).
 */
trait SeedsLeadActivitySources
{
    use CreatesEventLookups;

    protected Apps $kanvasApp;
    protected Companies $company;
    protected Users $rep;
    protected MessageType $sms;
    protected MessageType $email;

    /**
     * A company of its own, open 09:00–17:00 on weekdays: every assertion is a count over one
     * company, so a sibling worker writing to the shared test company would change the answer.
     */
    protected function seedDealer(): void
    {
        $this->kanvasApp = app(Apps::class);
        $this->rep = auth()->user();
        $this->company = Companies::factory()->create(['users_id' => $this->rep->getId()]);
        $this->company->associateApp($this->kanvasApp);
        $this->company->timezone = 'America/New_York';
        $this->company->saveOrFail();
        $this->company->set(ConfigurationEnum::WORKING_HOURS->value, [
            'monday' => '09:00 - 17:00',
            'tuesday' => '09:00 - 17:00',
            'wednesday' => '09:00 - 17:00',
            'thursday' => '09:00 - 17:00',
            'friday' => '09:00 - 17:00',
            'saturday' => 'Closed',
            'sunday' => 'Closed',
        ]);

        $this->sms = MessageType::factory()->create([
            'apps_id' => $this->kanvasApp->getId(),
            'verb' => 'sms-' . fake()->unique()->lexify('????'),
        ]);
        $this->email = MessageType::factory()->create([
            'apps_id' => $this->kanvasApp->getId(),
            'verb' => 'email-' . fake()->unique()->lexify('????'),
        ]);
    }

    protected function lead(string $createdAt, ?Companies $company = null, ?Users $owner = null): Lead
    {
        $lead = Lead::factory()
            ->withAppAndCompany($this->kanvasApp->getId(), ($company ?? $this->company)->getId())
            ->create(['leads_owner_id' => ($owner ?? $this->rep)->getId(), 'leads_sources_id' => 0]);
        Lead::query()->whereKey($lead->getId())->update(['created_at' => Carbon::parse($createdAt, 'UTC')]);

        return $lead->refresh();
    }

    /**
     * An AI send, unless `$reply` makes it the customer's message or `$from` a rep's.
     */
    protected function send(
        Lead $lead,
        MessageType $type,
        string $at,
        ?Companies $company = null,
        ?string $reply = null,
        bool $linked = true,
        ?Users $from = null
    ): Message {
        $company ??= $this->company;
        $payload = match (true) {
            $reply !== null => ['from_me' => false, 'text' => $reply],
            $from !== null => ['from_me' => true],
            default => ['from_me' => true, 'from_ia' => true],
        };
        $message = Message::factory()->create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $company->getId(),
            'users_id' => ($from ?? $this->rep)->getId(),
            'people_id' => $lead->people_id,
            'message_types_id' => $type->getId(),
            'message' => $payload,
        ]);
        Message::query()->whereKey($message->getId())->update(['created_at' => Carbon::parse($at, 'UTC')]);

        if ($linked) {
            $this->linkToLead($message, $lead);
        }

        return $message->refresh();
    }

    protected function linkToLead(Message $message, Lead $lead): void
    {
        AppModuleMessage::create([
            'message_id' => $message->getId(),
            'message_types_id' => $message->message_types_id,
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $message->companies_id,
            'system_modules' => Lead::class,
            'entity_id' => $lead->getId(),
            'is_deleted' => 0,
        ]);
    }

    /**
     * The shape MarkLeadMessagesAsRespondedAction leaves on a customer message a rep answered.
     */
    protected function answer(Message $inbound, Message $reply): void
    {
        Message::query()->whereKey($inbound->getId())->update(['response_message_id' => $reply->getId()]);
    }

    protected function delivered(Message $message, bool $opened): Delivery
    {
        return $this->delivery($message, 'delivered', [
            'delivered_at' => Carbon::now(),
            'opened_at' => $opened ? Carbon::now() : null,
        ]);
    }

    protected function bounced(Message $message): Delivery
    {
        return $this->delivery($message, 'failed', ['bounced_at' => Carbon::now()]);
    }

    /**
     * @param array<string, mixed> $outcome
     */
    protected function delivery(Message $message, string $status, array $outcome = []): Delivery
    {
        $delivery = new Delivery();
        $delivery->forceFill([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $message->companies_id,
            'request_id' => 0,
            'channel' => 'email',
            'status' => $status,
            'message_id' => $message->getId(),
            // The ledger row is written when the send goes out, not when its outcome arrives.
            'created_at' => $message->created_at,
            ...$outcome,
        ])->saveOrFail();

        return $delivery;
    }

    /**
     * The dealer's row for one source record, as the last fill left it.
     */
    protected function activityRow(LeadActivityKindEnum $kind, Message|Lead|int $source): object
    {
        $sourceId = is_int($source) ? $source : $source->getId();
        $row = LeadActivityDefinition::query($this->kanvasApp, $this->company)
            ->where('activity_id', $kind->activityId($sourceId))
            ->first();
        $this->assertNotNull($row, sprintf('no %s row for source id %d', $kind->value, $sourceId));

        return $row;
    }

    protected function optOut(Lead $lead): void
    {
        $contact = new Contact();
        $contact->forceFill([
            'peoples_id' => $lead->people_id,
            'contacts_types_id' => 2,
            'value' => '+1809555' . random_int(1000, 9999),
            'weight' => 0,
            'is_opt_out' => 1,
        ])->saveOrFail();
    }

    protected function handoff(
        Lead $lead,
        string $at,
        int $sequence = 1,
        ?string $reason = null
    ): int {
        return (int) LeadHandOffNotification::query()->insertGetId([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $lead->companies_id,
            'leads_id' => $lead->getId(),
            'sequence' => $sequence,
            'handoff_type' => 'human',
            'reason' => $reason,
            'created_at' => Carbon::parse($at, 'UTC'),
        ]);
    }

    protected function aiBooking(Lead $lead, string $at): int
    {
        $typeId = $this->eventLookupId('event_types', $this->company);
        $classId = $this->eventLookupId('event_classes', $this->company);

        return (int) DB::connection('event')->table('events')->insertGetId([
            'uuid' => fake()->uuid(),
            'users_id' => $this->rep->getId(),
            'companies_id' => $lead->companies_id,
            'apps_id' => $this->kanvasApp->getId(),
            'theme_id' => $this->eventLookupId('themes', $this->company),
            'theme_area_id' => $this->eventLookupId('theme_areas', $this->company),
            'event_status_id' => $this->eventLookupId('event_statuses', $this->company),
            'event_type_id' => $typeId,
            'event_class_id' => $classId,
            'event_category_id' => $this->eventLookupId('event_categories', $this->company, [
                'event_type_id' => $typeId,
                'event_class_id' => $classId,
                'slug' => 'test-category-' . uniqid('', true),
            ]),
            'name' => 'Test drive',
            'slug' => 'test-drive-' . fake()->unique()->uuid(),
            'resources_type' => Lead::class,
            'resources_id' => $lead->getId(),
            'booked_by_ai' => true,
            'is_deleted' => 0,
            'created_at' => Carbon::parse($at, 'UTC'),
            'updated_at' => Carbon::parse($at, 'UTC'),
        ]);
    }
}
