<?php use ChatParts\View\Notice; ?>

<?php if ($leases === []): ?>
    <?= new Notice($host, 'info', t('No live leases.')) ?>
<?php else: ?>
    <ul>
        <?php foreach ($leases as $lease): ?>
            <li>
                <strong><?= $host->escape($lease['agent']) ?></strong> ·
                <?= e('Expires at') ?>
                <time datetime="<?= gmdate(DATE_ATOM, $lease['expires_at']) ?>"><?= $host->escape($this->dt->datetime($lease['expires_at'])) ?></time>
                <p><code><?= $host->escape($lease['repo']) ?></code></p>
                <ul>
                    <?php foreach ($lease['paths'] as $path): ?>
                        <li><code><?= $host->escape($path) ?></code></li>
                    <?php endforeach ?>
                </ul>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
