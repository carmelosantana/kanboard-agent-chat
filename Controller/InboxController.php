<?php

namespace Kanboard\Plugin\AgentChat\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;

class InboxController extends BaseController
{
    private function ownerId(): int
    {
        $owner = (int) $this->userSession->getId();
        if ($owner < 1 || !isset($this->container['bosun'])) {
            throw new AccessForbiddenException();
        }
        return $owner;
    }

    public function index(): void
    {
        $owner = $this->ownerId();
        $this->hook->on('template:layout:css', ['template' => 'plugins/AgentChat/Assets/inbox.css']);
        $this->response->html($this->helper->layout->app('AgentChat:inbox/index', [
            'title' => t('Bosun Inbox'),
            'inbox' => $this->container['bosun']->inbox($owner),
            'selected' => $this->request->getIntegerParam('project_id'),
        ]));
    }

    public function change(): void
    {
        $owner = $this->ownerId();
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        $operation = $this->request->getRawValue('operation');
        $fields = match ($operation) {
            'create' => [],
            'bind' => ['agent_id'],
            'watch' => ['project_id', 'zone', 'hour'],
            'pause', 'resume', 'scan', 'remove' => ['watch_id'],
            'dismiss', 'snooze' => ['finding_id'],
            default => throw new AccessForbiddenException(),
        };
        $values = [];
        foreach ($fields as $field) {
            $value = $this->request->getRawValue($field);
            if (!is_string($value)) {
                throw new AccessForbiddenException();
            }
            $values[$field] = $value;
        }

        $params = ['plugin' => 'AgentChat'];
        if (!$this->container['bosun']->change($owner, $operation, $values)) {
            $this->flash->failure(t('Bosun could not complete that request. Check access and try again.'));
        } elseif (!in_array($operation, ['create', 'bind', 'remove'], true)) {
            $selected = $values['project_id'] ?? $this->request->getRawValue('selected');
            if (is_string($selected) && ctype_digit($selected)) {
                $params['project_id'] = (int) $selected;
            }
        }
        $this->response->redirect($this->helper->url->to('InboxController', 'index', $params));
    }
}
