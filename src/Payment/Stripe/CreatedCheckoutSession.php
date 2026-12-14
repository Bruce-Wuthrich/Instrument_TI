<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

final readonly class CreatedCheckoutSession
{
    public function __construct(
        public string $id,
        public string $url,
    ) {
    }
}
