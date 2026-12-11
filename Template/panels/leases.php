<?php if ($leases === []): ?>
    <p class="agentchat-pane__empty"><?= e('No live leases.') ?></p>
<?php else: ?>
    <ul class="agentchat-pane__list">
        <?php foreach ($leases as $lease): ?>
            <li class="agentchat-pane__item">
                <div class="agentchat-pane__who">
                    <strong><?= $host->escape($lease['agent']) ?></strong>
                    <span class="agentchat-pane__meta">
                        <?= e('Expires at') ?>
                        <time datetime="<?= gmdate(DATE_ATOM, $lease['expires_at']) ?>"><?= $host->escape($this->dt->datetime($lease['expires_at'])) ?></time>
                    </span>
                </div>
                <code class="agentchat-pane__code"><?= $host->escape($lease['repo']) ?></code>
                <ul class="agentchat-pane__paths">
                    <?php foreach ($lease['paths'] as $path): ?>
                        <li><code class="agentchat-pane__code"><?= $host->escape($path) ?></code></li>
                    <?php endforeach ?>
                </ul>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
