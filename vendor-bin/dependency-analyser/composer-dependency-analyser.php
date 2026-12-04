<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;

// Lives next to the isolated analyser install in vendor-bin/dependency-analyser/; source paths reach the project root via ../../.
return (new Configuration())
    ->disableComposerAutoloadPathScan()
    ->setFileExtensions(['php'])
    ->addPathToScan(__DIR__ . '/../../src', isDev: false)
    ->addPathToScan(__DIR__ . '/../../tests', isDev: true);
