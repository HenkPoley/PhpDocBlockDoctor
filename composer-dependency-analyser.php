<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;

return (new Configuration())
    ->addPathToScan(__DIR__ . '/bin/doc-block-doctor', false)
    // These refer to classes that do not exist on purpose
    ->addPathToExclude(__DIR__ . '/tests/fixtures')
    ->addPathToExclude(__DIR__ . '/tests/unit_fixtures');
