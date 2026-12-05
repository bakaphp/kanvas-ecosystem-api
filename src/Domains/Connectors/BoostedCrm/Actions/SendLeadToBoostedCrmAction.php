<?php

declare(strict_types=1);

namespace Kanvas\Connectors\BoostedCrm\Actions;

use Kanvas\Connectors\BoostedCrm\Client;
use Kanvas\Connectors\BoostedCrm\DataTransferObject\Enquiry;
use Kanvas\Connectors\BoostedCrm\Enums\CustomFieldEnum;
use Kanvas\Guild\Leads\Models\Lead;

class SendLeadToBoostedCrmAction
{
    /**
     * The function that files an Enquiry; it takes exactly the Enquiry payload.
     */
    public const string FUNCTION_NAME = 'applypath_to_zoho';

    public function __construct(
        protected Lead $lead,
    ) {
    }

    /**
     * @return array{payload: array, response: array}
     */
    public function execute(): array
    {
        $payload = Enquiry::fromLead($this->lead)->toArray();
        $response = new Client($this->lead->company)->executeFunction(self::FUNCTION_NAME, $payload);

        $this->lead->set(CustomFieldEnum::SENT_AT->value, now()->toIso8601String());

        return [
            'payload' => $payload,
            'response' => $response,
        ];
    }
}
