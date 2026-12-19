<?php

require_once 'tests/units/Base.php';

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\BulkProjectDelete\Plugin;
use KanboardTests\units\Base;

class McpTest extends Base
{
    private const TABLES = ['projects', 'tasks', 'subtasks', 'comments', 'task_has_files', 'project_has_files', 'settings'];

    private Plugin $plugin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plugin = new Plugin($this->container);
        $this->signIn(Role::APP_ADMIN);
    }

    /** Catches a renamed handler, a stale version, text over the contract's client limits and a lost read-only flag. */
    public function testManifestFollowsTheContract(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
        $plugin = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('BulkProjectDelete', $manifest['plugin']);
        $this->assertSame($plugin['version'], $manifest['version']);
        $this->assertSame($plugin['version'], $this->plugin->getPluginVersion());
        $this->assertSame('0.7.0', array_column($plugin['recommends'], 'min_version', 'plugin')['McpServer'] ?? null);
        $this->assertNotContains('McpServer', array_column($plugin['requires'] ?? [], 'plugin'));

        $this->assertSame(['bulkdelete_preview'], array_column($manifest['tools'], 'name'));
        [$tool] = $manifest['tools'];
        $this->assertLessThanOrEqual(32, strlen($tool['name']));
        $this->assertMatchesRegularExpression('/^[A-Z][A-Za-z ]{1,63}$/D', $tool['title']);
        $this->assertSame(['admin'], $tool['profiles']);
        $this->assertTrue($tool['annotations']['readOnlyHint']);
        $this->assertTrue($tool['readTokens']);

        $this->assertGreaterThanOrEqual(200, strlen($tool['description']));
        $this->assertLessThanOrEqual(600, strlen($tool['description']));
        $this->assertLessThan(250, strpos($tool['description'], '. '));
        $sentences = count(preg_split('/(?<=\.) (?=[A-Z])/', $tool['description']));
        $this->assertGreaterThanOrEqual(2, $sentences);
        $this->assertLessThanOrEqual(5, $sentences);
        $this->assertStringContainsString('Bulk Project Delete', $tool['description']);

        $handlers = $this->plugin->getMcpHandlers();
        $this->assertSame(array_keys($handlers), array_column($tool['actions'], 'handler'));
        $this->assertContainsOnlyInstancesOf(Closure::class, $handlers);
        foreach ($tool['actions'] as $action) {
            $this->assertStringContainsString($action['name'], $tool['description']);
            foreach ([...$action['params']['required'], ...$action['params']['optional']] as $argument) {
                $this->assertArrayHasKey($argument, $tool['argumentSchemas']);
            }
        }
        foreach ($tool['argumentSchemas'] as $schema) {
            $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''));
        }
        $this->assertLessThan(4000, strlen(json_encode($tool['argumentSchemas'])));
    }

    public static function roles(): array
    {
        return ['signed out' => [null], 'user' => [Role::APP_USER], 'manager' => [Role::APP_MANAGER]];
    }

    /**
     * Catches a missing admin check, and one that accepts managers.
     *
     * @dataProvider roles
     */
    public function testOnlyAnAdminMayCall(?string $role): void
    {
        $project = $this->project('Private');
        $this->signIn($role);
        $this->expectException(AccessDeniedException::class);
        $this->impact([$project]);
    }

    public static function refused(): array
    {
        return [
            'an empty list' => [[]],
            '51 ids' => [array_fill(0, 51, 1)],
            'zero' => [[1, 0]],
            'a negative id' => [[1, -1]],
        ];
    }

    /**
     * Catches a dropped limit and bad ids that are skipped instead of refused.
     *
     * @dataProvider refused
     */
    public function testBadIdListsAreRefused(array $ids): void
    {
        $this->assertSame(1, $this->project('First'));
        $this->expectException(InvalidArgumentException::class);
        $this->impact($ids);
    }

    /** Catches a write, duplicates counted twice, unknown ids in the link and an uncapped name. */
    public function testImpactCountsOnceReportsUnknownIdsAndWritesNothing(): void
    {
        $one = $this->project('One');
        $two = $this->project(str_repeat('é', 250));
        $this->container['taskCreationModel']->create(['project_id' => $one, 'title' => 'Task']);
        $this->applicationUrl('https://kanboard.example/');
        $before = $this->snapshot();

        $result = $this->impact([$one, 999, $one, $two]);

        $this->assertSame($before, $this->snapshot());
        $this->assertSame([$one, $two], array_column($result['projects'], 'id'));
        $this->assertSame([1, 0], array_column($result['projects'], 'tasks'));
        $this->assertSame(200, mb_strlen($result['projects'][1]['name']));
        $this->assertSame(1, $result['totals']['tasks']);
        $this->assertSame([999], $result['not_found']);
        $this->assertStringStartsWith('https://kanboard.example/', $result['confirm_url']);
        parse_str(parse_url($result['confirm_url'], PHP_URL_QUERY), $query);
        $this->assertSame([(string) $one, (string) $two], array_values($query['project_ids']));
        $this->assertSame(['BulkDeleteController', 'confirm', 'BulkProjectDelete'], [$query['controller'], $query['action'], $query['plugin']]);
    }

    /** Core falls back to http://localhost/, which would send a person to the wrong host. */
    public function testLinkIsRelativeWithoutAnApplicationUrl(): void
    {
        $this->applicationUrl('');
        $this->assertStringNotContainsString('localhost', $this->impact([$this->project('One')])['confirm_url']);
    }

    /** Catches a link to a page with nothing to confirm. */
    public function testNoLinkWhenNoProjectExists(): void
    {
        $result = $this->impact([999]);
        $this->assertSame([], $result['projects']);
        $this->assertArrayNotHasKey('confirm_url', $result);
    }

    private function impact(array $ids): array
    {
        return $this->plugin->getMcpHandlers()['previewImpact'](['project_ids' => $ids]);
    }

    private function project(string $name): int
    {
        return $this->container['projectModel']->create(['name' => $name]);
    }

    private function signIn(?string $role): void
    {
        session_set('user', $role === null ? [] : ['id' => 1, 'username' => 'someone', 'role' => $role]);
    }

    private function applicationUrl(string $url): void
    {
        $this->container['configModel']->save(['application_url' => $url]);
        $this->container['memoryCache']->flush();
    }

    private function snapshot(): string
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = $this->container['db']->table($table)->findAll();
        }

        return json_encode($rows);
    }
}
