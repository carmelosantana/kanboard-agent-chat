<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\AgentChat\Model\ProjectSettings;
use Kanboard\Plugin\AgentChat\Plugin;

class HarborTokensTest extends Base
{
    private const KIT_TOKENS = [
        'muted', 'card', 'foreground', 'muted-foreground', 'border', 'primary', 'ring',
        'primary-foreground', 'highlight', 'input', 'success', 'warning',
        'destructive-text', 'radius-lg', 'shadow-md',
    ];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $tokens = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($tokens)) {
            $harbor = file_get_contents($tokens);
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('~^\s*--'.$token.'\s*:~m', $harbor);
            }
        }

        $css = $this->css();
        $this->assertDoesNotMatchRegularExpression('~\bvar\(\s*--[\w-]+\s*\)~', $css);
        $kitVar = '~var\(\s*--(?:'.implode('|', self::KIT_TOKENS).')\s*,[^()]*(?:\([^()]*\)[^()]*)*\)~';
        $outsideKitVars = preg_replace($kitVar, 'var()', $css);
        $this->assertDoesNotMatchRegularExpression('~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i', $outsideKitVars);
    }

    public function testKitModulesRequestChatOnChatPages(): void
    {
        $this->container->register(new \Kanboard\ServiceProvider\ApiProvider());
        (new Plugin($this->container))->initialize();
        $this->container['configModel']->save([
            'aiconnector_profiles' => json_encode([['id' => 'p1', 'label' => 'Test', 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5']]),
            'aiconnector_default' => 'p1',
            'aiconnector_key_p1' => 'sk-test-fake-key',
        ]);
        $project = (int) $this->container['projectModel']->create(['name' => 'Website']);
        $member = (int) $this->container['userModel']->create(['username' => 'mia', 'name' => 'Mia']);
        $viewer = (int) $this->container['userModel']->create(['username' => 'vic', 'name' => 'Vic']);
        $this->container['projectUserRoleModel']->addUser($project, $member, Role::PROJECT_MEMBER);
        $this->container['projectUserRoleModel']->addUser($project, $viewer, Role::PROJECT_VIEWER);
        $task = (int) $this->container['taskCreationModel']->create(['project_id' => $project, 'title' => 'Fix the login page']);
        $login = function (int $id): void {
            $this->container['userSession']->initialize($this->container['userModel']->getById($id));
            $this->container['memoryCache']->flush();
        };

        $login($member);
        $this->assertSame(['chat'], $this->modules('RoomController', 'show', 'AgentChat'));
        $this->assertSame(['chat'], $this->modules('DrawerController', 'show', 'AgentChat', $task));
        $this->assertSame(['chat'], $this->modules('TaskViewController', 'show', '', $task), 'the drawer button renders here');
        $this->assertSame([], $this->modules('TaskViewController', 'show', '', 0), 'no task, no button');
        $this->assertSame([], $this->modules('BoardViewController', 'show'));
        $this->assertSame([], $this->modules('ChatSettingsController', 'project', 'AgentChat'));
        $this->assertSame([], $this->modules('RoomController', 'show', 'AnotherPlugin'));

        $login($viewer);
        $this->assertSame([], $this->modules('TaskViewController', 'show', '', $task), 'a viewer gets no drawer button');

        $login($member);
        (new ProjectSettings($this->container, $project))->setBotEnabled(false);
        $this->container['memoryCache']->flush();
        $this->assertSame([], $this->modules('TaskViewController', 'show', '', $task), 'the project bot is off');
    }

    private function modules(string $controller, string $action, string $plugin = '', int $task = 0): array
    {
        unset($this->container['request']);
        $this->container['request'] = new Request(
            $this->container, ['REQUEST_METHOD' => 'GET'], ['controller' => $controller, 'action' => $action, 'plugin' => $plugin] + ($task > 0 ? ['task_id' => $task] : []), [], [], []
        );
        $this->container['router']->dispatch();
        $requested = [];
        $this->container['hook']->merge('kit:modules', $requested, [$this->container['router']->getController(), $this->container['router']->getPlugin() ?: null]);
        return $requested;
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../Template'));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $this->assertDoesNotMatchRegularExpression(
                    "~\sstyle\s*=\s*(?!\"--[\w-]+:\s*<\?=)[\"']~i",
                    file_get_contents($file->getPathname()),
                    $file->getPathname()
                );
            }
        }
    }

    public function testPrivatePaletteAliasesKitTokens(): void
    {
        $vendor = file_get_contents(__DIR__.'/../vendor-chatparts/assets/chatparts.css');
        preg_match('~:root\s*\{([^}]*)\}~', $vendor, $root);
        $defaults = $this->palette($root[1]);
        unset($defaults['--cp-code-bg'], $defaults['--cp-code-text'], $defaults['--cp-mono']);
        $this->assertCount(17, $defaults);

        $css = $this->css();
        $preset = 'html[class*="preset-"]';
        $allowedSelectors = [$preset, $preset.' .cp-dark'];
        $covered = [];
        preg_match_all('~([^{}]+)\{([^{}]*)\}~', $css, $rules, PREG_SET_ORDER);
        foreach ($rules as [, $selectors, $body]) {
            $aliases = $this->palette($body);
            if ($aliases === []) {
                continue;
            }
            $expectedAliases = [
                '--cp-hover' => 'var(--highlight, '.$defaults['--cp-hover'].')',
                '--cp-error' => 'var(--destructive-text, '.$defaults['--cp-error'].')',
            ];
            $this->assertEquals($expectedAliases, array_intersect_key($aliases, $expectedAliases));
            foreach ($defaults as $property => $fallback) {
                $this->assertArrayHasKey($property, $aliases);
                $this->assertMatchesRegularExpression(
                    '~^var\(--(?:'.implode('|', self::KIT_TOKENS).'),\s*'.preg_quote($fallback, '~').'\)$~',
                    $aliases[$property],
                    $property
                );
            }
            $this->assertCount(count($defaults), $aliases);
            foreach (array_map('trim', explode(',', $selectors)) as $selector) {
                $this->assertContains($selector, $allowedSelectors);
                $covered[] = $selector;
            }
        }
        $this->assertEqualsCanonicalizing($allowedSelectors, $covered, 'Each selector must alias --cp-surface and the rest of the chat palette.');
    }

    private function css(): string
    {
        return preg_replace('~/\*.*?\*/~s', '', file_get_contents(__DIR__.'/../Assets/agentchat.css'));
    }

    private function palette(string $body): array
    {
        preg_match_all('~(--cp-[\w-]+)\s*:\s*([^;]+);~', $body, $declarations, PREG_SET_ORDER);
        $palette = [];
        foreach ($declarations as [, $property, $value]) {
            $palette[$property] = trim($value);
        }
        return $palette;
    }
}
