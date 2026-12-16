<section class="hero">
    <div class="hero-text">
        <h1><?= e($hotel['name']) ?></h1>
        <p><?= e($hotel['tagline']) ?></p>
    </div>
</section>

<section class="search-panel">
    <form method="get" action="/book" class="search-form">
        <?php if (!empty($typeId)): ?><input type="hidden" name="type" value="<?= (int)$typeId ?>"><?php endif; ?>
        <label>Заезд<input type="date" name="in" value="<?= e($dateIn) ?>" required></label>
        <label>Выезд<input type="date" name="out" value="<?= e($dateOut) ?>" required></label>
        <label>Гостей
            <select name="guests">
                <?php for ($i = 1; $i <= 8; $i++): ?>
                    <option value="<?= $i ?>" <?= $guests === $i ? 'selected' : '' ?>><?= $i ?></option>
                <?php endfor; ?>
            </select>
        </label>
        <button class="btn" type="submit">Найти номер</button>
    </form>
</section>

<?php if ($searched): ?>
<section class="results">
    <h2>Свободно на <?= e(dd($dateIn)) ?> → <?= e(dd($dateOut)) ?></h2>
    <?php if (!$types): ?>
        <p class="empty">На эти даты свободных номеров нет. Попробуйте другие даты или позвоните нам.</p>
    <?php else: ?>
        <div class="cards">
        <?php foreach ($types as $t): ?>
            <article class="room-card">
                <div class="room-card-body">
                    <h3><?= e($t['name']) ?></h3>
                    <?= amenities_badges_html($t['amenity_list'] ?? []) ?>
                    <p><?= e(mb_substr($t['description'], 0, 140)) ?></p>
                    <p class="muted small">Свободно номеров: <?= (int)$t['free_rooms'] ?> · мест: <?= e((string)($t['capacity_label'] ?? (int)$t['capacity'])) ?></p>
                    <?php if ((float)($t['extra_price'] ?? 0) > 0): ?>
                        <p class="muted small">Доп. место: <?= e(money((float)$t['extra_price'])) ?>/сутки</p>
                    <?php endif; ?>
                    <div class="room-card-foot">
                        <div>
                            <b><?= e(money((float)($t['price_quote']['total'] ?? $t['price_total']))) ?></b>
                            <span class="muted"> за <?= nights_between($dateIn, $dateOut) ?> ноч.</span>
                            <?php $ex = $t['extra_quote'] ?? ['count' => 0, 'amount' => 0.0]; ?>
                            <?php if ((int)$ex['count'] > 0): ?>
                                <div class="muted small">в т.ч. доп. места: <?= (int)$ex['count'] ?> × <?= e(money((float)($t['extra_price'] ?? 0))) ?> × <?= nights_between($dateIn, $dateOut) ?> = <?= e(money((float)$ex['amount'])) ?></div>
                            <?php endif; ?>
                        </div>
                        <form method="post" action="/book">
                            <?= csrf_field() ?>
                            <input type="hidden" name="roistat_visit" class="roistat-visit" value="">
                            <input type="hidden" name="room_type_id" value="<?= (int)$t['room_type_id'] ?>">
                            <input type="hidden" name="date_in" value="<?= e($dateIn) ?>">
                            <input type="hidden" name="date_out" value="<?= e($dateOut) ?>">
                            <input type="hidden" name="adults" value="<?= (int)$guests ?>">
                            <div class="guest-fields">
                                <input name="name" placeholder="Имя и фамилия" required maxlength="160">
                                <input name="phone" placeholder="Телефон" required maxlength="32">
                                <input type="email" name="email" placeholder="E-mail" required maxlength="120" autocomplete="email">
                                <input name="promo_code" placeholder="Промокод (если есть)" maxlength="40" style="text-transform:uppercase">
                            </div>
                            <div class="guest-fields">
                                <?php for ($g = 1; $g <= (int)$guests; $g++): ?>
                                    <input name="guest_name[]" placeholder="ФИО гостя <?= $g ?>" required maxlength="160">
                                <?php endfor; ?>
                            </div>
                            <?php if (!empty($paymentOptions)): ?>
                                <label>Способ оплаты
                                    <select name="payment_option_id">
                                        <?php foreach ($paymentOptions as $opt): ?>
                                            <option value="<?= (int)$opt['id'] ?>"><?= e((string)$opt['name']) ?> — <?= e(payment_option_label($opt)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            <?php endif; ?>
                            <button class="btn" type="submit">Забронировать</button>
                        </form>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php else: ?>
<section class="intro">
    <h2>Выберите даты — покажем свободные номера и цены</h2>
    <p>Бронирование напрямую: без комиссии посредников, подтверждение от службы приёма.</p>
</section>
<?php endif; ?>
