<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Leads;

use DOMDocument;
use DOMElement;
use DOMXPath;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Kanvas\Connectors\VinSolution\Exceptions\SessionExpiredException;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
use Kanvas\Connectors\VinSolution\Support\CustomerFormFields;
use Psr\Http\Message\ResponseInterface;

/**
 * The customer edit page of CarDashboard, saved the way its own Save button does: the whole form goes
 * back, so a save built on an old copy of the page undoes what was changed since. Signed by the session
 * cookies.
 *
 * The page carries the customer's full SSN. Nothing read here may be logged or put in an exception.
 */
class CustomerFormClient
{
    private const FORM_URL = 'https://vinsolutions.app.coxautoinc.com/CarDashboard/Pages/Global/Customer/GlobalCustomerEdit.aspx';
    private const SAVE_BUTTON = CustomerFormFields::PREFIX . 'WindowFrame1SaveButtonTop';
    private const NOT_SENT = ['submit', 'button', 'image', 'reset', 'file'];

    public function __construct(
        protected GuzzleClient $client = new GuzzleClient(['timeout' => 60, 'connect_timeout' => 10]),
    ) {
    }

    /**
     * @return array<string, string> every field the browser would send, by its name
     */
    public function read(string $cookies, int $customerId): array
    {
        return $this->fields($this->send('GET', $this->options($cookies, $customerId)));
    }

    /**
     * @param array<string, string> $fields the page as just read
     * @param array<string, string> $changes
     */
    public function save(
        string $cookies,
        int $customerId,
        array $fields,
        array $changes
    ): void {
        if (($unknown = array_diff_key($changes, $fields)) !== []) {
            throw new VinSolutionException(
                'The VinSolutions customer page no longer has: ' . implode(', ', array_keys($unknown))
            );
        }

        $response = $this->send('POST', [
            ...$this->options($cookies, $customerId),
            'form_params' => [
                ...$fields,
                ...$changes,
                self::SAVE_BUTTON . '.x' => '5',
                self::SAVE_BUTTON . '.y' => '5',
            ],
        ]);

        if ($response->getStatusCode() >= 300 && SessionExpiredException::isSignInPage($response)) {
            throw new SessionExpiredException();
        }
    }

    /**
     * Guzzle's own exception carries the request, SSN and cookies with it, so it never leaves here, not
     * even as the previous one.
     */
    private function send(string $method, array $options): ResponseInterface
    {
        try {
            return $this->client->request($method, self::FORM_URL, $options);
        } catch (GuzzleException $e) {
            if (SessionExpiredException::isRefusal($e)) {
                throw new SessionExpiredException();
            }

            $status = $e instanceof RequestException ? $e->getResponse()?->getStatusCode() : null;

            throw new VinSolutionException(
                'The VinSolutions customer page did not answer' . ($status === null ? '' : " ({$status})")
            );
        }
    }

    private function options(string $cookies, int $customerId): array
    {
        return [
            'headers' => ['Cookie' => $cookies, 'Accept' => 'text/html'],
            'query' => ['source' => 'customerpanel', 'GlobalCustomerID' => $customerId],
            'allow_redirects' => false,
        ];
    }

    private function fields(ResponseInterface $response): array
    {
        $html = (string) $response->getBody();

        if ($response->getStatusCode() !== 200 || ! str_contains($html, self::SAVE_BUTTON)) {
            throw SessionExpiredException::isSignInPage($response)
                ? new SessionExpiredException()
                : new VinSolutionException(
                    "VinSolutions did not answer with the customer page ({$response->getStatusCode()})"
                );
        }

        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $fields = [];

        foreach (new DOMXPath($document)->query('//input[@name] | //select[@name] | //textarea[@name]') as $element) {
            /** @var DOMElement $element */
            if (($value = $this->valueOf($element)) !== null) {
                $fields[$element->getAttribute('name')] = $value;
            }
        }

        return $fields;
    }

    /**
     * @return string|null null for a control the browser does not send
     */
    private function valueOf(DOMElement $element): ?string
    {
        $type = strtolower($element->getAttribute('type'));

        if ($element->hasAttribute('disabled') || in_array($type, self::NOT_SENT, true)) {
            return null;
        }

        return match (true) {
            $element->nodeName === 'textarea' => preg_replace('/^\r?\n/', '', $element->textContent),
            $element->nodeName === 'select' => $this->selected($element),
            in_array($type, ['checkbox', 'radio'], true) => $element->hasAttribute('checked')
                ? ($element->getAttribute('value') ?: 'on')
                : null,
            default => $element->getAttribute('value'),
        };
    }

    private function selected(DOMElement $select): ?string
    {
        $first = null;

        foreach ($select->getElementsByTagName('option') as $option) {
            $value = $option->hasAttribute('value') ? $option->getAttribute('value') : trim($option->textContent);
            $first ??= $value;

            if ($option->hasAttribute('selected')) {
                return $value;
            }
        }

        return $first;
    }
}
