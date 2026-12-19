<?php
namespace Kanboard\Plugin\AgentChat;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\AgentChat\Api\AgentChatKnowledgeProcedure;
use Kanboard\Plugin\AgentChat\Api\AgentChatRoomProcedure;
use Kanboard\Plugin\AgentChat\Helper\KanboardHost;
use Kanboard\Plugin\AgentChat\Model\AccessPolicy;
use Kanboard\Plugin\AgentChat\Model\AiGate;
use Kanboard\Plugin\AgentChat\Model\McpKnowledge;
use Kanboard\Plugin\AgentChat\Model\ProjectModelWithChatFiles;

class Plugin extends Base
{
    public function initialize(): void
    {
        // chatparts UI kit, vendored as a hash-checked copy (scripts/sync-chatparts.sh).
        require_once __DIR__.'/vendor-chatparts/autoload.php';

        $this->route->addRoute('agentchat/inbox', 'InboxController', 'index', 'AgentChat');
        $this->route->addRoute('agentchat/inbox/change', 'InboxController', 'change', 'AgentChat');
        $this->applicationAccessMap->add('InboxController', ['index', 'change'], Role::APP_USER);
        $this->projectAccessMap->add('InboxController', ['index'], Role::PROJECT_VIEWER);
        $this->hook->on('template:header:dropdown', [
            'template' => 'AgentChat:inbox/menu',
            'callable' => fn () => ['bosunAvailable' => isset($this->container['bosun']) && $this->userSession->isLogged()],
        ]);

        $this->route->addRoute('project/:project_id/chat', 'RoomController', 'show', 'AgentChat');
        $this->route->addRoute('agentchat/:project_id/poll', 'RoomController', 'poll', 'AgentChat');
        $this->route->addRoute('agentchat/:project_id/send', 'RoomController', 'send', 'AgentChat');
        $this->route->addRoute('agentchat/:project_id/stop', 'RoomController', 'stop', 'AgentChat');
        $this->route->addRoute('agentchat/:project_id/context', 'RoomController', 'context', 'AgentChat');
        $this->route->addRoute('agentchat/:project_id/panel/switch', 'PanelController', 'switch', 'AgentChat');
        $this->route->addRoute('agentchat/:project_id/panel/primary', 'PanelController', 'makePrimary', 'AgentChat');
        $this->route->addRoute('agentchat/:project_id/panel/orchestrator', 'PanelController', 'makeOrchestrator', 'AgentChat');
        $this->route->addRoute('agentchat/:project_id/panel/:tab', 'PanelController', 'show', 'AgentChat');
        $this->route->addRoute('agentchat/:project_id/skills', 'PanelController', 'skills', 'AgentChat');
        $this->route->addRoute('agentchat/orchestrator', 'PanelController', 'orchestrator', 'AgentChat');
        $this->route->addRoute('agentchat/skills', 'PanelController', 'reportSkills', 'AgentChat');
        $this->applicationAccessMap->add('PanelController', ['orchestrator', 'reportSkills'], Role::APP_PUBLIC);
        // No project_id: the single-use sid names the run, and only its asker can claim it.
        $this->route->addRoute('agentchat/stream', 'StreamController', 'stream', 'AgentChat');
        // Core's middleware asks for a project role first; RoomController applies AccessPolicy on top.
        $this->projectAccessMap->add('RoomController', '*', Role::PROJECT_VIEWER);
        $this->projectAccessMap->add('PanelController', ['show', 'skills'], Role::PROJECT_VIEWER);
        $this->projectAccessMap->add('PanelController', ['switch', 'makePrimary', 'makeOrchestrator'], Role::PROJECT_MANAGER);
        // No project_id in this route: KnowledgeController checks AccessPolicy for the document's project.
        $this->route->addRoute('agentchat/knowledge/:id', 'KnowledgeController', 'show', 'AgentChat');
        // Chat images: FileController checks the file's room, project and private owner.
        $this->route->addRoute('agentchat/file/:id', 'FileController', 'show', 'AgentChat');
        $this->route->addRoute('agentchat/file/:id/thumb', 'FileController', 'thumb', 'AgentChat');
        // The task drawer: DrawerController checks the task's project and the task itself.
        $this->route->addRoute('agentchat/drawer/:task_id', 'DrawerController', 'show', 'AgentChat');
        $this->route->addRoute('agentchat/drawer/:task_id/send', 'DrawerController', 'send', 'AgentChat');
        $this->route->addRoute('agentchat/drawer/:task_id/share', 'DrawerController', 'share', 'AgentChat');
        $this->projectAccessMap->add('DrawerController', '*', Role::PROJECT_VIEWER);
        // Settings: project managers for their project, the app admin for the run limits; the
        // controller checks AccessPolicy::canManage and the app role again.
        $this->route->addRoute('project/:project_id/chat/settings', 'ChatSettingsController', 'project', 'AgentChat');
        $this->route->addRoute('settings/chat', 'ChatSettingsController', 'limits', 'AgentChat');
        $this->projectAccessMap->add('ChatSettingsController', ['project', 'saveProject'], Role::PROJECT_MANAGER);
        $this->applicationAccessMap->add('ChatSettingsController', ['limits', 'saveLimits'], Role::APP_ADMIN);
        $this->hook->on('kit:modules', function (string $controller, ?string $plugin): array {
            if ($plugin === 'AgentChat' && $controller === 'ChatSettingsController') {
                $action = strtolower($this->router->getAction());
                return in_array($action, ['limits', 'savelimits', 'project', 'saveproject'], true) ? ['settings'] : [];
            }
            if ($plugin === 'AgentChat' && in_array($controller, ['RoomController', 'DrawerController'], true)) {
                return ['chat'];
            }
            // The task page carries the drawer only where the "Ask the bot" button renders.
            if (($plugin === null || $plugin === '') && $controller === 'TaskViewController') {
                $task = $this->taskFinderModel->getById($this->request->getIntegerParam('task_id'));
                return !empty($task) && $this->canAskOnTask($task) ? ['chat'] : [];
            }
            return [];
        });
        $this->removeChatFilesWithProjects();
        // AiConnector's model routing picks the bot's profile (AiGate::botProfile); core's hook,
        // so this is harmless without AiConnector.
        $this->hook->on('aiconnector:features', fn () => [
            ['id' => AiGate::FEATURE, 'label' => t('Chat bot'), 'plugin' => 'AgentChat'],
        ]);

        // JSON-RPC: withObject so core wins any name clash (withCallback/withClassAndMethod would shadow core).
        $this->api->getProcedureHandler()->withObject(new AgentChatKnowledgeProcedure($this->container));
        $this->api->getProcedureHandler()->withObject(new AgentChatRoomProcedure($this->container));

        $this->hook->on('template:project-header:view-switcher', [
            'template' => 'AgentChat:project_header/tab',
            'callable' => fn (array $project) => [
                'agentchat_can_view' => (new AccessPolicy($this->container))->canView((int) $this->userSession->getId(), (int) $project['id']),
            ],
        ]);
        $this->hook->on('template:project:sidebar', [
            'template' => 'AgentChat:settings/project_sidebar',
            'callable' => fn (array $project) => [
                'agentchat_can_manage' => (new AccessPolicy($this->container))->canManage((int) $this->userSession->getId(), (int) $project['id']),
            ],
        ]);
        $this->hook->on('template:config:sidebar', ['template' => 'AgentChat:settings/config_sidebar']);
        // "Ask the bot" on the task view, for whoever may ask the bot there now; the button also
        // loads the kit's assets on that page. The kit's CSS, JS and htmx-config meta otherwise
        // load on the chat page only (RoomController::show()).
        $this->hook->on('template:task:sidebar:information', [
            'template' => 'AgentChat:drawer/button',
            'callable' => function (array $task): array {
                $canAsk = $this->canAskOnTask($task);
                if ($canAsk) {
                    (new KanboardHost($this->container))->registerAssets();
                }
                return ['agentchat_can_ask' => $canAsk];
            },
        ]);
    }

    /** The one guard for "Ask the bot" on a task page: the button and the chat kit module both use it. */
    private function canAskOnTask(array $task): bool
    {
        return (new AccessPolicy($this->container))->canAskBot((int) $this->userSession->getId(), (int) $task['project_id']);
    }

    /**
     * Kanboard has no project-removal event: swap in a ProjectModel that also removes the
     * project's chat images, unless another plugin already replaced core's (then the blobs of a
     * removed project stay in storage, and the log says so).
     */
    private function removeChatFilesWithProjects(): void
    {
        if (get_class($this->container['projectModel']) !== \Kanboard\Model\ProjectModel::class) {
            $this->logger->warning('AgentChat: projectModel is replaced by another plugin; chat images are not removed with their project.');
            return;
        }
        unset($this->container['projectModel']);
        $this->container['projectModel'] = static fn ($c) => new ProjectModelWithChatFiles($c);
    }

    /** Handlers behind mcp-tools.json, read by McpServer. Its chat and lease tools are its own. */
    public function getMcpHandlers(): array
    {
        $knowledge = new McpKnowledge($this->container);
        return [
            'searchKnowledge' => $knowledge->search(...),
            'getKnowledge' => $knowledge->get(...),
            'saveKnowledge' => $knowledge->save(...),
        ];
    }

    public function getPluginName(): string        { return 'AgentChat'; }
    public function getPluginDescription(): string { return t('Project chat rooms for people and agents, with an AI project bot.'); }
    public function getPluginAuthor(): string      { return 'Carmelo Santana'; }
    public function getPluginVersion(): string     { return '0.7.0'; }
    public function getPluginHomepage(): string    { return 'https://github.com/carmelosantana/kanboard-agent-chat'; }
    public function getCompatibleVersion(): string { return '>=1.2.47'; }
}
