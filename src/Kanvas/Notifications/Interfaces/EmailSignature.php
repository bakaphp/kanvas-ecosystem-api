<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Interfaces;

/**
 * What closes an email, whichever way it was built. `toHtml()` carries UserEmailSignature::MARKER on
 * its outer element, which is how a body is checked for a signature already placed.
 */
interface EmailSignature
{
    public const string DEFAULT_SIGNOFF = 'Best Regards,';

    public function toHtml(): string;

    /**
     * The sign-off line included, for the text/plain part.
     */
    public function toText(): string;
}
