<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Enum\SpecialFolderRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpecialFolderRoleTest extends TestCase
{
    /**
     * @return iterable<string, array{0: list<string>, 1: string, 2: SpecialFolderRole}>
     */
    public static function provideFolders(): iterable
    {
        yield 'inbox flag' => [['\Inbox'], 'Posteingang', SpecialFolderRole::Inbox];
        yield 'sent flag' => [['\Sent', '\HasNoChildren'], 'Outgoing', SpecialFolderRole::Sent];
        yield 'drafts flag' => [['\Drafts'], 'Drafts', SpecialFolderRole::Drafts];
        yield 'trash flag' => [['\Trash'], 'Bin', SpecialFolderRole::Trash];
        yield 'archive flag' => [['\Archive'], 'Old', SpecialFolderRole::Archive];
        yield 'junk flag' => [['\Junk'], 'Spam', SpecialFolderRole::Spam];
        yield 'all flag is not inbox' => [['\All'], 'All Mail', SpecialFolderRole::Other];
        yield 'inbox by name' => [[], 'INBOX', SpecialFolderRole::Inbox];
        yield 'sent by name' => [[], 'INBOX/Sent Items', SpecialFolderRole::Sent];
        yield 'sent by german name' => [[], 'Gesendete Elemente', SpecialFolderRole::Sent];
        yield 'drafts by name' => [[], 'Entwürfe', SpecialFolderRole::Drafts];
        yield 'trash by name' => [[], 'Deleted Items', SpecialFolderRole::Trash];
        yield 'archive by name' => [[], 'Archiv', SpecialFolderRole::Archive];
        yield 'spam by name' => [[], 'INBOX/Junk E-mail', SpecialFolderRole::Spam];
        yield 'unknown folder' => [[], 'Projects', SpecialFolderRole::Other];
    }

    /**
     * @param list<string> $flags
     */
    #[DataProvider('provideFolders')]
    public function testDetect(array $flags, string $path, SpecialFolderRole $expected): void
    {
        self::assertSame($expected, SpecialFolderRole::detect($flags, $path));
    }
}
