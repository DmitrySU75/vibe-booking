<?php
$active = 'rates';
$activeTab = 'calendar';
$viewLabels = ['week' => '7 дней', 'month' => 'Месяц', 'quarter' => '3 месяца'];
$link = static function (array $over) use ($typeId, $window): string {
    return '/rates/calendar?' . http_build_query(array_merge([
        'type' => (int)$typeId,
        'view' => $window['view'],
        'date' => $window['from'],
    ], $over));
};
$groups = [];
foreach ($days as $d) {
    $groups[substr((string)$d['date'], 0, 7)][] = $d;
}
$monthLabels = [];
foreach ($window['months'] as $m) {
    $monthLabels[$m['key']] = $m['label'];
}
$isQuarter = $window['view'] === 'quarter';
?>
<header class="topbar">
    <div>
        <h1>Календарь цен</h1>
        <p class="muted">Цена по дням для категории. Отметьте дни и задайте цену — она станет правилом на эти даты.</p>
    </div>
    <form method="get" action="/rates/calendar" class="inline">
        <input type="hidden" name="view" value="<?= e($window['view']) ?>">
        <input type="hidden" name="date" value="<?= e($window['from']) ?>">
        <label>Категория
            <select name="type" data-autosubmit>
                <?php foreach ($types as $t): ?>
                    <option value="<?= (int)$t['id'] ?>" <?= (int)$t['id'] === (int)$typeId ? 'selected' : '' ?>><?= e((string)$t['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <noscript><button class="btn btn-sm" type="submit">Показать</button></noscript>
    </form>
</header>

<?php include __DIR__ . '/_rates_tabs.php'; ?>

<?php if (!$types): ?>
    <section class="card"><p class="empty">Категорий номеров пока нет — создайте их в разделе «Номерной фонд».</p></section>
<?php else: ?>
<section class="card">
    <div class="inline view-switch" style="margin-bottom:10px">
        <?php foreach ($viewLabels as $key => $label): ?>
            <a class="btn btn-sm <?= $key === $window['view'] ? 'is-active' : '' ?>" href="<?= e($link(['view' => $key])) ?>"<?= $key === $window['view'] ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>
    <div class="grid-nav" style="margin-bottom:12px">
        <a class="btn btn-sm" href="<?= e($link(['date' => $window['prev']])) ?>">← Раньше</a>
        <b><?= e($window['label']) ?></b>
        <a class="btn btn-sm" href="<?= e($link(['date' => $window['next']])) ?>">Позже →</a>
    </div>

    <form method="post" action="/rates/day-price" class="stack">
        <?= csrf_field() ?>
        <input type="hidden" name="room_type_id" value="<?= (int)$typeId ?>">
        <input type="hidden" name="view" value="<?= e($window['view']) ?>">
        <input type="hidden" name="date" value="<?= e($window['from']) ?>">

        <?php foreach ($groups as $monthKey => $monthDays): ?>
            <?php if ($isQuarter): ?>
                <h3 class="rpc-month"><?= e($monthLabels[$monthKey] ?? $monthKey) ?></h3>
            <?php endif; ?>
            <div class="rpc-weekdays" aria-hidden="true">
                <?php foreach (['пн', 'вт', 'ср', 'чт', 'пт', 'сб', 'вс'] as $wd): ?>
                    <span><?= e($wd) ?></span>
                <?php endforeach; ?>
            </div>
            <div class="room-price-cal">
                <?php $lead = max(0, (int)($monthDays[0]['dow'] ?? 1) - 1); ?>
                <?php for ($i = 0; $i < $lead; $i++): ?>
                    <div class="rpc-blank" aria-hidden="true"></div>
                <?php endfor; ?>
                <?php foreach ($monthDays as $d): ?>
                    <label class="rpc-cell <?= in_array($d['dow'], [5, 6], true) ? 'is-weekend' : '' ?> <?= $d['rate'] ? 'is-custom' : '' ?>">
                        <input type="checkbox" name="days[]" value="<?= e($d['date']) ?>">
                        <span class="rpc-dow"><?= e(['', 'пн', 'вт', 'ср', 'чт', 'пт', 'сб', 'вс'][$d['dow']]) ?></span>
                        <b><?= (int)(new DateTimeImmutable($d['date']))->format('d') ?></b>
                        <span class="rpc-price"><?= e(money($d['price'])) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>

        <?php if (can('rates.edit')): ?>
            <div class="form-grid">
                <label>Цена за ночь, ₽<input name="price" required inputmode="decimal" placeholder="<?= e(number_format((float)($type['base_price'] ?? 0), 0, '.', '')) ?>"></label>
                <label>Мин. срок, ночей<input name="min_stay" value="1" min="1" max="30"></label>
            </div>
            <div class="inline">
                <button class="btn" type="submit" name="scope" value="selected">Применить к выбранным дням</button>
                <button class="btn btn-sm" type="submit" name="scope" value="weekends"><?= $window['view'] === 'month' ? 'Всем выходным месяца' : 'Всем выходным периода' ?></button>
            </div>
            <p class="muted small">Цена дня перекрывает сезонные правила. Базовую цену категории и сезонные периоды меняйте в разделе «Тарифы».</p>
        <?php endif; ?>
    </form>
</section>

<section class="card">
    <h2>Цены на отдельные дни месяца</h2>
    <?php $custom = array_values(array_filter($days, static fn(array $d): bool => $d['rate'] !== null)); ?>
    <?php if (!$custom): ?>
        <p class="empty">Отдельных цен на дни нет — действуют базовая цена и сезонные правила.</p>
    <?php else: ?>
        <table class="tbl">
            <thead><tr><th>День</th><th>Цена</th><th>Мин. срок</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($custom as $d): ?>
                <tr>
                    <td><?= e(dd($d['date'])) ?></td>
                    <td><b><?= e(money($d['price'])) ?></b></td>
                    <td><?= (int)$d['rate']['min_stay'] ?></td>
                    <td>
                        <?php if (can('rates.edit')): ?>
                        <form method="post" action="/rates/delete" class="inline" data-confirm="Убрать цену этого дня?">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$d['rate']['id'] ?>">
                            <button class="link danger" type="submit">Убрать</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
<?php endif; ?>
