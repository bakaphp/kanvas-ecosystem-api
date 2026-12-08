<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Support;

use Baka\Contracts\CompanyInterface;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Companies\Models\Companies;
use Kanvas\Users\Models\Users;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;
use WeakMap;

final class PaymentFailureAccess
{
    private static ?WeakMap $decisions = null;

    public static function allows(?UserInterface $user, CompanyInterface|int $company): bool
    {
        if (! $user instanceof Users) {
            return false;
        }

        $companyId = $company instanceof CompanyInterface ? (int) $company->getId() : $company;
        self::$decisions ??= new WeakMap();
        $decided = self::$decisions[$user] ?? [];
        $decided[$companyId] ??= self::decide($user, $companyId);
        self::$decisions[$user] = $decided;

        return $decided[$companyId];
    }

    public static function assert(?UserInterface $user, CompanyInterface|int $company): void
    {
        if (! self::allows($user, $company)) {
            throw new AuthorizationException('You are not allowed to see payment failures.');
        }
    }

    private static function decide(Users $user, int $companyId): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        $current = $user->getCurrentCompany();

        return $current instanceof Companies
            && (int) $current->getId() === $companyId
            && $current->isOwner($user);
    }
}
