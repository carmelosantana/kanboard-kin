<?php
use Kanboard\Plugin\Kin\Model\Contacts;
$fields = function () use ($person) { ?>
    <?= $this->form->csrf() ?>
    <input type="hidden" name="id" value="<?= $person['id'] ?>">
    <input type="hidden" name="revision" value="<?= $person['revision'] ?>">
<?php };
$format = fn ($day) => (new DateTimeImmutable($day))->format('M j, Y');
$entry = $logDraft + ['kind'=>'Call', 'day'=>$today, 'note'=>'', 'next_day'=>''];
// Field-level errors for the log and task forms, tied to their inputs.
$problems = ['log'=>$logErrors, 'task'=>$taskErrors];
$bad = fn ($form, $field) => isset($problems[$form][$field])
    ? ' aria-invalid="true" aria-describedby="kin-'.$form.'-'.$field.'-error"' : '';
$why = fn ($form, $field) => isset($problems[$form][$field])
    ? '<span class="kin-error" id="kin-'.$form.'-'.$field.'-error">'.$this->text->e($problems[$form][$field]).'</span>' : '';
?>
<main class="kin">
    <div class="kin-line">
        <a href="<?= $this->url->href('KinController', 'index', ['plugin'=>'Kin']) ?>">← <?= t('All contacts') ?></a>
        <span class="kin-hint"><i class="fa fa-lock" aria-hidden="true"></i> <?= t('Only you') ?></span>
    </div>
    <h1><?= $this->text->e($person['name']) ?></h1>
    <p class="kin-when">
        <?= t('Next follow-up') ?> <time class="kin-next" datetime="<?= $person['next_day'] ?>"><?= $format($person['next_day']) ?></time>
        · <?= $person['weeks'] === 1 ? t('Weekly') : t('Every %d weeks', $person['weeks']) ?>
    </p>
    <div class="kin-layout kin-detail">
        <div>
            <section class="kin-box">
                <h2><?= t('Log an interaction') ?></h2>
                <form class="kin-grid kin-log" method="post" action="<?= $update ?>">
                    <?php $fields() ?>
                    <?php if (isset($logErrors['form'])): ?>
                        <p class="kin-alert kin-wide" role="alert"><?= $this->text->e($logErrors['form']) ?></p>
                    <?php endif ?>
                    <label><?= t('How') ?>
                        <select name="kind"<?= $bad('log', 'kind') ?>>
                            <?php foreach (Contacts::KINDS as $kind): ?>
                                <option value="<?= $kind ?>"<?= $entry['kind'] === $kind ? ' selected' : '' ?>><?= t($kind) ?></option>
                            <?php endforeach ?>
                        </select>
                        <?= $why('log', 'kind') ?>
                    </label>
                    <label><?= t('When') ?><input type="date" name="day" required value="<?= $this->text->e($entry['day']) ?>" max="<?= $today ?>"<?= $bad('log', 'day') ?>><?= $why('log', 'day') ?></label>
                    <label class="kin-wide"><?= t('Private note') ?><textarea name="note" rows="2" maxlength="2000"<?= $bad('log', 'note') ?>><?= $this->text->e($entry['note']) ?></textarea><?= $why('log', 'note') ?></label>
                    <label class="kin-wide"><?= t('Next follow-up (optional)') ?><input type="date" name="next_day" value="<?= $this->text->e($entry['next_day']) ?>"<?= $bad('log', 'next_day') ?>><?= $why('log', 'next_day') ?></label>
                    <span class="kin-wide kin-hint"><?= t('Leave blank to use the usual interval. Older entries keep the current schedule.') ?></span>
                    <button class="kin-wide kin-primary" name="intent" value="log"><?= t('Save interaction') ?></button>
                </form>
            </section>
            <section class="kin-history">
                <h2><?= t('History') ?></h2>
                <?php if (!$history): ?><p class="kin-hint"><?= t('No interactions yet') ?></p><?php endif ?>
                <?php foreach ($history as $event): ?>
                    <article class="kin-event">
                        <div class="kin-line">
                            <strong><?= $this->text->e(t($event['kind'])) ?> · <?= $format($event['happened']) ?></strong>
                            <?php if ((int)$event['revision'] === $person['revision']): ?>
                                <form method="post" action="<?= $update ?>">
                                    <?php $fields() ?>
                                    <button name="intent" value="undo"><?= t('Undo') ?></button>
                                </form>
                            <?php endif ?>
                        </div>
                        <div class="kin-note"><?= $this->text->e($event['note']) ?></div>
                    </article>
                <?php endforeach ?>
            </section>
        </div>
        <aside>
            <div class="kin-box">
                <h2><?= t('Contact details') ?></h2>
                <?php foreach (['phone'=>t('Phone'), 'email'=>t('Email'), 'birthday'=>t('Birthday'), 'special_day'=>$person['occasion']] as $key=>$label): ?>
                    <?php if ($person[$key] !== ''): ?>
                        <p><span class="kin-hint"><?= $this->text->e($label) ?></span><br>
                        <?= $this->text->e(in_array($key, ['birthday','special_day'], true) ? $format($person[$key]) : $person[$key]) ?></p>
                    <?php endif ?>
                <?php endforeach ?>
                <details class="kin-edit"<?= $contactDraft ? ' open' : '' ?>>
                    <summary><?= t('Edit contact') ?></summary>
                    <?= $this->render('Kin:kin/editor', compact('update', 'person', 'today', 'contactDraft', 'contactErrors')) ?>
                </details>
            </div>
            <details class="kin-task kin-box"<?= $taskDraft ? ' open' : '' ?>>
                <summary><?= t('Create a project task') ?></summary>
                <?php if ($projects): ?>
                    <p><?= t('Anyone who can see this task will see your title and you as creator. Kin keeps the contact, dates and notes private.') ?></p>
                    <form method="post" action="<?= $update ?>" class="kin-grid">
                        <?php $fields() ?>
                        <label><?= t('Project and column') ?>
                            <select name="project" required>
                                <option value=""><?= t('Choose a project') ?></option>
                                <?php foreach ($projects as $projectId=>$target): ?>
                                    <option value="<?= (int)$projectId ?>"<?= ($taskDraft['project'] ?? 0) === (int)$projectId ? ' selected' : '' ?>><?= t('%s › %s', $target['name'], $target['column']) ?></option>
                                <?php endforeach ?>
                            </select>
                        </label>
                        <span class="kin-hint"><?= t('The task lands in the first column where you can create tasks.') ?></span>
                        <label><?= t('Title the project sees') ?><input type="text" name="title" required maxlength="120" value="<?= $this->text->e($taskDraft['title'] ?? t('Follow up')) ?>"<?= $bad('task', 'title') ?>><?= $why('task', 'title') ?></label>
                        <button class="kin-primary" name="intent" value="task"><?= t('Create task') ?></button>
                    </form>
                <?php else: ?>
                    <p><?= t('You need a project where you can create tasks.') ?></p>
                <?php endif ?>
            </details>
            <details class="kin-delete">
                <summary><?= t('Delete contact') ?></summary>
                <p><?= t('Permanently delete this contact and the entire history? Existing project tasks will remain.') ?></p>
                <form method="post" action="<?= $update ?>">
                    <?php $fields() ?>
                    <button name="intent" value="delete"><?= t('Delete permanently') ?></button>
                </form>
            </details>
        </aside>
    </div>
</main>
