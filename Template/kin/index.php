<?php
$link = fn ($id) => $this->url->href('KinController', 'index', ['plugin'=>'Kin','contact'=>$id]);
$date = fn ($day) => (new DateTimeImmutable($day))->format(substr($day, 0, 4) === substr($today, 0, 4) ? 'M j' : 'M j, Y');
$empty = !$due && !$later;
?>
<main class="kin">
    <div class="kin-line">
        <h1><?= t('Keep in touch') ?></h1>
        <span class="kin-hint"><i class="fa fa-lock" aria-hidden="true"></i> <?= t('Only you') ?></span>
    </div>
    <p class="kin-hint"><?= (new DateTimeImmutable($today))->format('l, F j') ?> · <?= $this->text->e($zone) ?></p>
    <?php if ($empty): ?>
        <p><?= t('Add someone you want to stay in touch with. Pick the first day to reach out and how often to check in.') ?></p>
    <?php endif ?>
    <div class="kin-tools">
        <?php if (!$empty): ?>
            <input hidden type="search" class="kin-filter" placeholder="<?= t('Find a contact') ?>" aria-label="<?= t('Find a contact') ?>">
        <?php endif ?>
        <details class="kin-add"<?= $empty || $contactDraft ? ' open' : '' ?>>
            <summary><?= t('Add contact') ?></summary>
            <?= $this->render('Kin:kin/editor', compact('update', 'today', 'contactDraft', 'contactErrors')) ?>
        </details>
    </div>
    <?php if ($undo): ?>
        <div class="kin-undo kin-box" role="status">
            <span><?= t('%s with %s logged.', t($undo['event']['kind']), $undo['person']['name']) ?></span>
            <form method="post" action="<?= $update ?>">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="id" value="<?= $undo['person']['id'] ?>">
                <input type="hidden" name="revision" value="<?= $undo['person']['revision'] ?>">
                <input type="hidden" name="from" value="list">
                <button name="intent" value="undo" aria-label="<?= $this->text->e(t('Undo %s with %s', t($undo['event']['kind']), $undo['person']['name'])) ?>">
                    <i class="fa fa-undo" aria-hidden="true"></i> <?= t('Undo') ?>
                </button>
            </form>
        </div>
    <?php endif ?>
    <?php if (!$empty): ?>
    <div class="kin-layout">
        <div>
            <?php foreach (['due'=>$due,'later'=>$later] as $group=>$people): ?>
                <section class="kin-<?= $group ?>">
                    <h2><?= $group === 'due' ? t('Due now') : t('Coming up') ?> <span class="kin-count"><?= count($people) ?></span></h2>
                    <?php if (!$people): ?>
                        <p class="kin-hint"><?= $group === 'due' ? t('All caught up for today.') : t('Your next calls will appear here.') ?></p>
                    <?php endif ?>
                    <?php foreach ($people as $p): ?>
                    <article class="kin-row" id="kin-<?= $p['id'] ?>">
                        <div>
                            <a class="kin-name" href="<?= $link($p['id']) ?>"><?= $this->text->e($p['name']) ?></a>
                            <div class="kin-when">
                                <time datetime="<?= $p['next_day'] ?>"><?= $p['next_day'] === $today ? t('Today') : t('Due %s', $date($p['next_day'])) ?></time>
                                · <?= $p['weeks'] === 1 ? t('Weekly') : t('Every %d weeks', $p['weeks']) ?>
                            </div>
                            <span class="kin-hint"><?= $p['last_day'] ? t('Last contact %s', $date($p['last_day'])) : t('No interactions yet') ?></span>
                        </div>
                        <?php if ($group === 'due'): ?>
                        <form method="post" action="<?= $update ?>">
                            <?= $this->form->csrf() ?>
                            <input type="hidden" name="id" value="<?= $p['id'] ?>">
                            <input type="hidden" name="revision" value="<?= (int)$p['revision'] ?>">
                            <input type="hidden" name="day" value="<?= $today ?>">
                            <button class="kin-primary" name="intent" value="quick" aria-label="<?= $this->text->e(t('Log call with %s', $p['name'])) ?>">
                                <i class="fa fa-phone" aria-hidden="true"></i> <?= t('Log call') ?>
                            </button>
                        </form>
                        <?php else: ?>
                        <a class="kin-open" href="<?= $link($p['id']) ?>"><?= t('Details') ?> →</a>
                        <?php endif ?>
                    </article>
                    <?php endforeach ?>
                </section>
            <?php endforeach ?>
            <p hidden class="kin-no-match" role="status"><?= t('No contacts match your search.') ?></p>
        </div>
        <aside class="kin-dates kin-box">
            <h2><i class="fa fa-calendar-o" aria-hidden="true"></i> <?= t('Dates to remember') ?></h2>
            <p class="kin-hint"><?= t('Today and the next 30 days') ?></p>
            <?php foreach ($dates as $event): ?>
                <div class="kin-date">
                    <time datetime="<?= $event['day'] ?>"><?= $event['day'] === $today ? t('Today') : $date($event['day']) ?></time>
                    <div><a href="<?= $link($event['id']) ?>"><?= $this->text->e($event['name']) ?></a>
                        <div class="kin-hint"><?= $this->text->e($event['label']) ?></div>
                    </div>
                </div>
            <?php endforeach ?>
            <?php if (!$dates): ?><p><?= t('No birthdays or occasions coming up.') ?></p><?php endif ?>
        </aside>
    </div>
    <?php endif ?>
</main>
