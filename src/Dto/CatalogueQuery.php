<?php

declare(strict_types=1);

namespace App\Dto;

use App\Enum\ProductSort;
use Symfony\Component\Validator\Constraints as Assert;

/** Paramètres d'URL du catalogue : `?page=2&sort=price_asc&rare=1`. */
final readonly class CatalogueQuery
{
    public function __construct(
        #[Assert\Positive(message: 'La page doit être un entier positif.')]
        public int $page = 1,
        public ProductSort $sort = ProductSort::Newest,
        public bool $rare = false,
    ) {
    }

    /**
     * Paramètres à conserver dans les liens (page exclue).
     *
     * @return array<string, string>
     */
    public function toParams(): array
    {
        $params = [];
        if (ProductSort::Newest !== $this->sort) {
            $params['sort'] = $this->sort->value;
        }
        if ($this->rare) {
            $params['rare'] = '1';
        }

        return $params;
    }
}
