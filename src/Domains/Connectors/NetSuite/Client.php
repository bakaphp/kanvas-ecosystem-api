<?php

declare(strict_types=1);

namespace Kanvas\Connectors\NetSuite;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Closure;
use Exception;
use Illuminate\Support\Facades\Cache;
use Kanvas\Connectors\NetSuite\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use NetSuite\Classes\GetRequest;
use NetSuite\Classes\Record;
use NetSuite\Classes\RecordRef;
use NetSuite\Classes\SearchMoreWithIdRequest;
use NetSuite\Classes\SearchRecord;
use NetSuite\Classes\SearchRequest;
use NetSuite\NetSuiteService;
use SoapFault;
use Throwable;

class Client
{
    protected string $apiUrl;
    protected string $endPoint = '2021_1';
    protected ?NetSuiteService $service = null;

    public const int SEARCH_PAGE_SIZE = 200;
    private const int DEFAULT_REQUEST_TIMEOUT_SECONDS = 180;

    // Max concurrent requests (NetSuite limit is 4, default 2 to leave room for other integrations)
    protected int $maxConcurrentRequests;
    protected int $requestTimeoutSeconds;
    protected int $lockTimeoutSeconds;
    protected int $maxRetries = 5;

    public function __construct(
        protected AppInterface $app,
        protected CompanyInterface $company
    ) {
        $this->apiUrl = $app->get(ConfigurationEnum::NET_SUITE_CUSTOM_API_URL->value) ?? 'https://webservices.netsuite.com';
        $this->maxConcurrentRequests = (int) ($app->get(ConfigurationEnum::NET_SUITE_MAX_CONCURRENT_REQUESTS->value) ?? 2);
        $this->requestTimeoutSeconds = (int) ($app->get(ConfigurationEnum::NET_SUITE_REQUEST_TIMEOUT_SECONDS->value)
            ?? self::DEFAULT_REQUEST_TIMEOUT_SECONDS);
        // A slot that expired mid-request would let another worker past NetSuite's concurrency limit.
        $this->lockTimeoutSeconds = $this->requestTimeoutSeconds + 30;
    }

    public function getService(): NetSuiteService
    {
        if ($this->service !== null) {
            return $this->service;
        }

        $config = $this->app->get(ConfigurationEnum::NET_SUITE_ACCOUNT_CONFIG->value);

        if (empty($config)) {
            throw new ValidationException('NetSuite configuration is missing.');
        }

        $config = [
            // required -------------------------------------
            'endpoint' => $this->endPoint,
            'host' => $this->apiUrl,
            'account' => $config['account'],
            'consumerKey' => $config['consumerKey'],
            'consumerSecret' => $config['consumerSecret'],
            'token' => $config['token'],
            'tokenSecret' => $config['tokenSecret'],
            // optional -------------------------------------
            'signatureAlgorithm' => 'sha256', // Defaults to 'sha256'
            'logging' => config('app.debug', false), // Only enable logging if in debug mode
            'log_path' => storage_path('logs/netsuite.log'),
            'log_format' => 'netsuite-php-%date-%operation',
            'log_dateformat' => 'Ymd.His.u',
        ];

        $this->service = new NetSuiteService($config);

        return $this->service;
    }

    /**
     * The message keeps the "Error retrieving {label}:" shape, which NetSuiteHandler::setup() matches on.
     */
    public function getRecord(string $type, int|string $internalId, string $label): Record
    {
        $ref = new RecordRef();
        $ref->internalId = $internalId;
        $ref->type = $type;

        $getRequest = new GetRequest();
        $getRequest->baseRef = $ref;

        return $this->executeWithRateLimit(function (NetSuiteService $service) use ($getRequest, $label) {
            $response = $service->get($getRequest);

            if ($response->readResponse->status->isSuccess) {
                return $response->readResponse->record;
            }

            throw new ModelNotFoundException(
                'Error retrieving ' . $label . ': ' . $response->readResponse->status->statusDetail[0]->message
            );
        });
    }

    /**
     * Every result of a search, across all its pages: SuiteTalk answers the first page from search()
     * and the rest only through searchMoreWithId on the same searchId. A basic search answers in
     * records and an advanced (saved) one in rows. A failed page throws rather than being skipped, so
     * a caller never mistakes a partial result for the whole set.
     *
     * @return list<object>
     */
    public function searchAll(SearchRecord $searchRecord): array
    {
        $request = new SearchRequest();
        $request->searchRecord = $searchRecord;

        // The preference rides on the service's SOAP headers, so the searchMoreWithId pages keep it too.
        $page = $this->executeWithRateLimit(function (NetSuiteService $service) use ($request) {
            $service->setSearchPreferences(pageSize: self::SEARCH_PAGE_SIZE);

            return $service->search($request);
        })->searchResult;
        $results = $this->pageResults($page);
        $searchId = $page->searchId ?? null;
        $totalPages = (int) ($page->totalPages ?? 1);

        for ($pageIndex = (int) ($page->pageIndex ?? 1) + 1; $searchId !== null && $pageIndex <= $totalPages; $pageIndex++) {
            $moreRequest = new SearchMoreWithIdRequest();
            $moreRequest->searchId = $searchId;
            $moreRequest->pageIndex = $pageIndex;

            $more = $this->executeWithRateLimit(
                fn (NetSuiteService $service) => $service->searchMoreWithId($moreRequest)
            );
            $results = array_merge($results, $this->pageResults($more->searchResult));
        }

        return $results;
    }

    /**
     * @return list<object>
     */
    private function pageResults(object $page): array
    {
        if (! $page->status->isSuccess) {
            throw new Exception(
                'NetSuite search failed: ' . ($page->status->statusDetail[0]->message ?? 'unknown error')
            );
        }

        return $page->searchRowList->searchRow ?? $page->recordList->record ?? [];
    }

    /**
     * Execute a NetSuite operation with rate limiting using Redis semaphore.
     * This ensures we never exceed the concurrent request limit (max 4 in NetSuite).
     */
    public function executeWithRateLimit(Closure $operation): mixed
    {
        $lockKey = $this->getLockKey();
        $attempt = 0;

        while ($attempt < $this->maxRetries) {
            // Try to acquire one of the available slots
            for ($slot = 0; $slot < $this->maxConcurrentRequests; $slot++) {
                $slotKey = "{$lockKey}:slot:{$slot}";
                $lock = Cache::lock($slotKey, $this->lockTimeoutSeconds);

                if ($lock->get()) {
                    try {
                        $result = $this->withRequestTimeout($operation);
                        $lock->forceRelease();

                        return $result;
                    } catch (SoapFault $e) {
                        $lock->forceRelease();

                        if ($this->isRateLimitError($e)) {
                            $attempt++;
                            // Exponential backoff: 2s, 4s, 8s
                            sleep(pow(2, $attempt));

                            continue 2; // Break out and retry the while loop
                        }

                        throw $e;
                    } catch (Throwable $e) {
                        $lock->forceRelease();

                        throw $e;
                    }
                }
            }

            // No slot available, wait and retry
            $attempt++;
            // Shorter wait: 1s, 2s, 3s
            sleep($attempt);
        }

        throw new ValidationException(
            "NetSuite rate limit: Could not acquire API slot after {$this->maxRetries} attempts. Check for stale locks in Redis with key: {$lockKey}"
        );
    }

    /**
     * SoapClient has no read timeout of its own: it waits default_socket_timeout (60s) for the response
     * headers, then fails with "Error Fetching http headers". A large search can take NetSuite longer.
     */
    protected function withRequestTimeout(Closure $operation): mixed
    {
        $previous = ini_set('default_socket_timeout', (string) $this->requestTimeoutSeconds);

        try {
            return $operation($this->getService());
        } finally {
            if ($previous !== false) {
                ini_set('default_socket_timeout', $previous);
            }
        }
    }

    protected function getLockKey(): string
    {
        // Use NetSuite account ID as lock key so all apps sharing the same NS account share the lock pool
        $config = $this->app->get(ConfigurationEnum::NET_SUITE_ACCOUNT_CONFIG->value);
        $accountId = $config['account'] ?? $this->app->getId();

        return 'netsuite_rate_limit:' . $accountId;
    }

    protected function isRateLimitError(SoapFault $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'concurrent request limit exceeded')
            || str_contains($message, 'request blocked')
            || str_contains($message, 'suitetalk concurrent request limit');
    }
}
