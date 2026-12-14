<?php

declare(strict_types=1);

namespace App\Webhook;

use App\Payment\Stripe\InvalidStripeSignatureException;
use App\Payment\Stripe\StripeApi;
use App\Payment\Stripe\StripePhpApi;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\HeaderRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\IsJsonRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Lecteur du webhook Stripe (ADR 0010 §7) : POST JSON signé, 256 Kio au plus.
 *
 * La signature (tolérance de 300 s) est vérifiée par `StripeApi` (SDK, sans réseau). La charge utile du
 * `RemoteEvent` est réduite aux champs utiles : jamais d'email, d'adresse ni de JSON brut, car elle est
 * sérialisée dans `messenger_messages`. Un type non traité donne un événement à charge utile vide (réponse 2xx,
 * pour que Stripe ne réessaie pas). Aucun journal ne contient le corps, l'en-tête de signature ni le secret.
 */
final class StripeRequestParser extends AbstractRequestParser
{
    public const MAX_BODY_BYTES = 262144;

    /** Message neutre commun au « non configuré » et à la « signature invalide » (la distinction n'est que dans le journal). */
    private const string REJECTED_MESSAGE = 'Webhook rejeté.';

    public const EVENT_CHECKOUT_COMPLETED = 'checkout.session.completed';

    public function __construct(
        private readonly StripeApi $stripe,
        private readonly LoggerInterface $logger,
    ) {
    }

    protected function getRequestMatcher(): RequestMatcherInterface
    {
        return new ChainRequestMatcher([
            new MethodRequestMatcher('POST'),
            new HeaderRequestMatcher('Stripe-Signature'),
            new IsJsonRequestMatcher(),
        ]);
    }

    protected function validate(Request $request): void
    {
        // Avant toute analyse du corps (json_validate comprise) : un corps énorme n'est jamais parcouru.
        if (\strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            throw new RejectWebhookException(413, 'Corps de requête trop volumineux.');
        }

        parent::validate($request);
    }

    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): RemoteEvent
    {
        if ('' === $secret || !str_starts_with($secret, 'whsec_') || str_contains($secret, 'FAUX')) {
            // Réponse identique à celle d'une signature invalide : rien ne révèle l'état de la configuration.
            $this->logger->warning('STRIPE_WEBHOOK_SECRET non configuré : webhook Stripe rejeté.');

            throw new RejectWebhookException(406, self::REJECTED_MESSAGE);
        }

        try {
            $event = $this->stripe->verifyWebhookEvent($request->getContent(), (string) $request->headers->get('Stripe-Signature', ''), $secret);
        } catch (InvalidStripeSignatureException) {
            // Ni corps ni en-tête dans le journal.
            $this->logger->warning('Webhook Stripe rejeté : signature invalide.');

            throw new RejectWebhookException(406, self::REJECTED_MESSAGE);
        }

        if (self::EVENT_CHECKOUT_COMPLETED !== $event->type) {
            return new RemoteEvent($event->type, $event->id, []);
        }

        $object = $event->object;
        $metadata = \is_array($object['metadata'] ?? null) ? $object['metadata'] : [];
        $paymentIntent = $object['payment_intent'] ?? null;
        if (\is_array($paymentIntent)) {
            $paymentIntent = $paymentIntent['id'] ?? null;
        }

        return new RemoteEvent($event->type, $event->id, [
            'livemode' => $event->livemode,
            'created' => $event->created,
            'session_id' => self::string($object['id'] ?? null),
            'mode' => self::string($object['mode'] ?? null),
            'payment_status' => self::string($object['payment_status'] ?? null),
            'amount_total' => \is_int($object['amount_total'] ?? null) ? $object['amount_total'] : null,
            'currency' => self::string($object['currency'] ?? null),
            'client_reference_id' => self::string($object['client_reference_id'] ?? null),
            'metadata_order_id' => self::string($metadata['order_id'] ?? null),
            'metadata_instance' => self::string($metadata[StripePhpApi::INSTANCE_METADATA_KEY] ?? null),
            'payment_intent' => self::string($paymentIntent),
        ]);
    }

    private static function string(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? substr($value, 0, 255) : null;
    }
}
