# Календарь цен: форматы «7 дней / месяц / 3 месяца»

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** На странице `/rates/calendar` показать цены категории в трёх форматах с сохранением выбора в адресе.

**Architecture:** Одна чистая функция `rates_calendar_window()` считает границы видимого периода и ссылки навигации; страница и обработчик формы используют её же, поэтому «выходные окна» и приём выбранных дней совпадают с тем, что видит пользователь.

**Tech Stack:** PHP 8.3 без зависимостей, MySQL/SQLite, серверный рендер, `public/assets/app.css`.

**Spec:** `.superpowers/specs/2026-12-15-rates-calendar-views.md`

## Global Constraints

- Без новых зависимостей и без JS-фреймворков.
- Адрес страницы: `/rates/calendar?type=<id>&view=week|month|quarter&date=YYYY-MM-DD`.
- Старые ссылки `?month=YYYY-MM` продолжают работать (превращаются в `date=YYYY-MM-01`, `view=month`).
- Тесты запускаются с `DB_DRIVER=sqlite` и временным `DATA_DIR`.

## Review Focus

- Неделя, пересекающая границу месяца и года (`2026-12-31`), не теряет дни и навигацию.
- Последний день видимого периода получает цену, а не ноль.
- «Всем выходным» в режиме «3 месяца» не выходит за пределы окна.

---

### Task 1: Окно календаря

**Files:**
- Create: `bin/test_rates_calendar.php`
- Modify: `src/domain.php` (после `date_range()`)

**Interfaces:**
- Produces: `rates_calendar_window(string $view, string $anchor): array` → `['view','from','to','prev','next','label','months'=>[['key','label'],…]]`; `rates_month_label(DateTimeImmutable $d): string`.

- [ ] **Step 1: Failing test** — три формата, переход года, неизвестный формат, пустой якорь.
- [ ] **Step 2: Run** `php bin/test_rates_calendar.php` → `undefined function`.
- [ ] **Step 3: Implement** функции в `src/domain.php`.
- [ ] **Step 4: Run** тест → все `ok`.
- [ ] **Step 5: Commit.**

### Task 2: Страница календаря

**Files:**
- Modify: `src/routes/pages.php:586-642` (`page_rates_calendar`)
- Modify: `src/views/rates_calendar.php`
- Modify: `public/assets/app.css` (блок «Календарь цен категории»)

**Interfaces:**
- Consumes: `rates_calendar_window()`.

- [ ] **Step 1: Страница** читает `view`/`date` (с фолбэком на `month`), строит дни по окну, цены запрашивает до `to +1 день`.
- [ ] **Step 2: Вид** — переключатель трёх форматов, навигация по `prev`/`next`, для «3 месяцев» три блока с заголовками месяцев.
- [ ] **Step 3: Проверка** — `php -l`, запуск сервера, три адреса открываются без ошибок.
- [ ] **Step 4: Commit.**

### Task 3: Массовая правка дней

**Files:**
- Modify: `src/routes/actions.php:761-810` (`action_rate_day_price`)

**Interfaces:**
- Consumes: `rates_calendar_window()`.

- [ ] **Step 1: Обработчик** принимает `date`/`view`, границы выбранных дней и «все выходные» берёт из окна.
- [ ] **Step 2: Проверка** — POST выбранного дня и «всем выходным» в каждом формате, редирект с теми же параметрами.
- [ ] **Step 3: Commit.**

## Следующие планы (не в этом)

- `.superpowers/plans/2026-12-15-rate-conditions.md` — тарифные условия LitePMS (скидка от длительности, варианты размещения, дни заезда/выезда, «дней до заезда», четыре типа цены, закрытие на заезд/выезд, скидка предварительного бронирования).
- `.superpowers/plans/2026-12-15-promo-codes.md` — промокоды: только проживание, лимит на код целиком.
