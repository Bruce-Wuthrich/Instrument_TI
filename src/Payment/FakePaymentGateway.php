<?php

declare(strict_types=1);

namespace App\Payment;

use App\Entity\Order;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Passerelle factice (sandbox) : l'issue est choisie par le client sur `FakePaymentController`. */
#[AsTaggedItem(index: 'fake')]
final class FakePaymentGateway implements PaymentGatewayInterface
{
    public const ISSUE_SUCCESS = 'succes';
    public const ISSUE_FAILURE = 'echec';
    public const ISSUE_CANCEL = 'abandon';

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function provider(): PaymentProvider
    {
        return PaymentProvider::Fake;
    }

    public function initiate(Order $order): string
    {
        return $this->urlGenerator->generate('app_fake_payment', ['id' => $order->getId()->toRfc4122()]);
    }

    /** Propre à la passerelle factice (hors interface) : traduit l'issue choisie par le client. */
    public function confirm(Order $order, string $issue): PaymentResult
    {
        return match ($issue) {
            self::ISSUE_SUCCESS => PaymentResult::success($this->generateReference()),
            self::ISSUE_CANCEL => PaymentResult::cancelled(),
            default => PaymentResult::failure(PaymentFailureReason::Declined),
        };
    }

    /** Succès immédiat, sans appel externe. */
    public function refund(Order $order): PaymentRefund
    {
        return new PaymentRefund('FAKE-REFUND-'.strtoupper(bin2hex(random_bytes(8))), RefundStatus::Succeeded);
    }

    public function abandon(Order $order): void
    {
    }

    /** Référence aléatoire côté serveur (jamais fournie par le client). */
    private function generateReference(): string
    {
        return 'FAKE-'.strtoupper(bin2hex(random_bytes(8)));
    }
}
