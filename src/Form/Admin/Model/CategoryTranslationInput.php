<?php

declare(strict_types=1);

namespace App\Form\Admin\Model;

use App\Entity\CategoryTranslation;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Objet de saisie d'un onglet de langue de la fiche catégorie (ADR 0006 § 8).
 *
 * Volontairement mutable : le composant Form doit pouvoir l'écrire. Ce n'est pas un DTO de requête.
 * Règle « tout ou rien » : tout vide = langue absente ; le nom est obligatoire dès qu'un champ est rempli
 * (le slug, s'il est vide, est généré à partir du nom).
 */
final class CategoryTranslationInput
{
    // Longueur et format du nom et du slug sont contrôlés une seule fois, par `CategoryTranslation` (erreur rattachée
    // au champ par `error_mapping`) : pas de contrainte ici, pour ne pas afficher le message en double.
    public ?string $name = null;

    public ?string $slug = null;

    public ?string $description = null;

    public static function fromTranslation(?CategoryTranslation $translation): self
    {
        $input = new self();
        if (null !== $translation) {
            $input->name = $translation->getName();
            $input->slug = $translation->getSlug();
            $input->description = $translation->getDescription();
        }

        return $input;
    }

    public function isEmpty(): bool
    {
        return '' === trim((string) $this->name) && '' === trim((string) $this->slug) && '' === trim((string) $this->description);
    }

    public function isComplete(): bool
    {
        return '' !== trim((string) $this->name);
    }

    /** Slug vide : généré depuis le nom traduit (ADR 0006 § 6), avec les règles de la langue. */
    public function generateSlugIfMissing(string $locale): void
    {
        if ('' === trim((string) $this->slug) && $this->isComplete()) {
            $this->slug = (new AsciiSlugger($locale))->slug(trim((string) $this->name))->lower()->toString();
        }
    }

    #[Assert\Callback]
    public function validatePartial(ExecutionContextInterface $context): void
    {
        if ($this->isEmpty() || $this->isComplete()) {
            return;
        }

        $context->buildViolation('validation.admin.translation_category_partial')
            ->atPath('name')
            ->addViolation();
    }
}
