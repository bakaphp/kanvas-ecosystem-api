<?php

declare(strict_types=1);

namespace App\GraphQL\Intelligence\Mutations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Traits\HasMutationUploadFiles;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Agents\Enums\AgentChatStatusEnum;
use Kanvas\Intelligence\Agents\Exceptions\AgentReplySkippedException;
use Kanvas\Intelligence\Agents\Exceptions\AgentTurnCancelledException;
use Kanvas\Intelligence\Agents\Helpers\AgentChatBroadcastChannel;
use Kanvas\Intelligence\Agents\Helpers\AttachmentPromptBuilder;
use Kanvas\Intelligence\Agents\Jobs\ProcessAgentChatTurnJob;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentTurnCancellationService;
use Kanvas\Intelligence\Sessions\Actions\CreateSessionAction;
use Kanvas\Intelligence\Sessions\Actions\CreateUserSessionAction;
use Kanvas\Intelligence\Sessions\Actions\SaveChatQuestionAction;
use Kanvas\Intelligence\Sessions\DataTransferObject\Session as DataTransferObjectSession;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Intelligence\Sessions\Services\UserAgentChannelService;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;

class AgentChatMutation
{
    use HasMutationUploadFiles;

    public function chat(mixed $root, array $req): string
    {
        /** @var array<string, mixed> $input */
        $input = $req['input'] ?? [];
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        /** @var Agent $agent */
        $agent = Agent::getByIdWithGlobalFallback(
            id: (int) $input['agent_id'],
            app: $app,
            company: $company
        );

        $session = $this->sessionByUuid($app, $company, $agent, (string) $input['session_id']);

        [$mergedImages, $mergedFiles, $attachments] = $this->mergeUploadsWithUrls(
            $input,
            $user,
            $app,
            $session ?? $agent
        );

        try {
            return new AgentChatKernel(
                agent: $agent,
                session: $session,
                message: AttachmentPromptBuilder::withFilesystemMarkers(
                    AttachmentPromptBuilder::withAttachments(
                        (string) $input['message'],
                        $mergedFiles,
                    ),
                    $attachments,
                ),
                user: $user,
                images: $mergedImages,
                attachments: $attachments,
                documents: $mergedFiles,
            )->execute();
        } catch (AgentReplySkippedException) {
            throw $this->deactivatedAgentError();
        }
    }

    public function createSession(mixed $root, array $req): string
    {
        $app = app(Apps::class);
        $user = auth()->user();
        /** @var Companies $company */
        $company = $user->getCurrentCompany();
        $input = $req['input'] ?? [];
        /** @var Agent $agent */
        $agent = Agent::getByIdFromCompanyApp(
            id: $input['agent_id'],
            app: $app,
            company: $company
        );

        /** @var Lead $lead */
        $lead = Lead::getByIdFromCompanyApp(
            id: $input['lead_id'],
            app: $app,
            company: $company
        );

        $people = $lead->people;
        if ($people === null) {
            throw new ValidationException(
                "Lead {$lead->getId()} has no people record; cannot create a People-keyed session."
            );
        }

        return $this->findOrCreatePeopleSession(
            people: $people,
            agent: $agent,
            user: $user,
            app: $app,
            company: $company,
            canalId: (string) $input['canal_id'],
        )->uuid;
    }

    public function userChat(mixed $root, array $req): array
    {
        $app = app(Apps::class);
        $user = auth()->user();
        /** @var Companies $company */
        $company = $user->getCurrentCompany();
        /** @var array<string, mixed> $input */
        $input = $req['input'] ?? [];

        $agent = Agent::getByIdWithGlobalFallback(
            id: (int) $input['agent_id'],
            app: $app,
            company: $company
        );

        $currentLead = ! empty($input['lead_id'])
            ? Lead::getByIdFromCompanyApp(id: (int) $input['lead_id'], app: $app, company: $company)
            : null;

        $session = $this->resolveSession(
            $input,
            $currentLead,
            $agent,
            $user,
            $app,
            $company,
        );

        // Post-promote sessions are People-keyed and the frontend won't know
        // the new lead_id — resolve it server-side so the agent's prompt has
        // lead context (otherwise it would re-fire create_lead every turn).
        if ($currentLead === null && $session->entity_namespace === People::class) {
            $people = $session->entity();
            if ($people instanceof People) {
                $currentLead = LeadsRepository::getPeopleActiveLead($people);
            }
        }

        [$mergedImages, $mergedFiles, $attachments] = $this->mergeUploadsWithUrls(
            $input,
            $user,
            $app,
            $session
        );

        $message = AttachmentPromptBuilder::withFilesystemMarkers(
            AttachmentPromptBuilder::withAttachments(
                (string) $input['message'],
                $mergedFiles,
            ),
            $attachments,
        );

        // A request for a stream this agent or this server cannot give is answered as if never asked:
        // queueing it anyway would leave a client with no broadcaster waiting for a reply forever. A sync
        // queue runs the job inline, so the stream would be over before the client learns the channel.
        // AI Assist never streams: the pieces would put its text on a public channel. Asked to, it queues.
        $isAiAssist = $session->isAiAssist();
        $wantsStream = ! empty($input['stream']);
        $streaming = $wantsStream
            && ! $isAiAssist
            && config('queue.default') !== 'sync'
            && $agent->streamsReplies()
            && AgentChatBroadcastChannel::streamFor($agent, $session->uuid) !== null;

        if ($streaming || ($wantsStream && $isAiAssist) || $this->shouldRunAsync($input, $app)) {
            $question = $isAiAssist
                ? new SaveChatQuestionAction(
                    session: $session,
                    agent: $agent,
                    user: $user,
                    message: $message,
                    images: array_values($mergedImages),
                    attachments: $attachments,
                    documents: array_values($mergedFiles),
                    clientRef: $input['client_ref'] ?? null,
                )->execute()
                : null;

            ProcessAgentChatTurnJob::dispatch(
                app: $app,
                agent: $agent,
                session: $session,
                user: $user,
                message: $message,
                images: $mergedImages,
                documents: $mergedFiles,
                attachmentIds: array_map(static fn (Filesystem $file): int => $file->getId(), $attachments),
                currentLeadId: $currentLead?->getId(),
                streams: $streaming,
                questionId: $question?->getId(),
            );

            return [
                'response' => '',
                'session_id' => $session->uuid,
                'message' => null,
                'channel' => $session->channel,
                'status' => AgentChatStatusEnum::PENDING->value,
                'broadcast_channel' => AgentChatBroadcastChannel::nameFor($agent, $session->uuid),
                'streaming' => $streaming,
                'question_id' => $question?->getId(),
            ];
        }

        $processor = new AgentChatKernel(
            agent: $agent,
            session: $session,
            message: $message,
            user: $user,
            images: $mergedImages,
            attachments: $attachments,
            currentLead: $currentLead,
            documents: $mergedFiles,
            rendersArtifacts: ! $isAiAssist,
        );

        try {
            $response = $processor->execute();
        } catch (AgentReplySkippedException) {
            throw $this->deactivatedAgentError();
        } catch (AgentTurnCancelledException) {
            throw new ValidationException('This turn was cancelled; send the message again to retry.');
        }

        /** @var Message $reply userChat always supplies a Session, so persistence always runs and sets the reply (or throws). */
        $reply = $processor->persistedReply();

        return [
            'response' => $response,
            'session_id' => $session->uuid,
            'message' => $reply,
            'channel' => $reply->channels()->first(),
            'status' => AgentChatStatusEnum::COMPLETED->value,
            'broadcast_channel' => AgentChatBroadcastChannel::nameFor($agent, $session->uuid),
            'streaming' => false,
            'question_id' => null,
        ];
    }

    /**
     * @param array<string, mixed> $req
     */
    public function cancel(mixed $rootValue, array $req): bool
    {
        /** @var array<string, mixed> $input */
        $input = $req['input'];
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        /** @var Agent $agent */
        $agent = Agent::getByIdWithGlobalFallback(
            id: (int) $input['agent_id'],
            app: $app,
            company: $company
        );

        // userChat threads the turn by the session uuid (AgentChatKernel::threadId() with no source
        // channel), so the session uuid is the key the running turn checks.
        $session = $this->sessionByUuid($app, $company, $agent, (string) $input['session_id']);

        if ($session === null) {
            throw new ValidationException('Session not found.');
        }

        AgentTurnCancellationService::request($session->uuid);

        return true;
    }

    private function sessionByUuid(
        Apps $app,
        Companies $company,
        Agent $agent,
        string $uuid
    ): ?Session {
        return Session::fromApp($app)
            ->fromCompany($company)
            ->fromAgent($agent)
            ->where('uuid', $uuid)
            ->first();
    }

    /**
     * AgentReplySkippedException is not ClientAware, so letting it escape hands the caller a generic
     * 503 in production.
     */
    private function deactivatedAgentError(): ValidationException
    {
        return new ValidationException(AgentReplySkippedException::DEACTIVATED_USER_MESSAGE);
    }

    /**
     * Per-request `async` wins so one heavy turn can be forced onto the queue (or opted back out);
     * otherwise the app-level setting decides.
     *
     * @param array<string, mixed> $input
     */
    protected function shouldRunAsync(array $input, Apps $app): bool
    {
        if (array_key_exists('async', $input) && $input['async'] !== null) {
            return (bool) $input['async'];
        }

        return (bool) ($app->get(AppSettingsEnums::AGENT_CHAT_ASYNC->getValue()) ?? false);
    }

    /**
     *  - session_id explicit → continue that session (back-compat); an AI Assist one that is not
     *    found is refused, because the fallback below can end on the customer's own conversation
     *  - lead_id → find or create the prospect's People-keyed session (one per
     *    People + Agent for the lifetime of the prospect)
     *  - neither → anonymous User-scoped session
     *
     * @param array<string, mixed> $input
     */
    protected function resolveSession(
        array $input,
        ?Lead $currentLead,
        Agent $agent,
        Users $user,
        Apps $app,
        Companies $company,
    ): Session {
        if (! empty($input['session_id'])) {
            $session = $this->sessionByUuid($app, $company, $agent, (string) $input['session_id']);

            if ($session !== null) {
                return $session;
            }

            if (SessionChannelService::isAiAssistSessionUuid((string) $input['session_id'])) {
                throw new ValidationException('AI Assist session not found.');
            }
        }

        // Internal system agents get a durable DM keyed on the staffer, never on the lead —
        // any lead is per-turn context (currentLead), so the chat stays out of the lead timeline.
        if ($agent->conversesWithUser()) {
            return new UserAgentChannelService()->resolveSession(
                human: $user,
                agent: $agent,
                app: $app,
                company: $company,
                entity: $user,
            );
        }

        if ($currentLead !== null) {
            $people = $currentLead->people;

            if ($people !== null) {
                return $this->findOrCreatePeopleSession(
                    people: $people,
                    agent: $agent,
                    user: $user,
                    app: $app,
                    company: $company,
                );
            }
        }

        return new CreateUserSessionAction(
            agent: $agent,
            user: $user,
            app: $app,
            company: $company,
        )->execute();
    }

    /**
     * One session per (People, Agent, App, Company) — the durable thread that
     * accumulates every conversation with this prospect across every Lead.
     */
    protected function findOrCreatePeopleSession(
        People $people,
        Agent $agent,
        Users $user,
        Apps $app,
        Companies $company,
        ?string $canalId = null,
    ): Session {
        $session = Session::fromApp($app)
            ->fromCompany($company)
            ->where('agents_id', $agent->getId())
            ->where('entity_namespace', People::class)
            ->where('entity_id', $people->getId())
            ->withoutAiAssist()
            ->first();

        if ($session !== null) {
            return $session;
        }

        $channel = new PeopleChannelService()->findOrCreateForPeople($people, $app, $company, $user);

        return new CreateSessionAction(
            DataTransferObjectSession::from([
                'app' => $app,
                'company' => $company,
                'channel' => $channel,
                'entity_namespace' => People::class,
                'entity_id' => $people->getId(),
                'canal_id' => $canalId ?? (string) $agent->getId(),
                'user' => [
                    'name' => $people->getName(),
                    'id' => $people->getId(),
                    'email' => $people->getEmails()->first()?->value,
                ],
                'agent' => $agent,
            ])
        )->execute();
    }

    /**
     * @deprecated Thin alias around findOrCreatePeopleSession kept for any
     *             external callers — delete once we confirm no one calls it.
     */
    protected function createLeadSession(
        Lead $lead,
        Agent $agent,
        Users $user,
        Apps $app,
        Companies $company,
        ?string $canalId = null,
    ): Session {
        $people = $lead->people;
        if ($people === null) {
            throw new ValidationException(
                "Lead {$lead->getId()} has no people record; cannot create a People-keyed session."
            );
        }

        return $this->findOrCreatePeopleSession(
            people: $people,
            agent: $agent,
            user: $user,
            app: $app,
            company: $company,
            canalId: $canalId,
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: list<string>, 1: list<string>, 2: list<Filesystem>} `[$images, $files, $attachments]`
     */
    protected function mergeUploadsWithUrls(
        array $input,
        Users $user,
        Apps $app,
        ?Model $attachTo
    ): array {
        /** @var list<string> $images */
        $images = $input['images'] ?? [];
        /** @var list<string> $files */
        $files = $input['files'] ?? [];
        $attachments = [];

        $uploads = array_values(array_filter(
            $input['uploads'] ?? [],
            static fn (mixed $item): bool => $item instanceof UploadedFile,
        ));

        if ($uploads !== [] && $attachTo !== null) {
            foreach ($this->uploadFilesAndCollect($attachTo, $app, $user, $uploads) as $filesystem) {
                if ($filesystem->mediaType()->isImage()) {
                    $images[] = $filesystem->url;
                } else {
                    $files[] = $filesystem->url;
                }
                $attachments[] = $filesystem;
            }
        }

        // Keyed by id, because the URLs just uploaded are in $images/$files too and would otherwise
        // resolve back to rows already collected — the same file, marked up twice in the prompt.
        $collected = [];

        foreach ([...$attachments, ...$this->resolveOwnedFilesystems([...$images, ...$files], $app, $user)] as $filesystem) {
            $collected[$filesystem->getId()] = $filesystem;
        }

        return [$images, $files, array_values($collected)];
    }

    /**
     * Filesystem rows behind URLs the client passed instead of uploading through this mutation.
     *
     * A client that uploads first and then sends the URL leaves `$attachments` empty, so the agent
     * gets the image natively but no `filesystem_id` marker — it can read the receipt and then asks
     * the person for a file id they have no way to know. Resolving the URL back gives the same
     * marker the multipart path produces.
     *
     * Scoped to the caller's own app + company: the URL is client-supplied, so an unscoped lookup
     * would hand back another tenant's filesystem_id, and every file tool keys on that id.
     *
     * @param  list<string>  $urls
     * @return list<Filesystem>
     */
    private function resolveOwnedFilesystems(array $urls, Apps $app, Users $user): array
    {
        $urls = array_values(
            array_unique(
                array_filter(
                    $urls,
                    static fn (mixed $url): bool => is_string($url) && $url !== ''
                )
            )
        );

        if ($urls === []) {
            return [];
        }

        $company = $user->getCurrentCompany();

        return Filesystem::query()
            ->fromApp($app)
            ->fromCompany($company)
            ->notDeleted()
            ->whereIn('url', $urls)
            ->get()
            ->all();
    }
}
