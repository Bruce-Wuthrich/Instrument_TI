<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Payment\Stripe\StripePendingRefundRetrier;
use App\Service\Payment\Stripe\StripeRefundReconciler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Relance les remboursements Stripe automatiques en attente depuis plus de 30 minutes (ADR 0010, révision 1), puis
 * réconcilie les remboursements non terminés (`pending`, `requires_action`) ; planifiée toutes les 15 minutes.
 */
#[AsCommand(name: 'app:stripe:retry-pending-refunds', description: 'Relance les remboursements Stripe automatiques restés en attente')]
final class RetryPendingStripeRefundsCommand
{
    public function __construct(
        private readonly StripePendingRefundRetrier $retrier,
        private readonly StripeRefundReconciler $reconciler,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Nombre maximal d\'événements repris par passage')]
        int $limit = StripePendingRefundRetrier::DEFAULT_LIMIT,
    ): int {
        if ($limit < 1) {
            $io->error('L\'option --limit doit être un entier supérieur ou égal à 1.');

            return Command::INVALID;
        }

        $report = $this->retrier->retry($limit);
        $io->writeln(sprintf('%d remboursement(s) relancé(s), %d ignoré(s), %d en échec.', $report['retried'], $report['skipped'], $report['failed']));

        $reconciled = $this->reconciler->reconcile($limit);
        $io->writeln(sprintf('Réconciliation : %d confirmé(s), %d en échec, %d toujours en cours, %d erreur(s).', $reconciled['succeeded'], $reconciled['failed'], $reconciled['in_progress'], $reconciled['errors']));

        return Command::SUCCESS;
    }
}
