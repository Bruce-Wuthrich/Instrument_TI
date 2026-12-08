<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Category;
use App\Entity\Product;
use App\Form\Admin\ProductImageType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\MoneyField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use Symfony\Component\Security\Http\Attribute\IsGranted;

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
    private const VERSION_FIELD = 'expectedVersion';

    private const CONFLICT_MESSAGE = 'Ce produit a été modifié entre-temps (par exemple par un paiement), rechargez la page.';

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
        return $actions->add(Crud::PAGE_INDEX, Action::DETAIL);
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(BooleanFilter::new('isPublished', 'Publié'))
            ->add(BooleanFilter::new('isRare', 'Pièce rare'));
    }

    public function configureFields(string $pageName): iterable
    {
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
        yield DateTimeField::new('createdAt', 'Créé le')->onlyOnDetail();
        yield DateTimeField::new('updatedAt', 'Modifié le')->onlyOnDetail();
    }

    public function createEntity(string $entityFqcn): Product
    {
        return Product::blank();
    }

    /**
     * Ajoute au formulaire d'édition la version lue (champ caché non mappé) et la vérifie à la soumission.
     */
    public function createEditFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        $builder = parent::createEditFormBuilder($entityDto, $formOptions, $context);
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
        } catch (OptimisticLockException) {
            // Modification concurrente entre la vérification du formulaire et le flush.
            $this->addFlash('danger', self::CONFLICT_MESSAGE);
        }
    }
}
