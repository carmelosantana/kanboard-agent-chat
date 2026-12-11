<?php // Searches from the chat page land on the task list. ?>
<?= $this->projectHeader->render($project, 'TaskListController', 'show') ?>
<?php // The shell is the page's grid (agentchat.css): thread and composer, the members rail, the panels' toggle and pane. ?>
<div class="agentchat-shell">
<?= $this->render('AgentChat:panels/panel', ['host' => $host, 'project' => $project]) ?>

<div class="agentchat-room">
    <div class="agentchat-room__main">
        <?= new \ChatParts\View\Conversation($host, $messages, $host->url('poll', ['project_id' => $project['id']]), $afterId) ?>
        <?php if ($messages === []): ?>
            <?php // Shown while the thread is empty (CSS); the first message hides it. ?>
            <div class="agentchat-empty">
                <i class="fa fa-comments-o" aria-hidden="true"></i>
                <p class="agentchat-empty__title"><?= t('No messages yet') ?></p>
                <p class="agentchat-empty__hint"><?= match (true) {
                    ! $canPost => t('Nobody has posted in this room so far.'),
                    $canAsk => t('Say hello, type @ to mention someone, or @bot to ask the project bot.'),
                    default => t('Say hello, or type @ to mention someone.'),
                } ?></p>
            </div>
        <?php endif ?>
        <?php if ($botUnavailable): ?>
            <?= new \ChatParts\View\Notice($host, 'info', t('The project bot is unavailable: AiConnector is missing, too old, or has no AI provider ready. The chat works for people and agents.')) ?>
        <?php endif ?>
        <?php if ($canPost): ?>
            <?php // The wrapper anchors the @ list, which opens above the composer. ?>
            <div class="agentchat-composer">
                <?= new \ChatParts\View\Composer($host, $host->url('send', ['project_id' => $project['id']]), ['canAsk' => $canAsk, 'allowImages' => true, 'botSeesImages' => ! $canAsk || $botImages, 'stopUrl' => $host->url('stop', ['project_id' => $project['id']])] + ($canAsk ? ['contextUrl' => $host->url('context', ['project_id' => $project['id']])] : [])) ?>
                <?php if (! empty($mentions)): ?>
                    <?= new \ChatParts\View\MentionPicker($host, $mentions) ?>
                <?php endif ?>
            </div>
        <?php else: ?>
            <?= new \ChatParts\View\Notice($host, 'info', t('You can read this room but not post in it.')) ?>
        <?php endif ?>
    </div>
    <?= $this->render('AgentChat:room/rail', ['host' => $host, 'members' => $members]) ?>
</div>
</div>
