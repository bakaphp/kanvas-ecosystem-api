<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Symfony\Component\HttpFoundation\Response;

/**
 * A machine authenticates with its own token, never a user's: kanvas-agent keeps no person's
 * credentials after enrollment. Its own header, so the Kanvas user guard never tries to read it as a JWT.
 */
class AuthenticateRunnerMachine
{
    public const string HEADER = 'X-Kanvas-Machine-Token';

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->header(self::HEADER, '');
        $machine = $token === '' ? null : AgentMachine::findRunnerByToken($token);

        if ($machine === null || (int) $machine->apps_id !== app(Apps::class)->getId()) {
            return response()->json(['message' => 'Unknown or revoked machine token; enroll this machine again.'], 401);
        }

        $request->attributes->set(AgentMachine::class, $machine);

        return $next($request);
    }
}
