<?php

declare(strict_types=1);

namespace App\Tests\Scheduler;

use App\Scheduler\MainSchedule;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Generator\MessageContext;

/** Le planning applicatif (ADR 0007, §5) est testé comme un simple objet. */
final class MainScheduleTest extends TestCase
{
    public function testDeuxMessagesRecurrentsToutesLes15Minutes(): void
    {
        $messages = (new MainSchedule())->getSchedule()->getRecurringMessages();

        self::assertCount(2, $messages, 'Le planning contient l\'annulation des commandes expirées et la reprise des remboursements Stripe.');
        $debut = new \DateTimeImmutable('2026-12-11 12:00:00');
        foreach ($messages as $message) {
            $declencheur = $message->getTrigger();
            self::assertSame('every 15 minutes', (string) $declencheur, 'La périodicité attendue est de 15 minutes.');
            self::assertEquals($debut->modify('+15 minutes'), $declencheur->getNextRunDate($debut), 'Le prochain déclenchement doit avoir lieu 15 minutes plus tard.');
        }
    }

    public function testLeSecondMessageRelanceLesRemboursementsStripeEnAttente(): void
    {
        $recurrent = (new MainSchedule())->getSchedule()->getRecurringMessages()[1];
        $contexte = new MessageContext('default', $recurrent->getId(), $recurrent->getTrigger(), new \DateTimeImmutable('2026-12-11 12:00:00'));

        $envoyes = iterator_to_array($recurrent->getMessages($contexte), false);

        self::assertCount(1, $envoyes);
        self::assertInstanceOf(RunCommandMessage::class, $envoyes[0]);
        self::assertSame('app:stripe:retry-pending-refunds', $envoyes[0]->input);
    }

    public function testLeMessageLanceLaCommandeDAnnulationDesCommandesExpirees(): void
    {
        $recurrent = (new MainSchedule())->getSchedule()->getRecurringMessages()[0];
        $contexte = new MessageContext('default', $recurrent->getId(), $recurrent->getTrigger(), new \DateTimeImmutable('2026-12-11 12:00:00'));

        $envoyes = iterator_to_array($recurrent->getMessages($contexte), false);

        self::assertCount(1, $envoyes);
        self::assertInstanceOf(RunCommandMessage::class, $envoyes[0]);
        self::assertSame('app:orders:cancel-expired', $envoyes[0]->input);
    }

    public function testLePlanningNEstNiStatefulNiVerrouille(): void
    {
        $planning = (new MainSchedule())->getSchedule();

        self::assertNull($planning->getState(), 'Pas de cache d\'état : le traitement est idempotent (ADR 0007, §5).');
        self::assertNull($planning->getLock());
    }
}
