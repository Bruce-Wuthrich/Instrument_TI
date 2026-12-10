<?php

declare(strict_types=1);

namespace App\Service\Checkout;

use App\Dto\Checkout\AddressData;
use App\Dto\Checkout\CheckoutData;
use App\Entity\Embeddable\PostalAddress;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\User;
use App\I18n\Locales;
use App\Service\CartService;
use App\Workflow\BlockerMessageFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Transforme le panier de session en commande `pending_payment` (ADR 0005).
 *
 * Tout se fait dans une transaction : construction, snapshot des lignes, validation, transition
 * `checkout` du workflow, persistance. Le panier n'est vidé qu'après le commit.
 */
class OrderPlacer
{
    public function __construct(
        private readonly CartService $cart,
        private readonly CheckoutSession $checkoutSession,
        private readonly OrderImageArchiver $imageArchiver,
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly WorkflowInterface $orderProcessStateMachine,
        private readonly BlockerMessageFactory $blockerMessages,
    ) {
    }

    /**
     * `$locale` : langue de la commande (langue de la requête) ; `InvalidArgumentException` si elle n'est pas prise en charge.
     *
     * @throws EmptyCartException    panier vide
     * @throws CartChangedException  panier modifié ou corrigé depuis l'affichage du récapitulatif
     * @throws OrderBlockedException garde du workflow `checkout` non satisfaite (ex. total trop élevé) ; panier conservé
     */
    public function place(User $customer, CheckoutData $data, string $locale = Locales::DEFAULT): Order
    {
        $lines = $this->cart->getItems();
        $notices = $this->cart->consumeNotices();

        if ([] === $lines) {
            throw new EmptyCartException();
        }

        $fingerprint = $this->cart->fingerprint();
        if ([] !== $notices || !hash_equals($fingerprint, $data->cartFingerprint)) {
            throw new CartChangedException($notices);
        }

        // Copies d'images créées pendant la transaction : supprimées si elle échoue (pas d'orphelin).
        $copies = [];

        try {
            $order = $this->entityManager->wrapInTransaction(function () use ($customer, $data, $lines, $locale, &$copies): Order {
                $order = new Order(
                    $customer,
                    $this->toPostalAddress($data->shipping),
                    $this->toPostalAddress($data->effectiveBilling()),
                    $locale,
                );
                foreach ($lines as $line) {
                    $copy = $this->imageArchiver->archiveMainImage($line->product);
                    if (null !== $copy) {
                        $copies[] = $copy;
                    }
                    OrderItem::snapshotOf($order, $line->product, $line->quantity, $copy);
                }

                $violations = $this->validator->validate($order);
                if (\count($violations) > 0) {
                    throw new ValidationFailedException($order, $violations);
                }

                if (!$this->orderProcessStateMachine->can($order, 'checkout')) {
                    $blockers = $this->orderProcessStateMachine->buildTransitionBlockerList($order, 'checkout');
                    throw new OrderBlockedException(array_map($this->blockerMessages->create(...), iterator_to_array($blockers, false)));
                }
                $this->orderProcessStateMachine->apply($order, 'checkout');
                $this->entityManager->persist($order);

                return $order;
            });
        } catch (\Throwable $e) {
            foreach ($copies as $copy) {
                $this->imageArchiver->discard($copy);
            }

            throw $e;
        }

        // Après le commit seulement : un échec de transaction laisse le panier intact.
        $this->cart->clear();
        $this->checkoutSession->remember($fingerprint, $order->getId()->toRfc4122());

        return $order;
    }

    private function toPostalAddress(AddressData $a): PostalAddress
    {
        return new PostalAddress(
            firstName: trim($a->firstName),
            lastName: trim($a->lastName),
            street: trim($a->street),
            postalCode: trim($a->postalCode),
            city: trim($a->city),
            countryCode: strtoupper((string) $a->countryCode),
            company: $this->nullIfBlank($a->company),
            streetComplement: $this->nullIfBlank($a->streetComplement),
            phone: $this->nullIfBlank($a->phone),
        );
    }

    private function nullIfBlank(?string $value): ?string
    {
        $value = null === $value ? '' : trim($value);

        return '' === $value ? null : $value;
    }
}
