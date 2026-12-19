<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Services;

use Baka\Support\Str;
use Baka\Support\Url;
use Kanvas\ActionEngine\Engagements\Repositories\EngagementRepository;
use Kanvas\Connectors\SalesAssist\Enums\ConfigurationEnum;
use Kanvas\Filesystem\Models\FilesystemEntities;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;
use Throwable;

class MessageNoteService
{
    public function __construct(
        protected Message $message
    ) {
    }

    /**
     * The note a CRM gets for an engagement message: its card text and a link to the message's files (or
     * its own link). Null when the message has no engagement, or nothing to say. DriveCentric hands in
     * the reply, whose engagement lives on the parent message.
     */
    public function crmNote(Lead $lead, bool $engagementFromParent = false): ?string
    {
        $data = $this->message->getMessage();

        try {
            $linkPreview = Url::getShortUrl($data['link'] ?? '', $lead->app, company: $lead->company);
        } catch (Throwable) {
            $linkPreview = (string) ($data['link'] ?? '');
        }

        try {
            $linkPreview = Str::trimToNull($this->generateFileLinks()) ?? $linkPreview;
        } catch (Throwable) {
            // Files are extra context; the note goes without them.
        }

        try {
            $source = $engagementFromParent && $this->message->parent ? $this->message->parent : $this->message;
            $parentEngagement = $source->getEngagement();
            $currentEngagement = EngagementRepository::findEngagementForLeadAndEntity(
                $lead,
                $data['verb'],
                $data['status'],
                $parentEngagement->entity_uuid
            );
        } catch (Throwable) {
            return null;
        }

        // Outside the try: a card that fails to render is a failed push, not an empty note.
        $cardText = new MessageNotificationTextService($currentEngagement ?: $parentEngagement)->cardText();

        return Str::trimToNull($cardText . ' ' . $linkPreview);
    }

    public function generateFileLinks(): ?string
    {
        $linkPreview = '';
        $totalCount = 0;

        foreach (array_filter([$this->message, $this->message->parent]) as $source) {
            $i = 1;
            foreach ($source->getFiles() ?: [] as $pdf) {
                $fileName = $this->cleanFiles($pdf, 'File' . $i);
                $url = Url::getShortUrl($pdf->url, $this->message->app, company: $this->message->company);
                $linkPreview .= '(' . $fileName . ': ' . $url . '),';
                $i++;
                $totalCount++;
            }
        }

        /**
         * @todo remove all previous code and just leave global file viewer
         */
        $lead = $this->message->entity(Lead::class);
        if ($lead instanceof Lead && $totalCount > 0) {
            $linkPreview = $this->filesViewUrl($lead);
        }

        return $linkPreview;
    }

    public function filesViewUrl(Lead $lead): string
    {
        $uuid = $this->message->parent ? $this->message->parent->uuid : $this->message->uuid;
        $url = $this->message->app->get(ConfigurationEnum::SALES_ASSIST_LANDING_PAGE->value) . '/global-viewer?lid=' . $lead->uuid . '&mid=' . $uuid . '&ia=1';

        return Url::getShortUrl($url, $this->message->app, company: $this->message->company) . '?openInSa=true';
    }

    public function cleanFiles(FilesystemEntities $file, string $proposeFileName): string
    {
        $fileName = preg_replace('/\\.[^.\\s]{3,4}$/', '', $file->field_name);

        return ! empty($fileName) ? $fileName : $proposeFileName;
    }
}
