<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Category;
use App\Entity\Product;
use App\Form\Admin\Model\ProductTranslationInput;
use App\Form\Admin\ProductImageType;
use App\Form\Admin\ProductTranslationFormType;
use App\I18n\Locales;
use App\Repository\ProductRepository;
use App\Service\Admin\AdminAuditLogger;
use App\Service\Admin\CatalogueTranslationSynchronizer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Event\AfterCrudActionEvent;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\MoneyField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * CRUD des produits.
 *
 * Verrou optimiste (audit M4) : la version du produit lue à l'affichage du formulaire voyage dans un
 * champ caché ; à la soumission, elle est comparée à la version actuelle (rechargée), pas à celle
 * relue par le formulaire. Un paiement survenu entre-temps (stock décrémenté) fait donc échouer
 * l'enregistrement avec un message clair plutôt qu'écraser le stock.
 *
 * @extends AbstractCrudController<Product>
 */
#[IsGranted('ROLE_ADMIN')]
class ProductCrudController extends AbstractCrudController
{
    use TranslationTabsErrorMappingTrait;

    private const VERSION_FIELD = 'expectedVersion';

    private const CONFLICT_MESSAGE = 'Ce produit a été modifié entre-temps (par exemple par un paiement), rechargez la page.';

    public function __construct(
        private readonly ProductRepository $products,
        private readonly AdminAuditLogger $auditLogger,
        private readonly CatalogueTranslationSynchronizer $translationSynchronizer,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return Product::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Produit')
            ->setEntityLabelInPlural('Produits')
            ->setDefaultSort(['createdAt' => 'DESC'])
            ->setSearchFields(['name', 'makerName'])
            ->setPaginatorPageSize(25);
    }

    public function configureActions(Actions $actions): Actions
    {
        // Un produit déjà vendu ne se supprime pas (il reste référencé par des commandes) : on le dépublie.
        // La garde de `deleteEntity()` couvre aussi la suppression groupée, qui ne peut pas être masquée ligne à ligne.
        $notSold = fn (Product $product): bool => !$this->products->isSold($product);

        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->update(Crud::PAGE_INDEX, Action::DELETE, static fn (Action $a): Action => $a->displayIf($notSold))
            ->update(Crud::PAGE_DETAIL, Action::DELETE, static fn (Action $a): Action => $a->displayIf($notSold));
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(BooleanFilter::new('isPublished', 'Publié'))
            ->add(BooleanFilter::new('isRare', 'Pièce rare'));
    }

    public function configureFields(string $pageName): iterable
    {
        $withTabs = \in_array($pageName, [Crud::PAGE_NEW, Crud::PAGE_EDIT], true);
        if ($withTabs) {
            yield FormField::addTab('Fiche (français)');
        }

        yield TextField::new('name', 'Nom');
        yield TextareaField::new('description', 'Description')->hideOnIndex();
        // Montant stocké en centimes (int) ; le formulaire convertit en euros et reconvertit en int.
        yield MoneyField::new('priceInCents', 'Prix TTC')
            ->setCurrency('EUR')
            ->setStoredAsCents(true)
            ->setFormTypeOption('input', 'integer')
            ->setHelp('Maximum : 5 000 000 €.');
        yield IntegerField::new('stock', 'Stock')
            ->setFormTypeOption('empty_data', '0');
        // Produit rattaché à une seule sous-catégorie (ADR 0001) : seules celles qui ont un parent sont proposées.
        yield AssociationField::new('category', 'Sous-catégorie')
            ->setQueryBuilder(static fn (QueryBuilder $qb): QueryBuilder => $qb
                ->andWhere('entity.parent IS NOT NULL')
                ->orderBy('entity.name', 'ASC'))
            ->setFormTypeOption('choice_label', static fn (Category $c): string => ($c->getParent()?->getName() ?? '').' › '.$c->getName());
        yield BooleanField::new('isPublished', 'Publié');
        yield TextField::new('makerName', 'Luthier / atelier')->hideOnIndex();
        yield IntegerField::new('yearMade', 'Année de fabrication')->hideOnIndex()->setFormTypeOption('grouping', false);
        yield TextField::new('provenance', 'Provenance')->hideOnIndex();
        yield BooleanField::new('hasCertificate', 'Certificat d\'authenticité')->hideOnIndex();
        yield BooleanField::new('isRare', 'Pièce rare');
        yield CollectionField::new('images', 'Images')
            ->setEntryType(ProductImageType::class)
            ->setEntryIsComplex(true)
            ->allowAdd()
            ->allowDelete()
            ->setFormTypeOption('by_reference', false)
            ->onlyOnForms();
        yield Field::new('images', 'Images')
            ->setTemplatePath('admin/product/_images.html.twig')
            ->onlyOnDetail();
        yield Field::new('translationsSummary', 'Traductions')
            ->setVirtual(true)
            ->setSortable(false)
            ->setTemplatePath('admin/_translation_summary.html.twig')
            ->onlyOnIndex();
        yield Field::new('translationsDetail', 'Traductions')
            ->setVirtual(true)
            ->setTemplatePath('admin/product/_translations.html.twig')
            ->onlyOnDetail();
        yield DateTimeField::new('createdAt', 'Créé le')->onlyOnDetail();
        yield DateTimeField::new('updatedAt', 'Modifié le')->onlyOnDetail();

        // Onglets de langue : toujours présents, un champ composé non mappé par langue (ADR 0006 § 8).
        if ($withTabs) {
            $product = $this->getContext()?->getEntity()->getInstance();
            foreach (Locales::TRANSLATED as $locale) {
                yield FormField::addTab(Locales::BACK_OFFICE_LABELS[$locale]);
                yield Field::new(CatalogueTranslationSynchronizer::FIELD_PREFIX.$locale, false)
                    ->setVirtual(true)
                    ->setFormType(ProductTranslationFormType::class)
                    ->setFormTypeOptions([
                        'mapped' => false,
                        'locale' => $locale,
                        'data' => ProductTranslationInput::fromTranslation($product instanceof Product ? $product->getTranslation($locale) : null),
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
        return $this->withTranslationSynchronization(parent::createNewFormBuilder($entityDto, $this->withTranslationErrorMapping($formOptions, ProductTranslationInput::class), $context));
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

    public function createEntity(string $entityFqcn): Product
    {
        return Product::blank();
    }

    /**
     * Ajoute au formulaire d'édition la version lue (champ caché non mappé) et la vérifie à la soumission.
     *
     * @return FormBuilderInterface<mixed>
     */
    public function createEditFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        $builder = $this->withTranslationSynchronization(parent::createEditFormBuilder($entityDto, $this->withTranslationErrorMapping($formOptions, ProductTranslationInput::class), $context));
        $product = $entityDto->getInstance();

        if ($product instanceof Product) {
            $builder->add(self::VERSION_FIELD, HiddenType::class, [
                'mapped' => false,
                'data' => (string) $product->getVersion(),
            ]);
            $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($product): void {
                $form = $event->getForm();
                $submitted = $form->get(self::VERSION_FIELD)->getData();

                // Absente ou falsifiée : refus également (échec fermé).
                if (!\is_string($submitted) || !ctype_digit($submitted) || (int) $submitted !== $product->getVersion()) {
                    $this->addFlash('danger', self::CONFLICT_MESSAGE);
                    $form->addError(new FormError('Les données affichées sont obsolètes : rien n\'a été enregistré.'));
                }
            });
        }

        return $builder;
    }

    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        if (!$entityInstance instanceof Product) {
            return;
        }

        // Date de modification (Doctrine n'émet l'UPDATE, donc l'incrément de version, que si une colonne du
        // produit change réellement ; une édition limitée aux images n'a pas besoin d'incrémenter la version :
        // le stock n'est pas touché et le contrôle `expectedVersion` du formulaire protège les autres cas).
        $entityInstance->touch();

        try {
            $entityManager->persist($entityInstance);
            $entityManager->flush();
        } catch (OptimisticLockException $e) {
            // Interrupteur « Publié » (PATCH AJAX) : l'erreur remonte à `ajaxEdit()`, qui répond 409.
            if ($this->getContext()?->getRequest()->isXmlHttpRequest()) {
                throw $e;
            }

            // Modification concurrente entre la vérification du formulaire et le flush.
            $this->addFlash('danger', self::CONFLICT_MESSAGE);
        }
    }

    /** Un conflit de version ne doit jamais se faire passer pour un succès : réponse 409 (l'interrupteur reste inchangé). */
    protected function ajaxEdit(EntityDto $entityDto, ?string $propertyName, bool $newValue): AfterCrudActionEvent
    {
        try {
            return parent::ajaxEdit($entityDto, $propertyName, $newValue);
        } catch (OptimisticLockException) {
            $event = new AfterCrudActionEvent($this->getContext(), KeyValueStore::new(['action' => Action::EDIT, 'entity' => $entityDto]));
            $event->setResponse(new Response(self::CONFLICT_MESSAGE, Response::HTTP_CONFLICT));

            return $event;
        }
    }

    public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        if (!$entityInstance instanceof Product) {
            return;
        }

        if ($this->products->isSold($entityInstance)) {
            $this->addFlash('danger', 'Produit déjà vendu : dépubliez-le plutôt.');

            return;
        }

        $id = $entityInstance->getId()->toRfc4122();
        parent::deleteEntity($entityManager, $entityInstance);
        $this->auditLogger->log('product.deleted', 'Product', $id);
    }
}
