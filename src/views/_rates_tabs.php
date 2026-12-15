<?php $tab = $activeTab ?? ''; ?>
<nav class="rate-tabs" aria-label="Разделы цен">
    <a href="/rates" class="<?= $tab === 'rates' ? 'on' : '' ?>"<?= $tab === 'rates' ? ' aria-current="page"' : '' ?>>Тарифы</a>
    <a href="/rates/calendar" class="<?= $tab === 'calendar' ? 'on' : '' ?>"<?= $tab === 'calendar' ? ' aria-current="page"' : '' ?>>Календарь цен</a>
    <a href="/tariffs" class="<?= $tab === 'conditions' ? 'on' : '' ?>"<?= $tab === 'conditions' ? ' aria-current="page"' : '' ?>>Условия</a>
</nav>
