<?php

declare(strict_types=1);

namespace App\Payment;

use App\Entity\Order;

/**
 * Contrat d'une passerelle de paiement, indépendant du fournisseur.
 *
 * Implémentation par défaut : `FakePaymentGateway` (sandbox). Une implémentation Stripe Test Mode
 * créerait une session de paiement dans `initiate()` et traduirait, dans `confirm()`, l'événement
 * reçu par le composant Webhook en `PaymentResult` ; les contrôleurs et `PaymentProcessor` n'ont
 * alors pas à changer.
 */
interface PaymentGatewayInterface
{
    /** URL vers laquelle rediriger le client pour payer la commande (page interne ou page hébergée du fournisseur). */
    public function initiate(Order $order): string;

    /**
     * Traduit le retour de la passerelle en résultat typé.
     *
     * @param string $issue issue transmise au retour (pour la passerelle factice : succes, echec ou abandon)
     */
    public function confirm(Order $order, string $issue): PaymentResult;
}
