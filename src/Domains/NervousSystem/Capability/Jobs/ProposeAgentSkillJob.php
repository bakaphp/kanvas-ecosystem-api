<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Capability\Actions\ProposeSkillAction;
use Throwable;

/**
 * Dispatched by the nightly summary once it has written the agent's day. One try: a retry is another
 * model call, and tomorrow's run picks the candidate up again anyway.
 */
class ProposeAgentSkillJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly Agent $agent, public readonly string $asOfDate)
    {
        $this->onQueue('agent-runtime');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->agent->app);

        try {
            new ProposeSkillAction($this->agent, Carbon::parse($this->asOfDate))->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
