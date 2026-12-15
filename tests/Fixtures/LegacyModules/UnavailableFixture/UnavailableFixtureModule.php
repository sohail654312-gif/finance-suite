<?php

declare(strict_types=1);

namespace Tests\Fixtures\LegacyModules\UnavailableFixture;

use RuntimeException;

final class UnavailableFixtureModule
{
    public function __construct()
    {
        throw new RuntimeException('Synthetic dependency unavailable');
    }
}
