# Перенос системы бронирования на собственный хостинг

Документ описывает перенос работающей системы с платформы VibeCode на ваш сервер
целиком: файлы, база данных, настройки, DNS и проверка.

## 1. Что переносим

> **Быстрый путь.** На чистом сервере достаточно скопировать папку и открыть
> `https://ваш-домен/install.php` — мастер сделает шаги 3–8 этого документа сам
> (база, схема, администратор, конфигурация, защита каталогов). Ручной порядок
> ниже нужен, когда важна тонкая настройка или переносятся существующие данные.

| Компонент | Что это | Куда едет |
|---|---|---|
| Код приложения | `public/`, `src/`, `bin/` | каталог сайта на сервере |
| Схема БД | `src/schema.php` | создаётся автоматически или из дампа |
| Данные | брони, гости, фонд, тарифы, настройки | дамп `export-*.sql` |
| Логи | `storage/app.log` | каталог `storage/` |

Внешних зависимостей нет: ни Composer, ни npm. Это упрощает перенос — достаточно
скопировать папку и подключить базу.

## 2. Требования к серверу

Минимум для отеля до 300 пользователей: 2 vCPU, 2 ГБ RAM, 20 ГБ SSD.

- PHP **8.2+** (рекомендуется 8.3), расширения: `pdo_mysql`, `mbstring`, `curl`,
  `openssl`, `json`, `fileinfo`
- MySQL **8.0+** или MariaDB **10.6+**, кодировка `utf8mb4`
- nginx или Apache, HTTPS-сертификат
- `php-fpm` с 4–8 воркерами

Проверка версии и расширений:

```sh
php -v
php -m | grep -E 'pdo_mysql|mbstring|curl|openssl'
```

## 3. Подготовка сервера (Ubuntu 24.04)

### Установка мастером (рекомендуется)

Порядок для чистого сервера:

1. Скопировать папку проекта в каталог сайта (шаг 4 ниже).
2. Дать права на запись: `sudo chown -R www-data:www-data storage && sudo chmod -R 770 storage`.
   Корень папки тоже должен быть доступен на запись — мастер создаст в нём `config.local.php`.
3. Открыть `https://ваш-домен/install.php`.
4. Шаги мастера:
   - **Проверка окружения** — версия PHP, расширения, права, адрес веб-корня;
   - **База данных** — host, порт, имя, пользователь, пароль. Мастер сам выполнит
     `CREATE DATABASE IF NOT EXISTS` и подключится. Если MySQL недоступен,
     предложит файловый режим (данные в `storage/booking.sqlite`);
   - **Развёртывание** — создаёт таблицы, справочники и (по выбору) демо-данные;
   - **Отель и вход** — название, телефон, логин и пароль управляющего;
   - **Оплата** — необязательный шаг: ЮKassa и СБП можно включить позже в настройках.
5. Мастер запишет `config.local.php` (права 640), поставит замок
   `storage/installed.lock` и создаст `.htaccess` с заглушками в `src/`, `bin/`,
   `storage/`, `docs/`, если веб-корень указывает на корень папки.
6. Удалить `install.php` и `public/install.php` — они больше не нужны.

Повторный запуск установщика блокируется. Переустановка: удалить
`storage/installed.lock` и `config.local.php`, данные в базе сохранятся.

Ручные шаги 5–8 ниже остаются актуальны, если вы настраиваете MySQL и nginx
до запуска мастера или хотите полный контроль над каждым параметром.

```sh
sudo apt update
sudo apt install -y nginx mysql-server php8.3-fpm php8.3-mysql php8.3-mbstring \
  php8.3-curl php8.3-xml certbot python3-certbot-nginx rsync
```

Каталог сайта:

```sh
sudo mkdir -p /var/www/booking
sudo chown -R www-data:www-data /var/www/booking
```

## 4. Перенос файлов

С текущего сервера (или из рабочей папки проекта):

```sh
rsync -avz --exclude 'storage/*.sqlite*' -e ssh ./ user@your-server:/var/www/booking/
```

На новом сервере:

```sh
cd /var/www/booking
sudo chown -R www-data:www-data storage
sudo chmod -R 770 storage
```

Веб-корень — только `public/`. Каталоги `src/`, `bin/`, `storage/`, `docs/`
наружу не отдаются.

## 5. База данных

Создать базу и отдельного пользователя (не root):

```sql
CREATE DATABASE avs_booking CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'booking'@'localhost' IDENTIFIED BY '<сильный-пароль>';
GRANT ALL PRIVILEGES ON avs_booking.* TO 'booking'@'localhost';
FLUSH PRIVILEGES;
```

### Вариант А — с сохранением данных (обычный случай)

На источнике сделать дамп:

```sh
php bin/export.php booking-data.sql
```

На новом сервере загрузить:

```sh
mysql -u booking -p avs_booking < booking-data.sql
```

Дамп содержит и `CREATE TABLE IF NOT EXISTS`, и данные.

### Вариант Б — пустая система

Ничего загружать не нужно: при первом запуске схема и демо-справочники
(объект, категории, номера) создадутся сами. Перед вводом в эксплуатацию
демо-брони удаляются в разделе «Брони» или запросом
`DELETE FROM bookings; DELETE FROM payments;`.

## 6. Настройка приложения

Приложение читает **переменные окружения**, файла `.env` нет.

| Переменная | Значение |
|---|---|
| `DB_HOST` | `127.0.0.1` |
| `DB_PORT` | `3306` |
| `DB_NAME` | `avs_booking` |
| `DB_USER` | `booking` |
| `DB_PASSWORD` | пароль из шага 5 |
| `APP_ALLOW_LOCAL_LOGIN` | **`1`** — на своём хостинге обязателен |
| `APP_TZ` | `Europe/Moscow` |
| `DATA_DIR` | `/var/www/booking/storage` |

`APP_ALLOW_LOCAL_LOGIN=1` включать обязательно: вне платформы VibeCode нет шлюза,
который передаёт сотрудника в заголовках, и без этой переменной вход по паролю
заблокирован. После переноса заведите сотрудникам логины и пароли в разделе
«Сотрудники» и отключите тестовую учётку `admin`.

Для php-fpm переменные задаются в пуле `/etc/php/8.3/fpm/pool.d/www.conf`:

```ini
env[DB_HOST] = 127.0.0.1
env[DB_NAME] = avs_booking
env[DB_USER] = booking
env[DB_PASSWORD] = <пароль>
env[APP_ALLOW_LOCAL_LOGIN] = 1
env[APP_TZ] = Europe/Moscow
env[DATA_DIR] = /var/www/booking/storage
```

После правки: `sudo systemctl restart php8.3-fpm`.

## 7. nginx

### Два варианта веб-корня

**Правильный:** `root /var/www/booking/public;` — наружу видны только `public/`.

**Допустимый (частый на shared-хостингах):** домен смотрит в корень папки.
Тогда в корне обязателен `index.php` (передаёт запрос в `public/index.php`)
и `.htaccess` с `DirectoryIndex index.php` и rewrite во фронт-контроллер.
Без них сервер отдаёт **403 Forbidden**: индексного файла нет, а листинг запрещён.

Проверка: `/` должен отвечать редиректом на `/login` или `/install.php`,
а не 403.

```nginx
server {
    listen 80;
    server_name booking.example.ru;
    root /var/www/booking/public;
    index index.php;

    client_max_body_size 10m;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param HTTPS on;
    }

    location ~ /\.(?!well-known) { deny all; }
}
```

Ключевое: `root` указывает на `public`, а `try_files` отдаёт все адреса
(`/grid`, `/booking/12`, `/api/channel/...`) в `index.php` — маршрутизация
внутри приложения.

## 8. Первый запуск

```sh
cd /var/www/booking
sudo -u www-data php bin/migrate.php
```

Ожидаемый вывод: `OK: драйвер mysql, таблиц 15`.

Если написано `драйвер sqlite` — MySQL не подключился, проверьте переменные
окружения и `systemctl status mysql`.

## 9. DNS и HTTPS

1. В панели домена создайте `A`-запись: `booking.example.ru → <IP сервера>`.
2. Уменьшите TTL до 300 секунд **за сутки** до переключения, чтобы откат был быстрым.
3. Дождитесь распространения: `dig +short booking.example.ru`.
4. Выпустите сертификат:

```sh
sudo certbot --nginx -d booking.example.ru
```

Переключение трафика делайте только после того, как новый сервер отвечает
по IP (проверка через `curl --resolve`).

## 10. Проверка после переноса

Чек-лист, который надо пройти целиком:

- [ ] `https://booking.example.ru/book` открывается, показывает категории и цены
- [ ] вход сотрудника по логину и паролю работает; роль отображается верно
- [ ] шахматка показывает занятость, клик по свободной ячейке открывает бронь
- [ ] создание брони сохраняется, повторная бронь того же номера на те же даты отклоняется
- [ ] оплата фиксируется, остаток пересчитывается
- [ ] отчёты за текущий месяц дают те же цифры, что на старом сервере
- [ ] публичная заявка создаёт бронь в статусе «Новая»
- [ ] API канала: `GET /api/channel/SITE/availability?...` отвечает `200`,
      без ключа — `401`
- [ ] в логах `storage/app.log` нет новых ошибок
- [ ] cron очереди каналов добавлен (см. ниже)

## 11. Регулярные задачи

```cron
# очередь выгрузки в каналы — каждые 5 минут
*/5 * * * * www-data /usr/bin/php /var/www/booking/bin/flush.php >> /var/log/booking-flush.log 2>&1

# очередь выгрузки в Битрикс24 — каждые 3 минуты
*/3 * * * * www-data /usr/bin/php /var/www/booking/bin/b24_flush.php >> /var/log/booking-b24.log 2>&1

# полный бэкап (база + storage + config.local.php) — каждую ночь, храним 14 дней
15 3 * * * www-data /usr/bin/php /var/www/booking/bin/backup.php --quiet >> /var/log/booking-backup.log 2>&1
```

Архивы складываются в `storage/backups/`, старые удаляются автоматически.
Восстановление — `php bin/restore.php <архив> --yes` (см. раздел 14).

## 12. Что меняется после переезда

- **Вход.** На платформе личность приходила от шлюза. На своём хостинге —
  только логин и пароль (`APP_ALLOW_LOCAL_LOGIN=1`). Пароли хранятся хешем,
  вход ограничен по частоте попыток.
- **Платёжные вебхуки.** В настройках ЮKassa укажите новый адрес:
  `https://booking.example.ru/pay/webhook/yookassa`.
- **Каналы.** В карточке канала обновите адрес выгрузки и перевыпустите ключ —
  старый ключ привязан к прежнему домену.
- **Домен в ссылках.** Он берётся из заголовка `Host`, отдельной настройки нет.

## 13. Откат

Пока TTL DNS не истёк, откат — это возврат `A`-записи на прежний адрес.
Данные, созданные на новом сервере за время переключения, переносятся
повторным `php bin/export.php` и импортом в обратную сторону.

## 14. Обновление кода в дальнейшем

```sh
cd /var/www/booking
sudo -u www-data php bin/backup.php          # архив базы и storage в storage/backups/
git pull origin main                         # код из репозитория
sudo -u www-data php bin/migrate.php   # безопасно: только CREATE IF NOT EXISTS
sudo systemctl reload php8.3-fpm
```

Схема дополняется, существующие таблицы не пересоздаются — данные сохраняются.

То же самое есть в интерфейсе: «Настройки» → «Обновление из git» (виден роли
«Разработчик»). Кнопка «Создать бэкап» делает архив, «Проверить обновления»
показывает разницу с `origin/main`, «Обновить» тянет код — но только если архив
сделан за последние 30 часов и на сервере нет посторонних незакоммиченных
изменений. Без свежего бэкапа обновление не запускается.

Если обновление сломало работу, откат — восстановление из архива:

```sh
sudo -u www-data php bin/restore.php storage/backups/<архив>.zip --yes
```
