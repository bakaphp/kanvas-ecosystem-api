<?php

declare(strict_types=1);

namespace App\Http\Controllers\Runner;

use App\Http\Controllers\BaseController;
use Baka\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\AppAccessToken;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineScopeEnum;
use Kanvas\Intelligence\AgentRuntime\Runner\Actions\EnrollRunnerMachineAction;
use Kanvas\Intelligence\AgentRuntime\Runner\DataTransferObject\RunnerEnrollment;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedCompanies;

/**
 * Two ways in. An admin key (`X-Kanvas-Key`) plus a branch (`X-Kanvas-Location`) enrolls a company
 * machine any of the company's agents may use. A user's own login enrolls a personal machine in their
 * company (the branch's, or their current one). Either way the machine belongs to exactly one company.
 */
class RunnerEnrollController extends BaseController
{
    public function __invoke(Request $request): JsonResponse
    {
        // The machine's own token would outlast it.
        if (app()->bound(AppAccessToken::class)) {
            return response()->json(['message' => 'Not available with an access token.'], 403);
        }

        $input = $request->validate([
            'name' => ['nullable', 'string', 'max:100'],
            'hostname' => ['required', 'string', 'max:255'],
            'os' => ['required', 'string', 'max:32'],
            'arch' => ['nullable', 'string', 'max:32'],
            'agent_version' => ['nullable', 'string', 'max:32'],
        ]);

        $user = $request->user();

        if (! $user instanceof Users) {
            return response()->json(['message' => 'Log in to Kanvas, or pass an admin key, to enroll a machine.'], 401);
        }

        $branch = app()->bound(CompaniesBranches::class) ? app(CompaniesBranches::class) : null;
        // Bound only once the middleware has validated the key; the header alone proves nothing. A valid key is
        // still not this user's authority unless they hold it; otherwise the request is a plain login and enrolls a
        // personal machine in a company they belong to. No "owner" shortcut: a machine runs the company's agents.
        $usesAdminKey = app()->bound(AppKey::class) && app(AppKey::class)->isHeldBy($user->getId());

        if ($usesAdminKey && $branch === null) {
            return response()->json(
                ['message' => 'An admin key enrolls a company machine: pass the company branch as X-Kanvas-Location.'],
                422
            );
        }

        $company = $branch?->company ?? $user->getCurrentCompany();

        // The caller's own membership row, read directly: a machine joins only a company its person belongs to.
        $isMember = UsersAssociatedCompanies::query()
            ->where('users_id', $user->getId())
            ->where('companies_id', $company->getId())
            ->where('is_deleted', 0)
            ->exists();

        if (! $usesAdminKey && ! $isMember) {
            return response()->json(['message' => 'You are not a member of that company.'], 403);
        }

        $enrolled = new EnrollRunnerMachineAction(
            new RunnerEnrollment(
                app: app(Apps::class),
                company: $company,
                user: $user,
                scope: $usesAdminKey ? MachineScopeEnum::COMPANY : MachineScopeEnum::PERSONAL,
                name: Str::trimToNull($input['name'] ?? null) ?? $input['hostname'],
                hostname: $input['hostname'],
                os: $input['os'],
                agentVersion: $input['agent_version'] ?? null,
            ),
        )->execute();

        return response()->json([
            'machine' => $enrolled['machine']->runnerSummary(),
            'token' => $enrolled['token'],
        ], 201);
    }
}
