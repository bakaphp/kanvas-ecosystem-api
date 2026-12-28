<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Services;

use Baka\Support\Str;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\AppEnums;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\DataTransferObject\AudienceCriteria;
use Kanvas\Guild\Campaigns\Enums\AudienceSkipReasonEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Support\AudienceMember;
use Kanvas\Guild\Campaigns\Support\AudiencePreview;
use Kanvas\Guild\Campaigns\Support\UserCampaignSettings;
use Kanvas\Guild\Customers\Services\ConsentGuard;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;
use Kanvas\Notifications\Enums\NotificationChannelEnum;
use Kanvas\Notifications\Models\EmailSuppression;
use Kanvas\Notifications\Models\NotificationTypes;
use Kanvas\Notifications\Models\UsersNotificationsSettings;
use Kanvas\Notifications\Repositories\NotificationSettingsRepository;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;

final class UserCampaignAudienceService
{
    private const array PROFILE_COLUMNS = ['id', 'users_id', 'firstname', 'is_active', 'is_deleted', 'banned', 'user_role'];

    private array $seenAddresses = [];
    private array $excludedRoleIds = [];
    private array $includedRoleIds = [];
    private int $minDaysBetweenCampaigns = 0;
    private bool $rechecking = false;
    private bool $frequencyCapDisabled = false;
    private ?NotificationTypes $marketingType = null;

    public function __construct(
        private readonly Apps $app,
        private readonly Companies $company,
        private readonly AudienceCriteria $criteria,
        private readonly int $chunkSize = 1000,
    ) {
    }

    public function preview(int $sampleSize = 5): AudiencePreview
    {
        $eligible = 0;
        $samples = [];
        $exclusions = [];

        foreach ($this->chunks() as $members) {
            foreach ($members as $member) {
                if (! $member->isEligible()) {
                    $reason = $member->skipReason->value;
                    $exclusions[$reason] = ($exclusions[$reason] ?? 0) + 1;

                    continue;
                }

                $eligible++;

                if (count($samples) < $sampleSize) {
                    $samples[] = [
                        'first_name' => $member->firstName,
                        'email' => Str::maskEmail($member->email),
                    ];
                }
            }
        }

        return new AudiencePreview($eligible, $samples, $exclusions);
    }

    public function chunks(bool $createMarketingType = false): Generator
    {
        $this->prepareRun($createMarketingType);
        $lastProfileId = 0;

        do {
            $profiles = $this->candidateProfiles($lastProfileId);

            if ($profiles->isEmpty()) {
                return;
            }

            $lastProfileId = (int) $profiles->last()->id;

            yield $this->classify($profiles->unique('users_id'));
        } while ($profiles->count() === $this->chunkSize);
    }

    public function recheck(array $destinationsByUserId, bool $withFrequencyCap = true): array
    {
        if ($destinationsByUserId === []) {
            return [];
        }

        $this->rechecking = true;
        $this->frequencyCapDisabled = ! $withFrequencyCap;
        $this->prepareRun(createMarketingType: false);

        $profiles = $this->profiles()
            ->whereIn('users_id', array_keys($destinationsByUserId))
            ->get(self::PROFILE_COLUMNS)
            ->unique('users_id');

        $verdicts = array_fill_keys(array_keys($destinationsByUserId), AudienceSkipReasonEnum::INACTIVE);

        foreach ($this->classify($profiles, $destinationsByUserId) as $member) {
            $verdicts[$member->userId] = $member->skipReason;
        }

        return $verdicts;
    }

    private function prepareRun(bool $createMarketingType): void
    {
        $settings = new UserCampaignSettings($this->app);

        $this->seenAddresses = [];
        $this->minDaysBetweenCampaigns = $this->frequencyCapDisabled ? 0 : $settings->minDaysBetweenCampaigns();
        $this->excludedRoleIds = $this->roleIdsByName($settings->excludedRoleNames());
        $this->includedRoleIds = $this->requiredRoleIds($this->criteria->roles);

        $marketing = new EnsureMarketingNotificationTypeAction($this->app);
        $this->marketingType = $createMarketingType ? $marketing->execute() : $marketing->find();
    }

    private function profiles(): Builder
    {
        return UsersAssociatedApps::query()
            ->where('apps_id', $this->app->getId())
            ->where('companies_id', AppEnums::GLOBAL_COMPANY_ID->getValue())
            ->where('is_deleted', 0);
    }

    private function candidateProfiles(int $afterProfileId): Collection
    {
        $query = $this->profiles()->where('id', '>', $afterProfileId);

        $this->applyCriteria($query);

        return $query
            ->orderBy('id')
            ->limit($this->chunkSize)
            ->get(self::PROFILE_COLUMNS);
    }

    private function applyCriteria(Builder $query): void
    {
        if ($this->criteria->verified_email !== null) {
            $query->where('is_verified', $this->criteria->verified_email ? 1 : 0);
        }

        if ($this->criteria->registered_from !== null) {
            $query->where('created_at', '>=', $this->criteria->registered_from);
        }

        if ($this->criteria->registered_to !== null) {
            $query->where('created_at', '<=', $this->criteria->registered_to);
        }

        if ($this->criteria->active_since !== null) {
            $query->where('lastvisit', '>=', $this->criteria->active_since);
        }

        if ($this->criteria->roles !== []) {
            $query->where(function ($roleQuery): void {
                $roleQuery->whereIn('user_role', $this->includedRoleIds)
                    ->orWhereIn('users_id', $this->roleAssignments($this->includedRoleIds)->select('entity_id'));
            });
        }
    }

    /**
     * @param array<int, string> $frozenAddresses  by user, the address the build stored: a user who has
     *                                             another one by now is not mailed at either
     */
    private function classify(Collection $profiles, array $frozenAddresses = []): array
    {
        $users = Users::query()
            ->whereIn('id', $profiles->pluck('users_id')->all())
            ->get(['id', 'email', 'firstname', 'is_deleted', 'banned'])
            ->keyBy('id');

        $basicReasons = [];
        $checkable = [];

        foreach ($profiles as $profile) {
            $userId = (int) $profile->users_id;
            $user = $users->get($userId);
            $basicReasons[$userId] = $this->basicReason($profile, $user);

            if ($basicReasons[$userId] !== null) {
                continue;
            }

            $address = EmailSuppression::normalizeEmail($user->email);
            if ($address !== EmailSuppression::normalizeEmail($frozenAddresses[$userId] ?? $user->email)) {
                $basicReasons[$userId] = AudienceSkipReasonEnum::EMAIL_CHANGED;

                continue;
            }

            $checkable[$userId] = $address;
        }

        $lookups = $this->lookups($checkable);
        $members = [];

        foreach ($profiles as $profile) {
            $userId = (int) $profile->users_id;
            $user = $users->get($userId);
            $reason = $basicReasons[$userId] ?? $this->lookupReason($profile, $checkable[$userId], $lookups);

            if (isset($checkable[$userId]) && $reason === null) {
                $this->seenAddresses[$checkable[$userId]] = true;
            }

            $members[] = new AudienceMember(
                userId: $userId,
                email: Str::trimToNull($user?->email),
                firstName: Str::trimToNull($profile->firstname) ?? Str::trimToNull($user?->firstname),
                skipReason: $reason,
            );
        }

        return $members;
    }

    private function basicReason(UsersAssociatedApps $profile, ?Users $user): ?AudienceSkipReasonEnum
    {
        if ($user === null || $user->is_deleted || ! $profile->isActive()) {
            return AudienceSkipReasonEnum::INACTIVE;
        }

        if ($user->isBanned() || $profile->isBanned()) {
            return AudienceSkipReasonEnum::BANNED;
        }

        $email = Str::trimToNull($user->email);

        if ($email === null || strlen($email) > 191 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return AudienceSkipReasonEnum::NO_EMAIL;
        }

        return null;
    }

    private function lookupReason(
        UsersAssociatedApps $profile,
        string $address,
        array $lookups
    ): ?AudienceSkipReasonEnum {
        $userId = (int) $profile->users_id;

        return match (true) {
            isset($lookups['excluded_role_users'][$userId]),
            in_array((int) $profile->user_role, $this->excludedRoleIds, true) => AudienceSkipReasonEnum::EXCLUDED_ROLE,
            isset($lookups['muted_users'][$userId]) => AudienceSkipReasonEnum::MARKETING_DISABLED,
            isset($lookups['suppressed'][$address]) => AudienceSkipReasonEnum::BOUNCED,
            isset($lookups['do_not_contact'][$address]) => AudienceSkipReasonEnum::DO_NOT_CONTACT,
            isset($lookups['recently_mailed'][$userId]) => AudienceSkipReasonEnum::FREQUENCY_CAP,
            ! $this->rechecking && isset($this->seenAddresses[$address]) => AudienceSkipReasonEnum::DUPLICATE,
            default => null,
        };
    }

    private function lookups(array $checkable): array
    {
        if ($checkable === []) {
            return [];
        }

        $userIds = array_keys($checkable);
        $addresses = array_values($checkable);

        return [
            'excluded_role_users' => $this->keyed($this->assignedAmong($this->excludedRoleIds, $userIds)),
            'muted_users' => $this->keyed($this->usersWithMarketingMuted($userIds)),
            'suppressed' => $this->keyed(EmailSuppression::suppressedAmong($this->app, $addresses)),
            'do_not_contact' => ConsentGuard::doNotContactEmails($addresses, $this->company, $this->app),
            'recently_mailed' => $this->keyed($this->usersMailedWithinCapWindow($userIds)),
        ];
    }

    private function usersWithMarketingMuted(array $userIds): array
    {
        if ($this->marketingType === null) {
            return [];
        }

        return NotificationSettingsRepository::getNotificationSettingsByTypeForUsers(
            $this->app,
            $this->marketingType,
            $userIds
        )
            ->reject(
                fn (UsersNotificationsSettings $setting): bool => $setting->allowsChannel(
                    NotificationChannelEnum::MAIL->value
                )
            )
            ->keys()
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function usersMailedWithinCapWindow(array $userIds): array
    {
        if ($this->minDaysBetweenCampaigns === 0) {
            return [];
        }

        $since = Carbon::now()->subDays($this->minDaysBetweenCampaigns);

        return CampaignRecipient::query()
            ->where('apps_id', $this->app->getId())
            ->where('recipient_type', RecipientTypeEnum::USER->value)
            ->whereIn('recipient_id', $userIds)
            ->where(
                fn (Builder $query) => $query
                    ->where('sent_at', '>', $since)
                    // An attempt nobody could confirm may have arrived, so it counts as mail.
                    ->orWhere(
                        fn (Builder $attempt) => $attempt
                            ->whereIn('status', [
                                CampaignRecipientStatusEnum::SENDING->value,
                                CampaignRecipientStatusEnum::UNCONFIRMED->value,
                            ])
                            ->where('attempted_at', '>', $since)
                    )
            )
            ->distinct()
            ->pluck('recipient_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function roleIdsByName(array $names): array
    {
        return array_values($this->roleIdMap($names));
    }

    private function requiredRoleIds(array $names): array
    {
        $map = $this->roleIdMap($names);
        $unknown = array_values(array_diff($names, array_keys($map)));

        if ($unknown !== []) {
            throw new ValidationException('Unknown roles in the audience filters: ' . implode(', ', $unknown));
        }

        return array_values($map);
    }

    private function roleIdMap(array $names): array
    {
        if ($names === []) {
            return [];
        }

        return $this->rbacTable('roles')
            ->where('scope', RolesEnums::getScope($this->app))
            ->whereIn('name', $names)
            ->pluck('id', 'name')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function roleAssignments(array $roleIds): QueryBuilder
    {
        return $this->rbacTable('assigned_roles')
            ->where('entity_type', Users::class)
            ->where('scope', RolesEnums::getScope($this->app))
            ->whereIn('role_id', $roleIds);
    }

    private function assignedAmong(array $roleIds, array $userIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        return $this->roleAssignments($roleIds)
            ->whereIn('entity_id', $userIds)
            ->pluck('entity_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function rbacTable(string $table): QueryBuilder
    {
        return DB::connection(new UsersAssociatedApps()->getConnectionName())->table($table);
    }

    private function keyed(array $values): array
    {
        return array_fill_keys($values, true);
    }
}
