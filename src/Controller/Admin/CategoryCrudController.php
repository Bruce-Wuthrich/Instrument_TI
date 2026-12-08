<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Category;
use App\Service\Admin\AdminAuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\SlugField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Security\Http\Attribute\IsGranted;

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
    public function __construct(private readonly AdminAuditLogger $auditLogger)
    {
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
        $currentId = $this->getContext()?->getEntity()->getInstance()?->getId();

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
