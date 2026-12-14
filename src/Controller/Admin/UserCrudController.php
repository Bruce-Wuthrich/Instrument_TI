<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\User;
use App\Repository\ResetPasswordRequestRepository;
use App\Repository\UserRepository;
use App\Security\EmailNormalizer;
use App\Service\Admin\AdminAuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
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

    public function __construct(
        private readonly UserRepository $users,
        private readonly ResetPasswordRequestRepository $resetRequests,
        private readonly AdminAuditLogger $auditLogger,
        private readonly EmailNormalizer $emails,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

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

    /**
     * Formulaire soumis mais refusé par la validation (ex. retrait de son propre ROLE_ADMIN) : EasyAdmin a déjà écrit
     * les valeurs soumises sur l'entité gérée. On la recharge depuis la base avant le rendu, pour que rien de non
     * enregistré ne reste en mémoire ; pour son propre compte, c'est l'utilisateur du jeton, sérialisé dans la session.
     * Le formulaire réaffiché garde la saisie et les erreurs (il porte ses propres données).
     */
    public function edit(AdminContext $context): KeyValueStore|Response
    {
        $result = parent::edit($context);

        $instance = $context->getEntity()->getInstance();
        if ($result instanceof KeyValueStore && $context->getRequest()->isMethod(Request::METHOD_POST) && $instance instanceof User) {
            $this->entityManager->refresh($instance);
        }

        return $result;
    }

    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        if (!$entityInstance instanceof User) {
            parent::updateEntity($entityManager, $entityInstance);

            return;
        }

        // Seconde barrière, au cas où la contrainte du formulaire serait contournée.
        if ($this->isCurrentUser($entityInstance) && !\in_array(self::ROLE_ADMIN, $entityInstance->getRoles(), true)) {
            // Le formulaire a déjà écrit les valeurs soumises sur l'entité gérée, qui est aussi l'utilisateur du jeton :
            // on les abandonne, sinon la session serait enregistrée avec un email jamais persisté (déconnexion au retour).
            $entityManager->refresh($entityInstance);
            $this->addFlash('danger', 'Vous ne pouvez pas retirer votre propre rôle administrateur : modification refusée.');

            return;
        }

        // Même forme canonique qu'à l'inscription (après la garde : une modification refusée ne touche pas l'entité).
        $entityInstance->setEmail($this->emails->normalize($entityInstance->getEmail()));

        // Rôles enregistrés avant la modification (l'état d'origine suivi par l'unité de travail).
        /** @var list<string> $storedRoles */
        $storedRoles = $entityManager->getUnitOfWork()->getOriginalEntityData($entityInstance)['roles'] ?? [];
        $before = self::normalizeRoles($storedRoles);
        $after = self::normalizeRoles($entityInstance->getRoles());
        // Un changement d'email invalide les demandes de réinitialisation en cours (liens envoyés à l'ancienne adresse).
        $originalEmail = $entityManager->getUnitOfWork()->getOriginalEntityData($entityInstance)['email'] ?? null;
        $emailChanged = \is_string($originalEmail) && $this->emails->normalize($originalEmail) !== $entityInstance->getEmail();
        $demotesAdmin = \in_array(self::ROLE_ADMIN, $before, true) && !\in_array(self::ROLE_ADMIN, $after, true);

        if ($demotesAdmin) {
            // Garde en transaction avec verrou : la plateforme ne doit jamais se retrouver sans administrateur.
            // Transaction explicite (et non `wrapInTransaction()`, qui flusherait même en cas de refus).
            $connection = $entityManager->getConnection();
            $connection->beginTransaction();
            try {
                $saved = 0 !== $this->users->countOtherAdminsLocked($entityInstance);
                if ($saved) {
                    parent::updateEntity($entityManager, $entityInstance);
                    if ($emailChanged) {
                        $this->resetRequests->removeRequests($entityInstance);
                    }
                    $connection->commit();
                } else {
                    $connection->rollBack();
                    // Abandonne les rôles modifiés en mémoire : rien ne doit être enregistré plus tard.
                    $entityManager->refresh($entityInstance);
                }
            } catch (\Throwable $e) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }

                throw $e;
            }

            if (!$saved) {
                $this->addFlash('danger', 'Modification refusée : la plateforme doit conserver au moins un administrateur.');

                return;
            }
        } elseif ($emailChanged) {
            // Enregistrement et purge des demandes dans la même transaction.
            $entityManager->wrapInTransaction(function () use ($entityManager, $entityInstance): void {
                parent::updateEntity($entityManager, $entityInstance);
                $this->resetRequests->removeRequests($entityInstance);
            });
        } else {
            parent::updateEntity($entityManager, $entityInstance);
        }

        if ($before !== $after) {
            $this->auditLogger->log('user.roles_changed', 'User', $entityInstance->getId()->toRfc4122(), ['before' => $before, 'after' => $after]);
        }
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

        $id = $entityInstance->getId()->toRfc4122();
        parent::deleteEntity($entityManager, $entityInstance);
        $this->auditLogger->log('user.deleted', 'User', $id);
        $this->addFlash('success', 'Utilisateur supprimé.');
    }

    /**
     * @param list<string> $roles
     *
     * @return list<string>
     */
    private static function normalizeRoles(array $roles): array
    {
        $roles[] = 'ROLE_USER';
        $roles = array_values(array_unique($roles));
        sort($roles);

        return $roles;
    }

    private function isCurrentUser(User $user): bool
    {
        $current = $this->getUser();

        return $current instanceof User && $current->getId()->equals($user->getId());
    }
}
