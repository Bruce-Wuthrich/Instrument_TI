<?php

declare(strict_types=1);

namespace App\Dto\Checkout;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** Données du formulaire de passage en caisse. */
final class CheckoutData
{
    #[Assert\Valid]
    public AddressData $shipping;

    public bool $billingSameAsShipping = true;

    /** Validée uniquement si la facturation diffère de la livraison (voir `validateBilling`). */
    public AddressData $billing;

    /** Empreinte du panier affiché ; la commande est refusée si le panier a changé depuis. */
    #[Assert\NotBlank(message: 'Le récapitulatif a expiré : rechargez la page.')]
    public string $cartFingerprint = '';

    public function __construct()
    {
        $this->shipping = new AddressData();
        $this->billing = new AddressData();
    }

    #[Assert\Callback]
    public function validateBilling(ExecutionContextInterface $context): void
    {
        if ($this->billingSameAsShipping) {
            return;
        }
        $context->getValidator()->inContext($context)->atPath('billing')->validate($this->billing);
    }

    /** Adresse de facturation effective. */
    public function effectiveBilling(): AddressData
    {
        return $this->billingSameAsShipping ? $this->shipping : $this->billing;
    }
}
