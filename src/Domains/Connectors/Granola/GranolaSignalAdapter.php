<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Granola;

use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Kanvas\Connectors\Granola\Enums\ConfigurationEnum;
use Kanvas\Connectors\Granola\Services\GranolaService;
use Kanvas\NervousSystem\Orchestrator\Signals\Concerns\NormalizesTranscriptCues;
use Kanvas\NervousSystem\Orchestrator\Signals\Contracts\SignalSourceAdapter;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\NervousSystem\Project\Enums\ProjectIngestTypeEnum;
use Override;
use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Granola webhook → InboundSignal. The delivery is `{event_id, event_type, note_id, occurred_at}` and
 * nothing else, so the note (summary, attendees, calendar event, transcript) is fetched with the
 * company's API key. `note.edited` is not routed: it fires on every summary edit or regeneration and
 * would send the same meeting through routing again.
 *
 * Signature (Standard Webhooks): `webhook-signature` holds space-separated `v1,<base64>` entries, each
 * the HMAC-SHA256 of `{webhook-id}.{webhook-timestamp}.{raw body}` keyed with the `whsec_` secret's
 * base64 part decoded. Granola drops a delivery we answer 401 without retrying, so a refusal loses it.
 */
final class GranolaSignalAdapter implements SignalSourceAdapter
{
    use NormalizesTranscriptCues;

    public const string SIGNATURE_HEADER = 'webhook-signature';

    public const array ROUTED_EVENTS = ['note.generated', 'note.access_granted'];

    private const string SECRET_PREFIX = 'whsec_';

    /** Granola only says "a few minutes"; five is the Standard Webhooks reference value. */
    private const int TOLERANCE_SECONDS = 300;

    #[Override]
    public function parse(array $payload, ?CompanyInterface $company = null): InboundSignal
    {
        $noteId = $this->text($payload, 'note_id');
        $routable = $noteId !== null && in_array($payload['event_type'] ?? null, self::ROUTED_EVENTS, true);

        $note = $routable && $company !== null
            ? GranolaService::forCompany($company)?->note($noteId)
            : null;

        if ($note === null) {
            return $this->signal(externalId: (string) $noteId, title: 'Untitled meeting', content: '');
        }

        $calendar = is_array($note['calendar_event'] ?? null) ? $note['calendar_event'] : [];
        $summary = $this->text($note, 'summary_markdown') ?? trim((string) ($note['summary_text'] ?? ''));
        $transcript = $this->contentFromCues($this->cues($note));

        return $this->signal(
            externalId: (string) ($note['id'] ?? $noteId),
            title: $this->text($note, 'title') ?? $this->text($calendar, 'event_title') ?? 'Untitled meeting',
            content: $transcript !== '' ? $transcript : $summary,
            occurredAt: $this->text($calendar, 'scheduled_start_time') ?? $this->text($note, 'created_at'),
            actors: $this->actors($note, $calendar),
            metadata: [
                'event_type' => (string) $payload['event_type'],
                'summary' => $summary,
                'report_url' => trim((string) ($note['web_url'] ?? '')),
            ],
        );
    }

    /**
     * A company without a signing secret has not connected Granola through us, so nothing it receives
     * with Granola's headers is trusted.
     */
    #[Override]
    public function authenticate(Request $request, CompanyInterface $company): bool
    {
        $key = $this->signingKey($company);
        $id = (string) $request->headers->get('webhook-id', '');
        $timestamp = (string) $request->headers->get('webhook-timestamp', '');
        $signatures = (string) $request->headers->get(self::SIGNATURE_HEADER, '');

        if ($key === null || $id === '' || ! ctype_digit($timestamp) || $signatures === '') {
            return false;
        }

        if (abs(Carbon::now()->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$request->getContent()}", $key, true));

        foreach (explode(' ', $signatures) as $entry) {
            [$version, $signature] = array_pad(explode(',', trim($entry), 2), 2, '');

            if ($version === 'v1' && hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    #[Override]
    public function claims(HeaderBag $headers): bool
    {
        return $headers->has(self::SIGNATURE_HEADER);
    }

    #[Override]
    public function isSigned(CompanyInterface $company): bool
    {
        return $this->signingKey($company) !== null;
    }

    private function signingKey(CompanyInterface $company): ?string
    {
        $secret = Str::trimToNull((string) $company->get(ConfigurationEnum::SIGNING_SECRET->value));

        if ($secret === null) {
            return null;
        }

        $key = base64_decode(Str::after($secret, self::SECRET_PREFIX), true);

        return $key === false || $key === '' ? null : $key;
    }

    /**
     * A speaker's resolved name when Granola has one, else its diarization label ("Speaker A"). The
     * note owner's own microphone is only marked `attribution: me`, so it takes the owner's name.
     *
     * @param array<string, mixed> $note
     *
     * @return list<array{speaker: string, text: string}>
     */
    private function cues(array $note): array
    {
        $ownerName = $this->text((array) ($note['owner'] ?? []), 'name');
        $cues = [];

        foreach ((array) ($note['transcript'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $text = trim((string) ($entry['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            $speaker = (array) ($entry['speaker'] ?? []);
            $name = $this->text($speaker, 'name')
                ?? (($speaker['attribution'] ?? null) === 'me' ? $ownerName : null)
                ?? trim((string) ($speaker['diarization_label'] ?? ''));

            $cues[] = ['speaker' => $name, 'text' => $text];
        }

        return $cues;
    }

    /**
     * Owner first, then attendees, then calendar invitees who never joined: an invited customer still
     * says whose meeting this was. De-duplicated by email.
     *
     * @param array<string, mixed> $note
     * @param array<string, mixed> $calendar
     *
     * @return list<array{name: string, email: ?string}>
     */
    private function actors(array $note, array $calendar): array
    {
        $people = [
            $note['owner'] ?? null,
            ...(array) ($note['attendees'] ?? []),
            ...(array) ($calendar['invitees'] ?? []),
        ];

        $actors = [];
        foreach ($people as $person) {
            if (! is_array($person)) {
                continue;
            }

            $email = $this->text($person, 'email');
            if ($email === null || isset($actors[strtolower($email)])) {
                continue;
            }

            $actors[strtolower($email)] = ['name' => trim((string) ($person['name'] ?? '')), 'email' => $email];
        }

        return array_values($actors);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function text(array $data, string $key): ?string
    {
        return Str::trimToNull((string) ($data[$key] ?? ''));
    }

    /**
     * @param list<array{name: string, email: ?string}> $actors
     * @param array<string, mixed> $metadata
     */
    private function signal(
        string $externalId,
        string $title,
        string $content,
        ?string $occurredAt = null,
        array $actors = [],
        array $metadata = [],
    ): InboundSignal {
        return new InboundSignal(
            source: SignalSourceEnum::GRANOLA,
            kind: ProjectIngestTypeEnum::TRANSCRIPT,
            externalId: $externalId,
            title: $title,
            content: $content,
            occurredAt: $occurredAt,
            actors: $actors,
            metadata: $metadata,
        );
    }
}
