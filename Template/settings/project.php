<?php

$askRoles = [
    'managers' => t('Managers only'),
    'members' => t('Members and managers'),
    'everyone' => t('Everyone with access, viewers included'),
];
$errorCount = count($errors);
$askRoleError = $errors['ask_role'][0] ?? '';
$askRoleAttributes = ['aria-describedby="ask_role-desc"'];
if ($askRoleError !== '') {
    $askRoleAttributes = ['aria-invalid="true"', 'aria-describedby="ask_role-desc ask_role-error"'];
    $askRoles = [$values['ask_role'] => e('Invalid selection (%s)', $values['ask_role'])] + $askRoles;
}
?>

<div class="page-header">
    <h2><?= t('Chat') ?></h2>
</div>
<div data-slot="settings-page" data-layout="split" data-scope="project">
    <?php if (! $botReady): ?>
        <div data-slot="settings-intro">
            <p class="alert alert-info"><?= t('The project bot is unavailable: AiConnector is missing, too old, or has no AI provider ready. The chat works for people and agents.') ?></p>
        </div>
    <?php endif ?>
    <form method="post" action="<?= $this->url->href('ChatSettingsController', 'saveProject', ['project_id' => $project['id'], 'plugin' => 'AgentChat']) ?>" autocomplete="off" data-settings-form>
        <?= $this->form->csrf() ?>

        <section data-slot="settings-section" id="agentchat-project-bot-settings">
            <header><h3><?= t('Project bot') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-kind="toggle">
                    <?= $this->form->label(t('Project bot'), 'bot_enabled') ?>
                    <p class="form-help" data-part="desc" id="bot_enabled-desc"><?= t('Answers @bot in the chat and in the task drawer.') ?></p>
                    <div data-part="control">
                        <input type="checkbox" role="switch" data-slot="switch" id="form-bot_enabled" name="bot_enabled"
                               value="1" aria-describedby="bot_enabled-desc"<?= $values['bot_enabled'] ? ' checked' : '' ?>>
                        <p class="form-errors" data-part="error" id="bot_enabled-error" hidden></p>
                    </div>
                </div>

                <div data-slot="setting" data-width="md">
                    <?= $this->form->label(t('Who may ask the bot'), 'ask_role') ?>
                    <p class="form-help" data-part="desc" id="ask_role-desc"><?= t('Viewers can only ask when this is set to Everyone.') ?></p>
                    <div data-part="control">
                        <?= $this->form->select('ask_role', $askRoles, $values, [], $askRoleAttributes) ?>
                        <p class="form-errors" data-part="error" id="ask_role-error"<?= $askRoleError === '' ? ' hidden' : '' ?>><?= $this->text->e($askRoleError) ?></p>
                    </div>
                </div>

                <div data-slot="setting" data-kind="toggle">
                    <?= $this->form->label(t('Send images to the bot'), 'bot_images') ?>
                    <p class="form-help" data-part="desc" id="bot_images-desc"><?= t('Images always stay in the chat for people; with this off the bot answers from the text alone.') ?></p>
                    <div data-part="control">
                        <input type="checkbox" role="switch" data-slot="switch" id="form-bot_images" name="bot_images"
                               value="1" aria-describedby="bot_images-desc"<?= $values['bot_images'] ? ' checked' : '' ?>>
                        <p class="form-errors" data-part="error" id="bot_images-error" hidden></p>
                    </div>
                </div>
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
