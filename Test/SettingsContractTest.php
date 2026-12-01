<?php
require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\AgentChat\Controller\ChatSettingsController;
use Kanboard\Plugin\AgentChat\Model\AiGate;
use Kanboard\Plugin\AgentChat\Model\LimitsSettings;
use Kanboard\Plugin\AgentChat\Model\ProjectSettings;
use Kanboard\Plugin\AgentChat\Plugin;
use Kanboard\ServiceProvider\ApiProvider;
use KanboardTests\units\Base;

class SettingsContractTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->container->register(new ApiProvider());
        (new Plugin($this->container))->initialize();
    }

    public function testLimitsPageRendersTheSettingsContract(): void
    {
        $this->route('ChatSettingsController', 'limits', 'AgentChat');
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));
        $defaults = (new LimitsSettings($this->container))->values();
        $values = array_map(static fn (int $default): string => (string) ($default + 1), $defaults);
        $this->assertTrue($this->container['configModel']->save($values));
        $this->container['memoryCache']->flush();

        $html = $this->renderSettings('limits');

        $this->assertSettingsContract($html, 'split', '#config-section .sidebar-content');

        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $page = $document->querySelector('#config-section .sidebar-content [data-slot="settings-page"]');
        $intro = $page->querySelector('[data-slot="settings-intro"]');
        $this->assertNotNull($intro);
        $this->assertStringContainsString('PHP-FPM pm.max_children', $intro->textContent);
        $form = $page->querySelector('form[data-settings-form]');
        $this->assertSame('post', $form->getAttribute('method'));
        $this->assertNotNull($form->querySelector('input[name="csrf_token"]'));
        $this->assertSame('All changes saved', trim($form->querySelector('[data-part="state"]')->textContent));
        $this->assertSame('Discard', trim($form->querySelector('button[data-action="discard"]')->textContent));

        $sections = $form->querySelectorAll('[data-slot="settings-section"]');
        $this->assertCount(1, $sections);
        $section = $sections->item(0);
        $this->assertSame('Project bot', trim($section->querySelector('h3')->textContent));
        $rows = $section->querySelectorAll('[data-slot="setting"]');
        $this->assertCount(count(LimitsSettings::FIELDS), $rows);
        $units = [LimitsSettings::MAX_RUN_SECONDS => 'seconds', LimitsSettings::MAX_RESPONSE_BYTES => 'bytes'];
        foreach (array_keys(LimitsSettings::FIELDS) as $index => $key) {
            $row = $rows->item($index);
            $this->assertSame($key === LimitsSettings::MAX_RESPONSE_BYTES ? 'sm' : 'xs', $row->getAttribute('data-width'));
            $input = $row->querySelector('input[type="number"][name="'.$key.'"]');
            $this->assertNotNull($input);
            $this->assertSame($values[$key], $input->getAttribute('value'));
            $label = $row->querySelector('label');
            $this->assertNotNull($label);
            $this->assertSame($input->getAttribute('id'), $label->getAttribute('for'));
            $description = $row->querySelector('[data-part="desc"]');
            $this->assertStringContainsString('Default: '.$defaults[$key].'.', $description->textContent);
            $this->assertStringContainsString('At least 1.', $description->textContent);
            $this->assertSame($description->getAttribute('id'), $input->getAttribute('aria-describedby'));
            $unit = $row->querySelector('[data-part="with-unit"]');
            if (isset($units[$key])) {
                $this->assertNotNull($unit);
                $this->assertTrue($unit->contains($input));
                $this->assertSame($units[$key], trim($unit->textContent));
            } else {
                $this->assertNull($unit);
            }
        }
    }

    public function testProjectPageRendersTheScopedSettingsContract(): void
    {
        $projectId = (int) $this->container['projectModel']->create(['name' => 'Website']);
        $managerId = (int) $this->container['userModel']->create(['username' => 'mona']);
        $this->container['projectUserRoleModel']->addUser($projectId, $managerId, Role::PROJECT_MANAGER);
        $this->container['userSession']->initialize($this->container['userModel']->getById($managerId));
        $this->container[AiGate::CONNECTOR_OVERRIDE] = false;
        $settings = new ProjectSettings($this->container, $projectId);
        $settings->setBotEnabled(true);
        $settings->setAskRole('everyone');
        $settings->setBotImages(true);
        $this->route('ChatSettingsController', 'project', 'AgentChat', ['project_id' => $projectId]);

        $html = $this->renderSettings('project');
        $this->assertSettingsContract($html, 'split', '.sidebar-content', 'project');

        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $page = $document->querySelector('.sidebar-content [data-slot="settings-page"]');
        $intro = $page->querySelector('[data-slot="settings-intro"] .alert');
        $this->assertNotNull($intro);
        $this->assertStringContainsString('The project bot is unavailable', $intro->textContent);
        $form = $page->querySelector('form[data-settings-form]');
        $this->assertSame('post', $form->getAttribute('method'));
        $this->assertNotNull($form->querySelector('input[name="csrf_token"]'));
        $this->assertSame('All changes saved', trim($form->querySelector('[data-part="state"]')->textContent));
        $this->assertSame('Discard', trim($form->querySelector('button[data-action="discard"]')->textContent));

        $sections = $form->querySelectorAll('[data-slot="settings-section"]');
        $this->assertCount(1, $sections);
        $section = $sections->item(0);
        $this->assertSame('agentchat-project-bot-settings', $section->id);
        $this->assertSame('Project bot', trim($section->querySelector('h3')->textContent));

        $rows = $section->querySelectorAll('[data-slot="setting"]');
        $fields = [
            ['bot_enabled', 'Project bot', 'Answers @bot in the chat and in the task drawer.'],
            ['ask_role', 'Who may ask the bot', 'Viewers can only ask when this is set to Everyone.'],
            ['bot_images', 'Send images to the bot', 'Images always stay in the chat for people; with this off the bot answers from the text alone.'],
        ];
        $this->assertCount(count($fields), $rows);
        foreach ($fields as $index => [$name, $label, $help]) {
            $row = $rows->item($index);
            $field = $row->querySelector('[data-part="control"] [name="'.$name.'"]');
            $this->assertNotNull($field);
            $this->assertSame($label, trim($row->querySelector('label')->textContent));
            $this->assertSame($field->id, $row->querySelector('label')->getAttribute('for'));
            $desc = $row->querySelector('[data-part="desc"]');
            $this->assertSame($help, trim($desc->textContent));
            $this->assertSame($desc->id, $field->getAttribute('aria-describedby'));
            $error = $row->querySelector('[data-part="error"]');
            $this->assertNotNull($error);
            $this->assertTrue($error->hasAttribute('hidden'));
            $this->assertSame('', trim($error->textContent));
            if ($name === 'ask_role') {
                $this->assertSame('md', $row->getAttribute('data-width'));
                $this->assertSame('select', $field->localName);
                $this->assertNotNull($field->querySelector('option[value="everyone"][selected]'));
            } else {
                $this->assertSame('toggle', $row->getAttribute('data-kind'));
                $this->assertSame('input', $field->localName);
                $this->assertSame('checkbox', $field->getAttribute('type'));
                $this->assertSame('switch', $field->getAttribute('role'));
                $this->assertSame('switch', $field->getAttribute('data-slot'));
                $this->assertSame('1', $field->getAttribute('value'));
                $this->assertTrue($field->hasAttribute('checked'));
            }
        }
    }

    public function testKitModulesRequestSettingsOnlyForTheSettingsController(): void
    {
        $this->assertSame(['settings'], $this->modules('ChatSettingsController', 'limits', 'AgentChat'));
        $this->assertSame(['settings'], $this->modules('ChatSettingsController', 'saveLimits', 'AgentChat'));
        $this->assertSame(['settings'], $this->modules('ChatSettingsController', 'project', 'AgentChat'));
        $this->assertSame(['settings'], $this->modules('ChatSettingsController', 'saveProject', 'AgentChat'));
        $this->assertSame([], $this->modules('ChatSettingsController', 'unknown', 'AgentChat'));
        $this->assertSame(['chat'], $this->modules('RoomController', 'show', 'AgentChat'), 'the chat page asks for the chat module, not settings');
        $this->assertSame([], $this->modules('DashboardController', 'show'));
        $this->assertSame([], $this->modules('ChatSettingsController', 'limits', 'AnotherPlugin'));
        $this->assertSame([], $this->modules('ChatSettingsController', 'project', 'AnotherPlugin'));
    }

    private function renderSettings(string $action): string
    {
        $html = '';
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('html')->willReturnCallback(
            function (string $body, int $status) use (&$html): void {
                $this->assertSame(200, $status);
                $html = $body;
            }
        );
        $this->container['response'] = $response;
        (new ChatSettingsController($this->container))->$action();
        return $html;
    }

    private function modules(string $controller, string $action, string $plugin = ''): array
    {
        $this->route($controller, $action, $plugin);
        $router = $this->container['router'];
        $requested = [];
        $this->container['hook']->merge('kit:modules', $requested, [$router->getController(), $router->getPlugin() ?: null]);
        return $requested;
    }

    private function route(string $controller, string $action, string $plugin, array $query = []): void
    {
        unset($this->container['request']);
        $this->container['request'] = new Request(
            $this->container, ['REQUEST_METHOD' => 'GET'], compact('controller', 'action', 'plugin') + $query, [], [], []
        );
        $this->container['router']->dispatch();
    }

    private function assertSettingsContract(string $html, string $layout, string $contentSelector, ?string $scope = null): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertContains($layout, ['split', 'indexed']);
        $this->assertSame($layout, $page->getAttribute('data-layout'));
        if ($scope === null) {
            $this->assertFalse($page->hasAttribute('data-scope'));
        } else {
            $this->assertSame($scope, $page->getAttribute('data-scope'));
        }

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertTrue($page->contains($form));
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        $this->assertCount(1, $bars);
        $bar = $bars->item(0);
        $this->assertTrue($form->contains($bar));
        $this->assertTrue($bar->classList->contains('form-actions'));
        $submit = $bar->querySelector('button[type="submit"]');
        $this->assertNotNull($submit);
        $this->assertSame('Save', trim($submit->textContent));

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $width = $setting->getAttribute('data-width');
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($width, ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $id = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($id), 'Missing control for label targeting ' . $id);
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }
}
