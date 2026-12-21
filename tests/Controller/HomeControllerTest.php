<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HomeControllerTest extends WebTestCase
{
    public function testHomePageIsRenderedInGerman(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Deine Postfächer an einem Ort');
        self::assertSelectorExists('link[rel="stylesheet"]');
        self::assertSelectorNotExists('script[src*="jspm.io"]');
    }
}
