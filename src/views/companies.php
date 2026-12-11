<?php $active = 'companies'; ?>
<header class="topbar">
    <div>
        <h1>Юрлица</h1>
        <p class="muted">Реквизиты, банковские счета и способы оплаты. Брони и оплаты фиксируют юрлицо на момент создания.</p>
    </div>
</header>

<?php if ($canCreate): ?>
<section class="card">
    <details class="box">
        <summary class="link">Добавить юрлицо</summary>
        <form class="filters" method="post" action="/companies/save">
            <?= csrf_field() ?>
            <label>Название<input name="name" required maxlength="120" placeholder="Энергетик"></label>
            <label>Полное название<input name="full_name" maxlength="255"></label>
            <label>ИНН<input name="inn" maxlength="12" inputmode="numeric"></label>
            <label>КПП<input name="kpp" maxlength="9" inputmode="numeric"></label>
            <label>ОГРН<input name="ogrn" maxlength="15" inputmode="numeric"></label>
            <label>Префикс номера<input name="contract_prefix" maxlength="16" placeholder="ЭН-"></label>
            <label>Налоговая система
                <select name="tax_system">
                    <option value="USN">УСН</option>
                    <option value="OSNO">ОСНО</option>
                </select>
            </label>
            <label>Порядок<input name="sort" type="number" value="100" min="0" max="9999"></label>
            <button class="btn" type="submit">Добавить</button>
        </form>
    </details>
</section>
<?php endif; ?>

<?php if (!$companies): ?>
    <section class="card"><p class="muted">Юрлиц нет. Обратитесь к разработчику.</p></section>
<?php endif; ?>

<?php foreach ($companies as $c): ?>
    <?php $cid = (int)$c['id']; ?>
    <section class="card">
        <h2><?= e($c['name']) ?>
            <?php if (!(int)$c['active']): ?><span class="pill st-CANCELLED">отключено</span><?php endif; ?>
            <span class="muted small">ИНН <?= e($c['inn'] !== '' ? $c['inn'] : '—') ?></span>
        </h2>

        <details class="box">
            <summary class="link">Реквизиты</summary>
            <form class="filters" method="post" action="/companies/save">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= $cid ?>">
                <label>Название<input name="name" value="<?= e($c['name']) ?>" required maxlength="120"></label>
                <label>Полное название<input name="full_name" value="<?= e($c['full_name']) ?>" maxlength="255"></label>
                <label>ИНН<input name="inn" value="<?= e($c['inn']) ?>" maxlength="12"></label>
                <label>КПП<input name="kpp" value="<?= e($c['kpp']) ?>" maxlength="9"></label>
                <label>ОГРН<input name="ogrn" value="<?= e($c['ogrn']) ?>" maxlength="15"></label>
                <label>Юридический адрес<input name="legal_address" value="<?= e($c['legal_address']) ?>" maxlength="255"></label>
                <label>Фактический адрес<input name="actual_address" value="<?= e($c['actual_address']) ?>" maxlength="255"></label>
                <label>Телефон<input name="phone" value="<?= e($c['phone']) ?>" maxlength="40"></label>
                <label>E-mail<input name="email" value="<?= e($c['email']) ?>" maxlength="120" type="email"></label>
                <label>Налоговая система
                    <select name="tax_system">
                        <option value="USN" <?= $c['tax_system'] === 'USN' ? 'selected' : '' ?>>УСН</option>
                        <option value="OSNO" <?= $c['tax_system'] === 'OSNO' ? 'selected' : '' ?>>ОСНО</option>
                    </select>
                </label>
                <label>Префикс номера<input name="contract_prefix" value="<?= e($c['contract_prefix']) ?>" maxlength="16"></label>
                <label>Порядок<input name="sort" type="number" value="<?= (int)$c['sort'] ?>" min="0" max="9999"></label>
                <label>Активно
                    <select name="active">
                        <option value="1" <?= (int)$c['active'] === 1 ? 'selected' : '' ?>>Да</option>
                        <option value="0" <?= (int)$c['active'] !== 1 ? 'selected' : '' ?>>Нет</option>
                    </select>
                </label>
                <label>Примечание<textarea name="notes" rows="2" maxlength="2000"><?= e((string)$c['notes']) ?></textarea></label>
                <button class="btn btn-sm" type="submit">Сохранить</button>
            </form>
        </details>

        <h3>Счета в банках</h3>
        <?php if ($accounts[$cid] ?? []): ?>
            <table class="tbl">
                <thead><tr><th>Банк</th><th>Счёт</th><th>БИК</th><th>Назначение</th><th>Статус</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($accounts[$cid] as $a): ?>
                    <tr>
                        <td><?= e($a['bank_name']) ?></td>
                        <td><?= e($a['account']) ?><?php if ((int)$a['is_default']): ?> <span class="pill">основной</span><?php endif; ?></td>
                        <td><?= e($a['bik']) ?></td>
                        <td><?= e($a['purpose']) ?></td>
                        <td><?= (int)$a['active'] ? 'активен' : 'отключён' ?></td>
                        <td>
                            <form method="post" action="/companies/bank/toggle">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                                <button class="link small" type="submit"><?= (int)$a['active'] ? 'Отключить' : 'Включить' ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="muted">Счетов нет — оплата по этому юрлицу работать не будет.</p>
        <?php endif; ?>

        <details class="box">
            <summary class="link">Добавить счёт</summary>
            <form class="filters" method="post" action="/companies/bank">
                <?= csrf_field() ?>
                <input type="hidden" name="company_id" value="<?= $cid ?>">
                <label>Банк<input name="bank_name" maxlength="160" required></label>
                <label>БИК<input name="bik" maxlength="9" inputmode="numeric"></label>
                <label>Корр. счёт<input name="corr_account" maxlength="20" inputmode="numeric"></label>
                <label>Расчётный счёт<input name="account" maxlength="20" inputmode="numeric" required></label>
                <label>Валюта<input name="currency" maxlength="3" value="RUB"></label>
                <label>Назначение<input name="purpose" maxlength="40" value="Основной"></label>
                <label class="check"><input type="checkbox" name="is_default" value="1"> основной</label>
                <button class="btn btn-sm" type="submit">Добавить счёт</button>
            </form>
        </details>

        <h3>Способы оплаты</h3>
        <?php if ($methods[$cid] ?? []): ?>
            <table class="tbl">
                <thead><tr><th>Название</th><th>Код</th><th>Счёт</th><th>Комиссия</th><th>Предоплата</th><th>Статус</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($methods[$cid] as $m): ?>
                    <tr>
                        <td><b><?= e($m['name']) ?></b></td>
                        <td class="muted small"><?= e($m['code']) ?></td>
                        <td class="muted small"><?= e($m['bank_name'] !== null ? $m['bank_name'] . ' / ' . $m['account'] : '—') ?></td>
                        <td><?= (float)$m['commission_percent'] > 0 ? e((string)$m['commission_percent']) . '%' : '—' ?></td>
                        <td><?= (int)$m['allow_prepay'] ? 'да' : 'нет' ?></td>
                        <td><?= (int)$m['active'] ? 'активен' : 'отключён' ?></td>
                        <td>
                            <form method="post" action="/companies/method/toggle">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                <button class="link small" type="submit"><?= (int)$m['active'] ? 'Отключить' : 'Включить' ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="muted">Способов оплаты нет — брони по направлениям этого юрлица создать нельзя.</p>
        <?php endif; ?>

        <details class="box">
            <summary class="link">Добавить способ оплаты</summary>
            <form class="filters" method="post" action="/companies/method">
                <?= csrf_field() ?>
                <input type="hidden" name="company_id" value="<?= $cid ?>">
                <label>Название<input name="name" maxlength="80" required placeholder="Карта на ресепшн"></label>
                <label>Код<input name="code" maxlength="24" placeholder="CARD"></label>
                <label>Счёт
                    <select name="bank_account_id">
                        <option value="0">— не указан —</option>
                        <?php foreach ($accounts[$cid] ?? [] as $a): ?>
                            <?php if ((int)$a['active']): ?>
                                <option value="<?= (int)$a['id'] ?>"><?= e($a['bank_name'] . ' / ' . $a['account']) ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Комиссия, %<input name="commission_percent" type="number" step="0.01" min="0" max="100" value="0"></label>
                <label class="check"><input type="checkbox" name="allow_prepay" value="1" checked> допустим как предоплата</label>
                <label>Инструкция клиенту<textarea name="instructions" rows="2" maxlength="2000"></textarea></label>
                <label>Порядок<input name="sort" type="number" value="100" min="0" max="9999"></label>
                <button class="btn btn-sm" type="submit">Добавить способ оплаты</button>
            </form>
        </details>
    </section>
<?php endforeach; ?>
