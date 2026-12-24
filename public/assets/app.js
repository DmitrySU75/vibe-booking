(function () {
    'use strict';

    // Метка визита Roistat: кладём в скрытое поле формы брони.
    var visit = '';
    document.cookie.split(';').forEach(function (part) {
        var pair = part.trim().split('=');
        if (pair[0] === 'roistat_visit' && pair[1]) {
            visit = decodeURIComponent(pair[1]);
        }
    });
    if (visit) {
        document.querySelectorAll('.roistat-visit').forEach(function (input) {
            input.value = visit;
        });
    }

    // Клик по строке таблицы → переход
    document.addEventListener('click', function (event) {
        var row = event.target.closest('[data-href]');
        if (row && !event.target.closest('a, button, form, input, select, summary')) {
            window.location.href = row.getAttribute('data-href');
        }
    });

    // Клик по свободной ячейке шахматки → новая бронь на эту дату
    document.addEventListener('click', function (event) {
        var cell = event.target.closest('[data-new]');
        if (!cell) {
            return;
        }
        var roomId = cell.getAttribute('data-new');
        var date = cell.getAttribute('data-date');
        var stay = window.GRID_NIGHTS || 2;
        var out = new Date(date + 'T00:00:00');
        out.setDate(out.getDate() + stay);
        var iso = out.toISOString().slice(0, 10);
        window.location.href = '/booking/new?room=' + encodeURIComponent(roomId)
            + '&in=' + encodeURIComponent(date) + '&out=' + encodeURIComponent(iso);
    });

    // Подсказка при уходе с несохранённой формы.
    // Правкой считается только то, что сотрудник ввёл сам, — поле было в фокусе.
    // Значения, подставленные браузером (автозаполнение логина, имени, телефона)
    // или скриптом (каскад локация → направление, автоцены), правкой не являются
    // и становятся новой точкой отсчёта. Возврат к исходному значению снимает флаг.
    // Формы с data-no-guard и формы без единого сохраняемого поля не проверяются.
    function fieldValue(el) {
        if (el.type === 'checkbox' || el.type === 'radio') {
            return el.checked ? '1' : '0';
        }
        return el.value;
    }

    function fieldKey(el) {
        return el.name + (el.type === 'radio' || el.type === 'checkbox' ? ':' + el.value : '');
    }

    var untrackedTypes = ['hidden', 'password', 'submit', 'button', 'reset', 'image'];

    function trackable(el) {
        return !!el.name
            && untrackedTypes.indexOf(el.type) === -1
            && !el.readOnly
            && !el.disabled
            && !el.hasAttribute('data-scope')
            && !el.hasAttribute('data-autosubmit');
    }

    function formSnapshot(form) {
        var map = new Map();
        form.querySelectorAll('input[name], select[name], textarea[name]').forEach(function (el) {
            if (!trackable(el)) {
                return;
            }
            map.set(fieldKey(el), fieldValue(el));
        });
        return map;
    }

    var trackedForms = [];

    function stateFor(form) {
        for (var i = 0; i < trackedForms.length; i++) {
            if (trackedForms[i].form === form) {
                return trackedForms[i];
            }
        }
        return null;
    }

    function recompute(state) {
        var now = formSnapshot(state.form);
        state.dirty = false;
        // Сравниваем только поля, изменённые сотрудником: значения, переставленные
        // скриптом, предупреждение не вызывают.
        state.touched.forEach(function (key) {
            if (state.initial.get(key) !== now.get(key)) {
                state.dirty = true;
            }
        });
    }

    function markClean(form) {
        var state = stateFor(form);
        if (state) {
            state.dirty = false;
            state.touched.clear();
        }
    }

    function noteChange(event) {
        var target = event.target;
        var form = target && target.form;
        if (!form) {
            return;
        }
        var state = stateFor(form);
        if (!state || !trackable(target)) {
            return;
        }
        var key = fieldKey(target);
        var choice = target.type === 'checkbox' || target.type === 'radio';
        // Без фокуса значение подставил браузер (автозаполнение) или скрипт
        // (каскад, автоцены) — это не правка, а новая точка отсчёта.
        if (!choice && document.activeElement !== target) {
            state.initial.set(key, fieldValue(target));
            state.touched.delete(key);
            recompute(state);
            return;
        }
        state.touched.add(key);
        recompute(state);
    }

    document.querySelectorAll('form.stack').forEach(function (form) {
        if (form.hasAttribute('data-no-guard')) {
            return;
        }
        var state = { form: form, initial: formSnapshot(form), touched: new Set(), dirty: false };
        form.addEventListener('input', noteChange);
        form.addEventListener('change', noteChange);
        form.addEventListener('submit', function () { markClean(form); });
        form.addEventListener('reset', function () {
            window.setTimeout(function () {
                state.initial = formSnapshot(form);
                markClean(form);
            }, 0);
        });
        trackedForms.push(state);
    });

    // Любой программный сабмит (фильтры с data-autosubmit, кнопки-скрипты)
    // снимает предупреждение, иначе оно всплывает уже после сохранения.
    var nativeSubmit = window.HTMLFormElement && HTMLFormElement.prototype.submit;
    if (nativeSubmit) {
        HTMLFormElement.prototype.submit = function () {
            markClean(this);
            return nativeSubmit.apply(this, arguments);
        };
    }

    // Доступ снаружи замыкания для сброса флага перед программным сабмитом фильтров.
    window.avsMarkFormClean = markClean;
    window.avsAnyDirty = function () {
        return trackedForms.some(function (s) { return s.dirty; });
    };

    window.addEventListener('beforeunload', function (event) {
        if (window.avsAnyDirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
})();

/* Массовый выбор броней и объединение в группу */
(function () {
    var bar = document.getElementById('bulk-group');
    if (!bar) {
        return;
    }
    var picks = Array.prototype.slice.call(document.querySelectorAll('.bulk-pick'));
    var all = document.querySelector('[data-check-all]');
    var counter = bar.querySelector('[data-bulk-count]');

    function sync() {
        var n = picks.filter(function (p) { return p.checked; }).length;
        if (counter) {
            counter.textContent = String(n);
        }
        bar.classList.toggle('is-hidden', n === 0);
        if (all) {
            all.checked = n > 0 && n === picks.length;
            all.indeterminate = n > 0 && n < picks.length;
        }
    }

    picks.forEach(function (p) { p.addEventListener('change', sync); });
    if (all) {
        all.addEventListener('change', function () {
            picks.forEach(function (p) { p.checked = all.checked; });
            sync();
        });
    }
    // Клик по строке-ссылке не должен срабатывать на чекбоксе.
    picks.forEach(function (p) {
        p.addEventListener('click', function (e) { e.stopPropagation(); });
    });
    sync();
})();

// Часовая сетка шахматки: клик по свободному часу открывает бронь с временем
(function () {
    document.addEventListener('click', function (event) {
        var cell = event.target.closest('[data-new-hour]');
        if (!cell) {
            return;
        }
        var id = cell.getAttribute('data-new-hour');
        var date = cell.getAttribute('data-date');
        var from = cell.getAttribute('data-from');
        var to = cell.getAttribute('data-to');
        window.location.href = '/booking/new?kind=hour'
            + '&room=' + encodeURIComponent(id)
            + '&in=' + encodeURIComponent(date)
            + '&out=' + encodeURIComponent(date)
            + '&from=' + encodeURIComponent(from)
            + '&to=' + encodeURIComponent(to);
    });
})();

// Зависимый выбор «локация → направление / категория / номер».
// data-target может содержать несколько id через запятую.
document.querySelectorAll('[data-scope="location"]').forEach(function (loc) {
    var selects = (loc.dataset.target || '').split(',').map(function (id) {
        return document.getElementById(id.trim());
    }).filter(Boolean);
    if (!selects.length) {
        return;
    }
    function apply() {
        var value = loc.value;
        selects.forEach(function (select) {
            select.querySelectorAll('option[data-location]').forEach(function (opt) {
                var visible = !value || opt.dataset.location === value;
                opt.hidden = !visible;
                opt.disabled = !visible;
                if (!visible && opt.selected) {
                    var first = select.querySelector('option:not([disabled]):not([hidden])');
                    select.value = first ? first.value : '';
                }
            });
            select.querySelectorAll('optgroup[data-location]').forEach(function (grp) {
                var anyVisible = Array.prototype.some.call(
                    grp.querySelectorAll('option[data-location]'),
                    function (o) { return !o.hidden; }
                );
                grp.hidden = !anyVisible;
            });
        });
    }
    loc.addEventListener('change', apply);
    apply();
});

// Авто-отправка формы при изменении фильтра.
// CSP приложения запрещает встроенные обработчики (script-src 'self'),
// поэтому поведение задаётся атрибутами data-autosubmit / data-reset-direction.
document.addEventListener('change', function (event) {
    var field = event.target.closest('[data-autosubmit]');
    if (!field) {
        return;
    }
    var form = field.form;
    if (!form) {
        return;
    }
    if (field.hasAttribute('data-reset-direction')) {
        var direction = form.querySelector('[name="direction"]');
        if (direction) {
            direction.value = '0';
        }
    }
    if (typeof window.avsMarkFormClean === 'function') {
        window.avsMarkFormClean(form);
    }
    form.submit();
});

// Подтверждение действия перед отправкой формы.
document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form.hasAttribute || !form.hasAttribute('data-confirm')) {
        return;
    }
    if (!window.confirm(form.getAttribute('data-confirm'))) {
        event.preventDefault();
    }
});

// Суточное направление: время заезда/выезда вместо минут и шага сетки.
document.querySelectorAll('select[data-kind-toggle]').forEach(function (select) {
    var scope = select.closest('form') || document;
    function applyKind() {
        var isDay = select.value === 'DAY';
        scope.querySelectorAll('[data-hour-only]').forEach(function (el) {
            el.hidden = isDay;
            el.querySelectorAll('input, select').forEach(function (inp) { inp.disabled = isDay; });
        });
        scope.querySelectorAll('[data-day-only]').forEach(function (el) {
            el.hidden = !isDay;
            el.querySelectorAll('input, select').forEach(function (inp) { inp.disabled = !isDay; });
        });
    }
    select.addEventListener('change', applyKind);
    applyKind();
});

// Печать текущего списка.
document.addEventListener('click', function (event) {
    var trigger = event.target.closest('[data-print]');
    if (!trigger) {
        return;
    }
    event.preventDefault();
    window.print();
});

// Сворачивание категорий в шахматке с сохранением состояния.
(function () {
    var bodies = document.querySelectorAll('.grid-group-body');
    if (!bodies.length) {
        return;
    }
    var KEY = 'grid-collapsed';
    var collapsed = [];
    try {
        var saved = JSON.parse(window.localStorage.getItem(KEY) || '[]');
        if (Array.isArray(saved)) {
            collapsed = saved;
        }
    } catch (e) {
        collapsed = [];
    }

    function save() {
        try {
            window.localStorage.setItem(KEY, JSON.stringify(collapsed));
        } catch (e) {
            // приватный режим — просто не запоминаем
        }
    }

    bodies.forEach(function (body) {
        var group = body.getAttribute('data-group') || '';
        var toggle = body.querySelector('.grid-group-toggle');
        if (collapsed.indexOf(group) !== -1) {
            body.classList.add('is-collapsed');
        }
        if (!toggle) {
            return;
        }
        toggle.setAttribute('aria-expanded', body.classList.contains('is-collapsed') ? 'false' : 'true');
        toggle.addEventListener('click', function () {
            var isCollapsed = body.classList.toggle('is-collapsed');
            toggle.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
            var idx = collapsed.indexOf(group);
            if (isCollapsed && idx === -1) {
                collapsed.push(group);
            }
            if (!isCollapsed && idx !== -1) {
                collapsed.splice(idx, 1);
            }
            save();
        });
    });
})();

/* Вкладки карточки брони и формы создания: активная вкладка в адресе */
(function () {
    var wrap = document.querySelector('.booking-tabs');
    if (!wrap) {
        return;
    }
    var inputs = Array.prototype.slice.call(wrap.querySelectorAll(':scope > input[type="radio"]'));
    if (!inputs.length) {
        return;
    }
    var labels = Array.prototype.slice.call(wrap.querySelectorAll('.tabs-nav label'));

    function keyOf(input) {
        return (input.id || '').replace(/^[bn]tab-/, '');
    }

    function activate(key) {
        var target = inputs.filter(function (i) { return keyOf(i) === key; })[0];
        if (target) {
            target.checked = true;
        }
    }

    function currentKey() {
        var on = inputs.filter(function (i) { return i.checked; })[0];
        return on ? keyOf(on) : '';
    }

    var hash = (window.location.hash || '').replace('#', '');
    if (hash) {
        activate(hash);
    }

    labels.forEach(function (label) {
        var forId = label.getAttribute('for') || '';
        var key = forId.replace(/^[bn]tab-/, '');
        label.addEventListener('click', function () {
            if (history.replaceState) {
                history.replaceState(null, '', '#' + key);
            }
        });
    });

    inputs.forEach(function (input) {
        input.addEventListener('change', function () {
            var key = keyOf(input);
            if (key && history.replaceState) {
                history.replaceState(null, '', '#' + key);
            }
        });
    });
})();

// Список гостей: отметить всех на странице перед объединением
(function () {
    'use strict';
    document.addEventListener('DOMContentLoaded', function () {
        var all = document.querySelector('[data-guest-check-all]');
        var form = document.getElementById('guests-merge');
        if (!all || !form) {
            return;
        }
        function boxes() {
            return Array.prototype.slice.call(form.querySelectorAll('input[name="ids[]"]'));
        }
        all.addEventListener('change', function () {
            boxes().forEach(function (box) { box.checked = all.checked; });
        });
        form.addEventListener('change', function (event) {
            if (!event.target || event.target.name !== 'ids[]') {
                return;
            }
            var list = boxes();
            var picked = list.filter(function (box) { return box.checked; }).length;
            all.checked = picked > 0 && picked === list.length;
            all.indeterminate = picked > 0 && picked < list.length;
        });
    });
})();
