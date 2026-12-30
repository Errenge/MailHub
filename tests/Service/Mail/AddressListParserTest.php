<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Service\Mail\AddressListParser;
use PHPUnit\Framework\TestCase;

final class AddressListParserTest extends TestCase
{
    public function testSplitsCommaSemicolonAndNewlineLists(): void
    {
        $parser = new AddressListParser();

        self::assertSame([
            'alice@example.com',
            'bob@example.com',
            'carol@example.com',
            'dave@example.com',
        ], $parser->parse("alice@example.com, bob@example.com; carol@example.com\n\ndave@example.com"));
    }

    public function testKeepsQuotedDisplayNamesAndAngleBracketsTogether(): void
    {
        $parser = new AddressListParser();

        self::assertSame([
            '"Doe, John" <john@example.com>',
            'Jane <jane@example.com>',
            '"Smith; Alice" <alice@example.com>',
        ], $parser->parse('"Doe, John" <john@example.com>, Jane <jane@example.com>; "Smith; Alice" <alice@example.com>'));
    }

    public function testHandlesEscapedQuotesAndEmptyInput(): void
    {
        $parser = new AddressListParser();

        self::assertSame([], $parser->parse('  , ; '));
        self::assertSame([
            '"A \"quoted\", name" <a@example.com>',
        ], $parser->parse('"A \"quoted\", name" <a@example.com>'));
    }
}
