<?php

declare(strict_types=1);

namespace App\Form\Admin\Model;

use App\Entity\ProductTranslation;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Objet de saisie d'un onglet de langue de la fiche produit (ADR 0006 § 8).
 *
 * Volontairement mutable : le composant Form doit pouvoir l'écrire. Ce n'est pas un DTO de requête.
 * Règle « tout ou rien » : tout vide = langue absente ; nom et description obligatoires dès qu'un champ est rempli.
 */
final class ProductTranslationInput
{
    // Longueur du nom et de la provenance contrôlée une seule fois, par `ProductTranslation` (erreur rattachée au
    // champ par `error_mapping`) : pas de contrainte ici, pour ne pas afficher le message en double.
    public ?string $name = null;

    public ?string $description = null;

    public ?string $provenance = null;

    public static function fromTranslation(?ProductTranslation $translation): self
    {
        $input = new self();
        if (null !== $translation) {
            $input->name = $translation->getName();
            $input->description = $translation->getDescription();
            $input->provenance = $translation->getProvenance();
        }

        return $input;
    }

    public function isEmpty(): bool
    {
        return '' === trim((string) $this->name) && '' === trim((string) $this->description) && '' === trim((string) $this->provenance);
    }

    public function isComplete(): bool
    {
        return '' !== trim((string) $this->name) && '' !== trim((string) $this->description);
    }

    #[Assert\Callback]
    public function validatePartial(ExecutionContextInterface $context): void
    {
        if ($this->isEmpty() || $this->isComplete()) {
            return;
        }

        $context->buildViolation('validation.admin.translation_product_partial')
            ->atPath('' === trim((string) $this->name) ? 'name' : 'description')
            ->addViolation();
    }
}
