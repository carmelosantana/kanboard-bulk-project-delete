<?php

namespace Kanboard\Plugin\BulkProjectDelete;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\BulkProjectDelete\Model\McpPreview;

class Plugin extends Base
{
    public function initialize()
    {
        $this->on('app.bootstrap', function (): void {
            if ($this->isBulkDeleteRoute($this->router->getController(), $this->router->getPlugin() ?: null)) {
                $this->hook->on('template:layout:css', ['template' => 'plugins/BulkProjectDelete/Assets/css/bulk-delete.css']);
                $this->hook->on('template:layout:js', ['template' => 'plugins/BulkProjectDelete/Assets/js/bulk-delete.js']);
            }
        });
        $this->hook->on('kit:modules', fn (string $controller, ?string $plugin): array =>
            $this->isBulkDeleteRoute($controller, $plugin) ? ['float'] : []
        );
        $this->helper->hook->attach('template:project-list:menu:after', 'BulkProjectDelete:listing/toolbar');
        $this->route->addRoute('bulk-project-delete/confirm', 'BulkProjectDelete:BulkDeleteController', 'confirm');
        $this->route->addRoute('bulk-project-delete/remove',  'BulkProjectDelete:BulkDeleteController', 'remove');
    }

    private function isBulkDeleteRoute(string $controller, ?string $plugin): bool
    {
        return match ([$controller, $plugin, strtolower($this->router->getAction())]) {
            ['ProjectListController', null, 'show'],
            ['BulkDeleteController', 'BulkProjectDelete', 'confirm'] => true,
            default => false,
        };
    }

    /** Called by McpServer 0.7.0 and later for the tool in mcp-tools.json. */
    public function getMcpHandlers(): array
    {
        return ['previewImpact' => (new McpPreview($this->container))->previewImpact(...)];
    }

    public function getPluginName()        { return 'BulkProjectDelete'; }
    public function getPluginDescription() { return t('Bulk-delete multiple projects in one action.'); }
    public function getPluginAuthor()      { return 'Carmelo Santana'; }
    public function getPluginVersion()     { return '1.3.0'; }
    public function getPluginHomepage()    { return 'https://github.com/carmelosantana/kanboard-bulk-project-delete'; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
}
