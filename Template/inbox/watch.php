<?php
$zone = new DateTimeZone($watch['zone']);
$localTime = static fn (int $epoch) => (new DateTimeImmutable('@'.$epoch))->setTimezone($zone)->format('Y-m-d H:i');
?>
<section class="bosun-panel" data-watch-id="<?= (int) $watch['id'] ?>">
    <div class="bosun-row">
        <h2><?= $this->text->e($watch['name']) ?></h2>
        <form method="post" action="<?= $change ?>">
            <?= $this->form->csrf() ?>
            <input type="hidden" name="watch_id" value="<?= (int) $watch['id'] ?>">
            <input type="hidden" name="selected" value="<?= (int) $watch['project_id'] ?>">
            <?php if ($watch['paused']): ?>
                <button type="submit" name="operation" value="resume"><?= t('Resume') ?></button>
            <?php else: ?>
                <button type="submit" name="operation" value="scan" class="bosun-primary"><?= t('Scan now') ?></button>
                <button type="submit" name="operation" value="pause"><?= t('Pause') ?></button>
            <?php endif ?>
            <button type="submit" name="operation" value="remove"><?= t('Remove watch') ?></button>
        </form>
    </div>
    <p>
        <?= t('Daily at %s', sprintf('%02d:00', $watch['hour'])) ?> · <?= $this->text->e($watch['zone']) ?><br>
        <?= t('Last scan') ?> · <?= $watch['last_scan'] ? $localTime($watch['last_scan']) : t('Never') ?>
        <?php if (!$watch['paused'] && $watch['next_due']): ?>
            &nbsp; / &nbsp; <?= t('Next scan') ?> · <?= $localTime($watch['next_due']) ?>
        <?php endif ?>
    </p>
    <?php if ($watch['paused']): ?>
        <p class="bosun-notice"><?= t('Paused. Resume to check this project again.') ?></p>
    <?php elseif ($watch['error']): ?>
        <p class="bosun-notice"><?= t('The latest scan failed. Check project permissions and try again.') ?></p>
    <?php elseif (!$watch['items']): ?>
        <p class="bosun-quiet"><?= $watch['last_scan'] ? t('All quiet. No reminders need your attention.') : t('Waiting for the first scan. Scan now to check for overdue tasks.') ?></p>
    <?php endif ?>
    <?php foreach ($watch['items'] as $item): ?>
        <article data-finding-id="<?= (int) $item['id'] ?>">
            <span class="bosun-badge"><?= t('Overdue') ?></span>
            <?= t('Due %s', $localTime($item['due'])) ?> · <?= $this->text->e($watch['zone']) ?>
            <h3>
                <a href="<?= $this->url->href('TaskViewController', 'show', ['project_id' => $watch['project_id'], 'task_id' => $item['task_id']]) ?>">
                    #<?= (int) $item['task_id'] ?> <?= $this->text->e($item['title']) ?>
                </a>
            </h3>
            <p><?= $this->text->e($item['question']) ?></p>
            <form method="post" action="<?= $change ?>">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="finding_id" value="<?= (int) $item['id'] ?>">
                <input type="hidden" name="selected" value="<?= (int) $watch['project_id'] ?>">
                <button type="submit" name="operation" value="snooze"><?= t('Snooze 24 hours') ?></button>
                <button type="submit" name="operation" value="dismiss"><?= t('Dismiss') ?></button>
            </form>
        </article>
    <?php endforeach ?>
</section>
