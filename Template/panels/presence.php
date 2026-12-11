<?php

use ChatParts\Model\Participant;
use ChatParts\View\Avatar;
?>

<h3 class="agentchat-pane__heading"><?= e('Active sessions') ?></h3>
<?php if ($sessions === []): ?>
    <p class="agentchat-pane__empty"><?= e('No sessions active in the last 5 minutes.') ?></p>
<?php else: ?>
    <ul class="agentchat-pane__list">
        <?php foreach ($sessions as $session): ?>
            <?php
            $userId = (int) $session['user_id'];
            $sessionId = $session['session_id'];
            $isParent = ($parents[$userId] ?? null) === $sessionId;
            $isPrimary = $primary === $userId;
            $isOrchestrator = ($orchestrators[$userId] ?? null) === $sessionId;
            ?>
            <li class="agentchat-pane__item">
                <div class="agentchat-pane__who">
                    <?= new Avatar($host, new Participant('agent', (string) $userId, $session['username'])) ?>
                    <strong><?= $host->escape($session['username']) ?></strong>
                    <?php if ($isParent): ?><span class="agentchat-tag"><?= e('Parent') ?></span><?php endif ?>
                    <?php if ($isPrimary): ?><span class="agentchat-tag"><?= e('Primary agent') ?></span><?php endif ?>
                    <?php if ($isOrchestrator): ?><span class="agentchat-tag"><?= e('Orchestrator') ?></span><?php endif ?>
                </div>
                <code class="agentchat-pane__code"><?= $host->escape($sessionId) ?></code>
                <?php if ($can_operate && array_key_exists($userId, $orchestrators)): ?>
                    <form method="post" class="agentchat-pane__actions" data-session-action>
                        <?= $host->csrfField() ?>
                        <input type="hidden" name="user_id" value="<?= $userId ?>">
                        <input type="hidden" name="session" value="<?= $host->escape($sessionId) ?>">
                        <?php foreach ([
                            'switch' => $isParent ? null : t('Switch'),
                            'makePrimary' => $isPrimary ? null : t('Make primary'),
                            'makeOrchestrator' => $isOrchestrator || ! $can_orchestrate ? null : t('Make orchestrator'),
                        ] as $action => $label): ?>
                            <?php if ($label !== null): ?>
                                <button type="submit" class="btn" formaction="<?= $this->url->href('PanelController', $action, ['plugin' => 'AgentChat', 'project_id' => $project_id]) ?>"><?= $host->escape($label) ?></button>
                            <?php endif ?>
                        <?php endforeach ?>
                        <span role="status"></span>
                    </form>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>

<h3 class="agentchat-pane__heading"><?= e('Project parent slots') ?></h3>
<?php if ($slots === []): ?>
    <p class="agentchat-pane__empty"><?= e('No parent slots claimed.') ?></p>
<?php else: ?>
    <ul class="agentchat-pane__list">
        <?php foreach ($slots as $slot): ?>
            <li class="agentchat-pane__item">
                <div class="agentchat-pane__who">
                    <strong><?= $host->escape($slot['username']) ?></strong>
                    <span class="agentchat-pane__meta">
                        <?php if ($slot['fresh']): ?>
                            <?= e('Reclaim at') ?>
                            <time datetime="<?= gmdate(DATE_ATOM, $slot['reclaim_at']) ?>"><?= $host->escape($this->dt->datetime($slot['reclaim_at'])) ?></time>
                        <?php else: ?>
                            <?= e('Reclaimable now') ?>
                        <?php endif ?>
                    </span>
                </div>
                <code class="agentchat-pane__code"><?= $host->escape($slot['session_id']) ?></code>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
