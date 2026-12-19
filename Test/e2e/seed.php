<?php
// Run by mcp.sh inside the throwaway container. Prints ids and tokens as JSON.
require '/var/www/app/app/common.php';
$password = bin2hex(random_bytes(8));
$member = $container['userModel']->create(['username' => 'member', 'password' => $password]);
$container['configModel']->save(['application_url' => getenv('ORIGIN')]);
$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']);
$issue = static fn (string $username, int $id, string $scope): string => $username.':'.$tokens->issue($id, 'live', $scope, null)['token'];
$project = static fn (string $name): int => $container['projectModel']->create(['name' => $name], 1, true);

$source = $project('Source');
$container['tagModel']->create($source, 'urgent');
$container['tagModel']->create($source, 'later');
$container['categoryModel']->create(['project_id' => $source, 'name' => 'Bugs']);
$container['swimlaneModel']->create($source, 'Support');
// The action needs a column that the targets only get from the same copy.
$container['actionModel']->create([
    'project_id' => $source, 'event_name' => 'task.move.column', 'action_name' => '\Kanboard\Action\TaskEmail',
    'params' => ['column_id' => $container['columnModel']->create($source, 'Review'), 'user_id' => 0, 'subject' => 'private-subject'],
]);

$targets = [$project('Target one'), $project('Target two')];
$shipped = $container['columnModel']->create($targets[0], 'Shipped');
$closed = $container['taskCreationModel']->create(['project_id' => $targets[0], 'title' => 'closed work', 'column_id' => $shipped]);
$container['taskStatusModel']->close($closed);

echo json_encode([
    'source' => $source, 'targets' => $targets, 'closed' => $closed,
    'password' => $password,
    'admin' => $issue('admin', 1, 'write'),
    'reader' => $issue('admin', 1, 'read'),
    'user' => $issue('member', $member, 'write'),
]);
