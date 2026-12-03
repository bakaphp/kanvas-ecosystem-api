<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Traits;

use Baka\Support\Str;
use Exception;
use Illuminate\Support\Facades\Log;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Notifications\Interfaces\ProvidesPushDeepLinkData;
use Kanvas\Notifications\Models\NotificationTypes;
use Kanvas\Notifications\Support\PushTemplateParser;
use Kanvas\Notifications\Support\UserEmailSignature;
use Kanvas\Templates\Actions\RenderTemplateAction;
use Kanvas\Templates\Models\Templates;
use Kanvas\Templates\Repositories\TemplatesRepository;
use Kanvas\Templates\Support\TemplateSandbox;

trait NotificationRenderTrait
{
    protected ?string $templateName = null;
    protected ?string $pushTemplateName = null;
    protected ?string $pushTitleTemplateName = null;
    protected ?string $pushMessageTemplateName = null;
    protected ?string $pushSubtitleTemplateName = null;
    protected ?string $smsTemplateName = null;
    protected ?string $databaseTemplateName = null;
    public array $data = [];

    abstract public function getType(): NotificationTypes;

    public function message(): string
    {
        if ($this->databaseTemplateName !== null) {
            return $this->renderTemplate($this->databaseTemplateName);
        }

        // data['message'] is also used as a template variable, so callers may set it
        // to a model object (e.g. a Social Message). Only treat it as ready-made content
        // when it is actually a string; otherwise fall back to the rendered email body.
        $message = $this->data['message'] ?? null;

        return is_string($message) ? $message : $this->getEmailContentIfAvailable();
    }

    public function getEmailContent(): string
    {
        if (! $this->getType()->hasEmailTemplate()) {
            return '';
        }

        $body = $this->getEmailTemplate();
        $signature = $this->data['user_signature'] ?? null;

        if (! is_string($signature) || $signature === '' || str_contains($body, UserEmailSignature::MARKER)) {
            return $body;
        }

        // The template did not place `{{ user_signature|raw }}` itself: re-render with it closing the
        // content, so it sits right under the message instead of below the template's footer.
        if (is_string($this->data['content'] ?? null)) {
            $body = $this->renderTemplate(
                $this->getTemplateName(),
                ['content' => $this->data['content'] . $signature] + $this->getData()
            );
        }

        return UserEmailSignature::ensureIn($body, $signature);
    }

    /**
     * Exposed to the template as `user_signature` (already-rendered HTML, so `{{ user_signature|raw }}`);
     * getEmailContent() adds it when the template does not.
     */
    public function setUserSignature(?UserEmailSignature $signature): self
    {
        if ($signature !== null) {
            $this->data['user_signature'] = $signature->toHtml();
        }

        return $this;
    }

    public function getNotificationTitle(): ?string
    {
        $template = $this->findTemplateByName();

        if ($template instanceof Templates && $template->subject !== null) {
            return new RenderTemplateAction($this->app, $this->company)->renderSubject($template, $this->getData());
        }

        $title = $this->getType()->title;

        return $title ? TemplateSandbox::render($title, $this->getData()) : null;
    }

    public function setTemplateName(string $name): self
    {
        $this->templateName = $name;

        return $this;
    }

    public function setPushTemplateName(string $name): self
    {
        $this->pushTemplateName = $name;

        return $this;
    }

    public function setPushTitleTemplateName(string $name): self
    {
        $this->pushTitleTemplateName = $name;

        return $this;
    }

    public function setPushMessageTemplateName(string $name): self
    {
        $this->pushMessageTemplateName = $name;

        return $this;
    }

    public function setPushSubtitleTemplateName(string $name): self
    {
        $this->pushSubtitleTemplateName = $name;

        return $this;
    }

    public function setSmsTemplateName(string $name): self
    {
        $this->smsTemplateName = $name;

        return $this;
    }

    public function setDatabaseTemplateName(string $name): self
    {
        $this->databaseTemplateName = $name;

        return $this;
    }

    public function setData(array $data): self
    {
        $this->data = array_merge($this->data, $data);

        return $this;
    }

    public function getData(): array
    {
        return $this->data;
    }

    /**
     * What goes out as the push/expo additional data: the entity's deep-link keys (a lead's
     * people_id, branch_id, ...) under whatever the notification set itself.
     *
     * @return array<string, mixed>
     */
    public function getPushData(): array
    {
        $deepLink = $this->entity instanceof ProvidesPushDeepLinkData
            ? $this->entity->pushDeepLinkData()
            : [];

        return [...$deepLink, ...$this->getData()];
    }

    public function getTemplateName(): string
    {
        return $this->templateName ?? $this->getType()->getTemplateName();
    }

    protected function getPushTemplate(): string
    {
        return $this->renderTemplate($this->resolvePushTemplateName());
    }

    private function resolvePushTemplateName(): string
    {
        return $this->pushTemplateName
            ?? $this->templateName
            ?? $this->getType()->getPushTemplateName();
    }

    /**
     * Resolve push title/message/subtitle as separate rendered strings.
     *
     * @return array{title: string, message: string, subtitle: string|null}
     */
    protected function getPushContent(): array
    {
        if ($this->pushTitleTemplateName !== null
            || $this->pushMessageTemplateName !== null
            || $this->pushSubtitleTemplateName !== null) {
            return [
                'title' => $this->tryRenderTemplate($this->pushTitleTemplateName) ?? '',
                'message' => $this->tryRenderTemplate($this->pushMessageTemplateName) ?? '',
                'subtitle' => $this->tryRenderTemplate($this->pushSubtitleTemplateName),
            ];
        }

        $rendered = Str::cleanJsonString($this->getPushTemplate());

        $strict = PushTemplateParser::parseStrict($rendered);

        if ($strict !== null) {
            return $strict;
        }

        Log::warning('Push template rendered to invalid JSON, recovered via lenient parser', [
            'notification' => static::class,
            'template' => $this->resolvePushTemplateName(),
            'apps_id' => $this->app->getId(),
            'companies_id' => $this->company?->getId(),
            'rendered' => Str::limit($rendered, 500),
        ]);

        return PushTemplateParser::parseLenient($rendered);
    }

    private function tryRenderTemplate(?string $templateName): ?string
    {
        if ($templateName === null || $templateName === '') {
            return null;
        }

        try {
            return $this->renderTemplate($templateName);
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    protected function getSmsTemplate(): string
    {
        $templateName = $this->smsTemplateName
            ?? $this->templateName
            ?? $this->getType()->getSmsTemplateName();

        return $this->renderTemplate($templateName);
    }

    protected function getEmailTemplate(): string
    {
        if (! $this->getType()->hasEmailTemplate()) {
            throw new Exception('This notification type does not have an email template');
        }

        return $this->renderTemplate($this->getTemplateName());
    }

    protected function getEmailContentIfAvailable(): string
    {
        return $this->getType()->hasEmailTemplate() ? $this->getEmailTemplate() : '';
    }

    protected function findTemplateByName(): ?object
    {
        try {
            return TemplatesRepository::getByName(
                $this->getTemplateName(),
                $this->app,
                $this->company
            );
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    protected function renderTemplate(string $templateName, ?array $data = null): string
    {
        $renderTemplate = new RenderTemplateAction($this->app, $this->company);

        return $renderTemplate->execute($templateName, $data ?? $this->getData());
    }
}
