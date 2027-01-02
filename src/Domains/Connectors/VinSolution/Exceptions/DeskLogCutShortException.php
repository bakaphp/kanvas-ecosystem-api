<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Exceptions;

/**
 * VinSolutions did not send every lead of a day. Only that day is incomplete.
 */
class DeskLogCutShortException extends VinSolutionException
{
}
