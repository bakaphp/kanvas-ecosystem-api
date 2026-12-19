<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\System;

use Baka\Support\Str;
use Kanvas\Connectors\Slack\Client;
use Kanvas\Connectors\Slack\Services\SlackMarkdownService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\RecordsUnpromptedSlackMessage;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ResolvesFilesToSend;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\FindsTeammates;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Services\NativeChannelDeliveryService;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Social\Messages\Models\Message;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

#[AgentTool(name: 'Send Slack File', category: 'ecosystem')]
class SendSlackFileTool extends Tool implements RequiresSystemAgent
{
    use FindsTeammates;
    use HasKanvasContext;
    use RecordsUnpromptedSlackMessage;
    use ResolvesFilesToSend;
    use TrackByInputs;

    private const int MAX_FILES = 10;

    // Every file is held in memory until Slack has taken it.
    private const int MAX_MEGABYTES = 25;

    protected string $name = 'send_slack_file';

    protected ?string $description = 'Send files stored in Kanvas as real Slack attachments. Without recipient_email '
        . 'they go into the Slack conversation you are answering, in its thread; with recipient_email they go '
        . 'to that teammate as a direct message. Use it whenever someone on Slack asks you to send, share '
        . 'or forward a file, rather than emailing it or pasting its content. The recipient must be a '
        . 'member of this company. Still reply in the current conversation after sending.';

    public function __construct(
        private readonly ?Agent $agent = null,
        private readonly ?Session $session = null,
        private readonly ?int $inboundMessageId = null,
    ) {
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ArrayProperty(
                name: 'filesystem_ids',
                description: 'The files to send, by filesystem_id — the ids in the "Attached file on this message" '
                    . 'markers of the conversation, or ones a file or upload tool returned. Never a guessed id. Up '
                    . 'to ' . self::MAX_FILES . ' files, ' . self::MAX_MEGABYTES . ' MB together.',
                required: true,
                items: new ToolProperty(
                    name: 'filesystem_id',
                    type: PropertyType::INTEGER,
                    description: 'The id of a file already stored in Kanvas.',
                ),
                minItems: 1,
                maxItems: self::MAX_FILES,
            ),
            new ToolProperty(
                name: 'message',
                type: PropertyType::STRING,
                description: 'Optional short line posted with the files, e.g. what they are.',
                required: false,
            ),
            new ToolProperty(
                name: 'recipient_email',
                type: PropertyType::STRING,
                description: 'Only to send the files as a private Slack DM instead: the teammate\'s email address, '
                    . 'which must belong to a user in this company. Omit it to send them in the conversation you '
                    . 'are answering.',
                required: false,
            ),
        ];
    }

    /**
     * @param array<int, mixed>|int|string|null $filesystem_ids
     *
     * @return array<string, mixed>
     */
    public function __invoke(
        array|int|string|null $filesystem_ids = null,
        ?string $message = null,
        ?string $recipient_email = null,
    ): array {
        if ($this->agent === null) {
            return ['status' => 'error', 'message' => 'No Slack agent is in scope, so I cannot send a file on Slack.'];
        }

        try {
            $files = $this->resolveFilesToSend(
                $filesystem_ids,
                $this->agent->app,
                $this->agent->company,
                self::MAX_FILES,
                self::MAX_MEGABYTES,
                'a Slack message',
            );
        } catch (ValidationException $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        }

        if ($files->isEmpty()) {
            return ['status' => 'error', 'message' => 'Nothing was sent: name at least one file by its filesystem_id.'];
        }

        $message = Str::trimToNull($message);
        $recipient_email = Str::trimToNull($recipient_email);
        $recipient = $recipient_email !== null ? $this->teammateByEmail($recipient_email, $this->agent) : null;

        if ($recipient_email !== null && $recipient === null) {
            return [
                'status' => 'error',
                'message' => "Nothing was sent: no teammate in this company has the email {$recipient_email}. Ask the "
                    . 'user to confirm who to send it to.',
            ];
        }

        [$slackChannelId, $threadTs] = NativeChannelDeliveryService::slackTargetFromCanalId($this->session?->canal_id);

        if ($recipient === null && $slackChannelId === '') {
            return [
                'status' => 'error',
                'message' => 'Nothing was sent: this conversation is not on Slack, so there is no thread to put the '
                    . 'file in. Pass recipient_email to send it to a teammate as a Slack DM.',
            ];
        }

        try {
            $client = Client::getInstanceByAgent($this->agent);

            if ($recipient === null) {
                $refusal = $this->threadRefusal($client, $slackChannelId);

                if ($refusal !== null) {
                    return ['status' => 'error', 'message' => $refusal];
                }
            }

            if ($recipient !== null) {
                $slackUserId = $client->lookupUserIdByEmail($recipient->email);

                if ($slackUserId === null) {
                    return [
                        'status' => 'error',
                        'message' => "Nothing was sent: {$recipient->email} is a teammate but isn't in the connected "
                            . "Slack workspace, so I can't DM them there.",
                    ];
                }

                $slackChannelId = $client->openDirectMessageChannel($slackUserId);
                $threadTs = '';
            }

            $client->uploadFiles(
                $slackChannelId,
                $this->readFilesToSend($files),
                $message !== null ? SlackMarkdownService::toMrkdwn($message) : null,
                $threadTs !== '' ? $threadTs : null,
            );
        } catch (ValidationException $e) {
            return ['status' => 'error', 'message' => $this->refusal($e)];
        } catch (Throwable $e) {
            report($e);

            return [
                'status' => 'error',
                'message' => 'The file could not be sent on Slack right now. Tell the user, and do not say it '
                    . 'was sent.',
            ];
        }

        $sent = $this->describeSentFiles($files);

        if ($recipient !== null) {
            $this->recordUnpromptedSlackMessage(
                $this->agent,
                $slackChannelId,
                trim($message . "\n\nFiles sent: " . implode(', ', array_column($sent, 'file_name'))),
                $recipient,
            );
        }

        return [
            'status' => 'success',
            'sent_to' => $recipient?->email ?? 'this Slack conversation',
            'files' => $sent,
            'message' => count($sent) . ' file(s) sent '
                . ($recipient !== null ? "to {$recipient->email} as a Slack DM." : 'in this Slack conversation.'),
        ];
    }

    /**
     * Any file of the company resolves by id, so a file goes into a thread only when everyone who
     * can read it could be a teammate: the person asking is a verified one, and the channel is not
     * shared with another organization. A room speaker without a matched account is recorded under
     * the receiver's user, so only the inbound message's own flag tells them apart.
     */
    private function threadRefusal(Client $client, string $slackChannelId): ?string
    {
        $inbound = $this->inboundMessageId === null ? null : Message::query()
            ->where('id', $this->inboundMessageId)
            ->fromApp($this->agent->app)
            ->fromCompany($this->agent->company)
            ->first();
        $payload = $inbound?->message ?? [];
        $askedByVerifiedTeammateHere = ($payload['slack_speaker_resolved'] ?? false) === true
            && ($payload['slack_channel'] ?? null) === $slackChannelId;

        if (! $askedByVerifiedTeammateHere) {
            return 'Nothing was sent: I can only post a file in a Slack thread for a teammate I have verified, and '
                . 'the person asking is not one. Do not retry here. Send it to a teammate by DM with '
                . 'recipient_email, or tell the person to ask from their own Kanvas account.';
        }

        if ((bool) ($client->conversationInfo($slackChannelId)['is_ext_shared'] ?? false)) {
            return 'Nothing was sent: this Slack channel is shared with another organization, so a company file '
                . 'posted here would reach people outside it. Do not retry here. Send it by DM with recipient_email.';
        }

        return null;
    }

    /**
     * A Slack app installed before `files:write` was in the manifest refuses every upload until it is
     * reinstalled, which no retry fixes.
     */
    private function refusal(ValidationException $e): string
    {
        if (str_contains($e->getMessage(), 'missing_scope')) {
            return 'Nothing was sent: this agent\'s Slack app is not allowed to upload files. Do not retry. Tell the '
                . 'user an admin has to reinstall the Slack app so it gets the files:write permission.';
        }

        return 'Nothing was sent, Slack refused the file: ' . $e->getMessage();
    }
}
