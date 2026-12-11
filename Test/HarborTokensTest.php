<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Core\Plugin\Loader;
use KanboardTests\units\Base;
use Symfony\Contracts\EventDispatcher\Event;

class HarborTokensTest extends Base
{
    private const KIT_TOKENS = [
        '--alert-background-color-error', '--border', '--destructive', '--destructive-text',
        '--field-md', '--foreground', '--muted', '--muted-foreground', '--primary',
        '--radius', '--row-line', '--secondary', '--success', '--warning',
    ];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $tokensPath = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($tokensPath)) {
            $tokens = self::stripComments(file_get_contents($tokensPath));
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('/^\s*'.preg_quote($token, '/').'\s*:/m', $tokens, $token);
            }
        }

        $css = self::stripComments(file_get_contents(__DIR__.'/../Assets/css/feature-sync.css'));
        $this->assertDoesNotMatchRegularExpression('/\bvar\(\s*--[\w-]+\s*\)/i', $css);
        $kitTokens = implode('|', array_map(fn ($token) => preg_quote($token, '~'), self::KIT_TOKENS));
        $outsideKitVars = preg_replace(
            '~\bvar\(\s*(?:'.$kitTokens.')\s*,(?:[^()]++|(?&group))*\)(?(DEFINE)(?<group>\((?:[^()]++|(?&group))*\)))~',
            'var()',
            $css
        );
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(/i', $outsideKitVars);
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $templates = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(__DIR__.'/../Template', FilesystemIterator::SKIP_DOTS)
        );
        foreach ($templates as $template) {
            if ($template->getExtension() === 'php') {
                $this->assertDoesNotMatchRegularExpression(
                    '~\bstyle\s*=\s*["\x27](?!--[\w-]+:\s*<\?=)~i',
                    file_get_contents($template->getPathname()),
                    $template->getPathname()
                );
            }
        }
    }

    /** @dataProvider routes */
    public function testAssetsLoadOnlyOnOwnRoutes(string $controller, string $action, string $plugin, bool $expected): void
    {
        (new Loader($this->container))->initializePlugin('FeatureSync');
        $this->route($controller, $action, $plugin);
        $this->dispatcher->dispatch(new Event(), 'app.bootstrap');

        foreach (['css', 'js'] as $type) {
            $asset = "plugins/FeatureSync/Assets/$type/feature-sync.$type";
            $html = $this->container['helper']->hook->asset($type, "template:layout:$type");
            $this->assertSame($expected ? 1 : 0, substr_count($html, $asset), $asset);
        }
    }

    public static function routes(): array
    {
        return [
            'wizard start' => ['FeatureSyncController', 'index', 'FeatureSync', true],
            'preview' => ['FeatureSyncController', 'preview', 'FeatureSync', true],
            'apply report' => ['FeatureSyncController', 'apply', 'FeatureSync', true],
            'core dashboard' => ['DashboardController', 'show', '', false],
            'another controller' => ['OtherController', 'index', 'FeatureSync', false],
            'another plugin' => ['FeatureSyncController', 'index', 'Other', false],
            'unknown action' => ['FeatureSyncController', 'unknown', 'FeatureSync', false],
        ];
    }

    public function testHarborIsRecommendedAndOptional(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, 512, JSON_THROW_ON_ERROR);
        $recommendations = array_column($manifest['recommends'] ?? [], 'min_version', 'plugin');
        $this->assertSame('2.3.0', $recommendations['Harbor'] ?? null);
        $this->assertNotContains('Harbor', array_column($manifest['requires'] ?? [], 'plugin'));
    }

    private function route(string $controller, string $action, string $plugin): void
    {
        $this->container['request'] = new Request(
            $this->container,
            ['REQUEST_URI' => '/index.php', 'SCRIPT_NAME' => '/index.php'],
            compact('controller', 'action', 'plugin')
        );
        $this->container['router']->dispatch();
    }

    private static function stripComments(string $css): string
    {
        return preg_replace('~/\*.*?\*/~s', '', $css);
    }
}
