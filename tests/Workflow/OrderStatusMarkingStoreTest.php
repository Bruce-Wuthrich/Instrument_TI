<?php

declare(strict_types=1);

namespace App\Tests\Workflow;

use App\Entity\Embeddable\PostalAddress;
use App\Entity\Order;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Payment\PaymentProvider;
use App\Workflow\OrderStatusMarkingStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Workflow\Marking;

final class OrderStatusMarkingStoreTest extends TestCase
{
    private function commande(): Order
    {
        $adresse = new PostalAddress('Ada', 'Lovelace', '1 rue du Violon', '75001', 'Paris', 'FR');

        return new Order(new User('ada@test.fr', 'Ada', 'Lovelace'), $adresse, $adresse);
    }

    public function testLectureDuStatutSousFormeDeMarquage(): void
    {
        $marking = (new OrderStatusMarkingStore())->getMarking($this->commande());

        self::assertSame(['cart' => 1], $marking->getPlaces(), 'Le marquage initial doit être la place « cart ».');
    }

    public function testEcritureDuStatutEnEnum(): void
    {
        $store = new OrderStatusMarkingStore();
        $order = $this->commande();

        $store->setMarking($order, new Marking(['paid' => 1]));

        self::assertSame(OrderStatus::Paid, $order->getStatus(), 'Le statut doit être écrit comme une enum OrderStatus.');
    }

    public function testRefusDunSujetQuiNEstPasUneCommande(): void
    {
        $store = new OrderStatusMarkingStore();

        $this->expectException(\InvalidArgumentException::class);
        $store->getMarking(new \stdClass());
    }

    public function testRefusEcritureSurUnSujetQuiNEstPasUneCommande(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new OrderStatusMarkingStore())->setMarking(new \stdClass(), new Marking(['paid' => 1]));
    }

    public function testRefusDunMarquageAPlusieursPlaces(): void
    {
        $this->expectException(\LogicException::class);
        (new OrderStatusMarkingStore())->setMarking($this->commande(), new Marking(['paid' => 1, 'shipped' => 1]));
    }

    public function testRefusDunMarquageSansPlace(): void
    {
        $this->expectException(\LogicException::class);
        (new OrderStatusMarkingStore())->setMarking($this->commande(), new Marking([]));
    }

    public function testRefusDUnStatutInconnu(): void
    {
        $this->expectException(\ValueError::class);
        (new OrderStatusMarkingStore())->setMarking($this->commande(), new Marking(['inconnu' => 1]));
    }

    public function testAucuneMethodePubliqueDeCommandeNeModifieLeStatut(): void
    {
        $methodes = (new \ReflectionClass(Order::class))->getMethods(\ReflectionMethod::IS_PUBLIC);
        foreach ($methodes as $methode) {
            // Un setter de statut accepterait un OrderStatus ou une chaîne nommée « status ». Exemptions : les lectures
            // seules `getStatus()` et `getRefundStatus()` (statut du remboursement chez la passerelle, pas de la commande).
            self::assertDoesNotMatchRegularExpression('/status/i', \in_array($methode->getName(), ['getStatus', 'getRefundStatus'], true) ? '' : $methode->getName(), sprintf('La méthode publique « %s » ne doit pas toucher au statut.', $methode->getName()));
            foreach ($methode->getParameters() as $parametre) {
                $type = (string) $parametre->getType();
                self::assertStringNotContainsString('OrderStatus', $type, sprintf('« %s » ne doit pas accepter un OrderStatus.', $methode->getName()));
            }
        }
        self::assertFalse((new \ReflectionProperty(Order::class, 'status'))->isPublic(), 'La propriété status doit être privée.');
    }

    public function testAucuneTransitionHorsWorkflowParLesMethodesPubliques(): void
    {
        // Effet comportemental : appeler chaque méthode publique sans argument de type enum ne change pas le statut.
        $order = $this->commande();
        $order->touch();
        $order->markPaidAt(new \DateTimeImmutable());
        $order->recordPayment(PaymentProvider::Fake, 'ref');
        $order->recordRefund('re_test');
        $order->attachStripeCheckoutSession('cs_test');

        self::assertSame(OrderStatus::Cart, $order->getStatus(), 'touch, markPaidAt, recordPayment, recordRefund et attachStripeCheckoutSession ne doivent pas changer le statut.');
    }
}
