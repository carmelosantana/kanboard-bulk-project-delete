<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Plugin\BulkProjectDelete\Plugin;
use KanboardTests\units\Base;
use Symfony\Contracts\EventDispatcher\Event;

class HarborTokensTest extends Base
{
    private const KIT_TOKENS = [
        '--alert-background-color-error',
        '--alert-color-error',
        '--background',
        '--border',
        '--card',
        '--card-foreground',
        '--destructive',
        '--destructive-foreground',
        '--destructive-text',
        '--foreground',
        '--highlight',
        '--input',
        '--input-surface',
        '--muted',
        '--muted-foreground',
        '--primary',
        '--primary-foreground',
        '--radius-lg',
        '--radius-md',
        '--radius-sm',
        '--ring',
        '--secondary',
        '--secondary-foreground',
        '--shadow-lg',
        '--warning',
    ];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $harborTokens = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($harborTokens)) {
            $declarations = self::stripComments(file_get_contents($harborTokens));
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('~'.preg_quote($token, '~').'\s*:~', $declarations);
            }
        }

        $css = self::stripComments(file_get_contents(__DIR__.'/../Assets/css/bulk-delete.css'));
        $tokens = implode('|', array_map(static fn ($token) => preg_quote($token, '~'), self::KIT_TOKENS));
        $outsideVar = preg_replace('~var\(\s*(?:'.$tokens.')\s*,[^()]*(?:\([^()]*\)[^()]*)*\)~', '', $css);

        $this->assertDoesNotMatchRegularExpression('~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i', $outsideVar);
        $this->assertDoesNotMatchRegularExpression('~var\(\s*--[\w-]+\s*\)~', $css, 'Every variable needs a fallback.');
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $templates = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../Template'));
        foreach ($templates as $template) {
            if ($template->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($template->getPathname());
            $this->assertDoesNotMatchRegularExpression(
                '~\bstyle\s*=\s*(?!["\x27]--[\w-]+:\s*<\?=)["\x27]~i',
                $source,
                $template->getPathname()
            );
        }
    }

    public static function routes(): array
    {
        return [
            'project list' => ['ProjectListController', 'show', '', true],
            'confirm' => ['BulkDeleteController', 'confirm', 'BulkProjectDelete', true],
            'remove' => ['BulkDeleteController', 'remove', 'BulkProjectDelete', false],
            'dashboard' => ['DashboardController', 'show', '', false],
            'foreign project list' => ['ProjectListController', 'show', 'Other', false],
            'foreign confirm' => ['BulkDeleteController', 'confirm', 'Other', false],
        ];
    }

    /** @dataProvider routes */
    public function testAssetsLoadOnlyOnOwnRoutes(string $controller, string $action, string $plugin, bool $expected): void
    {
        unset($this->container['request']);
        $this->container['request'] = new Request(
            $this->container,
            ['REQUEST_METHOD' => 'GET'],
            ['controller' => $controller, 'action' => $action, 'plugin' => $plugin],
            [],
            [],
            []
        );
        (new Plugin($this->container))->initialize();
        $this->container['router']->dispatch();
        $this->container['dispatcher']->dispatch(new Event(), 'app.bootstrap');

        foreach (['css', 'js'] as $type) {
            $assets = $this->container['helper']->hook->asset($type, 'template:layout:'.$type);
            $path = "plugins/BulkProjectDelete/Assets/$type/bulk-delete.$type";
            $this->assertSame($expected, str_contains($assets, $path), $path);
        }

        $modules = [];
        $this->container['hook']->merge('kit:modules', $modules, [$controller, $plugin ?: null]);
        $this->assertSame($expected ? ['float'] : [], $modules);
    }

    public function testConfirmFieldUsesTheKitTypedConfirm(): void
    {
        $totals = ['tasks' => 2, 'subtasks' => 1, 'comments' => 3, 'files' => 1, 'bytes' => 1024];
        $html = $this->container['template']->render('BulkProjectDelete:remove/confirm', [
            'rows' => [['id' => 1, 'name' => 'Project', ...$totals]],
            'totals' => $totals,
        ]);

        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $this->assertNotNull($document->querySelector('[data-slot="typed-confirm"] input#bpd-confirm-input'));
    }

    public function testHarbor230IsOptional(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, 512, JSON_THROW_ON_ERROR);
        $recommended = array_column($manifest['recommends'] ?? [], 'min_version', 'plugin');
        $required = array_column($manifest['requires'] ?? [], 'plugin');

        $this->assertSame('2.3.0', $recommended['Harbor'] ?? null);
        $this->assertNotContains('Harbor', $required);
    }

    private static function stripComments(string $css): string
    {
        return preg_replace('~/\*.*?\*/~s', '', $css);
    }
}
