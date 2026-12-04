<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\Product;

/** Une page de résultats du catalogue. */
final readonly class ProductPage
{
    /**
     * @param list<Product> $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $page,
        public int $perPage,
    ) {
    }

    public function pageCount(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }
}
