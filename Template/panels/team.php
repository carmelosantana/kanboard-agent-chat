<?php

use ChatParts\Model\Participant;
use ChatParts\View\Avatar;
?>

<?php if ($agents === []): ?>
    <p class="agentchat-pane__empty"><?= e('No agents on the roster.') ?></p>
<?php else: ?>
    <ul class="agentchat-pane__list">
        <?php foreach ($agents as $id => $agent): ?>
            <li class="agentchat-pane__item">
                <div class="agentchat-pane__who">
                    <?= new Avatar($host, new Participant('agent', (string) $id, $agent['username'])) ?>
                    <strong><?= $host->escape($agent['username']) ?></strong>
                    <span class="agentchat-tag"><?= $host->escape($agent['kind']) ?></span>
                </div>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
