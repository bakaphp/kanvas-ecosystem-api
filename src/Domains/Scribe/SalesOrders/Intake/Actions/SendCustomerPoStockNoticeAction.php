<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Kanvas\Intelligence\Agents\Actions\Outreach\PersistOutboundMessageAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Scribe\Delivery\Services\DocumentPdfMailerService;
use Kanvas\Scribe\SalesOrders\Intake\Notifications\CustomerPoStockNoticeNotification;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoStockNotice;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Users\Models\Users;
use Throwable;

/** Tells the customer what is available, never changing the order; a plain email, as there is no page for it. */
class SendCustomerPoStockNoticeAction
{
    public const string SENT_FIELD = 'customer_po_stock_notice';

    /**
     * @param list<string> $recipients
     * @param array<string, mixed> $approved CustomerPoStockNotice::of() as the person saw it
     */
    public function __construct(
        private readonly SalesOrder $order,
        private readonly Users $user,
        private readonly array $recipients,
        private readonly array $approved,
        private readonly ?string $note = null,
        private readonly ?Agent $agent = null,
    ) {
    }

    /**
     * One mail per address, so one that fails does not hide who already has the notice.
     *
     * @return array{sent_to: list<string>, failed: list<string>}
     */
    public function execute(): array
    {
        $notice = new CustomerPoStockNotice()->of($this->order);

        if ($notice !== $this->approved) {
            throw new ValidationException(
                "{$this->order->order_number} changed since the notice was shown, so nothing was sent. Show it again."
            );
        }

        $recipients = DocumentPdfMailerService::validRecipients($this->recipients, 'stock notice');

        $sentTo = [];
        $failed = [];

        foreach ($recipients as $email) {
            $notification = new CustomerPoStockNoticeNotification($this->order, $notice, $this->note);

            try {
                NotificationFacade::route('mail', $email)->notifyNow($notification);
                $sentTo[] = $email;
            } catch (Throwable $e) {
                report($e);
                $failed[] = $email;

                continue;
            }

            $this->recordOnPerson($email, $notification);
        }

        if ($sentTo !== []) {
            $this->order->set(self::SENT_FIELD, [
                'sent_at' => Carbon::now()->toIso8601String(),
                'sent_to' => $sentTo,
                'users_id' => $this->user->getId(),
            ]);
        }

        return ['sent_to' => $sentTo, 'failed' => $failed];
    }

    /** A history that fails to save never turns a delivered email into a failed send. */
    private function recordOnPerson(string $email, CustomerPoStockNoticeNotification $notification): void
    {
        try {
            $person = People::query()
                ->fromCompany($this->order->company)
                ->fromApp($this->order->app)
                ->notDeleted()
                ->whereIn('id', $this->order->customer?->peoples()->pluck('peoples.id')->all() ?? [])
                ->whereHas('contacts', fn (Builder $query): Builder => $query->where('value', $email))
                ->first();

            if ($person === null) {
                return;
            }

            new PersistOutboundMessageAction(
                entity: $person,
                user: $this->agent?->user ?? $this->user,
                channelType: LeadCommunicationChannelEnum::EMAIL->value,
                recipient: $email,
                content: $notification->getEmailContent(),
                subject: $notification->getSubject(),
                agent: $this->agent,
                fromAi: $this->agent !== null,
                tag: 'scribe-stock-notice',
            )->execute([]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
