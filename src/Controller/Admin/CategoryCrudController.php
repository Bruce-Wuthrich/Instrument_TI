<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Category;
use App\Form\Admin\CategoryTranslationFormType;
use App\Form\Admin\Model\CategoryTranslationInput;
use App\I18n\Locales;
use App\Service\Admin\AdminAuditLogger;
use App\Service\Admin\CatalogueTranslationSynchronizer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\SlugField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * CRUD des catégories (arbre à 2 niveaux, ADR 0001).
 *
 * Parent : seules les racines sont proposées (profondeur 2 maximum) et la catégorie éditée est exclue ;
 * le validateur `CategoryDepth` de l'entité garde les mêmes règles côté serveur.
 *
 * @extends AbstractCrudController<Category>
 */
#[IsGranted('ROLE_ADMIN')]
class CategoryCrudController extends AbstractCrudController
{
    use TranslationTabsErrorMappingTrait;

    public function __construct(
        private readonly AdminAuditLogger $auditLogger,
        private readonly CatalogueTranslationSynchronizer $translationSynchronizer,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return Category::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Catégorie')
            ->setEntityLabelInPlural('Catégories')
            ->setDefaultSort(['position' => 'ASC'])
            ->setSearchFields(['name', 'slug']);
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->disable(Action::BATCH_DELETE)
            // Suppression proposée seulement pour une catégorie vide (le refus reste contrôlé côté serveur).
            ->update(Crud::PAGE_INDEX, Action::DELETE, static fn (Action $a): Action => $a->displayIf(static fn (Category $c): bool => self::isEmpty($c)))
            ->update(Crud::PAGE_DETAIL, Action::DELETE, static fn (Action $a): Action => $a->displayIf(static fn (Category $c): bool => self::isEmpty($c)));
    }

    public function configureFields(string $pageName): iterable
    {
        $category = $this->getContext()?->getEntity()->getInstance();
        $currentId = $category?->getId();
        $withTabs = \in_array($pageName, [Crud::PAGE_NEW, Crud::PAGE_EDIT], true);
        if ($withTabs) {
            yield FormField::addTab('Français (référence)');
        }

        yield TextField::new('name', 'Nom');
        yield SlugField::new('slug', 'Slug (URL)')
            ->setTargetFieldName('name')
            ->setHelp('Minuscules, chiffres et tirets ; généré à partir du nom.');
        yield AssociationField::new('parent', 'Catégorie parente')
            ->setRequired(false)
            ->setHelp('Vide pour une catégorie racine ; sinon, une racine (2 niveaux maximum).')
            ->setQueryBuilder(static function (QueryBuilder $qb) use ($currentId): QueryBuilder {
                $qb->andWhere('entity.parent IS NULL')->orderBy('entity.position', 'ASC');
                if (null !== $currentId) {
                    $qb->andWhere('entity.id != :self')->setParameter('self', $currentId, 'uuid');
                }

                return $qb;
            });
        yield IntegerField::new('position', 'Position')->setFormTypeOption('empty_data', '0');
        yield TextareaField::new('description', 'Description')->hideOnIndex();
        yield Field::new('translationsSummary', 'Traductions')
            ->setVirtual(true)
            ->setSortable(false)
            ->setTemplatePath('admin/_translation_summary.html.twig')
            ->onlyOnIndex();
        yield Field::new('translationsDetail', 'Traductions')
            ->setVirtual(true)
            ->setTemplatePath('admin/category/_translations.html.twig')
            ->onlyOnDetail();

        // Onglets de langue : toujours présents, un champ composé non mappé par langue (ADR 0006 § 8).
        if ($withTabs) {
            foreach (Locales::TRANSLATED as $locale) {
                yield FormField::addTab(Locales::BACK_OFFICE_LABELS[$locale]);
                yield Field::new(CatalogueTranslationSynchronizer::FIELD_PREFIX.$locale, false)
                    ->setVirtual(true)
                    ->setFormType(CategoryTranslationFormType::class)
                    ->setFormTypeOptions([
                        'mapped' => false,
                        'locale' => $locale,
                        'data' => CategoryTranslationInput::fromTranslation($category instanceof Category ? $category->getTranslation($locale) : null),
                        'constraints' => [new Assert\Valid()],
                    ])
                    ->onlyOnForms();
            }
        }
    }

    /**
     * @return FormBuilderInterface<mixed>
     */
    public function createNewFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        return $this->withTranslationSynchronization(parent::createNewFormBuilder($entityDto, $this->withTranslationErrorMapping($formOptions, CategoryTranslationInput::class), $context));
    }

    /**
     * @return FormBuilderInterface<mixed>
     */
    public function createEditFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        return $this->withTranslationSynchronization(parent::createEditFormBuilder($entityDto, $this->withTranslationErrorMapping($formOptions, CategoryTranslationInput::class), $context));
    }

    /**
     * Priorité supérieure à celle du `ValidationListener` (0) : la validation de l'entité porte sur l'état final.
     *
     * @param FormBuilderInterface<mixed> $builder
     *
     * @return FormBuilderInterface<mixed>
     */
    private function withTranslationSynchronization(FormBuilderInterface $builder): FormBuilderInterface
    {
        $builder->addEventListener(
            FormEvents::POST_SUBMIT,
            fn (FormEvent $event) => $this->translationSynchronizer->synchronizeForm($event->getForm()),
            10,
        );

        return $builder;
    }

    public function createEntity(string $entityFqcn): Category
    {
        return new Category('', '');
    }

    public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        if (!$entityInstance instanceof Category) {
            return;
        }

        if (!$entityInstance->getProducts()->isEmpty()) {
            $this->addFlash('danger', 'Suppression refusée : la catégorie contient des produits.');

            return;
        }
        if (!$entityInstance->getChildren()->isEmpty()) {
            $this->addFlash('danger', 'Suppression refusée : la catégorie contient des sous-catégories.');

            return;
        }

        $id = $entityInstance->getId()->toRfc4122();
        parent::deleteEntity($entityManager, $entityInstance);
        $this->auditLogger->log('category.deleted', 'Category', $id);
        $this->addFlash('success', 'Catégorie supprimée.');
    }

    private static function isEmpty(Category $category): bool
    {
        return $category->getProducts()->isEmpty() && $category->getChildren()->isEmpty();
    }
}
