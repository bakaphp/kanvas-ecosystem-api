<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Exceptions;

use Kanvas\Exceptions\ValidationException;

/**
 * The agent has no model it may call: no key for its provider, or an LLM config it cannot use. Every
 * turn fails the same way until an admin fixes the setup, so the message names the cause and the fix,
 * and an internal caller is shown it instead of a hiccup it would read as transient.
 */
class AgentModelUnavailableException extends ValidationException
{
}
