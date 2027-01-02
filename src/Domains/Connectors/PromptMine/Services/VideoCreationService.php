<?php

declare(strict_types=1);

namespace Kanvas\Connectors\PromptMine\Services;

use Baka\Contracts\AppInterface;
use Kanvas\Connectors\PromptMine\Actions\MessageOrderFulfillmentAction;
use Kanvas\Connectors\PromptMine\Actions\ProcessVideoRequestAction;
use Kanvas\Social\Messages\Models\Message;
use Throwable;

class VideoCreationService
{
    public function __construct(
        protected AppInterface $app,
        protected Message $entity,
        protected ?array $params = null,
    ) {
    }

    public function execute(): array
    {
        // The caller checked this one, and the refresh below can bring another.
        $checkedPrompt = (string) ($this->entity->message['prompt'] ?? '');
        sleep($this->app->get('PROMPT_VIDEO_WAIT_TIME') ?? 10);
        $this->entity->refresh();

        $this->entity->setPrivate();

        $processVideoAction = new ProcessVideoRequestAction($this->entity, $this->app, $checkedPrompt, $this->params ?? []);
        $submittedRequest = $processVideoAction->submittedRequest();

        if ($submittedRequest !== null) {
            return $submittedRequest;
        }

        $charge = new MessageOrderFulfillmentAction($this->entity);

        try {
            $orderCredit = $charge->execute('video');

            // Use the ProcessVideoRequestAction for the core logic
            $result = $processVideoAction->execute();

            if (! ($result['result'] ?? false)) {
                $charge->refundDeducted();

                return [
                    'result' => false,
                    'nsfw_flag' => $result['nsfw_flag'] ?? false,
                    'message_id' => $this->entity->getId(),
                    'message' => $result['message'] ?? 'Failed to submit video processing request',
                ];
            }

            $params['video_url_key'] = isset($result['is_google_service']) && $result['is_google_service'] ? 'videoUri' : 'video_url';
            $params['videoKey'] = $result['videoKey'] ?? null;
            $params[VideoProcessingService::CHARGED_MODELS] = $charge->deductedModelIndexes();
            $params[VideoProcessingService::CHECKED_FILES] = $result[VideoProcessingService::CHECKED_FILES] ?? [];

            if ($result['result'] && isset($result['request_id'])) {
                // Schedule delayed processing using the service
                $this->scheduleVideoProcessingCheck(
                    $this->entity,
                    $this->app,
                    $result['request_id'],
                    $result['model'],
                    $params
                );
            }

            $result['orderCredit'] = $orderCredit;

            return [
                'result' => true,
                'status' => 'COMPLETED',
                'video_url' => $result['video_url'] ?? null,
                'result_data' => $result['result_data'] ?? null,
                'request_id' => $result['request_id'] ?? null,
                'message' => $result['message'] ?? 'Video processing started',
                'data' => $result,
            ];
        } catch (Throwable $e) {
            $charge->refundDeducted();
            $processVideoAction->forgetRequest();

            // report($e);
            return [
                'result' => false,
                'message_id' => $this->entity->getId(),
                'message' => 'Error submitting video processing request: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Schedule a delayed job to check video processing status
     */
    protected function scheduleVideoProcessingCheck(
        Message $entity,
        AppInterface $app,
        string $requestId,
        string $videoModel,
        array $params
    ): void {
        dispatch(function () use ($entity, $app, $requestId, $videoModel, $params) {
            $service = new VideoProcessingService($entity, $app, $params);
            $service->checkVideoProcessingStatus($requestId, $videoModel, $params);
        })->delay(now()->addMinutes(5)); // Wait 5 minutes before first check
    }
}
