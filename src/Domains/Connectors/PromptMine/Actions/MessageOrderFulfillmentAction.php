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
    protected ?string $deductedModelIndex = null;
    protected ?string $deductedRelatedModelIndex = null;

    public function __construct(protected Message $message)
    {
        //why? dont know but the model cache causes issues
        $this->user = Users::getById($this->message->users_id);
    }

    public function execute(string $aiIndex, bool $refundCredit = false): array
    {
        // Deduct user credit based on the selected video filter
        $modelIndex = $this->message->message['ai_model']['value'] ?? null;
        //$aiModelKey = $variant->getAttributeBySlug('ai-model')?->value;

        if ($modelIndex === null) {
            return [];
        }

        $variant = Variants::searchByAttributeValue($this->message->app, 'ai-model', $modelIndex)->first();
        $relatedModelIndex = $variant?->getAttributeBySlug('ai-model-related')?->value ?? null;

        $orderCredit = $this->user->get('order_credits', []);

        if ($refundCredit) {
            // Refund: Add credits back
            if (! isset($orderCredit[$aiIndex])) {
                $orderCredit[$aiIndex] = [];
            }

            if (! isset($orderCredit[$aiIndex][$modelIndex])) {
                $orderCredit[$aiIndex][$modelIndex] = 0;
            }
            $orderCredit[$aiIndex][$modelIndex] += 1;

            if ($relatedModelIndex !== null && $relatedModelIndex !== $modelIndex) {
                if (! isset($orderCredit[$aiIndex][$relatedModelIndex])) {
                    $orderCredit[$aiIndex][$relatedModelIndex] = 0;
                }
                $orderCredit[$aiIndex][$relatedModelIndex] += 1;
            }

            $this->user->set('order_credits', $orderCredit, true);
        } elseif (isset($orderCredit[$aiIndex][$modelIndex]) && $orderCredit[$aiIndex][$modelIndex] > 0) {
            // Deduct: Remove credits
            $orderCredit[$aiIndex][$modelIndex] -= 1;
            $this->deductedAiIndex = $aiIndex;
            $this->deductedModelIndex = (string) $modelIndex;
            $this->deductedRelatedModelIndex = null;

            if ($relatedModelIndex !== null
                && $relatedModelIndex !== $modelIndex
                && isset($orderCredit[$aiIndex][$relatedModelIndex])
                && $orderCredit[$aiIndex][$relatedModelIndex] > 0) {
                $orderCredit[$aiIndex][$relatedModelIndex] -= 1;
                $this->deductedRelatedModelIndex = (string) $relatedModelIndex;
                if ($orderCredit[$aiIndex][$relatedModelIndex] <= 0) {
                    unset($orderCredit[$aiIndex][$relatedModelIndex]);
                }
            }

            if ($orderCredit[$aiIndex][$modelIndex] <= 0) {
                unset($orderCredit[$aiIndex][$modelIndex]);
            }

            $this->user->set('order_credits', $orderCredit, true);
        }

        return $orderCredit;
    }

    public function refundDeducted(string $aiIndex): void
    {
        if ($this->deductedModelIndex === null || $this->deductedAiIndex !== $aiIndex) {
            return;
        }

        $orderCredit = $this->user->get('order_credits', []);
        $refundedIndexes = array_filter(
            [$this->deductedModelIndex, $this->deductedRelatedModelIndex],
            fn ($index) => $index !== null
        );

        foreach ($refundedIndexes as $index) {
            $orderCredit[$aiIndex][$index] = ($orderCredit[$aiIndex][$index] ?? 0) + 1;
        }

        $this->user->set('order_credits', $orderCredit, true);
        $this->deductedAiIndex = null;
        $this->deductedModelIndex = null;
        $this->deductedRelatedModelIndex = null;
    }
}
