<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Utilisateurs : liste, détail et édition (identité et rôles). Pas de création, aucun champ de mot de passe.
 *
 * Garde-fous : un administrateur ne peut ni retirer son propre ROLE_ADMIN ni supprimer son propre compte ;
 * un compte ayant des commandes ne peut pas être supprimé (FK RESTRICT).
 *
 * @extends AbstractCrudController<User>
 */
#[IsGranted('ROLE_ADMIN')]
class UserCrudController extends AbstractCrudController
{
    private const ROLE_ADMIN = 'ROLE_ADMIN';

    public static function getEntityFqcn(): string
    {
        return User::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Utilisateur')
            ->setEntityLabelInPlural('Utilisateurs')
            ->setDefaultSort(['createdAt' => 'DESC'])
            ->setSearchFields(['email', 'firstName', 'lastName']);
    }

    public function configureActions(Actions $actions): Actions
    {
        $canDelete = fn (User $user): bool => $user->getOrders()->isEmpty() && !$this->isCurrentUser($user);

        return $actions
            ->disable(Action::NEW, Action::BATCH_DELETE)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->update(Crud::PAGE_INDEX, Action::DELETE, static fn (Action $a): Action => $a->displayIf($canDelete))
            ->update(Crud::PAGE_DETAIL, Action::DELETE, static fn (Action $a): Action => $a->displayIf($canDelete));
    }

    public function configureFields(string $pageName): iterable
    {
        $edited = $this->getContext()?->getEntity()->getInstance();
        $editsSelf = $edited instanceof User && $this->isCurrentUser($edited);

        yield TextField::new('id', 'Identifiant')->onlyOnDetail();
        yield EmailField::new('email', 'Email');
        yield TextField::new('firstName', 'Prénom');
        yield TextField::new('lastName', 'Nom');
        yield ChoiceField::new('roles', 'Rôles')
            ->setChoices(['Utilisateur' => 'ROLE_USER', 'Administrateur' => self::ROLE_ADMIN])
            ->allowMultipleChoices()
            ->renderExpanded()
            ->setFormTypeOption('constraints', [
                new Callback(static function (mixed $roles, ExecutionContextInterface $context) use ($editsSelf): void {
                    if ($editsSelf && !\in_array(self::ROLE_ADMIN, (array) $roles, true)) {
                        $context->buildViolation('Vous ne pouvez pas retirer votre propre rôle administrateur.')->addViolation();
                    }
                }),
            ]);
        yield DateTimeField::new('createdAt', 'Inscrit le')->hideOnForm();
        yield Field::new('orders', 'Commandes')
            ->setVirtual(true)
            ->formatValue(static fn (mixed $value, User $user): int => $user->getOrders()->count())
            ->onlyOnDetail();
    }

    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        // Seconde barrière, au cas où la contrainte du formulaire serait contournée.
        if ($entityInstance instanceof User && $this->isCurrentUser($entityInstance) && !\in_array(self::ROLE_ADMIN, $entityInstance->getRoles(), true)) {
            $this->addFlash('danger', 'Vous ne pouvez pas retirer votre propre rôle administrateur : modification refusée.');

            return;
        }

        parent::updateEntity($entityManager, $entityInstance);
    }

    public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        if (!$entityInstance instanceof User) {
            return;
        }

        if ($this->isCurrentUser($entityInstance)) {
            $this->addFlash('danger', 'Vous ne pouvez pas supprimer votre propre compte.');

            return;
        }
        if (!$entityInstance->getOrders()->isEmpty()) {
            $this->addFlash('danger', 'Suppression refusée : ce compte a des commandes.');

            return;
        }

        parent::deleteEntity($entityManager, $entityInstance);
        $this->addFlash('success', 'Utilisateur supprimé.');
    }

    private function isCurrentUser(User $user): bool
    {
        $current = $this->getUser();

        return $current instanceof User && $current->getId()->equals($user->getId());
    }
}
