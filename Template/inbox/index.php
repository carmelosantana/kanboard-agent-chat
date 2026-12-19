<?php
$change = $this->url->href('InboxController', 'change', ['plugin' => 'AgentChat']);
$agent = $inbox['agents'][$inbox['agent_id']] ?? null;
?>
<div class="bosun-inbox" data-theme="<?= $this->text->e($this->user->getTheme()) ?>">
    <div class="bosun-row">
        <div>
            <h1><?= t('Bosun Inbox') ?></h1>
            <p><i class="fa fa-lock" aria-hidden="true"></i> <?= t('Only you can see these reminders. Bosun never posts to chat or changes tasks.') ?></p>
        </div>
    </div>

    <?php if ($agent === null): ?>
        <section class="bosun-panel bosun-setup">
            <h2><?= t('Set up your private inbox') ?></h2>
            <p><?= t('Choose a Bosun agent for daily checks. You decide which projects it watches and when it scans.') ?></p>
            <?php if ($inbox['agents']): ?>
                <form method="post" action="<?= $change ?>">
                    <?= $this->form->csrf() ?>
                    <label><?= t('Your agent') ?>
                        <select name="agent_id" required>
                            <?php foreach ($inbox['agents'] as $id => $name): ?>
                                <option value="<?= (int) $id ?>">@<?= $this->text->e($name) ?></option>
                            <?php endforeach ?>
                        </select>
                    </label>
                    <button type="submit" name="operation" value="bind"><?= t('Use this agent') ?></button>
                </form>
            <?php endif ?>
            <form method="post" action="<?= $change ?>">
                <?= $this->form->csrf() ?>
                <button type="submit" name="operation" value="create" class="bosun-primary"><?= t('Create Bosun') ?></button>
                <span><?= t('Creates an agent without project access.') ?></span>
            </form>
        </section>
    <?php else: ?>
        <?php
        $watches = array_column($inbox['watches'], null, 'project_id');
        $projects = array_diff_key($inbox['projects'], $watches);
        $watch = $watches[$selected] ?? reset($watches);
        $pending = array_sum(array_map(static fn ($row) => count($row['items']), $watches));
        ?>
        <?php if (!$inbox['healthy']): ?>
            <p class="bosun-notice"><?= t('No recent scheduler check. Ask your administrator to check the Bosun schedule. You can still scan manually.') ?></p>
        <?php endif ?>
        <div class="bosun-grid">
            <nav class="bosun-panel" aria-label="<?= t('Watched projects') ?>">
                <div class="bosun-row">
                    <h2><?= t('Watches') ?></h2>
                    <span class="bosun-badge"><?= t('%d pending', $pending) ?></span>
                </div>
                <p><?= t('Scanning as') ?> <strong>@<?= $this->text->e($agent) ?></strong></p>
                <?php foreach ($watches as $id => $row): ?>
                    <a class="bosun-project" href="<?= $this->url->href('InboxController', 'index', ['plugin' => 'AgentChat', 'project_id' => $id]) ?>"
                       <?= $id === $watch['project_id'] ? 'aria-current="page"' : '' ?>>
                        <strong><?= $this->text->e($row['name']) ?></strong>
                        <span><?= $row['paused'] ? t('Paused') : ($row['error'] ? t('Scan failed') : t('%d pending', count($row['items']))) ?></span>
                    </a>
                <?php endforeach ?>
                <?php if ($watch): ?>
                    <a class="bosun-add" href="#bosun-add"><?= t('Add a watch') ?> &darr;</a>
                <?php endif ?>
            </nav>
            <div>
                <?php if ($watch): ?>
                    <?= $this->render('AgentChat:inbox/watch', ['watch' => $watch, 'change' => $change]) ?>
                <?php endif ?>
                <section class="bosun-panel" id="bosun-add">
                    <h2><?= $watch ? t('Add a watch') : t('Watch your first project') ?></h2>
                    <p><?= t('In Project settings → Permissions, add yourself and') ?>
                        <strong>@<?= $this->text->e($agent) ?></strong>
                        <?= t('as direct project members. Group access alone does not qualify.') ?></p>
                    <?php if ($projects): ?>
                        <form method="post" action="<?= $change ?>">
                            <?= $this->form->csrf() ?>
                            <label><?= t('Project') ?>
                                <select name="project_id" required>
                                    <?php foreach ($projects as $id => $name): ?>
                                        <option value="<?= (int) $id ?>"><?= $this->text->e($name) ?></option>
                                    <?php endforeach ?>
                                </select>
                            </label>
                            <label><?= t('Daily scan') ?>
                                <select name="hour">
                                    <?php for ($hour = 0; $hour < 24; ++$hour): ?>
                                        <option value="<?= $hour ?>" <?= $hour === 9 ? 'selected' : '' ?>><?= sprintf('%02d:00', $hour) ?></option>
                                    <?php endfor ?>
                                </select>
                            </label>
                            <label><?= t('Time zone') ?>
                                <select name="zone">
                                    <?php $local = $this->app->getTimezone(); ?>
                                    <?php foreach (DateTimeZone::listIdentifiers() as $zone): ?>
                                        <option value="<?= $zone ?>" <?= $local === $zone ? 'selected' : '' ?>><?= $zone ?></option>
                                    <?php endforeach ?>
                                </select>
                            </label>
                            <button type="submit" name="operation" value="watch" class="bosun-primary"><?= t('Watch project') ?></button>
                        </form>
                    <?php else: ?>
                        <p><?= t('No other projects available.') ?> <?= $this->url->link(t('Refresh projects'), 'InboxController', 'index', ['plugin' => 'AgentChat']) ?></p>
                    <?php endif ?>
                </section>
            </div>
        </div>
    <?php endif ?>
</div>
