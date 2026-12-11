<div class="agentchat-knowledge">
    <div class="page-header">
        <h2><?= $this->text->e($doc['title']) ?></h2>
        <ul>
            <li><?= $this->url->icon('comments', t('Back to the chat'), 'RoomController', 'show', ['project_id' => $project['id'], 'plugin' => 'AgentChat']) ?></li>
        </ul>
    </div>

    <dl class="agentchat-knowledge__meta">
        <div><dt><?= t('Source') ?></dt><dd><?= $this->text->e($doc['source']) ?></dd></div>
        <?php if ((string) $doc['author'] !== ''): ?>
            <div><dt><?= t('Author') ?></dt><dd><?= $this->text->e($doc['author']) ?></dd></div>
        <?php endif ?>
        <?php if ((int) $doc['occurred_at'] > 0): ?>
            <div><dt><?= t('Date') ?></dt><dd><?= $this->dt->datetime((int) $doc['occurred_at']) ?></dd></div>
        <?php endif ?>
        <?php if ($url !== ''): ?>
            <div><dt><?= t('Original') ?></dt><dd><a href="<?= $this->text->e($url) ?>" rel="noopener noreferrer" target="_blank"><?= $this->text->e($url) ?></a></dd></div>
        <?php endif ?>
    </dl>

    <?php // $body is KanboardHost::markdown() output: safe-mode Markdown with link and image allow-lists. ?>
    <article class="markdown agentchat-knowledge__body"><?= $body ?></article>
</div>
