<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Support\CampaignContent;
use Kanvas\Guild\Campaigns\Support\CampaignTemplateContext;
use Kanvas\Templates\Actions\RenderTemplateAction;
use Kanvas\Users\Models\Users;

/**
 * The email as the job renders it, for the person looking at it. The unsubscribe link goes nowhere, so opening
 * a preview can never turn that person's own marketing mail off.
 */
class RenderUserCampaignAction
{
    public function __construct(
        private readonly Campaign $campaign,
        private readonly Users $viewer,
    ) {
    }

    /**
     * @return array{html: string, has_unsubscribe_link: bool}
     */
    public function execute(): array
    {
        $content = CampaignContent::load($this->campaign);

        return [
            'html' => new RenderTemplateAction($this->campaign->app, $this->campaign->company)->renderWithParent(
                $content->body,
                $content->parent,
                [
                    ...CampaignTemplateContext::forUser($this->campaign, $this->viewer),
                    CampaignContent::UNSUBSCRIBE_VARIABLE => '#',
                ]
            ),
            'has_unsubscribe_link' => $content->hasUnsubscribeFooter(),
        ];
    }
}
