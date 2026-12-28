<?php

declare(strict_types=1);

namespace Kanvas\Analytics\Reporting\Contracts;

use Baka\Contracts\AppInterface;
use Carbon\CarbonInterface;
use Kanvas\Companies\Models\Companies;

/**
 * A definition too large to rebuild whole on a schedule, and with no single model whose save
 * invalidates a row: it is kept current by re-reading a recent window instead.
 *
 * The window is a look-back from now, so a run needs no memory of the one before it: runs overlap
 * on purpose, and a missed run is covered by the next.
 */
interface WindowedReportInterface extends RefreshableReportInterface
{
    /**
     * Rows for everything that was created or changed at the source since `$since`.
     *
     * @return iterable<array<string, mixed>>
     */
    public function rowsSince(AppInterface $app, Companies $company, CarbonInterface $since): iterable;

    /**
     * The companies `rowsSince()` would return anything for. A scheduled look-back builds rows for
     * these alone: setting up every company of the app costs far more than the rows it finds.
     *
     * @return list<int>
     */
    public function companiesSince(AppInterface $app, CarbonInterface $since): array;
}
