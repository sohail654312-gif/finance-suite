<?php

declare(strict_types=1);

return [
    'demo' => (bool) env('FINANCE_SUITE_DEMO', false),
    'require_supplier_payment_review' => (bool) env('FINANCE_SUITE_REQUIRE_SUPPLIER_PAYMENT_REVIEW', false),
];
