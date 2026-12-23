<?php $active = 'settings'; ?>
<header class="topbar">
    <div>
        <h1>Настройки</h1>
        <p class="muted">Объект, платёжные системы, интеграции</p>
    </div>
</header>

<div class="cols">
    <section class="card">
        <h2>Объект размещения</h2>
        <form class="stack" method="post" action="/settings/save">
            <?= csrf_field() ?>
            <input type="hidden" name="section" value="hotel">
            <label>Название<input name="hotel_name" value="<?= e((string)($hotel['name'] ?? '')) ?>" maxlength="120"></label>
            <label>Слоган<input name="hotel_tagline" value="<?= e((string)($hotel['tagline'] ?? '')) ?>" maxlength="160"></label>
            <label>Телефон<input name="hotel_phone" value="<?= e((string)($hotel['phone'] ?? '')) ?>" maxlength="40"></label>
            <label>E-mail<input name="hotel_email" value="<?= e((string)($hotel['email'] ?? '')) ?>" maxlength="120"></label>
            <button class="btn" type="submit">Сохранить</button>
        </form>
    </section>

    <section class="card" id="org">
        <h2>Реквизиты организации</h2>
        <p class="muted" style="margin-top:-6px">Печатаются в счёте на оплату для юрлиц.</p>
        <form class="stack" method="post" action="/settings">
            <?= csrf_field() ?>
            <input type="hidden" name="section" value="org">
            <label>Наименование<input name="org_name" value="<?= e((string)setting_get('org_name', '')) ?>" maxlength="255"></label>
            <label>ИНН<input name="org_inn" value="<?= e((string)setting_get('org_inn', '')) ?>" maxlength="12" inputmode="numeric"></label>
            <label>КПП<input name="org_kpp" value="<?= e((string)setting_get('org_kpp', '')) ?>" maxlength="9" inputmode="numeric"></label>
            <label>ОГРН / ОГРНИП<input name="org_ogrn" value="<?= e((string)setting_get('org_ogrn', '')) ?>" maxlength="15" inputmode="numeric"></label>
            <label>Юридический адрес<input name="org_address" value="<?= e((string)setting_get('org_address', '')) ?>" maxlength="255"></label>
            <label>Банк<input name="org_bank" value="<?= e((string)setting_get('org_bank', '')) ?>" maxlength="255"></label>
            <label>БИК<input name="org_bik" value="<?= e((string)setting_get('org_bik', '')) ?>" maxlength="9" inputmode="numeric"></label>
            <label>Корр. счёт<input name="org_corr_account" value="<?= e((string)setting_get('org_corr_account', '')) ?>" maxlength="20" inputmode="numeric"></label>
            <label>Расчётный счёт<input name="org_account" value="<?= e((string)setting_get('org_account', '')) ?>" maxlength="20" inputmode="numeric"></label>
            <label>Телефон<input name="org_phone" value="<?= e((string)setting_get('org_phone', '')) ?>" maxlength="40"></label>
            <label>E-mail<input name="org_email" value="<?= e((string)setting_get('org_email', '')) ?>" maxlength="120"></label>
            <button class="btn" type="submit">Сохранить</button>
        </form>
    </section>

    <section class="card">
        <h2>Интеграция с Битрикс24</h2>
        <form class="stack" method="post" action="/settings/save">
            <?= csrf_field() ?>
            <input type="hidden" name="section" value="b24">
            <label>Включена
                <select name="b24_enabled">
                    <option value="0" <?= empty($b24['enabled']) ? 'selected' : '' ?>>Нет</option>
                    <option value="1" <?= !empty($b24['enabled']) ? 'selected' : '' ?>>Да</option>
                </select>
            </label>
            <label>Входящий вебхук<input name="b24_webhook" value="<?= e((string)($b24['webhook'] ?? '')) ?>" maxlength="255" placeholder="https://portal/rest/1/..."></label>
            <button class="btn" type="submit">Сохранить</button>
            <p class="muted small">Интеграция пока выключена. События броней уже ставятся в очередь —
                при включении они уйдут в CRM лидами с полями заезда, выезда, номера и суммы.</p>
        </form>
    </section>
</div>

<section class="card">
    <h2>Онлайн-оплата</h2>
    <form class="stack" method="post" action="/settings/save">
        <?= csrf_field() ?>
        <input type="hidden" name="section" value="payments">
        <div class="cols">
            <div class="stack box">
                <b>ЮKassa — карты</b>
                <p class="muted small"><?= e($providers['yookassa']['hint']) ?></p>
                <label>Включена
                    <select name="enabled_yookassa">
                        <option value="0" <?= empty($config['yookassa']['enabled']) ? 'selected' : '' ?>>Нет</option>
                        <option value="1" <?= !empty($config['yookassa']['enabled']) ? 'selected' : '' ?>>Да</option>
                    </select>
                </label>
                <label>shopId<input name="shop_id_yookassa" value="<?= e((string)($config['yookassa']['shop_id'] ?? '')) ?>" maxlength="120"></label>
                <label>Секретный ключ<input type="password" name="secret_yookassa" value="<?= e((string)($config['yookassa']['secret'] ?? '')) ?>" maxlength="255"></label>
            </div>
            <div class="stack box">
                <b>СБП</b>
                <p class="muted small"><?= e($providers['sbp']['hint']) ?></p>
                <label>Включён
                    <select name="enabled_sbp">
                        <option value="0" <?= empty($config['sbp']['enabled']) ? 'selected' : '' ?>>Нет</option>
                        <option value="1" <?= !empty($config['sbp']['enabled']) ? 'selected' : '' ?>>Да</option>
                    </select>
                </label>
                <label>shopId<input name="shop_id_sbp" value="<?= e((string)($config['sbp']['shop_id'] ?? '')) ?>" maxlength="120"></label>
                <label>Секретный ключ<input type="password" name="secret_sbp" value="<?= e((string)($config['sbp']['secret'] ?? '')) ?>" maxlength="255"></label>
            </div>
        </div>
        <div class="actions">
            <button class="btn" type="submit">Сохранить платёжные настройки</button>
            <span class="muted small">Вебхук ЮKassa: <?= e(base_url()) ?>/pay/webhook/yookassa</span>
        </div>
    </form>
</section>

<?php $pm = $paymentModule ?? []; ?>
<section class="card" id="payments">
    <h2>Платёжный модуль</h2>
    <p class="muted small">Как гость оплачивает бронь в модуле бронирования: способы оплаты, размер предоплаты,
        статус брони после оплаты и отмена неоплаченных.</p>
    <form class="stack" method="post" action="/settings/save">
        <?= csrf_field() ?>
        <input type="hidden" name="section" value="payment_module">
        <div class="form-grid">
            <label>Включить платёжный модуль
                <select name="pm_enabled">
                    <option value="0" <?= empty($pm['enabled']) ? 'selected' : '' ?>>Нет</option>
                    <option value="1" <?= !empty($pm['enabled']) ? 'selected' : '' ?>>Да</option>
                </select>
            </label>
            <label>Статус брони после оплаты
                <select name="pm_status_after">
                    <?php foreach (['PENDING' => 'Не подтверждено', 'CONFIRMED' => 'Подтверждено', 'CHECKIN' => 'Заезд'] as $code => $label): ?>
                        <option value="<?= e($code) ?>" <?= ($pm['status_after'] ?? '') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Предоплата по умолчанию
                <select name="pm_prepay_mode">
                    <?php foreach (['FULL' => 'Вся сумма', 'FIRST_NIGHT' => 'Стоимость первых суток', 'FIXED' => 'Фиксированная сумма', 'PERCENT' => 'Процент от суммы'] as $code => $label): ?>
                        <option value="<?= e($code) ?>" <?= ($pm['prepay_mode'] ?? '') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Сумма или процент<input name="pm_prepay_value" value="<?= e((string)(float)($pm['prepay_value'] ?? 0)) ?>" maxlength="12"></label>
            <label>Оплата при заселении доступна за, дней до заезда (0 — всегда)
                <input name="pm_onsite_days" value="<?= (int)($pm['onsite_days'] ?? 0) ?>" maxlength="3"></label>
            <label>Отменить бронь, если не оплачена в течение, дней (0 — не отменять)
                <input name="pm_unpaid_days" value="<?= (int)($pm['unpaid_days'] ?? 0) ?>" maxlength="3"></label>
            <label>Статус неоплаченной брони
                <select name="pm_unpaid_status">
                    <?php foreach (['CANCELLED' => 'Отменено', 'NOSHOW' => 'Незаезд', 'PENDING' => 'Не подтверждено'] as $code => $label): ?>
                        <option value="<?= e($code) ?>" <?= ($pm['unpaid_status'] ?? '') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Напоминать гостю об оплате раз в сутки
                <select name="pm_remind">
                    <option value="0" <?= empty($pm['remind']) ? 'selected' : '' ?>>Нет</option>
                    <option value="1" <?= !empty($pm['remind']) ? 'selected' : '' ?>>Да</option>
                </select>
            </label>
        </div>
        <fieldset class="box">
            <legend>Способы оплаты в модуле бронирования</legend>
            <?php $methods = (array)($pm['methods'] ?? []); ?>
            <?php foreach (['onsite' => 'Оплата при заселении', 'card' => 'Онлайн банковской картой', 'sbp' => 'Онлайн через СБП', 'requisites' => 'По банковским реквизитам'] as $code => $label): ?>
                <label class="check">
                    <input type="checkbox" name="pm_methods[]" value="<?= e($code) ?>" <?= in_array($code, $methods, true) ? 'checked' : '' ?>>
                    <?= e($label) ?>
                </label>
            <?php endforeach; ?>
        </fieldset>
        <label>Сообщение после успешной оплаты
            <textarea name="pm_message" rows="2" maxlength="1000"><?= e((string)($pm['message'] ?? '')) ?></textarea></label>
        <button class="btn" type="submit">Сохранить настройки модуля</button>
    </form>

    <h3>Варианты оплаты</h3>
    <p class="muted small">Свои варианты для страницы оформления брони: название, описание и инструкция по оплате.</p>
    <?php if (!empty($paymentOptions)): ?>
    <table class="tbl">
        <thead><tr><th>Название</th><th>Оплачивается</th><th>Показывать</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($paymentOptions as $opt): ?>
            <tr>
                <td><b><?= e((string)$opt['name']) ?></b>
                    <?php if ((string)$opt['description'] !== ''): ?><div class="muted small"><?= e((string)$opt['description']) ?></div><?php endif; ?></td>
                <td><?= e(payment_option_label($opt)) ?></td>
                <td><?= (int)$opt['active'] === 1 ? 'да' : 'нет' ?></td>
                <td>
                    <form method="post" action="/settings/payment-option/delete" class="inline" data-confirm="Удалить вариант оплаты?">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int)$opt['id'] ?>">
                        <button class="link danger" type="submit">Удалить</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?>
        <p class="empty">Вариантов пока нет — работают только способы оплаты выше.</p>
    <?php endif; ?>

    <form class="stack box" method="post" action="/settings/payment-option">
        <?= csrf_field() ?>
        <div class="form-grid">
            <label>Название<input name="name" required maxlength="120" placeholder="Оплата по номеру карты"></label>
            <label>Оплачивается
                <select name="pay_mode">
                    <option value="FULL">Вся сумма</option>
                    <option value="FIRST_NIGHT">Стоимость первых суток</option>
                    <option value="FIXED">Фиксированная сумма</option>
                    <option value="PERCENT">Процент от суммы</option>
                </select>
            </label>
            <label>Сумма или процент<input name="fixed_amount" value="0" maxlength="12"></label>
            <label>Процент<input name="percent" value="0" maxlength="5"></label>
            <label>№ по порядку<input name="sort" value="100" maxlength="4"></label>
            <label>Показывать
                <select name="active"><option value="1">Да</option><option value="0">Нет</option></select>
            </label>
        </div>
        <label>Описание<textarea name="description" rows="2" maxlength="500"></textarea></label>
        <label>Инструкция по оплате<textarea name="instruction" rows="3" maxlength="4000"></textarea></label>
        <button class="btn btn-sm" type="submit">Добавить вариант</button>
    </form>
</section>

<section class="card">
    <h2>API бронирования</h2>
    <p class="muted small">
        Внешняя система создаёт заказы, меняет статусы и читает свободные номера.
        Авторизация — ключ в параметре <code>api_key</code>, доверенная сумма — <code>secret_key</code>.
    </p>
    <div class="api-doc">
        <pre>POST <?= e(base_url()) ?>/booking/order
     api_key=...&parent_tables_count[12]=1
     &time_from=16.12.2026&time_to=17.12.2026
     &cl_name=Пётр&phone=+79009999999&comment=...

POST <?= e(base_url()) ?>/booking/action/changeOrderStatus
     api_key=...&secret_key=...&status=b&num=171

GET  <?= e(base_url()) ?>/booking/get_free_tables?time_from=16.12.2026&time_to=17.12.2026
     api_key=...</pre>
        <p class="muted small">Статусы: <code>b</code> — подтверждена, <code>r</code> — новая,
            <code>p</code> — оплачена, <code>c</code> — отменена, <code>released</code> — выехал.
            Почасовые заказы передаются со временем в <code>time_from</code> / <code>time_to</code>
            (например <code>16.12.2026 10:00</code>).</p>
    </div>
    <dl class="kv">
        <dt>Ключ выдан</dt>
        <dd><?= setting_get('api_key_hash') ? 'да, ' . e(date('d.m.Y H:i', strtotime((string)setting_get('api_key_issued_at', 'now')))) : 'ещё не выдавался' ?></dd>
    </dl>
    <form method="post" action="/settings/api-keys"
          data-confirm="Выпустить новые ключи? Старые перестанут работать.">
        <?= csrf_field() ?>
        <button class="btn" type="submit">Выпустить ключи API</button>
    </form>
</section>

<section class="card">
    <h2>Roistat — сквозная аналитика</h2>
    <p class="muted small">
        Бронь уходит в Roistat вместе с меткой визита <code>roistat_visit</code>, поэтому
        рекламный источник связывается с заказом. Адрес вебхука берётся в личном кабинете
        Roistat: «Интеграции» → «Свой вебхук».
    </p>
    <form class="stack" method="post" action="/settings/save">
        <?= csrf_field() ?>
        <input type="hidden" name="section" value="roistat">
        <label>Включена
            <select name="roistat_enabled">
                <option value="0" <?= empty($roistat['enabled']) ? 'selected' : '' ?>>Нет</option>
                <option value="1" <?= !empty($roistat['enabled']) ? 'selected' : '' ?>>Да</option>
            </select>
        </label>
        <label>Адрес вебхука (https)
            <input name="roistat_webhook" value="<?= e((string)($roistat['webhook'] ?? '')) ?>" maxlength="255"
                   placeholder="https://cloud.roistat.com/...">
        </label>
        <label>Номер проекта (необязательно)
            <input name="roistat_project" value="<?= e((string)($roistat['project'] ?? '')) ?>" maxlength="32">
        </label>
        <button class="btn" type="submit">Сохранить</button>
        <p class="muted small">Передаём: номер брони, сумму, статус, даты, номер, метку визита.
            Отправка идёт после создания брони; ошибки пишутся в журнал.</p>
    </form>
</section>

<section class="card">
    <h2>Блок бронирования для сторонних сайтов</h2>
    <p class="muted small">
        Вставьте блок на сайт партнёра. Внутри — изолированная рамка, высота подстраивается
        автоматически, метка Roistat передаётся из cookie сайта-владельца.
    </p>
    <form class="stack" method="post" action="/settings/save">
        <?= csrf_field() ?>
        <input type="hidden" name="section" value="embed">
        <label>Встраивание включено
            <select name="embed_enabled">
                <option value="0" <?= empty($embed['enabled']) ? 'selected' : '' ?>>Нет</option>
                <option value="1" <?= !empty($embed['enabled']) ? 'selected' : '' ?>>Да</option>
            </select>
        </label>
        <label>Разрешённые домены (по одному в строке)
            <textarea name="embed_domains" rows="4" placeholder="site-partner.ru&#10;www.site-partner.ru"><?= e((string)($embed['domains'] ?? '')) ?></textarea>
        </label>
        <button class="btn" type="submit">Сохранить</button>
        <p class="muted small">Пока список пуст, блок не открывается ни на одном сайте.</p>
    </form>

    <?php if (!empty($embedDomains)): ?>
        <hr>
        <p class="muted small">Код для сайта:</p>
        <pre>&lt;div id="avs-booking"&gt;&lt;/div&gt;
&lt;script src="<?= e(base_url()) ?>/embed.js"&gt;&lt;/script&gt;</pre>
        <p class="muted small">Вариант без скрипта:</p>
        <pre>&lt;iframe src="<?= e(base_url()) ?>/embed/book"
        style="width:100%;height:780px;border:0"&gt;&lt;/iframe&gt;</pre>
        <p class="muted small">Разрешено на: <?= e(implode(', ', $embedDomains)) ?></p>
    <?php endif; ?>
</section>

<?php if (!empty($dev)): ?>
    <?php include __DIR__ . '/_dev_git.php'; ?>
<?php endif; ?>

<section class="card">
    <h2>Почта и уведомления гостям</h2>
    <p class="muted small">Письма уходят через ваш почтовый сервер напрямую. Яндекс: smtp.yandex.ru, порт 465, SSL (пароль — «пароль приложения» из настроек аккаунта). Mail.ru: smtp.mail.ru, порт 465, SSL.</p>
    <form class="stack" method="post" action="/settings/save">
        <?= csrf_field() ?>
        <input type="hidden" name="section" value="mail">
        <label>Отправка писем
            <select name="mail_enabled">
                <option value="0" <?= empty($mail['enabled']) ? 'selected' : '' ?>>Выключена</option>
                <option value="1" <?= !empty($mail['enabled']) ? 'selected' : '' ?>>Включена</option>
            </select>
        </label>
        <label>Сервер SMTP<input name="mail_host" value="<?= e((string)$mail['host']) ?>" placeholder="smtp.yandex.ru"></label>
        <label>Порт<input name="mail_port" type="number" min="1" max="65535" value="<?= (int)$mail['port'] ?>"></label>
        <label>Шифрование
            <select name="mail_secure">
                <option value="ssl" <?= ($mail['secure'] ?? '') === 'ssl' ? 'selected' : '' ?>>SSL (обычно 465)</option>
                <option value="tls" <?= ($mail['secure'] ?? '') === 'tls' ? 'selected' : '' ?>>STARTTLS (обычно 587)</option>
                <option value="none" <?= ($mail['secure'] ?? '') === 'none' ? 'selected' : '' ?>>Без шифрования</option>
            </select>
        </label>
        <label>Логин<input name="mail_username" value="<?= e((string)$mail['username']) ?>" autocomplete="off"></label>
        <label>Пароль<input type="password" name="mail_password" value="" autocomplete="new-password"
            placeholder="<?= !empty($mail['password']) ? 'сохранён — оставьте пустым, чтобы не менять' : 'пароль приложения' ?>"></label>
        <label>Адрес отправителя<input name="mail_from_email" value="<?= e((string)$mail['from_email']) ?>" placeholder="booking@your-hotel.ru"></label>
        <label>Имя отправителя<input name="mail_from_name" value="<?= e((string)$mail['from_name']) ?>" placeholder="Отель"></label>
        <label>Почта администратора<input name="mail_admin_email" value="<?= e((string)$mail['admin_email']) ?>" placeholder="admin@your-hotel.ru"></label>

        <h3>Какие письма отправлять</h3>
        <table class="kv">
            <tr><th>Событие</th><th>Гостю</th><th>Администратору</th></tr>
            <?php foreach ($notifyEvents as $ev => $label): ?>
                <tr>
                    <td><?= e($label) ?></td>
                        <td><input type="checkbox" name="ev_<?= e($ev) ?>_guest" value="1"
                                   aria-label="Письмо гостю по событию «<?= e($ev) ?>»"
                                   title="Гостю" <?= !empty($mail['events'][$ev]['guest']) ? 'checked' : '' ?>></td>
                        <td><input type="checkbox" name="ev_<?= e($ev) ?>_admin" value="1"
                                   aria-label="Письмо администратору по событию «<?= e($ev) ?>»"
                                   title="Администратору" <?= !empty($mail['events'][$ev]['admin']) ? 'checked' : '' ?>></td>
                </tr>
            <?php endforeach; ?>
        </table>

        <h3>Тексты писем</h3>
        <p class="muted small">Переменные: {code} {guest} {room} {type} {dates} {sum} {paid} {prepay} {status} {hotel} {phone_hotel} {comment} {guest_phone} {guest_email} {source}. Пустое поле — берётся стандартный текст.</p>
        <?php foreach ($notifyEvents as $ev => $label): ?>
            <details>
                <summary><?= e($label) ?></summary>
                <label>Гостю — тема<input name="tpl_<?= e($ev) ?>_guest_subject" value="<?= e((string)($notifyTemplates[$ev]['guest']['subject'] ?? '')) ?>"></label>
                <label>Гостю — текст<textarea name="tpl_<?= e($ev) ?>_guest_body" rows="6"><?= e((string)($notifyTemplates[$ev]['guest']['body'] ?? '')) ?></textarea></label>
                <label>Администратору — тема<input name="tpl_<?= e($ev) ?>_admin_subject" value="<?= e((string)($notifyTemplates[$ev]['admin']['subject'] ?? '')) ?>"></label>
                <label>Администратору — текст<textarea name="tpl_<?= e($ev) ?>_admin_body" rows="5"><?= e((string)($notifyTemplates[$ev]['admin']['body'] ?? '')) ?></textarea></label>
            </details>
        <?php endforeach; ?>

        <button class="btn" type="submit">Сохранить настройки почты</button>
    </form>
    <hr>
    <form class="stack" method="post" action="/settings/mail-test">
        <?= csrf_field() ?>
        <label>Проверка: отправить тестовое письмо на
            <input name="to" value="<?= e((string)$mail['admin_email']) ?>" placeholder="you@example.ru"></label>
        <button class="btn btn-ghost" type="submit">Отправить тестовое письмо</button>
        <p class="muted small">Если письма не доходят — проверьте папку «Спам» и пароль приложения.</p>
    </form>
</section>

<section class="card">
    <h2>Обмен с 1С</h2>
    <p class="muted small">Система передаёт 1С события по броням: создание, изменение, оплату и отмену — JSON-запросом на указанный адрес. Приём заявок из 1С — через публичный API (раздел «API бронирования» выше).</p>
    <form class="stack" method="post" action="/settings/save">
        <?= csrf_field() ?>
        <input type="hidden" name="section" value="one_c">
        <label>Обмен событиями
            <select name="one_c_enabled">
                <option value="0" <?= empty($oneC['enabled']) ? 'selected' : '' ?>>Выключен</option>
                <option value="1" <?= !empty($oneC['enabled']) ? 'selected' : '' ?>>Включён</option>
            </select>
        </label>
        <label>Адрес приёма в 1С (https)<input name="one_c_url" value="<?= e((string)$oneC['url']) ?>" placeholder="https://server.1c.ru/hs/booking/events"></label>
        <label>Токен<input name="one_c_token" value="<?= e((string)$oneC['token']) ?>" autocomplete="off" placeholder="X-Api-Key и Authorization: Bearer"></label>
        <label>Таймаут, секунд<input name="one_c_timeout" type="number" min="3" max="60" value="<?= (int)$oneC['timeout'] ?>"></label>
        <button class="btn" type="submit">Сохранить настройки 1С</button>
    </form>
    <form class="stack" method="post" action="/settings/one-c-test">
        <?= csrf_field() ?>
        <button class="btn btn-ghost" type="submit">Проверить связь с 1С</button>
    </form>

    <?php if (!empty($oneCLog)): ?>
        <hr>
        <h3>Последние отправки</h3>
        <table class="kv">
            <tr><th>Когда</th><th>Событие</th><th>Статус</th><th>Попытки</th><th>Ошибка</th></tr>
            <?php foreach ($oneCLog as $row): ?>
                <tr>
                    <td><?= e((string)$row['created_at']) ?></td>
                    <td><?= e((string)$row['event']) ?></td>
                    <td><?= e((string)$row['status']) ?></td>
                    <td><?= (int)$row['attempts'] ?></td>
                    <td><?= e(mb_substr((string)$row['last_error'], 0, 120)) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</section>
