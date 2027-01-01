<?php

declare(strict_types=1);

namespace App\Tests\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class ProdSecurityConfigTest extends TestCase
{
    public function testProdFrameworkConfigurationHardensSessionsAndProxyTrust(): void
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 2).'/config/packages/framework.yaml');

        if (!\is_array($config)) {
            self::fail('framework.yaml did not parse to an array.');
        }

        $base = $config['framework'] ?? null;

        if (!\is_array($base) || !\is_array($base['session'] ?? null)) {
            self::fail('Base framework.session configuration is missing.');
        }

        $baseSession = $base['session'];
        self::assertSame('mailhub_dev_session', $baseSession['name'] ?? null);
        self::assertSame('auto', $baseSession['cookie_secure'] ?? null);
        self::assertTrue($baseSession['cookie_httponly'] ?? null);
        self::assertSame('lax', $baseSession['cookie_samesite'] ?? null);

        $whenProd = $config['when@prod'] ?? null;

        if (!\is_array($whenProd) || !\is_array($whenProd['framework'] ?? null)) {
            self::fail('when@prod framework configuration is missing.');
        }

        $prod = $whenProd['framework'];

        if (!\is_array($prod['session'] ?? null)) {
            self::fail('when@prod session configuration is missing.');
        }

        $prodSession = $prod['session'];
        self::assertSame('mailhub_prod_session', $prodSession['name'] ?? null);
        self::assertSame('%env(bool:APP_COOKIE_SECURE)%', $prodSession['cookie_secure'] ?? null);
        self::assertSame('session.handler.native_file', $prodSession['handler_id'] ?? null);
        self::assertSame('%kernel.share_dir%/sessions', $prodSession['save_path'] ?? null);
        self::assertSame('%env(TRUSTED_HOSTS)%', $prod['trusted_hosts'] ?? null);
        self::assertSame('%env(TRUSTED_PROXIES)%', $prod['trusted_proxies'] ?? null);
    }

    public function testQuickLoginIsDisabledByDefaultAndEnabledOnlyForTests(): void
    {
        $env = (string) file_get_contents(\dirname(__DIR__, 2).'/.env');
        $envTest = (string) file_get_contents(\dirname(__DIR__, 2).'/.env.test');

        self::assertMatchesRegularExpression('/^DEV_QUICK_LOGIN_ENABLED=0$/m', $env);
        self::assertMatchesRegularExpression('/^DEV_QUICK_LOGIN_ENABLED=1$/m', $envTest);
        self::assertStringContainsString("TRUSTED_HOSTS='^localhost$,^127\\.0\\.0\\.1$,^\\[::1\\]\$'", $env);
        self::assertMatchesRegularExpression('/^TRUSTED_PROXIES=$/m', $env);
        self::assertMatchesRegularExpression('/^APP_HTTPS_REDIRECT=1$/m', $env);
        self::assertMatchesRegularExpression('/^APP_COOKIE_SECURE=1$/m', $env);
    }
}
