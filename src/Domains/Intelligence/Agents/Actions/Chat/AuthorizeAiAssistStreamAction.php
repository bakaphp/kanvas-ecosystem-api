<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Chat;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Support\Facades\Broadcast;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Intelligence\Agents\Helpers\AgentChatBroadcastChannel;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;

/**
 * Lets a person's Pusher connection open the private channel an AI Assist answer is written on. The
 * signature is the only thing that keeps outsiders off it, so every doubt is a refusal, and all of
 * them read the same: the answer never tells whether a customer exists.
 */
class AuthorizeAiAssistStreamAction
{
    private const string SOCKET_ID = '/\A\d+\.\d+\z/';

    public function __construct(
        protected readonly Users $user,
        protected readonly AppInterface $app,
        protected readonly CompanyInterface $company,
        protected readonly string $channelName,
        protected readonly string $socketId,
    ) {
    }

    /**
     * @return string the JSON Pusher's client takes as its authorization: {"auth": "<key>:<signature>"}
     */
    public function execute(): string
    {
        // The connection the pieces leave on: signed with another one's secret, Pusher refuses it.
        $broadcaster = Broadcast::connection();
        $channel = $this->belongsToTheCompany() ? $this->ownChannel() : null;

        if (
            $channel === null
            || ! $broadcaster instanceof PusherBroadcaster
            || preg_match(self::SOCKET_ID, $this->socketId) !== 1
        ) {
            throw new AuthorizationException('You cannot listen to this channel.');
        }

        return $broadcaster->getPusher()->authorizeChannel($channel, $this->socketId);
    }

    /**
     * The current company is a saved preference, and it outlives the membership.
     */
    private function belongsToTheCompany(): bool
    {
        try {
            UsersRepository::belongsToCompany($this->user, $this->company);
        } catch (ModelNotFoundException) {
            return false;
        }

        return true;
    }

    /**
     * The name asked for, rebuilt from a session of this company, or null when none has it.
     */
    private function ownChannel(): ?string
    {
        $sessionId = AgentChatBroadcastChannel::aiAssistSessionIn($this->channelName);

        if ($sessionId === null) {
            return null;
        }

        // Agents of one company share the uuid of a channel's session, so there can be several.
        return Session::query()
            ->fromApp($this->app)
            // By id: given the model, an app key on the request widens this to every company.
            ->fromCompany((int) $this->company->getId())
            ->where('uuid', $sessionId)
            ->notDeleted()
            ->with(['agent', 'channel'])
            ->get()
            ->filter(fn (Session $session): bool => $session->agent !== null && $session->isAiAssist())
            ->map(fn (Session $session): string => AgentChatBroadcastChannel::streamNameFor(
                $session->agent,
                $session->uuid
            ))
            ->first(fn (string $name): bool => $name === $this->channelName);
    }
}
