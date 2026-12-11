<?php

use ChatParts\View\Drawer;

$tabs = ['presence' => t('Presence'), 'tasks' => t('Tasks'), 'leases' => t('Leases'), 'team' => t('Team')];
$base = $this->url->dir();

ob_start();
?>
<div role="tablist" aria-label="<?= e('Room panels') ?>" class="agentchat-panels__tabs">
    <?php foreach ($tabs as $tab => $label): ?>
        <button type="button" class="btn" role="tab" id="agentchat-tab-<?= $tab ?>"
                aria-controls="agentchat-panel-<?= $tab ?>" aria-selected="false" tabindex="-1"
                data-url="<?= $this->url->href('PanelController', 'show', ['plugin' => 'AgentChat', 'project_id' => $project['id'], 'tab' => $tab]) ?>"><?= $host->escape($label) ?></button>
    <?php endforeach ?>
</div>
<?php foreach ($tabs as $tab => $label): ?>
    <div role="tabpanel" id="agentchat-panel-<?= $tab ?>" aria-labelledby="agentchat-tab-<?= $tab ?>"
         class="cp-response agentchat-panels__panel" tabindex="0" hidden></div>
<?php endforeach ?>
<?php $body = ob_get_clean(); ?>

<div class="agentchat-panels" data-agentchat-panels="<?= $host->escape($base.'agentchat.panels.'.$host->viewerId()) ?>"
     data-loading="<?= e('Loading…') ?>" data-error="<?= e('Could not load this panel.') ?>"
     data-action-error="<?= e('Could not update this session.') ?>"
     data-skills-url="<?= $this->url->href('PanelController', 'skills', ['plugin' => 'AgentChat', 'project_id' => $project['id']]) ?>"
     data-skills-label="<?= e('Skills') ?>">
    <button type="button" class="btn agentchat-panels__toggle" data-panel-toggle aria-expanded="false" aria-controls="cp-drawer" hidden><i class="fa fa-columns" aria-hidden="true"></i><?= e('Room panels') ?></button>
    <div class="agentchat-panels__pane" data-panel-drawer hidden>
        <?= new Drawer($host, t('Room panels'), '', $body) ?>
    </div>
</div>
<script defer src="<?= $host->escape($base.'plugins/AgentChat/Assets/panels.js') ?>"></script>
