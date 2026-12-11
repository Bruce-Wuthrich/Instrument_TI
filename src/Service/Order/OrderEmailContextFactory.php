<?php

declare(strict_types=1);

namespace App\Service\Order;

use App\Entity\Order;
use App\Service\PriceFormatter;

/** Éléments communs aux emails de commande : lignes archivées et total, formatés dans la langue de la commande. */
final class OrderEmailContextFactory
{
    public function __construct(private readonly PriceFormatter $priceFormatter)
    {
    }

    /**
     * Contexte scalaire uniquement (pas d'entité) : sûr même si l'email transite par Messenger.
     *
     * @return array{lines: list<array{name: string, quantity: int, unitPrice: string, lineTotal: string}>, total: string}
     */
    public function linesAndTotal(Order $order): array
    {
        $locale = $order->getLocale();
        $lines = [];
        foreach ($order->getItems() as $item) {
            $lines[] = [
                'name' => $item->getProductName(),
                'quantity' => $item->getQuantity(),
                'unitPrice' => $this->priceFormatter->format($item->getUnitPriceInCents(), $locale),
                'lineTotal' => $this->priceFormatter->format($item->getLineTotalInCents(), $locale),
            ];
        }

        return [
            'lines' => $lines,
            'total' => $this->priceFormatter->format($order->getTotalInCents(), $locale),
        ];
    }
}
