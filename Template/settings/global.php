<?php

use Kanboard\Plugin\AgentChat\Model\LimitsSettings;

$units = [
    LimitsSettings::MAX_RUN_SECONDS => t('seconds'),
    LimitsSettings::MAX_RESPONSE_BYTES => t('bytes'),
];
$errorCount = count($errors);
?>

<div class="page-header">
    <h2><?= t('Chat limits') ?></h2>
</div>
<div data-slot="settings-page" data-layout="split">
    <div data-slot="settings-intro">
        <p><?= t('Each streaming answer holds one PHP worker. Keep the instance limit below your PHP-FPM pm.max_children.') ?></p>
    </div>
    <form method="post" action="<?= $this->url->href('ChatSettingsController', 'saveLimits', ['plugin' => 'AgentChat']) ?>" autocomplete="off" data-settings-form>
        <?= $this->form->csrf() ?>

        <section data-slot="settings-section" id="agentchat-project-bot">
            <header><h3><?= t('Project bot') ?></h3></header>
            <div data-part="body">
                <?php foreach (LimitsSettings::FIELDS as $key => $label): ?>
                    <?php
                    $descId = $key.'-desc';
                    $errorId = $key.'-error';
                    $error = $errors[$key][0] ?? '';
                    $attributes = ['min="1"', 'step="1"', 'required="required"'];
                    $attributes[] = 'aria-describedby="'.$descId.($error !== '' ? ' '.$errorId : '').'"';
                    if ($error !== '') {
                        $attributes[] = 'aria-invalid="true"';
                    }
                    $input = $this->form->number($key, $values, [], $attributes);
                    ?>
                    <div data-slot="setting" data-width="<?= $key === LimitsSettings::MAX_RESPONSE_BYTES ? 'sm' : 'xs' ?>">
                        <?= $this->form->label(t($label), $key) ?>
                        <p class="form-help" data-part="desc" id="<?= $descId ?>"><?= t('Default: %d. At least 1.', $defaults[$key]) ?></p>
                        <div data-part="control">
                            <?php if (isset($units[$key])): ?>
                                <span data-part="with-unit"><?= $input ?> <?= $units[$key] ?></span>
                            <?php else: ?>
                                <?= $input ?>
                            <?php endif ?>
                            <p class="form-errors" data-part="error" id="<?= $errorId ?>"<?= $error === '' ? ' hidden' : '' ?>><?= $this->text->e($error) ?></p>
                        </div>
                    </div>
                <?php endforeach ?>
            </div>
        </section>

        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?= match ($errorCount) {
                0 => t('All changes saved'),
                1 => t('1 field needs fixing'),
                default => t('%d fields need fixing', $errorCount),
            } ?></span>
            <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>
</div>
