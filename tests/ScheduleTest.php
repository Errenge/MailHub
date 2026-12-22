<?php

declare(strict_types=1);

namespace App\Tests;

use App\Message\RunScheduledSyncMessage;
use App\Schedule;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;

final class ScheduleTest extends KernelTestCase
{
    public function testScheduleContainsRecurringSyncMessageEveryFiveMinutes(): void
    {
        self::bootKernel();
        $schedule = self::getContainer()->get(Schedule::class);

        $recurring = $schedule->getSchedule()->getRecurringMessages();

        self::assertCount(1, $recurring);
        self::assertInstanceOf(RecurringMessage::class, $recurring[0]);
        $trigger = $recurring[0]->getTrigger();
        self::assertInstanceOf(PeriodicalTrigger::class, $trigger);
        $firstRun = $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-22 10:00:00 UTC'));
        self::assertNotNull($firstRun);
        $secondRun = $trigger->getNextRunDate($firstRun);
        self::assertNotNull($secondRun);
        self::assertSame(300, $secondRun->getTimestamp() - $firstRun->getTimestamp());

        $messages = iterator_to_array($recurring[0]->getMessages(new MessageContext(
            'default',
            $recurring[0]->getId(),
            $trigger,
            $firstRun,
        )));
        self::assertCount(1, $messages);
        self::assertInstanceOf(RunScheduledSyncMessage::class, $messages[0]);
    }

    public function testScheduleRejectsTooShortInterval(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Schedule(new ArrayAdapter(), 5);
    }
}
