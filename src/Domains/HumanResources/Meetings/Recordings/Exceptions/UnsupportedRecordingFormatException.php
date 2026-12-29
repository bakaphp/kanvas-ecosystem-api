<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Exceptions;

use Kanvas\Exceptions\ValidationException;

/**
 * The bytes are not a recording this server opens. Trying again changes nothing, so a job that meets
 * it fails at once instead of retrying.
 */
class UnsupportedRecordingFormatException extends ValidationException
{
    public const string ERROR_CODE = 'unsupported_recording_format';
}
