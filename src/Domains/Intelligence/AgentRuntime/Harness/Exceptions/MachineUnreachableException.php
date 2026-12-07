<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Exceptions;

/**
 * Kanvas could not get a command onto the machine at all (SSH refused, timed out, a tunnel that did not
 * resolve). Says nothing about the run, which may be working fine: only that Kanvas cannot see it.
 */
class MachineUnreachableException extends HarnessTransportException
{
}
