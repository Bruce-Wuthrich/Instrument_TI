<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Product;
use App\Enum\OrderStatus;
use App\I18n\Locales;
use App\Payment\PaymentProvider;
use App\Service\Checkout\OrderImageArchiver;
use App\Service\Payment\OrderConfirmationMailer;
use Symfony\Component\Workflow\WorkflowInterface;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

use function Zenstruck\Foundry\lazy;

/**
 * Fabrique de commandes. Invariant de l'ADR 0005 : aucune ligne `orders` n'est persistée au statut
 * `cart`. Par défaut, la commande est donc `pending_payment` ; les états nommés (`paid()`,
 * `shipped()`, `cancelled()`, `refunded()`) sont obtenus en appliquant les transitions du workflow
 * `order_process` (gardes comprises), jamais en forçant le statut.
 *
 * Les lignes sont de vrais snapshots (`OrderItem::snapshotOf`) ; `lines` est une liste de paires
 * [Product, quantité]. Sans `lines`, une ligne par défaut est créée (produit publié, stock 10).
 * Pour `paid()` et au-delà, les produits fournis doivent être publiés et avoir un stock suffisant
 * (garde `pay`) ; `paid()` et `shipped()` déclenchent la transition `pay` : le subscriber `completed.pay` décrémente alors le stock des produits.
 *
 * `createdAt` (optionnel, `\DateTimeImmutable`) antidate la commande, par exemple pour une commande expirée (ADR 0007).
 *
 * `inCart()` (réservé aux tests du workflow) laisse la commande au statut initial `cart`.
 *
 * @extends PersistentObjectFactory<Order>
 */
final class OrderFactory extends PersistentObjectFactory
{
    /** Transitions à appliquer, dans l'ordre, pour atteindre chaque statut depuis `cart`. */
    private const PATHS = [
        'cart' => [],
        'pending_payment' => ['checkout'],
        'paid' => ['checkout', 'pay'],
        'shipped' => ['checkout', 'pay', 'ship'],
        'cancelled' => ['checkout', 'cancel'],
        'refunded' => ['checkout', 'pay', 'refund'],
    ];

    public function __construct(
        private readonly WorkflowInterface $orderProcessStateMachine,
        private readonly OrderImageArchiver $imageArchiver,
        private readonly OrderConfirmationMailer $confirmationMailer,
    ) {
        parent::__construct();
    }

    public static function class(): string
    {
        return Order::class;
    }

    /**
     * @param list<array{0: Product, 1: int}> $lines
     */
    public function withLines(array $lines): static
    {
        return $this->with(['lines' => $lines]);
    }

    /** Statut `cart` : uniquement pour tester le workflow, jamais pour les fixtures de démo. */
    public function inCart(): static
    {
        return $this->with(['status' => OrderStatus::Cart]);
    }

    public function pendingPayment(): static
    {
        return $this->with(['status' => OrderStatus::PendingPayment]);
    }

    public function paid(): static
    {
        return $this->with(['status' => OrderStatus::Paid]);
    }

    public function shipped(): static
    {
        return $this->with(['status' => OrderStatus::Shipped]);
    }

    public function cancelled(): static
    {
        return $this->with(['status' => OrderStatus::Cancelled]);
    }

    public function refunded(): static
    {
        return $this->with(['status' => OrderStatus::Refunded]);
    }

    protected function defaults(): array|callable
    {
        return [
            'customer' => lazy(static fn () => UserFactory::new()),
            'shippingAddress' => PostalAddressFactory::new(),
            'billingAddress' => null,
            'lines' => lazy(static fn () => [[ProductFactory::createOne(['stock' => 10, 'isPublished' => true]), 1]]),
            'status' => OrderStatus::PendingPayment,
            'locale' => Locales::DEFAULT,
            // Date de création forcée (commande ancienne, ex. expirée) ; `Order` n'a pas de setter, posée par réflexion.
            'createdAt' => null,
        ];
    }

    protected function initialize(): static
    {
        return $this->instantiateWith(function (array $a): Order {
            // Adresse de facturation = copie de la livraison si non précisée (ADR 0004).
            if (!\in_array($a['locale'], Locales::SUPPORTED, true)) {
                throw new \InvalidArgumentException(sprintf('Langue de commande « %s » non prise en charge (attendu : %s).', \is_string($a['locale']) ? $a['locale'] : get_debug_type($a['locale']), implode(', ', Locales::SUPPORTED)));
            }
            $order = new Order($a['customer'], $a['shippingAddress'], $a['billingAddress'] ?? $a['shippingAddress'], $a['locale']);
            foreach ($a['lines'] as [$product, $quantity]) {
                OrderItem::snapshotOf($order, $product, $quantity, $this->imageArchiver->archiveMainImage($product));
            }

            /** @var OrderStatus $status */
            $status = $a['status'];
            foreach (self::PATHS[$status->value] as $transition) {
                if ('pay' === $transition) {
                    // Commande de démonstration payée par la passerelle factice (ADR 0010).
                    $order->recordPayment(PaymentProvider::Fake, 'FAKE-'.strtoupper(bin2hex(random_bytes(8))));
                }
                $this->orderProcessStateMachine->apply($order, $transition);
            }
            if (\in_array($status, [OrderStatus::Paid, OrderStatus::Shipped, OrderStatus::Refunded], true)) {
                $order->markPaidAt(new \DateTimeImmutable());
                // `pay` appliqué hors PaymentProcessor : le subscriber a mémorisé un email que personne
                // n'enverra ; on le retire pour qu'il ne parte pas lors d'un paiement ultérieur du test.
                $this->confirmationMailer->reset();
            }

            if ($a['createdAt'] instanceof \DateTimeImmutable) {
                // Après les transitions (qui touchent `updatedAt`) : la date de modification est alignée sur la création.
                $reflection = new \ReflectionClass(Order::class);
                $reflection->getProperty('createdAt')->setValue($order, $a['createdAt']);
                $reflection->getProperty('updatedAt')->setValue($order, $a['createdAt']);
            }

            return $order;
        });
    }
}
