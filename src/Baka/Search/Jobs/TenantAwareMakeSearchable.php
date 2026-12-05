<?php

declare(strict_types=1);

namespace Baka\Search\Jobs;

use Baka\Search\Concerns\SyncsAsDispatchingTenant;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Laravel\Scout\Jobs\MakeSearchable;

class TenantAwareMakeSearchable extends MakeSearchable implements ShouldBeUniqueUntilProcessing
{
    use SyncsAsDispatchingTenant;
}
