<?php

declare(strict_types=1);

namespace Kanvas\Workflow\Actions;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Workflow\Jobs\ProcessWebhookJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\ReceiverWebhookCall;
use Throwable;

use function Sentry\captureException;

class ProcessWebhookAttemptAction
{
    private const array CREDENTIAL_HEADERS = ['authorization', 'proxy-authorization', 'php-auth-pw', 'php-auth-digest'];
    private const string REDACTED = '[redacted]';

    public function __construct(
        protected ReceiverWebhook $receiver,
        protected Request $request,
    ) {
    }

    public function execute(): ReceiverWebhookCall
    {
        $payload = $this->request->input();

        $uploadedFiles = $this->captureUploadedFiles();
        if ($uploadedFiles !== []) {
            $payload['uploaded_files'] = $uploadedFiles;
        }

        return ReceiverWebhookCall::create([
            'receiver_webhooks_id' => $this->receiver->getId(),
            'url' => $this->request->fullUrl(),
            'headers' => $this->storedHeaders(),
            'payload' => $payload,
            // Preserve the exact bytes so deferred jobs can verify body-hash signatures
            // (Stripe, GitHub, …); re-serialising `payload` would change the bytes.
            'raw_payload' => $this->rawBody(),
        ]);
    }

    /**
     * Any user of the receiver's company reads the stored call through workflowReceiverHistory, so a
     * credential the sender presents (RevenueCat's app-level secret) is kept out of it. Authentication
     * reads the live request, never these. Symfony also copies a Basic or Digest credential into php-auth-*.
     *
     * @return array<string, array<int, string|null>>
     */
    protected function storedHeaders(): array
    {
        $headers = $this->request->headers->all();

        foreach (self::CREDENTIAL_HEADERS as $name) {
            if (isset($headers[$name])) {
                $headers[$name] = [self::REDACTED];
            }
        }

        return $headers;
    }

    /**
     * Not for an upload: a multipart body is the files themselves, which are stored as files when captured
     * and are never what a signature hashes. Their bytes are not text the column can hold either: Octane hands
     * us the raw multipart body, and a binary attachment in it fails the insert.
     */
    private function rawBody(): ?string
    {
        $contentType = strtolower((string) $this->request->headers->get('Content-Type'));

        return str_starts_with($contentType, 'multipart/form-data') ? null : $this->request->getContent();
    }

    protected function captureUploadedFiles(): array
    {
        if (! $this->fileCaptureEnabled() || ! $this->requestIsAuthentic()) {
            return [];
        }

        $files = $this->request->allFiles();

        if ($files === []) {
            return [];
        }

        try {
            $filesystemService = new FilesystemServices($this->receiver->app, $this->receiver->company);
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        $user = $this->receiver->user;
        $captured = [];

        foreach ($files as $field => $file) {
            foreach (is_array($file) ? $file : [$file] as $uploadedFile) {
                if (! $uploadedFile instanceof UploadedFile) {
                    continue;
                }

                try {
                    $filesystem = $filesystemService->upload($uploadedFile, $user);
                    $captured[] = [
                        'filesystem_id' => $filesystem->getId(),
                        'name' => $uploadedFile->getClientOriginalName(),
                        'field' => (string) $field,
                    ];
                } catch (Throwable $e) {
                    captureException($e);
                }
            }
        }

        return $captured;
    }

    protected function fileCaptureEnabled(): bool
    {
        $jobClass = $this->jobClass();

        return (bool) ($this->receiver->configuration['capture_files'] ?? false)
            || ($jobClass !== null && $jobClass::capturesFiles());
    }

    protected function requestIsAuthentic(): bool
    {
        $jobClass = $this->jobClass();

        if ($jobClass === null) {
            return true;
        }

        return $jobClass::authenticateRequest($this->request, $this->receiver);
    }

    /**
     * @return class-string<ProcessWebhookJob>|null
     */
    private function jobClass(): ?string
    {
        $jobClass = $this->receiver->action?->model_name;

        return is_string($jobClass) && is_a($jobClass, ProcessWebhookJob::class, true) ? $jobClass : null;
    }
}
