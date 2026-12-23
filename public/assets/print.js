(function () {
    'use strict';

    // CSP запрещает inline-обработчики (script-src 'self'), поэтому печать
    // вешаем из внешнего файла: кнопка data-print или #btn-print.
    function bind(button) {
        if (!button || button.dataset.printBound === '1') {
            return;
        }
        button.dataset.printBound = '1';
        button.addEventListener('click', function (event) {
            event.preventDefault();
            window.print();
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-print], #btn-print').forEach(bind);
    });
})();
