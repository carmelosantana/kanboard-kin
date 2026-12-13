<?php if ($this->user->hasAccess('KinController', 'index')): ?>
<li><?= $this->url->icon('address-book-o', t('Kin'), 'KinController', 'index', ['plugin'=>'Kin']) ?></li>
<?php endif ?>
