<?php $active = 'settings'; ?>
<header class="topbar">
    <div>
        <h1>Настройки</h1>
        <p class="muted">Интеграции — свои у каждой локации и не наследуются. Правила наследуются: направление → локация → общие.</p>
    </div>
</header>

<section class="card">
    <div class="tabs">
        <a class="tab <?= $ctx['scope'] === 'global' ? 'on' : '' ?>" href="/settings?scope=global">Общие</a>
        <?php foreach ($locations as $l): ?>
            <a class="tab <?= ($ctx['scope'] !== 'global' && (int)$ctx['location_id'] === (int)$l['id']) ? 'on' : '' ?>"
               href="/settings?scope=location&loc=<?= (int)$l['id'] ?>"><?= e($l['name']) ?></a>
        <?php endforeach; ?>
    </div>
    <?php if ($ctx['scope'] !== 'global' && $directions): ?>
        <div class="tabs">
            <a class="tab <?= $ctx['scope'] === 'location' ? 'on' : '' ?>"
               href="/settings?scope=location&loc=<?= (int)$ctx['location_id'] ?>">Вся локация</a>
            <?php foreach ($directions as $d): ?>
                <a class="tab <?= ($ctx['scope'] === 'direction' && (int)$ctx['direction_id'] === (int)$d['id']) ? 'on' : '' ?>"
                   href="/settings?scope=direction&loc=<?= (int)$ctx['location_id'] ?>&dir=<?= (int)$d['id'] ?>"><?= e($d['name']) ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php $hidden = '<input type="hidden" name="scope" value="' . e($ctx['scope']) . '">'
    . '<input type="hidden" name="loc" value="' . (int)$ctx['location_id'] . '">'
    . '<input type="hidden" name="dir" value="' . (int)$ctx['direction_id'] . '">'; ?>

<?php if ($ctx['scope'] === 'location'): ?>
    <section class="card">
        <h2>Почта</h2>
        <p class="muted small">Письма гостям этой локации уходят только через этот ящик.
            Яндекс: <code>smtp.yandex.ru</code>, порт <code>465</code>, SSL, пароль приложения.
            Mail.ru: <code>smtp.mail.ru</code>, порт <code>465</code>, SSL.</p>
        <form class="stack" method="post" action="/settings/scope/save">
            <?= csrf_field() ?><?= $hidden ?>
            <input type="hidden" name="section" value="mail">
            <?php $mailEnabled = array_key_exists('enabled', $values['mail'])
                ? !empty($values['mail']['enabled'])
                : (!empty($values['mail']['host']) && !empty($values['mail']['from_email'] ?? ($values['mail']['from'] ?? ''))); ?>
            <label class="check"><input type="checkbox" name="mail_enabled" value="1" <?= $mailEnabled ? 'checked' : '' ?>> отправка писем включена</label>
            <div class="form-grid">
                <label>SMTP-хост<input name="mail_host" value="<?= e((string)($values['mail']['host'] ?? '')) ?>" maxlength="160" placeholder="smtp.yandex.ru"></label>
                <label>Порт<input name="mail_port" type="number" value="<?= (int)($values['mail']['port'] ?? 465) ?>" min="1" max="65535"></label>
            </div>
            <label>Пользователь (обычно e-mail)<input name="mail_user" value="<?= e((string)($values['mail']['username'] ?? ($values['mail']['user'] ?? ''))) ?>" maxlength="160"></label>
            <label>Пароль (пароль приложения)<input name="mail_pass" type="password" value="" maxlength="200" autocomplete="new-password" placeholder="<?= !empty($values['mail']['password'] ?? ($values['mail']['pass'] ?? '')) ? 'сохранён, оставьте пустым' : '' ?>"></label>
            <label>Адрес отправителя<input name="mail_from" value="<?= e((string)($values['mail']['from_email'] ?? ($values['mail']['from'] ?? ''))) ?>" maxlength="160" placeholder="booking@ваш-домен.ru"></label>
            <label>Имя отправителя<input name="mail_from_name" value="<?= e((string)($values['mail']['from_name'] ?? '')) ?>" maxlength="160"></label>
            <label>E-mail администратора для уведомлений<input name="mail_admin_email" type="email" value="<?= e((string)($values['mail']['admin_email'] ?? '')) ?>" maxlength="160"></label>
            <label>Шифрование
                <select name="mail_secure">
                    <option value="ssl" <?= ($values['mail']['secure'] ?? 'ssl') === 'ssl' ? 'selected' : '' ?>>SSL (порт 465)</option>
                    <option value="tls" <?= ($values['mail']['secure'] ?? '') === 'tls' ? 'selected' : '' ?>>STARTTLS (порт 587)</option>
                    <option value="none" <?= ($values['mail']['secure'] ?? '') === 'none' ? 'selected' : '' ?>>Без шифрования (порт 25)</option>
                </select>
            </label>
            <button class="btn" type="submit">Сохранить почту</button>
        </form>
    </section>

    <section class="card">
        <h2>1С</h2>
        <form class="stack" method="post" action="/settings/scope/save">
            <?= csrf_field() ?><?= $hidden ?>
            <input type="hidden" name="section" value="one_c">
            <label class="check"><input type="checkbox" name="one_c_enabled" value="1" <?= !empty($values['one_c']['enabled']) ? 'checked' : '' ?>> выгрузка включена</label>
            <label>Адрес<input name="one_c_url" value="<?= e((string)($values['one_c']['url'] ?? '')) ?>" maxlength="255"></label>
            <label>Пользователь<input name="one_c_user" value="<?= e((string)($values['one_c']['user'] ?? '')) ?>" maxlength="120"></label>
            <label>Пароль<input name="one_c_pass" type="password" value="" maxlength="200" placeholder="<?= !empty($values['one_c']['pass']) ? 'сохранён, оставьте пустым' : '' ?>"></label>
            <button class="btn" type="submit">Сохранить 1С</button>
        </form>
    </section>

    <section class="card">
        <h2>Платежи</h2>
        <form class="stack" method="post" action="/settings/scope/save">
            <?= csrf_field() ?><?= $hidden ?>
            <input type="hidden" name="section" value="payments">
            <label class="check"><input type="checkbox" name="enabled_yookassa" value="1" <?= !empty($values['payment_providers']['yookassa']['enabled']) ? 'checked' : '' ?>> ЮKassa</label>
            <label>Shop ID<input name="shop_id_yookassa" value="<?= e((string)($values['payment_providers']['yookassa']['shop_id'] ?? '')) ?>" maxlength="80"></label>
            <label>Secret<input name="secret_yookassa" type="password" value="" maxlength="200" placeholder="<?= !empty($values['payment_providers']['yookassa']['secret']) ? 'сохранён, оставьте пустым' : '' ?>"></label>
            <label class="check"><input type="checkbox" name="enabled_sbp" value="1" <?= !empty($values['payment_providers']['sbp']['enabled']) ? 'checked' : '' ?>> СБП</label>
            <label>Merchant<input name="shop_id_sbp" value="<?= e((string)($values['payment_providers']['sbp']['merchant'] ?? '')) ?>" maxlength="80"></label>
            <label>Ключ СБП<input name="secret_sbp" type="password" value="" maxlength="200" placeholder="<?= !empty($values['payment_providers']['sbp']['secret']) ? 'сохранён, оставьте пустым' : '' ?>"></label>
            <button class="btn" type="submit">Сохранить платежи</button>
        </form>
    </section>

    <section class="card">
        <h2>Roistat</h2>
        <form class="stack" method="post" action="/settings/scope/save">
            <?= csrf_field() ?><?= $hidden ?>
            <input type="hidden" name="section" value="roistat">
            <label>Вебхук<input name="roistat_webhook" value="<?= e((string)($values['roistat']['webhook'] ?? '')) ?>" maxlength="255" placeholder="https://"></label>
            <label>Счётчик<input name="roistat_counter" value="<?= e((string)($values['roistat']['counter'] ?? '')) ?>" maxlength="60"></label>
            <button class="btn" type="submit">Сохранить Roistat</button>
        </form>
    </section>

    <section class="card">
        <h2>Блок бронирования для сайта</h2>
        <form class="stack" method="post" action="/settings/scope/save">
            <?= csrf_field() ?><?= $hidden ?>
            <input type="hidden" name="section" value="embed">
            <label class="check"><input type="checkbox" name="embed_enabled" value="1" <?= !empty($values['embed']['enabled']) ? 'checked' : '' ?>> блок включён</label>
            <label>Заголовок<input name="embed_title" value="<?= e((string)($values['embed']['title'] ?? '')) ?>" maxlength="120"></label>
            <label>Домены, где разрешён блок<input name="embed_domains" value="<?= e((string)($values['embed']['domains'] ?? '')) ?>" maxlength="500" placeholder="site.ru, www.site.ru"></label>
            <div class="form-grid">
                <label>Цвет кнопок и акцентов<input name="embed_accent" value="<?= e((string)($values['embed']['accent'] ?? '')) ?>" maxlength="7" placeholder="#b9522b"></label>
                <label>Цвет фона модуля<input name="embed_bg" value="<?= e((string)($values['embed']['bg'] ?? '')) ?>" maxlength="7" placeholder="#fffdf8"></label>
                <label>Цвет текста<input name="embed_ink" value="<?= e((string)($values['embed']['ink'] ?? '')) ?>" maxlength="7" placeholder="#1b1917"></label>
            </div>
            <label class="check"><input type="checkbox" name="embed_transparent" value="1" <?= !empty($values['embed']['transparent']) ? 'checked' : '' ?>> Прозрачный фон (модуль сливается с фоном сайта)</label>
            <p class="muted small">Цвета в формате #RRGGBB; пусто — цвета по умолчанию. У каждой локации может быть своя тема и свои иконки удобств.</p>
            <button class="btn" type="submit">Сохранить блок</button>
        </form>
        <p class="muted small" style="margin-top:10px">Код для сайта этой локации:</p>
        <pre class="box small">&lt;div id="avs-booking"&gt;&lt;/div&gt;
&lt;script src="<?= e((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . (string)($_SERVER['HTTP_HOST'] ?? 'ваш-домен')) ?>/embed.js"
        data-location="<?= (int)$ctx['location_id'] ?>"<?= !empty($values['embed']['transparent']) ? ' data-transparent="1"' : '' ?> defer&gt;&lt;/script&gt;</pre>
    </section>

    <section class="card">
        <h2>Название и контакты локации</h2>
        <form class="stack" method="post" action="/settings/scope/save">
            <?= csrf_field() ?><?= $hidden ?>
            <input type="hidden" name="section" value="hotel">
            <label>Название<input name="hotel_name" value="<?= e((string)($values['hotel_titles']['name'] ?? '')) ?>" maxlength="120"></label>
            <label>Подзаголовок<input name="hotel_tagline" value="<?= e((string)($values['hotel_titles']['tagline'] ?? '')) ?>" maxlength="160"></label>
            <label>Телефон<input name="hotel_phone" value="<?= e((string)($values['hotel_titles']['phone'] ?? '')) ?>" maxlength="40"></label>
            <label>E-mail<input name="hotel_email" value="<?= e((string)($values['hotel_titles']['email'] ?? '')) ?>" maxlength="120"></label>
            <button class="btn" type="submit">Сохранить контакты</button>
        </form>
    </section>
<?php endif; ?>

<?php if ($ctx['scope'] === 'location'): ?>
    <?php $op = json_decode((string)($effective['object_profile']['value'] ?? '{}'), true) ?: []; ?>
    <section class="card">
        <h2>Объект размещения</h2>
        <p class="muted small">Основные параметры размещения и расчётов этой локации.</p>
        <form class="stack" method="post" action="/settings/scope/save">
            <?= csrf_field() ?>
            <input type="hidden" name="section" value="object">
            <div class="form-grid">
                <label>Режим бронирования
                    <select name="booking_mode">
                        <?php foreach (['CATEGORIES' => 'По категориям', 'ROOMS' => 'По номерам'] as $code => $label): ?>
                            <option value="<?= e($code) ?>" <?= ($op['booking_mode'] ?? 'CATEGORIES') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Тип размещения
                    <select name="placement_type">
                        <?php foreach (['ROOM' => 'Номер', 'ROOM_BED' => 'Место в номере', 'APARTMENT' => 'Апартаменты', 'HOUSE' => 'Дом', 'COTTAGE' => 'Коттедж', 'BUNGALOW' => 'Бунгало', 'PLACE' => 'Место', 'GAZEBO' => 'Беседка', 'NONE' => 'Не определён'] as $code => $label): ?>
                            <option value="<?= e($code) ?>" <?= ($op['placement_type'] ?? 'ROOM') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Валютa<input name="currency" maxlength="8" value="<?= e((string)($op['currency'] ?? 'RUB')) ?>"></label>
                <label>Знаков после запятой<input name="price_decimals" value="<?= (int)($op['price_decimals'] ?? 0) ?>"></label>
                <label>Заезд по умолчанию<input type="time" name="checkin_time" value="<?= e((string)($op['checkin_time'] ?? '14:00')) ?>"></label>
                <label>Выезд по умолчанию<input type="time" name="checkout_time" value="<?= e((string)($op['checkout_time'] ?? '12:00')) ?>"></label>
                <label>Детский возраст<input name="child_age" value="<?= (int)($op['child_age'] ?? 5) ?>"></label>
                <label>Режим платежей
                    <select name="payment_mode">
                        <?php foreach (['STAGED' => 'Поэтапный', 'FULL' => 'Полная сумма'] as $code => $label): ?>
                            <option value="<?= e($code) ?>" <?= ($op['payment_mode'] ?? 'STAGED') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php if (($ctx['scope'] ?? '') === 'location'): ?>
                    <label>Ставка турналога, %<input name="tax_rate" value="<?= e((string)(float)($op['tax_rate'] ?? 0)) ?>"></label>
                <?php endif; ?>
                <label>Ставка НДС, %<input name="vat_rate" value="<?= e((string)(float)($op['vat_rate'] ?? 0)) ?>"></label>
                <label>Статус при выезде
                    <select name="auto_status_out">
                        <?php foreach (['' => 'Не менять', 'CHECKOUT' => 'Выезд', 'NEW' => 'Не подтверждено', 'HOLD' => 'Резерв'] as $code => $label): ?>
                            <option value="<?= e($code) ?>" <?= (string)($op['auto_status_out'] ?? '') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <label class="check"><input type="checkbox" name="children_enabled" value="1" <?= !empty($op['children_enabled']) ? 'checked' : '' ?>> Есть детское размещение</label>
            <?php if (($ctx['scope'] ?? '') === 'location'): ?>
                <label class="check"><input type="checkbox" name="tax_enabled" value="1" <?= !empty($op['tax_enabled']) ? 'checked' : '' ?>> Считать туристический налог</label>
                <p class="muted small">Турналог считается от стоимости проживания и хранится в каждой брони отдельно. Ставка задаётся только для этой локации — на соседние не распространяется.</p>
            <?php else: ?>
                <p class="muted small">Турналог включается и настраивается в настройках конкретной локации. На этом уровне он не задаётся.</p>
            <?php endif; ?>
            <label class="check"><input type="checkbox" name="calendar_days" value="1" <?= !empty($op['calendar_days']) ? 'checked' : '' ?>> Считать по календарным дням</label>
            <div class="row"><button class="btn" type="submit">Сохранить</button></div>
        </form>
    </section>
<?php endif; ?>

<section class="card">
    <h2>Ключи API бронирования</h2>
    <p class="muted small">Новая пара «ключ + секрет» выдаётся один раз: сохраните её сразу, повторно показать нельзя.
        Прежние ключи после выпуска новых перестают работать.</p>
    <form method="post" action="/settings/api-keys" data-confirm="Выпустить новую пару ключей? Старые перестанут работать.">
        <?= csrf_field() ?>
        <button class="btn btn-ghost" type="submit">Выпустить новую пару ключей</button>
    </form>
</section>

<?php if ($ctx['scope'] === 'global'): ?>
    <?php $b24 = $values['b24']; ?>
    <section class="card">
        <h2>Интеграция с Битрикс24</h2>
        <p class="muted small">Обмен с CRM портала: брони и оплаты уходят в сделки (или лиды), гости — в контакты,
            смена стадии в CRM меняет статус брони. Подключение одно на все локации.</p>
        <form class="stack" method="post" action="/settings/save">
            <?= csrf_field() ?>
            <input type="hidden" name="section" value="b24">
            <label class="check"><input type="checkbox" name="b24_enabled" value="1" <?= !empty($b24['enabled']) ? 'checked' : '' ?>> интеграция включена</label>
            <label>Входящий вебхук портала<input name="b24_webhook" value="<?= e((string)($b24['webhook'] ?? '')) ?>" maxlength="255" placeholder="https://портал.bitrix24.ru/rest/1/ключ"></label>
            <p class="muted small">Создаётся в Битрикс24: «Разработчикам» → «Другое» → «Вебхук входящий». Права: <b>crm</b> и <b>user</b>.</p>
            <label>Тип записи в CRM
                <select name="b24_mode">
                    <option value="deal" <?= ($b24['mode'] ?? 'deal') === 'deal' ? 'selected' : '' ?>>Сделка</option>
                    <option value="lead" <?= ($b24['mode'] ?? '') === 'lead' ? 'selected' : '' ?>>Лид</option>
                </select>
            </label>
            <label>Код приложения (для ответов от CRM)<input name="b24_app_token" value="<?= e((string)($b24['app_token'] ?? '')) ?>" maxlength="64" placeholder="случайная строка"></label>
            <button class="btn" type="submit">Сохранить интеграцию</button>
        </form>
        <form class="row" method="post" action="/settings/b24-test" style="margin-top:12px">
            <?= csrf_field() ?>
            <button class="btn btn-ghost" type="submit">Проверить подключение</button>
        </form>
        <?php
        $q = $b24Queue ?? [];
        if ($q): ?>
            <p class="muted small">Очередь в CRM:
                новых <?= (int)($q['NEW'] ?? 0) ?>, не доставлено <?= (int)($q['FAILED'] ?? 0) ?>,
                доставлено <?= (int)($q['SENT'] ?? 0) ?>.
                Отправка — cron: <code>php bin/b24_flush.php</code>.</p>
        <?php endif; ?>
        <p class="muted small">Синхронизация статусов из CRM: в Битрикс24 создайте исходящий вебхук
            на событие <code>ONCRMDEALUPDATE</code> (для лидов — <code>ONCRMLEADUPDATE</code>) с адресом
            <code><?= e(rtrim((string)($_SERVER['REQUEST_SCHEME'] ?? 'https'), '/') . '://' . (string)($_SERVER['HTTP_HOST'] ?? 'домен')) ?>/api/b24/event</code>
            и тем же кодом приложения. Отмена сделки → бронь отменена, «Успешно» → выезд.</p>
    </section>
<?php endif; ?>

<section class="card">
    <h2>Проверка почты</h2>
    <form class="row" method="post" action="/settings/mail-test">
        <?= csrf_field() ?><?= $hidden ?>
        <?php if ($ctx['scope'] !== 'location'): ?>
            <label>Ящик локации
                <select name="loc">
                    <option value="0">Первая настроенная</option>
                    <?php foreach ($locations as $loc): ?>
                        <option value="<?= (int)$loc['id'] ?>" <?= (int)$ctx['location_id'] === (int)$loc['id'] ? 'selected' : '' ?>><?= e($loc['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <label>Кому отправить<input type="email" name="to" placeholder="адрес администратора"></label>
        <button class="btn btn-ghost" type="submit">Отправить тестовое письмо</button>
    </form>
</section>

<?php if ($ctx['scope'] !== 'location'): ?>
    <section class="card">
        <h2>Правила</h2>
        <p class="muted small">Действует: <?= e($ctx['scope'] === 'global' ? 'для всех, если ниже не переопределено' : 'для этого направления, если не переопределено сверху') ?>.</p>
        <table class="tbl">
            <thead><tr><th>Параметр</th><th>Значение</th><th>Источник</th><th></th></tr></thead>
            <tbody>
            <?php $ruleTitles = ['prepay_ttl_minutes' => 'Срок оплаты брони, мин', 'cancel_hours' => 'Бесплатная отмена, часов', 'price_round' => 'Округление цены, ₽']; ?>
            <?php foreach ($ruleTitles as $ruleKey => $ruleTitle): ?>
                <tr>
                    <td><?= e($ruleTitle) ?></td>
                    <td><b><?= e((string)($effective[$ruleKey]['value'] ?? '—')) ?></b></td>
                    <td class="muted small"><?= e(['direction' => 'направление', 'location' => 'локация', 'global' => 'общие', 'default' => 'по умолчанию', 'none' => 'не задано'][$effective[$ruleKey]['source']] ?? '') ?></td>
                    <td>
                        <form class="filters" method="post" action="/settings/scope/save">
                            <?= csrf_field() ?><?= $hidden ?>
                            <input type="hidden" name="section" value="rule">
                            <input type="hidden" name="rule_key" value="<?= e($ruleKey) ?>">
                            <input name="rule_value" value="<?= e((string)($effective[$ruleKey]['value'] ?? '')) ?>" style="width:90px">
                            <button class="btn btn-sm" type="submit">Сохранить</button>
                        </form>
                        <form method="post" action="/settings/scope/save">
                            <?= csrf_field() ?><?= $hidden ?>
                            <input type="hidden" name="section" value="rule">
                            <input type="hidden" name="rule_key" value="<?= e($ruleKey) ?>">
                            <input type="hidden" name="rule_value" value="">
                            <button class="link small" type="submit">Сбросить к верхнему уровню</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($ctx['scope'] === 'direction'): ?>
            <p class="muted small">Мин. срок, шаг, буфер и предоплата направления редактируются в разделе «Структура».</p>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if (!empty($dev)): ?>
    <?php include __DIR__ . '/_dev_git.php'; ?>
<?php endif; ?>
