<?php

declare(strict_types=1);

namespace App\Payment;

use App\Entity\Order;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Contrat d'une passerelle de paiement, indépendant du fournisseur (ADR 0010).
 *
 * La confirmation n'en fait pas partie : avec Stripe elle vient exclusivement du webhook signé ;
 * la passerelle factice garde sa propre méthode `confirm()`.
 */
#[AutoconfigureTag('app.payment_gateway')]
interface PaymentGatewayInterface
{
    public function provider(): PaymentProvider;

    /**
     * Démarre une tentative de paiement et renvoie l'URL de redirection. N'applique jamais la transition `pay`.
     *
     * @throws PaymentUnavailableException     paiement impossible maintenant (motif en liste blanche)
     * @throws PaymentOrderNotPendingException commande devenue non payable pendant le démarrage
     */
    public function initiate(Order $order): string;

    /**
     * Demande le remboursement intégral du paiement encaissé et renvoie sa référence et son statut. Seul
     * `succeeded` autorise la transition `refund` ; un statut intermédiaire (`pending`, `requires_action`) est
     * enregistré et réconcilié plus tard.
     *
     * @throws PaymentRefundException refus, panne, ou remboursement `failed` / `canceled` (la commande ne change pas)
     */
    public function refund(Order $order): PaymentRefund;

    /** Rend caduque la tentative en cours, au mieux (aucune exception). */
    public function abandon(Order $order): void;
}
