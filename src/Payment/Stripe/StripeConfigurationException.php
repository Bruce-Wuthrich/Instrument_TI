<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

/** Configuration Stripe invalide (clé, délai de paiement) : erreur de déploiement, jamais attrapée (500 explicite et journalisée). */
final class StripeConfigurationException extends \LogicException
{
}
