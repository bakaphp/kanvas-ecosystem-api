<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\DataTransferObject;

use Illuminate\Support\Carbon;
use Kanvas\Guild\Customers\Enums\PeopleAiContextEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Throwable;
use UnexpectedValueException;

/**
 * A person's AI settings, as stored in their `guild_ai_state` custom field. The `*Manual` flags say
 * a setting was picked by hand; one that is not manual is the default of the lead or context it was
 * reset to.
 */
final readonly class PeopleAiState
{
    public const string FIELD = 'guild_ai_state';

    private const int VERSION = 1;

    private const array MODES = [
        IntelligenceModeEnum::FULL_ON,
        IntelligenceModeEnum::SUPPORT,
        IntelligenceModeEnum::APPROVAL,
        IntelligenceModeEnum::IDLE,
    ];

    public function __construct(
        public PeopleAiContextEnum $context,
        public ?int $currentLeadId,
        public IntelligenceModeEnum $aiMode,
        public bool $followUp,
        public bool $aiModeManual = false,
        public bool $followUpManual = false,
        public int $revision = 0,
        public ?string $updatedAt = null,
    ) {
        if (! in_array($aiMode, self::MODES, true)) {
            throw new UnexpectedValueException('Not a People AI mode: ' . $aiMode->value);
        }

        if (($context === PeopleAiContextEnum::OPEN) !== ($currentLeadId !== null)) {
            throw new UnexpectedValueException('Only the open context has a current lead');
        }
    }

    /**
     * Throws on anything it cannot read: a broken stored state must stop the send, never fall back
     * to the lead's old values.
     */
    public static function fromStored(mixed $stored): self
    {
        try {
            if (! is_array($stored) || $stored['version'] !== self::VERSION) {
                throw new UnexpectedValueException('Unsupported version');
            }

            return new self(
                context: PeopleAiContextEnum::from($stored['context']),
                currentLeadId: $stored['current_lead_id'],
                aiMode: IntelligenceModeEnum::from($stored['ai_mode']),
                followUp: $stored['ai_follow_up'],
                aiModeManual: $stored['ai_mode_manual'],
                followUpManual: $stored['ai_follow_up_manual'],
                revision: $stored['revision'],
                updatedAt: $stored['updated_at'],
            );
        } catch (Throwable $e) {
            throw new UnexpectedValueException('Malformed People AI state: ' . $e->getMessage(), previous: $e);
        }
    }

    public function toArray(): array
    {
        return [
            'version' => self::VERSION,
            'revision' => $this->revision,
            'current_lead_id' => $this->currentLeadId,
            'context' => $this->context->value,
            'ai_mode' => $this->aiMode->value,
            'ai_follow_up' => $this->followUp,
            'ai_mode_manual' => $this->aiModeManual,
            'ai_follow_up_manual' => $this->followUpManual,
            'updated_at' => $this->updatedAt,
        ];
    }

    /**
     * A null leaves that setting as it is. Picking the value a default already had still makes it manual.
     */
    public function withManualChanges(?IntelligenceModeEnum $aiMode, ?bool $followUp): self
    {
        return new self(
            context: $this->context,
            currentLeadId: $this->currentLeadId,
            aiMode: $aiMode ?? $this->aiMode,
            followUp: $followUp ?? $this->followUp,
            aiModeManual: $aiMode !== null || $this->aiModeManual,
            followUpManual: $followUp !== null || $this->followUpManual,
            revision: $this->revision,
            updatedAt: $this->updatedAt,
        );
    }

    public function revised(): self
    {
        return new self(
            context: $this->context,
            currentLeadId: $this->currentLeadId,
            aiMode: $this->aiMode,
            followUp: $this->followUp,
            aiModeManual: $this->aiModeManual,
            followUpManual: $this->followUpManual,
            revision: $this->revision + 1,
            updatedAt: Carbon::now()->toIso8601String(),
        );
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /**
     * The note a rep reads: one line for the whole change, however many defaults it applied.
     */
    public function describeChangeFrom(?self $previous): string
    {
        $lines = [];

        if ($previous?->context !== $this->context || $previous->currentLeadId !== $this->currentLeadId) {
            $lines[] = match ($this->context) {
                PeopleAiContextEnum::OPEN => 'Lead #' . $this->currentLeadId . ' is now current.',
                PeopleAiContextEnum::CLOSED => 'No open lead: closed defaults applied.',
                PeopleAiContextEnum::NO_LEAD => 'No lead: default settings applied.',
            };
        }

        $lines[] = 'AI ' . $this->modeLabel() . ', Follow-Up ' . ($this->followUp ? 'On' : 'Off') . '.';

        if ($this->aiMode->isOff() && $this->followUp) {
            $lines[] = 'Follow-Up is paused while AI is off.';
        }

        return implode(' ', $lines);
    }

    private function modeLabel(): string
    {
        return match ($this->aiMode) {
            IntelligenceModeEnum::FULL_ON => 'Full On',
            IntelligenceModeEnum::SUPPORT => 'Support',
            IntelligenceModeEnum::APPROVAL => 'Approval',
            default => 'Off',
        };
    }
}
