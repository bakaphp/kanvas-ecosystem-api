<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Signals\Contracts;

use Baka\Contracts\CompanyInterface;
use Illuminate\Http\Request;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Adapts one source's raw webhook payload into the normalized InboundSignal. Each SignalSourceEnum case
 * names its implementation in `nervous-system.signal_sources`: a vendor's adapter lives in its connector,
 * a plain format (WebVTT, timestamped text) here. The implementation owns that source's field mapping,
 * signature/auth verification, and any (SSRF-guarded) content fetch.
 */
interface SignalSourceAdapter
{
    /**
     * @param array<string, mixed> $payload the raw source webhook body
     * @param CompanyInterface|null $company the receiver's company, for a source whose webhook carries only
     *                                       an id and whose content is fetched with the company's key
     */
    public function parse(array $payload, ?CompanyInterface $company = null): InboundSignal;

    /**
     * Whether the request really came from the source. Runs before the job, on the raw request.
     */
    public function authenticate(Request $request, CompanyInterface $company): bool;

    /**
     * Whether the company's requests from this source are signature-checked, recorded on every
     * routing event so unsigned tenants are easy to find.
     */
    public function isSigned(CompanyInterface $company): bool;

    /**
     * Whether the request names this source itself (its own signature headers), so it is authenticated
     * by this adapter whatever source the receiver was made for: a company has one orchestrator receiver
     * that several sources post to. Only a source whose authenticate() refuses every request without
     * its own secret may claim, or the claim is a way past the configured source's check. Headers, not
     * the request: the job decides again from the headers the receiver stored.
     */
    public function claims(HeaderBag $headers): bool;
}
