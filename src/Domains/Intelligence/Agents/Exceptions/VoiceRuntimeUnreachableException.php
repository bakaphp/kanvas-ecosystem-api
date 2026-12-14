<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Exceptions;

use Kanvas\Exceptions\ValidationException;

/**
 * The voice runtime didn't answer (network error or timeout). Unlike a refusal, the call may be live:
 * the runtime dials before it replies, so whoever asked must not assume nothing went out.
 */
class VoiceRuntimeUnreachableException extends ValidationException
{
}
