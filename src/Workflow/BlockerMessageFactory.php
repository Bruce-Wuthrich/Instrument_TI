<?php

declare(strict_types=1);

namespace App\Workflow;

use App\I18n\TranslatablePrice;
use App\Service\PriceFormatter;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Workflow\TransitionBlocker;

/**
 * Transforme un blocage du workflow en message traduisible à l'affichage. Les paramètres monétaires
 * (en centimes, `int`) sont formatés par `PriceFormatter` dans la langue d'affichage, jamais par ICU.
 */
final class BlockerMessageFactory
{
    /** Paramètres de blocage exprimés en centimes. */
    private const array PRICE_PARAMETERS = ['max'];

    public function __construct(private readonly PriceFormatter $priceFormatter)
    {
    }

    public function create(TransitionBlocker $blocker): TranslatableMessage
    {
        $parameters = $blocker->getParameters();
        foreach (self::PRICE_PARAMETERS as $name) {
            if (isset($parameters[$name]) && \is_int($parameters[$name])) {
                $parameters[$name] = new TranslatablePrice($parameters[$name], $this->priceFormatter);
            }
        }

        return new TranslatableMessage($blocker->getMessage(), $parameters);
    }
}
