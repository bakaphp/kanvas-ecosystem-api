<?php

declare(strict_types=1);

namespace App\GraphQL\Social\Mutations\Messages;

use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Exceptions\AuthenticationException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesComments\Actions\CreateMessageComment;
use Kanvas\Social\MessagesComments\DataTransferObject\MessageComment as CommentsDto;
use Kanvas\Social\MessagesComments\Models\MessageComment;

class MessageCommentManagementMutation
{
    public function addComment(mixed $root, array $request): MessageComment
    {
        $message = Message::getVisibleById(
            (int) $request['input']['message_id'],
            auth()->user(),
            app(Apps::class)
        );

        $parentId = $this->parentId($request['input'], $message->getId()) ?? 0;

        $dto = CommentsDto::from([
            'app' => app(Apps::class),
            'company' => auth()->user()->getCurrentCompany(),
            'user' => auth()->user(),
            'message' => $message,
            'comment' => $request['input']['comment'],
            'parent_id' => $parentId,
        ]);

        return new CreateMessageComment($dto)->execute();
    }

    public function updateComment(mixed $root, array $request): MessageComment
    {
        $comment = $this->getComment((int) $request['id']);
        $user = auth()->user();

        if (! $comment->canEdit($user)) {
            throw new AuthenticationException('You are not allowed to update this comment');
        }

        $parentId = $this->parentId($request['input'], $comment->message_id) ?? $comment->parent_id;

        $comment->update([
            'message' => $request['input']['comment'],
            'parent_id' => $parentId,
        ]);

        return $comment;
    }

    public function delete(mixed $root, array $request): bool
    {
        $comment = $this->getComment((int) $request['id']);
        if (! $comment->canDelete(auth()->user())) {
            throw new AuthenticationException('You are not allowed to delete this message');
        }

        return $comment->delete();
    }

    /**
     * Admins moderate the comments of their company and the ones on their company's messages.
     */
    private function getComment(int $id): MessageComment
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $comment = MessageComment::getById($id, $app);
        $companies = [$comment->companies_id, $comment->message()->value('companies_id')];
        $canReach = $comment->users_id === $user->getId()
            || $user->isOwnerOf($app)
            || in_array($user->currentCompanyId(), $companies, true);

        if (! $canReach) {
            throw new AuthenticationException('You are not allowed to change this comment');
        }

        return $comment;
    }

    private function parentId(array $input, int $messageId): ?int
    {
        if (empty($input['parent_id'])) {
            return null;
        }

        $parent = MessageComment::getById($input['parent_id'], app(Apps::class));

        if ($parent->message_id !== $messageId) {
            throw new ValidationException('The parent comment is invalid');
        }

        return $parent->getId();
    }
}
