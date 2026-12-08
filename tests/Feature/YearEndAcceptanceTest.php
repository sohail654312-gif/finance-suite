<?php

declare(strict_types=1);

use Tests\Support\YearEndAcceptance;

it('reconciles one synthetic PKR book from opening through year-end close and next-year reporting', function (): void {
    YearEndAcceptance::run($this);
});
