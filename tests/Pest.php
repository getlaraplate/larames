<?php

declare(strict_types=1);

use Laraplate\MES\Tests\TestCase;

pest()->extend(TestCase::class)
    ->in(__DIR__ . '/Integration', __DIR__ . '/Feature');
