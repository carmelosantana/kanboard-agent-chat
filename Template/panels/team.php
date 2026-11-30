<?php

use ChatParts\Model\Participant;
use ChatParts\View\Avatar;
use ChatParts\View\Notice;
?>

<?php if ($agents === []): ?>
    <?= new Notice($host, 'info', t('No agents on the roster.')) ?>
<?php else: ?>
    <ul class="cp-rail__list">
        <?php foreach ($agents as $id => $agent): ?>
            <li class="cp-rail__item">
                <?= new Avatar($host, new Participant('agent', (string) $id, $agent['username'])) ?>
                <strong><?= $host->escape($agent['username']) ?></strong>
                <span><?= $host->escape($agent['kind']) ?></span>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
