<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Journal d'audit du back-office (audit A5) : qui (email de l'administrateur), quoi, quelle entité (UUID).
 *
 * Écrit dans le canal Monolog `admin` (var/log/admin_<env>.log). Ne reçoit jamais de donnée sensible :
 * ni mot de passe ou hash, ni saisie libre ; seulement des identifiants, des rôles et des noms de transition.
 */
class AdminAuditLogger
{
    public function __construct(
        #[Autowire(service: 'monolog.logger.admin')]
        private readonly LoggerInterface $logger,
        private readonly Security $security,
    ) {
    }

    /**
     * @param string               $action  ex. `order.transition`, `user.roles_changed`, `product.deleted`
     * @param string               $entity  type d'entité (ex. `Order`)
     * @param string               $id      UUID de l'entité concernée
     * @param array<string, mixed> $details informations non sensibles (ex. rôles avant / après, transition)
     */
    public function log(string $action, string $entity, string $id, array $details = []): void
    {
        $admin = $this->security->getUser();

        $this->logger->info('Action du back-office', [
            'admin' => $admin instanceof User ? $admin->getEmail() : 'inconnu',
            'action' => $action,
            'entity' => $entity,
            'id' => $id,
            'details' => $details,
        ]);
    }
}
