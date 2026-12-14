/**
 * Блок бронирования для сторонних сайтов.
 *
 * <div id="avs-booking"></div>
 * <script src="https://ваш-домен/embed.js" data-in="2026-12-10" data-out="2026-12-13"></script>
 *
 * Метка Roistat берётся из cookie сайта клиента (первая сторона) и передаётся
 * в iframe параметром rv — внутри рамки чужие cookie недоступны.
 */
(function () {
    'use strict';

    var script = document.currentScript || (function () {
        var all = document.getElementsByTagName('script');
        return all[all.length - 1];
    })();

    var base = (script && script.src ? script.src : '').replace(/\/embed\.js.*$/, '');
    if (!base) {
        return;
    }

    var id = script.getAttribute('data-target') || 'avs-booking';
    var target = document.getElementById(id);
    if (!target) {
        target = document.createElement('div');
        target.id = id;
        script.parentNode.insertBefore(target, script);
    }

    function readVisit() {
        var match = document.cookie.match(/(?:^|;\s*)roistat_visit=([^;]+)/);
        return match ? encodeURIComponent(match[1]) : '';
    }

    function buildUrl() {
        var params = [];
        var rv = script.getAttribute('data-roistat') || readVisit();
        if (rv) {
            params.push('rv=' + encodeURIComponent(rv));
        }
        ['in', 'out', 'guests', 'object', 'room', 'location', 'accent', 'bg', 'ink', 'transparent'].forEach(function (key) {
            var value = script.getAttribute('data-' + key);
            if (value) {
                params.push(key + '=' + encodeURIComponent(value));
            }
        });
        return base + '/embed/book' + (params.length ? '?' + params.join('&') : '');
    }

    var width = script.getAttribute('data-width') || '100%';
    var height = parseInt(script.getAttribute('data-height') || '0', 10) || 760;

    var frame = document.createElement('iframe');
    frame.src = buildUrl();
    frame.title = 'Бронирование';
    frame.loading = 'lazy';
    frame.style.width = width;
    frame.style.height = height + 'px';
    frame.style.border = '0';
    frame.style.display = 'block';
    frame.setAttribute('allowtransparency', 'true');
    if (script.getAttribute('data-transparent') === '1') {
        frame.style.background = 'transparent';
        frame.style.colorScheme = 'normal';
    }
    target.appendChild(frame);

    var expectedOrigin = base.replace(/^https?:\/\//, '').split('/')[0];
    var frameUrl;
    try {
        frameUrl = new URL(base);
    } catch (e) {
        frameUrl = null;
    }

    window.addEventListener('message', function (event) {
        if (!frameUrl || event.origin !== frameUrl.origin) {
            return;
        }
        var data = event.data;
        if (!data || typeof data !== 'object') {
            return;
        }
        if (data.type === 'avs:height' && data.height > 0) {
            frame.style.height = Math.ceil(data.height) + 'px';
        }
        if (data.type === 'avs:roistat' && data.visit) {
            var url = new URL(frame.src, window.location.href);
            url.searchParams.set('rv', String(data.visit));
            frame.src = url.toString();
        }
        if (data.type === 'avs:booking' && typeof window.avsBookingOnCreate === 'function') {
            window.avsBookingOnCreate(data);
        }
    });

    // SPA и возврат из кэша: метка могла обновиться.
    window.addEventListener('pageshow', function () {
        var rv = readVisit();
        if (!rv) {
            return;
        }
        var url = new URL(frame.src, window.location.href);
        if (url.searchParams.get('rv') !== decodeURIComponent(rv)) {
            url.searchParams.set('rv', decodeURIComponent(rv));
            frame.src = url.toString();
        }
    });
})();
