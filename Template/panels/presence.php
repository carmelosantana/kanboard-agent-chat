<?php

use ChatParts\View\Notice;
use ChatParts\Model\Participant;
use ChatParts\View\Avatar;
?>

<h3><?= e('Active sessions') ?></h3>
<?php if ($sessions === []): ?>
    <?= new Notice($host, 'info', t('No sessions active in the last 5 minutes.')) ?>
<?php else: ?>
    <ul class="cp-rail__list">
        <?php foreach ($sessions as $session): ?>
            <?php
            $userId = (int) $session['user_id'];
            $sessionId = $session['session_id'];
            $isParent = ($parents[$userId] ?? null) === $sessionId;
            $isPrimary = $primary === $userId;
            $isOrchestrator = ($orchestrators[$userId] ?? null) === $sessionId;
            ?>
            <li>
                <div class="cp-rail__item">
                    <?= new Avatar($host, new Participant('agent', (string) $userId, $session['username'])) ?>
                    <strong><?= $host->escape($session['username']) ?></strong>
                    <code><?= $host->escape($sessionId) ?></code>
                </div>
                <?php if ($isParent): ?><span><?= e('Parent') ?></span><?php endif ?>
                <?php if ($isPrimary): ?><span><?= e('Primary agent') ?></span><?php endif ?>
                <?php if ($isOrchestrator): ?><span><?= e('Orchestrator') ?></span><?php endif ?>
                <?php if ($can_operate && array_key_exists($userId, $orchestrators)): ?>
                    <form method="post" data-session-action>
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

<h3><?= e('Project parent slots') ?></h3>
<?php if ($slots === []): ?>
    <?= new Notice($host, 'info', t('No parent slots claimed.')) ?>
<?php else: ?>
    <ul>
        <?php foreach ($slots as $slot): ?>
            <li>
                <strong><?= $host->escape($slot['username']) ?></strong>
                <code><?= $host->escape($slot['session_id']) ?></code><br>
                <?php if ($slot['fresh']): ?>
                    <?= e('Reclaim at') ?>
                    <time datetime="<?= gmdate(DATE_ATOM, $slot['reclaim_at']) ?>"><?= $host->escape($this->dt->datetime($slot['reclaim_at'])) ?></time>
                <?php else: ?>
                    <?= e('Reclaimable now') ?>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
