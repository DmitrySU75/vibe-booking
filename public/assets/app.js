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

    // Подсказка при уходе с несохранённой формы
    var dirty = false;
    document.querySelectorAll('form.stack').forEach(function (form) {
        form.addEventListener('input', function () { dirty = true; });
        form.addEventListener('submit', function () { dirty = false; });
    });
    window.addEventListener('beforeunload', function (event) {
        if (dirty) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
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
