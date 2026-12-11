<?php

use Kanboard\Plugin\AgentChat\Model\InboxModel;
?>

<?php if ($tasks === []): ?>
    <p class="agentchat-pane__empty"><?= e('No open ring tasks.') ?></p>
<?php else: ?>
    <ul class="agentchat-pane__list">
        <?php foreach ($tasks as $task): ?>
            <li class="agentchat-pane__item">
                <strong><?= $host->escape(t('%s to %s', InboxModel::senderName($task), $task['recipient'])) ?></strong>
                <p class="agentchat-pane__text"><?= $host->escape($task['body_text']) ?></p>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
