<?php

declare(strict_types=1);

namespace Tests\Fixtures\LegacyModules\VerifiedFixture;

use Closure;

final class VerifiedFixtureModule
{
    private readonly Closure $privateService;

    public function __construct()
    {
        $this->privateService = static fn (): string => 'local-only';
    }

    public function getName(): string
    {
        return 'VerifiedFixture';
    }

    public function getVersion(): string
    {
        return '2.8.0';
    }

    public function getDescription(): string
    {
        return 'Synthetic installed module';
    }
}
