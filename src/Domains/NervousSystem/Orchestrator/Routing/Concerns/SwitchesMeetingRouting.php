<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Concerns;

use Kanvas\NervousSystem\Orchestrator\Routing\Actions\SetMeetingRoutingAction;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Override;
use Throwable;

/**
 * For a meeting-notes integration handler (Read.ai, Granola): connecting it is what turns on lead, deal
 * and organization routing for the company, and disconnecting or switching off the last one still
 * active turns it back to projects only.
 */
trait SwitchesMeetingRouting
{
    #[Override]
    public function saved(IntegrationsCompany $integrationCompany): void
    {
        if ($integrationCompany->is_active) {
            $this->setMeetingRouting(true);
        }
    }

    #[Override]
    public function activeChanged(IntegrationsCompany $integrationCompany, bool $active): void
    {
        $this->setMeetingRouting($active);
    }

    #[Override]
    public function teardown(): void
    {
        parent::teardown();
        $this->setMeetingRouting(false);
    }

    /**
     * Routing is a convenience on top of the connection: a failure here (an orchestrator that can't
     * be provisioned yet) must not undo the key the admin just saved.
     */
    private function setMeetingRouting(bool $enabled): void
    {
        if (! $enabled && $this->anotherMeetingSourceIsActive()) {
            return;
        }

        try {
            new SetMeetingRoutingAction($this->app, $this->company, $enabled)->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Routing lives on the company's receivers, not on the integration, so switching one source off
     * must not take it away from another that is still connected.
     */
    private function anotherMeetingSourceIsActive(): bool
    {
        $own = static::class;

        return IntegrationsCompany::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->where('is_active', true)
            ->with('integration')
            ->get()
            ->contains(static function (IntegrationsCompany $row) use ($own): bool {
                $handler = $row->integration?->handler;

                return is_string($handler)
                    && $handler !== $own
                    && class_exists($handler)
                    && in_array(SwitchesMeetingRouting::class, class_uses_recursive($handler), true);
            });
    }
}
