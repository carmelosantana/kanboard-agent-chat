<?php

use ChatParts\View\Notice;
use ChatParts\View\PresenceList;
?>

<h3><?= e('Active sessions') ?></h3>
<?php if ($sessions === []): ?>
    <?= new Notice($host, 'info', t('No sessions active in the last 5 minutes.')) ?>
<?php else: ?>
    <?= new PresenceList($host, ['agents' => array_map(static fn (array $session) => [
        'id' => (string) $session['user_id'],
        'name' => $session['username'].' · '.$session['session_id'],
        'online' => true,
    ], $sessions)]) ?>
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
