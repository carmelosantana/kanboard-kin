<?php
$editing = isset($person);
$errors = $contactErrors ?? [];
$values = ($contactDraft ?? []) + ($person ?? []) + ['weeks'=>4, 'next_day'=>$today];
$e = fn ($field) => $this->text->e((string) ($values[$field] ?? ''));
// Field-level errors: the input points at its message, and the message sits right under the input.
$bad = fn ($field) => isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="kin-contact-'.$field.'-error"' : '';
$why = fn ($field) => isset($errors[$field])
    ? '<span class="kin-error" id="kin-contact-'.$field.'-error">'.$this->text->e($errors[$field]).'</span>' : '';
?>
<form class="kin-editor kin-grid" method="post" action="<?= $update ?>">
    <?= $this->form->csrf() ?>
    <?php if ($editing): ?>
        <input type="hidden" name="id" value="<?= $person['id'] ?>">
        <input type="hidden" name="revision" value="<?= $person['revision'] ?>">
    <?php else: ?>
        <input type="hidden" name="key" value="<?= $this->text->e($values['key'] ?? bin2hex(random_bytes(16))) ?>">
    <?php endif ?>
    <?php if (isset($errors['form'])): ?>
        <p class="kin-alert kin-wide" role="alert"><?= $this->text->e($errors['form']) ?></p>
    <?php endif ?>
    <label class="kin-wide"><?= t('Name') ?>
        <input type="text" name="name" value="<?= $e('name') ?>" maxlength="120" required autocomplete="off"<?= $bad('name') ?>>
        <?= $why('name') ?>
    </label>
    <label><?= t('Email') ?><input type="email" name="email" value="<?= $e('email') ?>" maxlength="254"<?= $bad('email') ?>><?= $why('email') ?></label>
    <label><?= t('Phone') ?><input type="tel" name="phone" value="<?= $e('phone') ?>" maxlength="60"<?= $bad('phone') ?>><?= $why('phone') ?></label>
    <label><?= t('Reach out every (weeks)') ?>
        <input type="number" name="weeks" min="1" max="52" value="<?= $e('weeks') ?>" required<?= $bad('weeks') ?>>
        <?= $why('weeks') ?>
    </label>
    <label><?= t('Next follow-up') ?><input type="date" name="next_day" required value="<?= $e('next_day') ?>"<?= $bad('next_day') ?>><?= $why('next_day') ?></label>
    <label class="kin-wide"><?= t('Birthday') ?><input type="date" name="birthday" max="<?= $today ?>" value="<?= $e('birthday') ?>"<?= $bad('birthday') ?>><?= $why('birthday') ?></label>
    <label><?= t('Occasion') ?><input type="text" name="occasion" placeholder="<?= t('Anniversary') ?>" value="<?= $e('occasion') ?>" maxlength="80"<?= $bad('occasion') ?>><?= $why('occasion') ?></label>
    <label><?= t('Annual date') ?><input type="date" name="special_day" value="<?= $e('special_day') ?>"<?= $bad('special_day') ?>><?= $why('special_day') ?></label>
    <button class="kin-primary kin-wide" name="intent" value="<?= $editing ? 'edit' : 'add' ?>">
        <?= $editing ? t('Save changes') : t('Add contact') ?>
    </button>
</form>
