<?php

declare(strict_types=1);

namespace Kanvas\Connectors\ChromeData\Exceptions;

use Exception;

/**
 * ChromeData answered with a SOAP fault: a VIN outside its US/CA coverage, an unknown style, a refused account.
 */
class ChromeDataApiException extends Exception
{
}
