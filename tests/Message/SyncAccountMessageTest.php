<?php

declare(strict_types=1);

namespace App\Tests\Message;

use App\Message\SyncAccountMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class SyncAccountMessageTest extends TestCase
{
    public function testPayloadContainsOnlyNormalizedAccountId(): void
    {
        $accountId = Uuid::v7()->toRfc4122();
        $message = new SyncAccountMessage($accountId);

        self::assertSame($accountId, $message->accountId);
        self::assertSame(
            ['accountId' => $accountId],
            json_decode((string) json_encode($message), true),
        );

        $upperCase = new SyncAccountMessage(strtoupper($accountId));
        self::assertSame($accountId, $upperCase->accountId);
    }

    public function testRejectsInvalidAccountId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SyncAccountMessage('not-a-uuid');
    }
}
