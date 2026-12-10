<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\I18n\Locales;
use App\Service\Admin\CatalogueTranslationSynchronizer;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;

/**
 * Rattache les violations de l'entité sur ses traductions à l'onglet de la langue concernée (ADR 0006 § 8).
 *
 * - `translations[<langue>].<champ>` s'affiche sous le champ `translation_<langue>.<champ>` ;
 * - `translations[<langue>]` (erreur propre à une langue, sans champ précis) s'affiche sur le sous-formulaire de
 *   l'onglet, donc dans l'onglet ;
 * - le reste (erreurs réellement globales) retombe en haut du formulaire.
 *
 * Les champs sont les propriétés publiques de l'objet de saisie de l'onglet : aucune liste à tenir à jour.
 */
trait TranslationTabsErrorMappingTrait
{
    /**
     * @param class-string $inputClass objet de saisie de l'onglet de langue (propriétés publiques = champs)
     */
    private function withTranslationErrorMapping(KeyValueStore $formOptions, string $inputClass): KeyValueStore
    {
        $fields = array_map(
            static fn (\ReflectionProperty $property): string => $property->getName(),
            (new \ReflectionClass($inputClass))->getProperties(\ReflectionProperty::IS_PUBLIC),
        );

        $mapping = $formOptions->has('error_mapping') ? (array) $formOptions->get('error_mapping') : [];
        foreach (Locales::TRANSLATED as $locale) {
            $tab = CatalogueTranslationSynchronizer::FIELD_PREFIX.$locale;
            $mapping['translations['.$locale.']'] = $tab;
            foreach ($fields as $field) {
                $mapping['translations['.$locale.'].'.$field] = $tab.'.'.$field;
            }
        }

        $formOptions->set('error_mapping', $mapping);

        return $formOptions;
    }
}
