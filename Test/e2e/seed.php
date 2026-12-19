<?php
// Run by mcp.sh inside the throwaway container. Prints ids and tokens as JSON.
require '/var/www/app/app/common.php';
$password = bin2hex(random_bytes(8));
$member = $container['userModel']->create(['username' => 'member', 'password' => $password]);
$container['configModel']->save(['application_url' => getenv('ORIGIN')]);
$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']);
$issue = static fn (string $username, int $id, string $scope): string => $username.':'.$tokens->issue($id, 'live', $scope, null)['token'];
$project = static fn (string $name): int => $container['projectModel']->create(['name' => $name], 1, true);

$full = $project('Full');
$tasks = [];
foreach (['one', 'two'] as $title) {
    $tasks[] = $task = $container['taskCreationModel']->create(['project_id' => $full, 'title' => $title]);
    $container['subtaskModel']->create(['task_id' => $task, 'title' => 'step']);
}
$container['commentModel']->create(['task_id' => $tasks[0], 'user_id' => 1, 'comment' => 'Hello']);
$container['db']->table('task_has_files')->insert(['task_id' => $tasks[0], 'name' => 'a.txt', 'path' => 'a', 'is_image' => 0, 'size' => 1024]);
$container['db']->table('project_has_files')->insert([
    'project_id' => $full, 'name' => 'b.txt', 'path' => 'b', 'is_image' => 0, 'size' => 2048, 'user_id' => 1, 'date' => time(),
]);

echo json_encode([
    'full' => $full, 'empty' => $project('Empty'), 'kept' => $project('Kept'), 'listed' => $project('Listed'),
    'password' => $password,
    'admin' => $issue('admin', 1, 'write'),
    'reader' => $issue('admin', 1, 'read'),
    'user' => $issue('member', $member, 'write'),
]);
