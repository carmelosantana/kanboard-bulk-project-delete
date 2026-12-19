<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\BulkProjectDelete\Controller\BulkDeleteController;
use Kanboard\Plugin\BulkProjectDelete\Model\ProjectImpactModel;
use KanboardTests\units\Base;

/** What deleting a project would destroy: the counts, and the page that shows them. */
class ConfirmImpactTest extends Base
{
    protected function tearDown(): void
    {
        unset($_GET['project_ids']);
        parent::tearDown();
    }

    // ── ProjectImpactModel ───────────────────────────────────────────────────

    /** Catches a missing join condition (counts bleeding between projects), a lost file table and a wrong order. */
    public function testCountsMatchTheSeededDataPerProject(): void
    {
        $full = $this->seedProject('Full', 2);
        $small = $this->seedProject('Small', 1);

        $impact = $this->impact([$small, $full]);

        $this->assertSame([
            ['id' => $small, 'name' => 'Small', 'tasks' => 1, 'subtasks' => 2, 'comments' => 1, 'files' => 2, 'bytes' => 3072],
            ['id' => $full, 'name' => 'Full', 'tasks' => 2, 'subtasks' => 4, 'comments' => 2, 'files' => 3, 'bytes' => 4096],
        ], $impact['rows']);
        $this->assertSame(['tasks' => 3, 'subtasks' => 6, 'comments' => 3, 'files' => 5, 'bytes' => 7168], $impact['totals']);
        $this->assertSame([], $impact['not_found']);
    }

    /** Regression: an empty project once reported the totals of the whole database. */
    public function testEmptyProjectIsZeroWhileOthersHaveData(): void
    {
        $this->seedProject('Full', 2);
        $empty = $this->container['projectModel']->create(['name' => 'Empty']);

        $this->assertSame(
            [['id' => $empty, 'name' => 'Empty', 'tasks' => 0, 'subtasks' => 0, 'comments' => 0, 'files' => 0, 'bytes' => 0]],
            $this->impact([$empty])['rows']
        );
    }

    /** Catches closed tasks being left out: deleting a project destroys them too. */
    public function testClosedTasksCount(): void
    {
        $project = $this->seedProject('Closed', 1);
        $this->container['db']->table('tasks')->eq('project_id', $project)->update(['is_active' => 0]);

        $this->assertSame(1, $this->impact([$project])['rows'][0]['tasks']);
    }

    /** Catches an unknown id that is dropped silently, and an empty list that matches every project. */
    public function testUnknownIdsAreReportedAndAnEmptyListIsEmpty(): void
    {
        $project = $this->seedProject('Known', 1);

        $impact = $this->impact([999, $project]);
        $this->assertSame([$project], array_column($impact['rows'], 'id'));
        $this->assertSame([999], $impact['not_found']);

        $zero = ['tasks' => 0, 'subtasks' => 0, 'comments' => 0, 'files' => 0, 'bytes' => 0];
        $this->assertSame(['rows' => [], 'totals' => $zero, 'not_found' => []], $this->impact([]));
    }

    /** The web selection has no limit. Catches ids sent to the database in one list, and chunks that overwrite each other. */
    public function testALongListIsCountedInChunks(): void
    {
        $first = $this->seedProject('First', 1);
        $last = $this->seedProject('Last', 1);

        $impact = $this->impact([$first, ...range(100000, 101200), $last]);

        $this->assertSame([$first, $last], array_column($impact['rows'], 'id'));
        $this->assertSame(2, $impact['totals']['tasks']);
        $this->assertCount(1201, $impact['not_found']);
    }

    // ── confirm() ────────────────────────────────────────────────────────────

    public static function roles(): array
    {
        return ['signed out' => [null], 'user' => [Role::APP_USER], 'manager' => [Role::APP_MANAGER]];
    }

    /**
     * Catches a missing admin check on either method.
     *
     * @dataProvider roles
     */
    public function testConfirmIsForAdminsOnly(?string $role): void
    {
        foreach (['GET', 'POST'] as $method) {
            try {
                $this->confirm($method, [$this->seedProject("Secret $method", 1)], $role);
                $this->fail("$method was allowed");
            } catch (AccessForbiddenException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** Catches a link that opens a bare fragment, or a page whose button can never be enabled. */
    public function testGetRendersAFullPageWithAWiredGate(): void
    {
        $project = $this->seedProject('Linked <b>', 1);
        $page = $this->confirm('GET', [$project, 999]);

        $this->assertNotNull($page->querySelector('head title'));
        $this->assertNotNull($page->querySelector('header'));
        $this->assertNotNull($page->querySelector('.js-bpd-bulk-select'), 'Nothing would enable the button');
        $this->assertNull($page->querySelector('#bpd-toggle'));
        $this->assertTrue($page->querySelector('#bpd-submit-btn')->hasAttribute('disabled'));
        $this->assertNotNull($page->querySelector('#bpd-confirm-form input[name="csrf_token"]'));
        $this->assertSame('1', $page->querySelector('input[name="project_count"]')->getAttribute('value'));
        $this->assertSame((string) $project, $page->querySelector('input[name="project_ids[]"]')->getAttribute('value'));
        $this->assertStringContainsString('Linked <b>', $page->querySelector('.bpd-impact-table tbody')->textContent);
    }

    /** Catches a layout inside the modal, and a second component that would bind the list's buttons twice. */
    public function testPostStillReturnsTheFragment(): void
    {
        $page = $this->confirm('POST', [$this->seedProject('Selected', 1)]);

        $this->assertNull($page->querySelector('title'));
        $this->assertNull($page->querySelector('header'));
        $this->assertNull($page->querySelector('.js-bpd-bulk-select'));
        $this->assertNotNull($page->querySelector('#bpd-confirm-form'));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function impact(array $ids): array
    {
        return (new ProjectImpactModel($this->container))->forProjects($ids);
    }

    private function confirm(string $method, array $ids, ?string $role = Role::APP_ADMIN): \Dom\HTMLDocument
    {
        session_set('user', $role === null ? [] : ['id' => 1, 'username' => 'admin', 'name' => '', 'email' => '', 'avatar_path' => '', 'language' => '', 'timezone' => '', 'role' => $role]);
        $_GET['project_ids'] = $method === 'GET' ? array_map('strval', $ids) : [];
        unset($this->container['request'], $this->container['response']);
        $this->container['request'] = new Request(
            $this->container,
            ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/index.php', 'PHP_SELF' => '/index.php', 'SCRIPT_NAME' => '/index.php'],
            [],
            $method === 'POST' ? ['project_ids' => array_map('strval', $ids)] : []
        );
        $html = '';
        $this->container['response'] = $this->createMock(Response::class);
        $this->container['response']->method('html')->willReturnCallback(function (string $body) use (&$html): void {
            $html = $body;
        });
        (new BulkDeleteController($this->container))->confirm();
        $this->assertNotSame('', $html);

        return \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }

    /** Per task: 2 subtasks, 1 comment and a 1024 byte file. Per project: one 2048 byte file. */
    private function seedProject(string $name, int $tasks): int
    {
        $db = $this->container['db'];
        $project = $this->container['projectModel']->create(['name' => $name]);
        for ($i = 1; $i <= $tasks; $i++) {
            $task = $this->container['taskCreationModel']->create(['project_id' => $project, 'title' => "$name $i"]);
            foreach (['a', 'b'] as $title) {
                $this->container['subtaskModel']->create(['task_id' => $task, 'title' => $title]);
            }
            $this->container['commentModel']->create(['task_id' => $task, 'user_id' => 1, 'comment' => 'Hello']);
            $db->table('task_has_files')->insert(['task_id' => $task, 'name' => 'a.txt', 'path' => "t/$task", 'is_image' => 0, 'size' => 1024]);
        }
        $db->table('project_has_files')->insert([
            'project_id' => $project, 'name' => 'b.pdf', 'path' => "p/$project", 'is_image' => 0, 'size' => 2048, 'user_id' => 1, 'date' => time(),
        ]);

        return $project;
    }
}
