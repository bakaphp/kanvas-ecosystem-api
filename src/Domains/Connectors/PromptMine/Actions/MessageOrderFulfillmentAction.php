<?php

declare(strict_types=1);

namespace Kanvas\Connectors\PromptMine\Actions;

use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;

class MessageOrderFulfillmentAction
{
    protected Users $user;
    protected ?string $deductedAiIndex = null;

    /**
     * @var array<int, string>
     */
    protected array $deductedModelIndexes = [];

    public function __construct(protected Message $message)
    {
        //why? dont know but the model cache causes issues
        $this->user = Users::getById($this->message->users_id);
    }

    public function execute(string $aiIndex): array
    {
        $this->deductedAiIndex = $aiIndex;
        $this->deductedModelIndexes = [];

        // Deduct user credit based on the selected video filter
        $modelIndex = $this->message->message['ai_model']['value'] ?? null;
        //$aiModelKey = $variant->getAttributeBySlug('ai-model')?->value;

        if ($modelIndex === null) {
            return [];
        }

        $orderCredit = $this->user->get('order_credits', []);

        if (($orderCredit[$aiIndex][$modelIndex] ?? 0) <= 0) {
            return $orderCredit;
        }

        $variant = Variants::searchByAttributeValue($this->message->app, 'ai-model', $modelIndex)->first();
        $relatedModelIndex = $variant?->getAttributeBySlug('ai-model-related')?->value ?? null;
        $this->deductedModelIndexes[] = (string) $modelIndex;

        if ($relatedModelIndex !== null
            && $relatedModelIndex !== $modelIndex
            && ($orderCredit[$aiIndex][$relatedModelIndex] ?? 0) > 0) {
            $this->deductedModelIndexes[] = (string) $relatedModelIndex;
        }

        foreach ($this->deductedModelIndexes as $index) {
            $orderCredit[$aiIndex][$index] -= 1;

            if ($orderCredit[$aiIndex][$index] <= 0) {
                unset($orderCredit[$aiIndex][$index]);
            }
        }

        $this->user->set('order_credits', $orderCredit, true);

        return $orderCredit;
    }

    /**
     * Empty when the user had no credit for the model: the request still goes ahead, and nothing is owed back.
     *
     * @return array<int, string>
     */
    public function deductedModelIndexes(): array
    {
        return $this->deductedModelIndexes;
    }

    public function refundDeducted(): void
    {
        if ($this->deductedAiIndex === null) {
            return;
        }

        $this->refund($this->deductedAiIndex, $this->deductedModelIndexes);
        $this->deductedModelIndexes = [];
    }

    /**
     * @param array<int, string> $modelIndexes the models deductedModelIndexes() reported when the charge was made
     */
    public function refund(string $aiIndex, array $modelIndexes): void
    {
        if ($modelIndexes === []) {
            return;
        }

        $orderCredit = $this->user->get('order_credits', []);

        foreach ($modelIndexes as $index) {
            $orderCredit[$aiIndex][$index] = ($orderCredit[$aiIndex][$index] ?? 0) + 1;
        }

        $this->user->set('order_credits', $orderCredit, true);
    }
}
