<?php

use Kanvas\CodeStyle\VerticalSignatureFixer;

/*
 * The shared config plus the vertical-signature rule (scripts/code-style/VerticalSignatureFixer.php).
 *
 * A separate file because CI checks the whole tree against .php-cs-fixer.php, and about 500
 * signatures written before the rule would fail it. Run this one on the files you touch:
 *
 *     php-cs-fixer fix --config=.php-cs-fixer.signatures.php path/to/File.php
 *
 * Once the tree has been reformatted in one pass, move the rule into .php-cs-fixer.php and delete this file.
 */
require_once __DIR__ . '/scripts/code-style/VerticalSignatureFixer.php';

$config = require __DIR__ . '/.php-cs-fixer.php';

return $config
    ->registerCustomFixers([new VerticalSignatureFixer()])
    ->setRules([...$config->getRules(), 'Kanvas/vertical_signature' => true]);
