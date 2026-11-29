<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every bundled theme layout has to fire `theme.after_content`, where
 * Webmention renders the received-webmentions part.
 *
 * The part decides for itself whether to render anything (author only, status
 * pages only, and only when the post has mentions — see
 * docs/webmentions.md). A layout that never fires the hook hides them from the
 * author entirely, which is what the default theme did: mentions were
 * received, verified and stored, and then shown nowhere.
 */
class ThemeWebmentionsPartTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function layoutProvider(): array
    {
        return [
            'base' => ['base'],
            '2026' => ['2026'],
        ];
    }

    /**
     * @dataProvider layoutProvider
     */
    public function testLayoutFiresTheAfterContentHook(string $theme): void
    {
        $layout = file_get_contents(dirname(__DIR__, 2) . "/src/themes/$theme/html.php");

        $this->assertIsString($layout);
        $this->assertMatchesRegularExpression('/render_safely\(\s*[\'"]theme\.after_content[\'"]\s*\)/', $layout);
    }

    public function testWebmentionRendersThePartFromTheHook(): void
    {
        $saved = \Lamb\Hooks\registry();
        try {
            \Lamb\Hooks\reset('theme.after_content');
            \Lamb\Webmention\register_hooks();
            $callbacks = \Lamb\Hooks\callbacks('theme.after_content');
        } finally {
            $registry = &\Lamb\Hooks\registry();
            $registry = $saved;
        }

        $this->assertSame(['Lamb\\Webmention\\print_received_mentions'], $callbacks);
    }
}
