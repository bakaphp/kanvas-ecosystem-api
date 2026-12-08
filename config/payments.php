<?php

declare(strict_types=1);

use Kanvas\Souk\Payments\Infrastructure\Processors\Azul\AzulFailureClassifier;
use Kanvas\Souk\Payments\Infrastructure\Processors\Portal\PortalFailureClassifier;

return [
    'payment_failure_classifiers' => [
        'portal' => PortalFailureClassifier::class,
        'azul' => AzulFailureClassifier::class,
    ],
];
