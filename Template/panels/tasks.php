<?php

use ChatParts\View\Notice;
use Kanboard\Plugin\AgentChat\Model\InboxModel;
?>

<?php if ($tasks === []): ?>
    <?= new Notice($host, 'info', t('No open ring tasks.')) ?>
<?php else: ?>
    <ul>
        <?php foreach ($tasks as $task): ?>
            <li>
                <strong><?= $host->escape(t('%s to %s', InboxModel::senderName($task), $task['recipient'])) ?></strong>
                <p><?= $host->escape($task['body_text']) ?></p>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
