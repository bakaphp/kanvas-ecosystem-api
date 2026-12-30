<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Notifications;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Kanvas\Apps\Models\Apps;
use Kanvas\Notifications\Actions\LiftEmailSuppressionAction;
use Kanvas\Notifications\Actions\SuppressEmailAddressAction;
use Kanvas\Notifications\Enums\EmailSuppressionReasonEnum;
use Kanvas\Notifications\Models\EmailSuppression;
use Tests\TestCase;

final class EmailSuppressionTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem'];

    private function suppress(string $email, ?Carbon $occurredAt = null, ?string $detail = null): EmailSuppression
    {
        return new SuppressEmailAddressAction(
            app: app(Apps::class),
            email: $email,
            reason: EmailSuppressionReasonEnum::HARD_BOUNCE,
            source: 'mailgun',
            occurredAt: $occurredAt,
            providerCode: '550',
            detail: $detail,
        )->execute();
    }

    public function testSuppressNormalizesTheAddressAndTheLookupDoes(): void
    {
        $this->suppress('  Mixed.Case@Example.COM ');

        $this->assertTrue(EmailSuppression::isSuppressed(app(Apps::class), 'mixed.case@example.com'));
        $this->assertTrue(EmailSuppression::isSuppressed(app(Apps::class), ' MIXED.case@example.com'));
        $this->assertFalse(EmailSuppression::isSuppressed(app(Apps::class), 'other@example.com'));
    }

    public function testASecondFailureRefreshesTheSameRow(): void
    {
        $first = $this->suppress('twice@example.com', Carbon::now()->subDay(), 'first');
        $second = $this->suppress('twice@example.com', Carbon::now(), 'second');

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame('second', $second->detail);
        $this->assertSame(
            1,
            EmailSuppression::query()->where('email', 'twice@example.com')->count()
        );
    }

    public function testLiftingStopsTheSuppression(): void
    {
        $this->suppress('lift@example.com');

        $lifted = new LiftEmailSuppressionAction(app(Apps::class), 'LIFT@example.com')->execute();

        $this->assertTrue($lifted);
        $this->assertFalse(EmailSuppression::isSuppressed(app(Apps::class), 'lift@example.com'));
        $this->assertNotNull(
            EmailSuppression::query()->where('email', 'lift@example.com')->firstOrFail()->lifted_at
        );
    }

    public function testLiftingAnUnsuppressedAddressChangesNothing(): void
    {
        $this->assertFalse(new LiftEmailSuppressionAction(app(Apps::class), 'none@example.com')->execute());
    }

    public function testALiftedAddressThatFailsAgainIsSwitchedBackOn(): void
    {
        $this->suppress('again@example.com', Carbon::now()->subDays(2));
        new LiftEmailSuppressionAction(app(Apps::class), 'again@example.com')->execute();

        $this->suppress('again@example.com', Carbon::now()->addMinute());

        $this->assertTrue(EmailSuppression::isSuppressed(app(Apps::class), 'again@example.com'));
    }

    public function testAnEventOlderThanTheLiftNeverSwitchesTheSuppressionBackOn(): void
    {
        $this->suppress('replay@example.com', Carbon::now()->subDays(3));
        new LiftEmailSuppressionAction(app(Apps::class), 'replay@example.com')->execute();

        $this->suppress('replay@example.com', Carbon::now()->subDay());

        $this->assertFalse(EmailSuppression::isSuppressed(app(Apps::class), 'replay@example.com'));
    }

    public function testAnOlderOutOfOrderEventDoesNotMoveTheSuppressionBackwards(): void
    {
        $newer = Carbon::now()->subHour()->startOfSecond();
        $this->suppress('order@example.com', $newer, 'newer');

        $row = $this->suppress('order@example.com', Carbon::now()->subDay(), 'older');

        $this->assertTrue($row->fresh()->suppressed_at->equalTo($newer));
        $this->assertSame('newer', $row->fresh()->detail);
    }

    public function testALostInsertRaceFallsBackToUpdatingTheWinnersRow(): void
    {
        $inserted = false;
        Event::listen('eloquent.creating: ' . EmailSuppression::class, function () use (&$inserted): void {
            if ($inserted) {
                return;
            }
            $inserted = true;
            DB::connection('ecosystem')->table('notification_email_suppressions')->insert([
                'apps_id' => app(Apps::class)->getId(),
                'email' => 'race@example.com',
                'reason' => 'hard_bounce',
                'source' => 'mailgun',
                'suppressed_at' => Carbon::now()->subDay(),
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        });

        try {
            $row = $this->suppress('race@example.com', Carbon::now(), 'loser');
        } finally {
            Event::forget('eloquent.creating: ' . EmailSuppression::class);
        }

        $this->assertSame('loser', $row->fresh()->detail);
        $this->assertSame(
            1,
            EmailSuppression::query()->where('email', 'race@example.com')->count()
        );
    }

    public function testLongDetailIsCutToTheColumnLength(): void
    {
        $suppression = $this->suppress('long@example.com', detail: str_repeat('x', 400));

        $this->assertSame(255, mb_strlen($suppression->fresh()->detail));
    }
}
