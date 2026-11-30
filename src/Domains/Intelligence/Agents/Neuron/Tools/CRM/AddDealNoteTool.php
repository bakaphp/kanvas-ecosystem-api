<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Kanvas\Guild\Deals\Actions\RecordDealNoteAction;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesDealForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\WritesNoteForEntity;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/**
 * Writes a note into the deal's thread. update_deal changes the deal's own fields and leaves no note,
 * so this is the only agent-facing path that records what happened on a deal for the team to read.
 */
#[AgentTool(name: 'Add Deal Note', category: 'crm')]
class AddDealNoteTool extends Tool
{
    use HasKanvasContext;
    use ResolvesDealForTool;
    use TrackByInputs;
    use WritesNoteForEntity;

    protected string $name = 'add_deal_note';

    protected ?string $description = 'Write a note on a deal so the team sees it in the deal\'s thread. '
        . 'Use this whenever you are asked to "leave a note", "log this on the deal", or to record what '
        . 'happened on it (the outcome of a call, what the customer asked for, why it moved stage). '
        . 'Use search_deals to get the deal_id first. A document the person sent with the request goes in '
        . 'filesystem_ids so it is attached to the note, never as a URL in the text. '
        . 'This only writes the note — use update_deal to change the deal\'s title, description, stage or '
        . 'status. A note about an opportunity that is still a lead belongs on that lead.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'deal_id',
                type: PropertyType::INTEGER,
                description: 'The ID of the deal to write the note on (from search_deals or get_deal_ref).',
                required: true,
            ),
            new ToolProperty(
                name: 'note',
                type: PropertyType::STRING,
                description: 'The note text, written for a human teammate to read.',
                required: true,
            ),
            $this->noteFilesProperty(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $deal_id, string $note, array|int|string|null $filesystem_ids = null): array
    {
        $note = trim($note);

        if ($note === '') {
            return $this->emptyNoteError();
        }

        $result = $this->resolveDealOrError($deal_id);
        if (is_array($result)) {
            return $result;
        }
        $deal = $result;

        $recorded = new RecordDealNoteAction($deal)->execute(
            $note,
            'agent-note',
            $this->contextUser(),
            isPublic: true,
        );

        return $this->finalizeNote(
            $recorded,
            $deal,
            $note,
            'deal_id',
            'the deal\'s thread',
            $this->normalizeIds($filesystem_ids),
        );
    }
}
