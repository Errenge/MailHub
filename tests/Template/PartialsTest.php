<?php

declare(strict_types=1);

namespace App\Tests\Template;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

final class PartialsTest extends KernelTestCase
{
    public function testPaginationPartialRendersPreviousAndNextLinks(): void
    {
        $html = $this->render('_pagination.html.twig', [
            'page' => 2,
            'total_pages' => 3,
            'route' => 'app_home',
            'route_params' => [],
        ]);

        self::assertStringContainsString('aria-label="Seitennavigation"', $html);
        self::assertStringContainsString('Seite 2 von 3', $html);
        self::assertStringContainsString('href="/?page=1"', $html);
        self::assertStringContainsString('href="/?page=3"', $html);
        self::assertStringContainsString('Zurück', $html);
        self::assertStringContainsString('Weiter', $html);
    }

    public function testPaginationPartialDisablesPreviousOnFirstPage(): void
    {
        $html = $this->render('_pagination.html.twig', [
            'page' => 1,
            'total_pages' => 3,
            'route' => 'app_home',
            'route_params' => [],
        ]);

        self::assertStringContainsString('Seite 1 von 3', $html);
        self::assertStringNotContainsString('href="/?page=0"', $html);
        self::assertStringContainsString('href="/?page=2"', $html);
        self::assertStringContainsString('aria-disabled="true"', $html);
    }

    public function testPaginationPartialDisablesNextOnLastPageAndMergesParams(): void
    {
        $html = $this->render('_pagination.html.twig', [
            'page' => 3,
            'total_pages' => 3,
            'route' => 'app_home',
            'route_params' => ['q' => 'test'],
        ]);

        self::assertStringContainsString('Seite 3 von 3', $html);
        self::assertStringContainsString('q=test&amp;page=2', $html);
        self::assertStringNotContainsString('href="/?q=test&amp;page=4"', $html);
        self::assertStringContainsString('aria-disabled="true"', $html);
    }

    public function testPaginationPartialClampsOutOfRangePage(): void
    {
        $html = $this->render('_pagination.html.twig', [
            'page' => 5,
            'total_pages' => 3,
            'route' => 'app_home',
            'route_params' => [],
        ]);

        self::assertStringContainsString('Seite 3 von 3', $html);
        self::assertStringContainsString('href="/?page=2"', $html);
        self::assertStringNotContainsString('Seite 5', $html);

        $htmlLow = $this->render('_pagination.html.twig', [
            'page' => 0,
            'total_pages' => 3,
            'route' => 'app_home',
            'route_params' => [],
        ]);

        self::assertStringContainsString('Seite 1 von 3', $htmlLow);
        self::assertStringContainsString('href="/?page=2"', $htmlLow);
    }

    public function testPaginationPartialIsHiddenForSinglePage(): void
    {
        $html = $this->render('_pagination.html.twig', [
            'page' => 1,
            'total_pages' => 1,
            'route' => 'app_home',
            'route_params' => [],
        ]);

        self::assertSame('', trim($html));
    }

    public function testEmptyStatePartialRendersTextAndOptionalAction(): void
    {
        $html = $this->render('_empty_state.html.twig', [
            'title' => 'Keine Nachrichten',
            'description' => 'Hier ist noch nichts.',
            'action_label' => 'Neu laden',
            'action_url' => '/',
        ]);

        self::assertStringContainsString('Keine Nachrichten', $html);
        self::assertStringContainsString('Hier ist noch nichts.', $html);
        self::assertStringContainsString('href="/"', $html);
        self::assertStringContainsString('Neu laden', $html);
    }

    public function testEmptyStatePartialWorksWithoutOptionalFields(): void
    {
        $html = $this->render('_empty_state.html.twig', ['title' => 'Nur Titel']);

        self::assertStringContainsString('Nur Titel', $html);
        self::assertStringNotContainsString('<a ', $html);
    }

    public function testFlashMessagesPartialRendersAccessibleRolesAndEscapesContent(): void
    {
        $app = new class {
            /**
             * @return array<string, list<string>>
             */
            public function getFlashes(): array
            {
                return [
                    'success' => ['Gespeichert.'],
                    'error' => ['Etwas ist schiefgelaufen.'],
                    'warning' => ['Achtung.'],
                    'info' => ['Hinweis.'],
                    'custom' => ['<script>alert(1)</script>'],
                ];
            }
        };

        $html = $this->render('_flash_messages.html.twig', ['app' => $app]);

        self::assertStringContainsString('role="status"', $html);
        self::assertStringContainsString('Gespeichert.', $html);
        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString('Etwas ist schiefgelaufen.', $html);
        self::assertStringContainsString('Achtung.', $html);
        self::assertStringContainsString('Hinweis.', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testConfirmDialogPartialRendersAccessibleDialog(): void
    {
        $html = $this->render('_confirm_dialog.html.twig', []);

        self::assertStringContainsString('<dialog', $html);
        self::assertStringContainsString('data-confirm-target="dialog"', $html);
        self::assertStringContainsString('data-confirm-target="message"', $html);
        self::assertStringContainsString('aria-labelledby="confirm-dialog-title"', $html);
        self::assertStringContainsString('aria-describedby="confirm-dialog-message"', $html);
        self::assertStringContainsString('id="confirm-dialog-title"', $html);
        self::assertStringContainsString('class="m-auto ', $html);
        self::assertStringContainsString('Bitte bestätigen', $html);
        self::assertStringContainsString('Abbrechen', $html);
        self::assertStringContainsString('Bestätigen', $html);
    }

    public function testConfirmDialogPartialSupportsCustomDialogId(): void
    {
        $html = $this->render('_confirm_dialog.html.twig', ['dialog_id' => 'delete-1']);

        self::assertStringContainsString('aria-labelledby="delete-1-title"', $html);
        self::assertStringContainsString('aria-describedby="delete-1-message"', $html);
        self::assertStringContainsString('id="delete-1-title"', $html);
        self::assertStringContainsString('id="delete-1-message"', $html);
    }

    public function testThemeTogglePartialRendersAccessibleButton(): void
    {
        $html = $this->render('_theme_toggle.html.twig', []);

        self::assertStringContainsString('type="button"', $html);
        self::assertStringContainsString('data-controller="theme"', $html);
        self::assertStringContainsString('data-action="theme#toggle"', $html);
        self::assertStringContainsString('aria-label="Zum dunklen Design wechseln"', $html);
        self::assertStringContainsString('data-theme-light-label-value="Zum hellen Design wechseln"', $html);
        self::assertStringContainsString('data-theme-dark-label-value="Zum dunklen Design wechseln"', $html);
        self::assertStringContainsString('dark:hidden', $html);
        self::assertStringContainsString('dark:block', $html);
        self::assertStringContainsString('aria-hidden="true"', $html);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context): string
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);

        return $twig->render($template, $context);
    }
}
