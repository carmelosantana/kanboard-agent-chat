<?php
// Fixture for mcp.sh: two projects and people of every role, with their MCP tokens. Prints JSON.
require '/var/www/app/app/common.php';

$container['configModel']->save(['application_url' => getenv('APP_URL')]);
$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']);
$out = ['users' => [], 'tokens' => []];
$project = $out['project'] = (int) $container['projectModel']->create(['name' => 'Archive']);
$other = $out['other'] = (int) $container['projectModel']->create(['name' => 'Other']);
foreach (['manager' => 'project-manager', 'member' => 'project-member', 'viewer' => 'project-viewer', 'agent' => 'project-member', 'stranger' => ''] as $name => $role) {
    $password = bin2hex(random_bytes(8));
    $id = (int) $container['userModel']->create(['username' => $name, 'password' => $password]);
    $container['projectUserRoleModel']->addUser($role === '' ? $other : $project, $id, $role ?: 'project-manager');
    $out['users'][$name] = ['id' => $id, 'password' => $password];
    $out['tokens'][$name] = $name.':'.$tokens->issue($id, 'live', 'write', null)['token'];
}
$out['tokens']['reader'] = 'manager:'.$tokens->issue($out['users']['manager']['id'], 'read', 'read', null)['token'];
(new Kanboard\Plugin\Agents\Model\AgentTable($container))->adopt($out['users']['manager']['id'], $out['users']['agent']['id'], 'claude');
echo json_encode($out);
