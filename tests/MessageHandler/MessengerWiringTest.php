<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class MessengerWiringTest extends KernelTestCase
{
    public function testMessengerHandlersAreRegistered(): void
    {
        $kernel = self::bootKernel();
        $application = new Application($kernel);
        $tester = new CommandTester($application->find('debug:messenger'));
        $tester->execute([]);

        $display = $tester->getDisplay();
        self::assertStringContainsString('App\Message\SyncAccountMessage', $display);
        self::assertStringContainsString('App\MessageHandler\SyncAccountMessageHandler', $display);
        self::assertStringContainsString('App\Message\RunScheduledSyncMessage', $display);
        self::assertStringContainsString('App\MessageHandler\RunScheduledSyncMessageHandler', $display);
    }
}
