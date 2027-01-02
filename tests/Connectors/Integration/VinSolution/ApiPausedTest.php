<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Client;
use Kanvas\Connectors\VinSolution\Dealers\Dealer;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Exceptions\ApiPausedException;
use Kanvas\Workflow\Contracts\SilentWorkflowException;
use Tests\Connectors\Traits\PausesVinSolutionApi;
use Tests\TestCase;

final class ApiPausedTest extends TestCase
{
    use PausesVinSolutionApi;

    public function testNothingIsPausedByDefault(): void
    {
        $this->assertFalse(ConfigurationEnum::isApiPaused(app(Apps::class), 50010));
    }

    public function testADealerCanComeBackOnItsOwn(): void
    {
        $app = $this->appWithVinSolutionPaused('50010, 50011');

        $this->assertFalse(ConfigurationEnum::isApiPaused($app, 50010));
        $this->assertFalse(ConfigurationEnum::isApiPaused($app, 50011));
        $this->assertTrue(ConfigurationEnum::isApiPaused($app, 50012));
        $this->assertFalse(ConfigurationEnum::isApiPaused($app, 0));
        $this->assertTrue(ConfigurationEnum::isApiPaused($this->appWithVinSolutionPaused(), 0));
    }

    public function testADealerLookupIsRefusedBeforeAnyCall(): void
    {
        $this->expectException(ApiPausedException::class);

        Dealer::getById(50010, $this->appWithVinSolutionPaused());
    }

    public function testTheClientIsRefusedBeforeAnyCall(): void
    {
        $this->expectException(ApiPausedException::class);

        new Client(50010, 1, $this->appWithVinSolutionPaused());
    }

    public function testAPauseIsNotReported(): void
    {
        $exception = ApiPausedException::forDealer(50010);

        $this->assertInstanceOf(SilentWorkflowException::class, $exception);
        $this->assertFalse(app(ExceptionHandler::class)->shouldReport($exception));
    }
}
