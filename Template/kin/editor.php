<?php
$editing = isset($person);
$person ??= ['weeks'=>4, 'next_day'=>$today];
$e = fn ($field) => $this->text->e($person[$field] ?? '');
?>
<form class="kin-editor kin-grid" method="post" action="<?= $update ?>">
    <?= $this->form->csrf() ?>
    <?php if ($editing): ?>
        <input type="hidden" name="id" value="<?= $person['id'] ?>">
        <input type="hidden" name="revision" value="<?= $person['revision'] ?>">
    <?php else: ?>
        <input type="hidden" name="key" value="<?= bin2hex(random_bytes(16)) ?>">
    <?php endif ?>
    <label class="kin-wide"><?= t('Name') ?>
        <input type="text" name="name" value="<?= $e('name') ?>" maxlength="120" required autocomplete="off">
    </label>
    <label><?= t('Email') ?><input type="email" name="email" value="<?= $e('email') ?>" maxlength="254"></label>
    <label><?= t('Phone') ?><input type="tel" name="phone" value="<?= $e('phone') ?>" maxlength="60"></label>
    <label><?= t('Reach out every (weeks)') ?>
        <input type="number" name="weeks" min="1" max="52" value="<?= $e('weeks') ?>" required>
    </label>
    <label><?= t('Next follow-up') ?><input type="date" name="next_day" required value="<?= $e('next_day') ?>"></label>
    <label class="kin-wide"><?= t('Birthday') ?><input type="date" name="birthday" max="<?= $today ?>" value="<?= $e('birthday') ?>"></label>
    <label><?= t('Occasion') ?><input type="text" name="occasion" placeholder="<?= t('Anniversary') ?>" value="<?= $e('occasion') ?>" maxlength="80"></label>
    <label><?= t('Annual date') ?><input type="date" name="special_day" value="<?= $e('special_day') ?>"></label>
    <button class="kin-primary kin-wide" name="intent" value="<?= $editing ? 'edit' : 'add' ?>">
        <?= $editing ? t('Save changes') : t('Add contact') ?>
    </button>
</form>
