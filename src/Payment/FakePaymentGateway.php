<?php

declare(strict_types=1);

namespace App\Payment;

use App\Entity\Order;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Passerelle factice (sandbox) : l'issue est choisie par le client sur `FakePaymentController`. */
#[AsAlias(PaymentGatewayInterface::class)]
final class FakePaymentGateway implements PaymentGatewayInterface
{
    public const ISSUE_SUCCESS = 'succes';
    public const ISSUE_FAILURE = 'echec';
    public const ISSUE_CANCEL = 'abandon';

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function initiate(Order $order): string
    {
        return $this->urlGenerator->generate('app_fake_payment', ['id' => $order->getId()->toRfc4122()]);
    }

    public function confirm(Order $order, string $issue): PaymentResult
    {
        return match ($issue) {
            self::ISSUE_SUCCESS => PaymentResult::success($this->generateReference()),
            self::ISSUE_CANCEL => PaymentResult::cancelled(),
            default => PaymentResult::failure('Paiement refusé : fonds insuffisants.'),
        };
    }

    /** Référence aléatoire côté serveur (jamais fournie par le client). */
    private function generateReference(): string
    {
        return 'FAKE-'.strtoupper(bin2hex(random_bytes(8)));
    }
}
