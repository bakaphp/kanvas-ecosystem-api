<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Signals\Enums;

use Baka\Contracts\CompanyInterface;
use Baka\Support\AllowedClass;
use Kanvas\NervousSystem\Orchestrator\Signals\Contracts\SignalSourceAdapter;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use LogicException;
use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Where an inbound orchestrator signal came from — a structured provider (Read.ai), a WebVTT transcript
 * recorder, a plain timestamped transcript export, an email connector, a CRM webhook, etc. Each case
 * names the adapter that normalizes its raw payload in `nervous-system.signal_sources`, so adding a
 * vendor is: a new case here + its adapter in the connector + one config line. Distinct from the signal's *kind*
 * (ProjectIngestTypeEnum) — one source can carry different kinds.
 */
enum SignalSourceEnum: string
{
    case READ_AI = 'read_ai';
    case WEBVTT = 'webvtt';
    case PLAIN_TRANSCRIPT = 'plain_transcript';
    case TRANSCRIPT = 'transcript';
    case GRANOLA = 'granola';
    case SENTRY = 'sentry';
    case EMAIL = 'email';

    public function adapter(): SignalSourceAdapter
    {
        $configured = config("nervous-system.signal_sources.{$this->value}");
        $class = AllowedClass::resolve(is_string($configured) ? $configured : null, SignalSourceAdapter::class);

        if ($class === null) {
            throw new LogicException("No signal adapter is configured for the '{$this->value}' source.");
        }

        return new $class();
    }

    /**
     * The source that authenticates a request, and so the only one allowed to parse it with the
     * company's credentials: the one that claims it by its own headers, else the receiver's. Checked
     * against the configured source's key instead, a delivery from another source sharing the receiver
     * gets a 401, which a provider like Granola never retries.
     */
    public static function forHeaders(HeaderBag $headers, ?self $configured): ?self
    {
        foreach (self::cases() as $source) {
            if ($source->adapter()->claims($headers)) {
                return $source;
            }
        }

        return $configured;
    }

    /**
     * Ingest is single-source per receiver, but a shared endpoint sometimes receives a format that
     * doesn't match its configured source (e.g. a WebVTT body on a `read_ai` receiver). For transcripts
     * we probe other formats before giving up: try the preferred source
     * first (respecting config), then every other adapter, and return the first that actually extracts
     * content. Each adapter yields content only for its own format, so mismatches fall through to empty.
     * Returns null when no adapter can parse the payload. The returned signal's `source` reflects the
     * adapter that matched, not necessarily the configured one. Only the preferred source, the one that
     * authenticated the request, gets the company: a source whose payload is only an id fetches with the
     * company's key, and an unsigned request that passed another source's check must not reach that.
     *
     * @param array<string, mixed> $payload
     */
    public static function parseWithFallback(
        array $payload,
        ?self $preferred = null,
        ?CompanyInterface $company = null
    ): ?InboundSignal {
        $ordered = $preferred !== null
            ? [$preferred, ...array_filter(self::cases(), static fn (self $case): bool => $case !== $preferred)]
            : self::cases();

        $tried = [];
        foreach ($ordered as $source) {
            $adapter = $source->adapter();
            if (isset($tried[$adapter::class])) {
                continue;
            }
            $tried[$adapter::class] = true;

            $signal = $adapter->parse($payload, $source === $preferred ? $company : null);
            if (trim($signal->content) !== '') {
                return $signal;
            }

            // A skipped issue must not be reinterpreted as a transcript.
            if ($preferred === self::SENTRY || $preferred === self::EMAIL) {
                return null;
            }
        }

        return null;
    }
}
