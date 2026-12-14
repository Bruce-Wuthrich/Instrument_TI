<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Outils des tests Stripe, sans aucun appel réseau : signature locale d'un événement de webhook et bascule
 * de la passerelle de paiement par variables d'environnement (à appeler AVANT `createClient()`).
 */
trait StripeWebhookTrait
{
    private const string WEBHOOK_SECRET = 'whsec_cle_de_test_locale_sans_valeur';

    /** Identifiant d'instance des tests (`APP_STRIPE_INSTANCE` de `.env.test`). */
    private const string INSTANCE = 'instance-de-test';

    /** @var array<string, array{server: ?string, env: ?string}> valeurs d'origine des variables modifiées */
    private array $variablesOrigine = [];

    /** Pose une variable d'environnement pour le prochain noyau (à restaurer par `restaurerVariables()` dans tearDown). */
    private function definirVariable(string $nom, string $valeur): void
    {
        $this->variablesOrigine[$nom] ??= [
            'server' => isset($_SERVER[$nom]) ? (string) $_SERVER[$nom] : null,
            'env' => isset($_ENV[$nom]) ? (string) $_ENV[$nom] : null,
        ];
        $_SERVER[$nom] = $_ENV[$nom] = $valeur;
    }

    private function activerPasserelleStripe(): void
    {
        $this->definirVariable('APP_PAYMENT_GATEWAY', 'stripe');
    }

    private function restaurerVariables(): void
    {
        foreach ($this->variablesOrigine as $nom => $valeurs) {
            if (null === $valeurs['server']) {
                unset($_SERVER[$nom]);
            } else {
                $_SERVER[$nom] = $valeurs['server'];
            }
            if (null === $valeurs['env']) {
                unset($_ENV[$nom]);
            } else {
                $_ENV[$nom] = $valeurs['env'];
            }
        }
        $this->variablesOrigine = [];
    }

    /**
     * Événement `checkout.session.completed` conforme à ce que Stripe envoie (seuls les champs utiles).
     *
     * @param array<string, mixed> $session   surcharges de l'objet session (clés Stripe : `amount_total`, `currency`, `metadata`…)
     * @param array<string, mixed> $evenement surcharges de l'enveloppe (`livemode`, `type`, `created`…)
     *
     * @return array<string, mixed>
     */
    private function evenementPaiement(string $eventId, string $orderId, int $amount, string $paymentIntent = 'pi_test_1', array $session = [], array $evenement = []): array
    {
        return array_replace([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'livemode' => false,
            'created' => time(),
            'data' => ['object' => array_replace([
                'id' => 'cs_test_'.substr(hash('sha256', $eventId), 0, 10),
                'object' => 'checkout.session',
                'mode' => 'payment',
                'payment_status' => 'paid',
                'amount_total' => $amount,
                'currency' => 'eur',
                'client_reference_id' => $orderId,
                'metadata' => ['order_id' => $orderId, 'app_instance' => self::INSTANCE],
                'payment_intent' => $paymentIntent,
                'customer_details' => ['email' => 'donnee.personnelle@example.test'],
            ], $session)],
        ], $evenement);
    }

    /** Signe localement le corps (`t=…,v1=HMAC-SHA256`) et l'envoie en POST sur `/webhook/stripe`. */
    private function envoyerWebhook(KernelBrowser $client, array|string $evenement, string $secret = self::WEBHOOK_SECRET, string $uri = '/webhook/stripe'): void
    {
        $payload = \is_string($evenement) ? $evenement : (string) json_encode($evenement, \JSON_THROW_ON_ERROR);
        $t = time();
        $client->request('POST', $uri, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, $secret),
        ], $payload);
    }
}
