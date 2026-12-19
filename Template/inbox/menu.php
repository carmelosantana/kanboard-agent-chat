<?php if ($bosunAvailable): ?>
    <li><?= $this->url->link('<i class="fa fa-inbox fa-fw"></i>'.t('Bosun Inbox'), 'InboxController', 'index', ['plugin' => 'AgentChat']) ?></li>
<?php endif ?>
