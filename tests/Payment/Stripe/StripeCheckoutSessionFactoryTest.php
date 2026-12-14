<?php

declare(strict_types=1);

namespace App\Tests\Payment\Stripe;

use App\Entity\Embeddable\PostalAddress;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\User;
use App\Payment\PaymentFailureReason;
use App\Payment\PaymentUnavailableException;
use App\Payment\Stripe\StripeCheckoutSessionFactory;
use App\Payment\Stripe\StripeInstance;
use App\Routing\PublicUrlGenerator;
use App\Service\Order\OrderPaymentDeadline;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/** Paramètres de la session Checkout (ADR 0010, D9, D12, D13), sans réseau ni base, horloge figée. */
final class StripeCheckoutSessionFactoryTest extends TestCase
{
    private function commande(int $unitPrice = 1999, int $quantity = 2, string $locale = 'nl'): Order
    {
        $adresse = new PostalAddress('Anne', 'Dupont', '1 rue de la Paix', '75002', 'Paris', 'FR');
        $order = new Order(new User('anne@example.test', 'Anne', 'Dupont'), $adresse, $adresse, $locale);
        $order->addItem(new OrderItem($order, null, 'Archet de violon', null, $unitPrice, $quantity));
        $order->addItem(new OrderItem($order, null, 'Colophane', null, 850, 1));

        return $order;
    }

    private function fabrique(Order $order, int $secondesApresCreation, string $ttl = 'PT24H'): StripeCheckoutSessionFactory
    {
        $clock = new MockClock($order->getCreatedAt()->modify(sprintf('+%d seconds', $secondesApresCreation)));
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext());
        $router->method('generate')->willReturnCallback(
            static fn (string $route, array $parameters): string => 'https://boutique.test/'.$parameters['_locale'].'/'.$route.'?payment='.$parameters['payment'],
        );

        return new StripeCheckoutSessionFactory($clock, new OrderPaymentDeadline($clock, $ttl), new PublicUrlGenerator($router, 'https://boutique.test'), new StripeInstance('instance-test', 'https://boutique.test'));
    }

    public function testLignesDetailleesEtSommeEgaleAuTotal(): void
    {
        $order = $this->commande();
        $request = $this->fabrique($order, 0)->create($order, 'nl');

        self::assertCount(2, $request->lines);
        self::assertSame('Archet de violon', $request->lines[0]->name);
        self::assertSame(1999, $request->lines[0]->unitAmountInCents);
        self::assertSame(2, $request->lines[0]->quantity);
        self::assertSame($order->getTotalInCents(), $request->totalInCents());
        self::assertSame(1999 * 2 + 850, $request->totalInCents());
    }

    public function testIdentifiantsEmailLangueEtDevise(): void
    {
        $order = $this->commande();
        $request = $this->fabrique($order, 0)->create($order, 'es');

        self::assertSame($order->getId()->toRfc4122(), $request->orderId);
        self::assertSame('anne@example.test', $request->customerEmail);
        self::assertSame('nl', $request->locale, 'La langue de Checkout est celle de la commande.');
        self::assertSame('eur', $request->currency);
        self::assertSame('https://boutique.test/es/app_order_show?payment=return', $request->successUrl, 'Langue de la requête, paramètre non traduit.');
        self::assertSame('https://boutique.test/es/app_order_show?payment=cancelled', $request->cancelUrl);
    }

    public function testExpirationEgaleEcheanceMoinsQuinzeMinutes(): void
    {
        $order = $this->commande();
        $fabrique = $this->fabrique($order, 0, 'PT2H');

        $request = $fabrique->create($order, 'fr');

        self::assertSame($order->getCreatedAt()->getTimestamp() + 7200 - 900, $request->expiresAt);
    }

    public function testExpirationPlafonneAVingtQuatreHeures(): void
    {
        $order = $this->commande();
        $maintenant = $order->getCreatedAt()->getTimestamp();

        $request = $this->fabrique($order, 0, 'P3D')->create($order, 'fr');

        self::assertSame($maintenant + 86400, $request->expiresAt);
    }

    public function testRefusSousTrenteEtUneMinutes(): void
    {
        $order = $this->commande();
        // TTL 1 h, 30 minutes écoulées : échéance − 15 min = maintenant + 15 min < 31 min.
        $fabrique = $this->fabrique($order, 1800, 'PT1H');

        try {
            $fabrique->create($order, 'fr');
            self::fail('Une exception était attendue.');
        } catch (PaymentUnavailableException $e) {
            self::assertSame(PaymentFailureReason::TooLate, $e->reason);
        }
    }

    public function testAcceptePileALaLimiteDeTrenteEtUneMinutes(): void
    {
        $order = $this->commande();
        // TTL 2 h, expiration = maintenant + 105 min − 0 : largement au-dessus ; puis limite exacte avec PT1H et 14 min écoulées.
        $request = $this->fabrique($order, 840, 'PT1H')->create($order, 'fr');

        self::assertSame($order->getCreatedAt()->getTimestamp() + 3600 - 900, $request->expiresAt);
    }

    public function testPlafondDePaiementStripe(): void
    {
        $order = $this->commande(unitPrice: StripeCheckoutSessionFactory::MAX_AMOUNT_IN_CENTS, quantity: 1);

        try {
            $this->fabrique($order, 0)->create($order, 'fr');
            self::fail('Une exception était attendue.');
        } catch (PaymentUnavailableException $e) {
            self::assertSame(PaymentFailureReason::AmountTooHigh, $e->reason);
        }
    }

    public function testRefusSiSommeDesLignesDifferenteDuTotal(): void
    {
        $order = $this->commande();
        $total = new \ReflectionProperty(Order::class, 'totalInCents');
        $total->setValue($order, $order->getTotalInCents() + 1);

        $this->expectException(\LogicException::class);

        $this->fabrique($order, 0)->create($order, 'fr');
    }
}
