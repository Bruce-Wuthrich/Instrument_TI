<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Order\ExpiredOrderCanceller;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Annule les commandes en attente de paiement dont le délai est dépassé (ADR 0007) ; planifiée toutes les 15 minutes. */
#[AsCommand(name: 'app:orders:cancel-expired', description: 'Annule les commandes en attente de paiement dont le délai de paiement est dépassé')]
final class CancelExpiredOrdersCommand
{
    public function __construct(private readonly ExpiredOrderCanceller $canceller)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Liste les commandes concernées sans rien modifier ni envoyer')]
        bool $dryRun = false,
        #[Option(description: 'Nombre maximal de commandes traitées par passage')]
        int $limit = ExpiredOrderCanceller::DEFAULT_LIMIT,
    ): int {
        if ($limit < 1) {
            $io->error('L\'option --limit doit être un entier supérieur ou égal à 1.');

            return Command::INVALID;
        }

        if ($dryRun) {
            $candidates = $this->canceller->candidates($limit);
            if ([] === $candidates) {
                $io->success('Aucune commande expirée à annuler.');

                return Command::SUCCESS;
            }
            $io->table(
                ['Commande', 'Créée le'],
                array_map(static fn (array $c): array => [$c['id']->toRfc4122(), $c['createdAt']->format('d/m/Y H:i')], $candidates),
            );
            $io->note(sprintf('%d commande(s) seraient annulées (simulation : aucune modification).', \count($candidates)));

            return Command::SUCCESS;
        }

        $report = $this->canceller->cancelExpired($limit);
        $io->writeln(sprintf('%d commande(s) annulée(s), %d ignorée(s).', \count($report->cancelledIds), $report->skipped));
        foreach ($report->cancelledIds as $id) {
            $io->writeln('  - '.$id->toRfc4122());
        }
        if ($report->limitReached) {
            $io->warning('Limite du lot atteinte : le reste sera traité au prochain passage.');
        }
        if ($report->hasFailed()) {
            $io->error('Lot interrompu par une erreur technique : '.$report->error);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
