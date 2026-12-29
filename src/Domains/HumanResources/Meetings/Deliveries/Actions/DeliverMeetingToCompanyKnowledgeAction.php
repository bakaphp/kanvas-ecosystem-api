<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Actions;

use Baka\Support\TempFile;
use Illuminate\Http\UploadedFile;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingDeliveryStatusEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;
use Kanvas\HumanResources\Meetings\Deliveries\Support\MeetingDeliveryDocument;
use Kanvas\Intelligence\Knowledge\Services\CompanyKnowledgeService;

/**
 * The meeting becomes a company knowledge document, through the same service as
 * `uploadCompanyKnowledge`. That makes a private meeting readable by every internal agent of the
 * company, which is what its owner asked for by choosing this target.
 */
class DeliverMeetingToCompanyKnowledgeAction
{
    public function __construct(
        protected readonly MeetingDelivery $delivery,
    ) {
    }

    public function execute(): MeetingDelivery
    {
        $meeting = $this->delivery->meeting;
        $document = new MeetingDeliveryDocument($meeting);

        $meeting->company->hasCompanyPermission($meeting->user, $meeting->app);

        // Plain text: the knowledge upload takes no Markdown extension.
        $files = TempFile::using(
            function (string $path) use ($meeting, $document): array {
                file_put_contents($path, $document->full($this->delivery->include_transcript));

                return new CompanyKnowledgeService()->upload(
                    $meeting->company,
                    $meeting->app,
                    $meeting->user,
                    [new UploadedFile($path, $document->fileName('txt'), 'text/plain', test: true)],
                );
            },
            extension: 'txt'
        );

        /** @var Filesystem $file */
        $file = $files[0] ?? throw new ValidationException('The meeting could not be stored as company knowledge');

        return $this->delivery->conclude(
            status: MeetingDeliveryStatusEnum::DELIVERED,
            reason: sprintf('Stored as the company knowledge document "%s"; it is indexed in the background.', $file->name),
            filesystemId: $file->getId(),
        );
    }
}
