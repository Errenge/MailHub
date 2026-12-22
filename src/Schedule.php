<?php

declare(strict_types=1);

namespace App;

use App\Message\RunScheduledSyncMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

#[AsSchedule]
final class Schedule implements ScheduleProviderInterface
{
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly int $syncIntervalSeconds = 300,
    ) {
        if ($syncIntervalSeconds < 10) {
            throw new \InvalidArgumentException('Sync interval must be at least 10 seconds.');
        }
    }

    public function getSchedule(): SymfonySchedule
    {
        return (new SymfonySchedule())
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true)
            ->add(RecurringMessage::every(\sprintf('%d seconds', $this->syncIntervalSeconds), new RunScheduledSyncMessage()));
    }
}
