<?php

declare(strict_types=1);

namespace App\Scheduler;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Planning applicatif (transport `scheduler_default`, consommé par le service `worker`).
 * Ni `stateful()` ni `lock()` : le traitement est idempotent et un seul worker tourne (ADR 0007, §5).
 */
#[AsSchedule('default')]
final class MainSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return (new Schedule())
            ->add(RecurringMessage::every('15 minutes', new RunCommandMessage('app:orders:cancel-expired')))
            // Reprise des remboursements Stripe automatiques restés en attente (ADR 0010, révision 1).
            ->add(RecurringMessage::every('15 minutes', new RunCommandMessage('app:stripe:retry-pending-refunds')));
    }
}
