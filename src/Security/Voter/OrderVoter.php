<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Order;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Service\Order\OrderPaymentDeadline;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Consultation : propriétaire ou administrateur. Paiement : propriétaire uniquement, commande en attente de paiement dont le délai n'est pas dépassé (ADR 0007).
 *
 * @extends Voter<string, Order>
 */
final class OrderVoter extends Voter
{
    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly OrderPaymentDeadline $deadline,
    ) {
    }

    public const VIEW = 'ORDER_VIEW';
    public const PAY = 'ORDER_PAY';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::VIEW, self::PAY], true) && $subject instanceof Order;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        /** @var Order $subject */
        $isOwner = $subject->getCustomer()->getId()->equals($user->getId());

        if (self::PAY === $attribute) {
            return $isOwner && OrderStatus::PendingPayment === $subject->getStatus() && !$this->deadline->isPassed($subject);
        }

        return $isOwner
            || $this->accessDecisionManager->decide($token, ['ROLE_ADMIN']);
    }
}
