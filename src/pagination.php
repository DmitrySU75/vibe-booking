<?php
declare(strict_types=1);

/**
 * Постраничный вывод для сводных таблиц.
 * Размер страницы выбирается в интерфейсе: 25 / 50 / 100 / 200 / 500.
 */

const PAGINATION_SIZES = [25, 50, 100, 200, 500];
const PAGINATION_DEFAULT = 50;

/**
 * Текущие параметры страницы из адреса.
 * @return array{page:int, per:int}
 */
function pagination_params(): array
{
    $per = q_int('per', PAGINATION_DEFAULT);
    if (!in_array($per, PAGINATION_SIZES, true)) {
        $per = PAGINATION_DEFAULT;
    }
    $page = q_int('page', 1);
    return ['page' => max(1, $page), 'per' => $per];
}

/**
 * Границы выборки и счётчики.
 * @return array{page:int, per:int, pages:int, offset:int, from:int, to:int, total:int}
 */
function pagination_state(int $total, int $page, int $per): array
{
    $pages = max(1, (int)ceil($total / max(1, $per)));
    $page = min(max(1, $page), $pages);
    $offset = ($page - 1) * $per;
    $from = $total === 0 ? 0 : $offset + 1;
    $to = min($total, $offset + $per);
    return [
        'page'   => $page,
        'per'    => $per,
        'pages'  => $pages,
        'offset' => $offset,
        'from'   => $from,
        'to'     => $to,
        'total'  => $total,
    ];
}

/**
 * Адрес текущей страницы с изменёнными параметрами.
 */
function pagination_url(array $state, array $override = []): string
{
    $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
    $query = $_GET;
    unset($query['_token']);
    $query['page'] = $state['page'];
    $query['per'] = $state['per'];
    foreach ($override as $key => $value) {
        if ($value === null) {
            unset($query[$key]);
            continue;
        }
        $query[$key] = $value;
    }
    $query = array_filter($query, static fn($value): bool => $value !== '');
    return $path . ($query ? '?' . http_build_query($query) : '');
}

/**
 * HTML блока пагинации: счётчик, размер страницы, переходы.
 */
function pagination_html(array $state, array $extra = []): string
{
    $pages = (int)$state['pages'];
    $page = (int)$state['page'];
    $per = (int)$state['per'];

    $html = '<div class="pager">';
    $html .= '<span class="pager-info">Показано ' . (int)$state['from'] . '–' . (int)$state['to']
        . ' из ' . (int)$state['total'] . '</span>';

    $html .= '<form class="pager-size" method="get" action="' . e(pagination_url(
        ['page' => 1, 'per' => $per],
        ['page' => null, 'per' => null]
    )) . '">';
    foreach ($extra as $key => $value) {
        if ($value !== null && $value !== '') {
            $html .= '<input type="hidden" name="' . e((string)$key) . '" value="' . e((string)$value) . '">';
        }
    }
    // CSP запрещает встроенные обработчики: отправку формы делает app.js по data-autosubmit.
    $html .= '<label>На странице <select name="per" data-autosubmit>';
    foreach (PAGINATION_SIZES as $size) {
        $html .= '<option value="' . $size . '"' . ($size === $per ? ' selected' : '') . '>' . $size . '</option>';
    }
    $html .= '</select></label><noscript><button class="btn btn-ghost" type="submit">Показать</button></noscript>';
    $html .= '</form>';

    if ($pages > 1) {
        $html .= '<div class="pager-nav">';
        $prev = pagination_url(['page' => max(1, $page - 1), 'per' => $per]);
        $next = pagination_url(['page' => min($pages, $page + 1), 'per' => $per]);
        $html .= $page > 1
            ? '<a class="pager-btn" href="' . e($prev) . '">← Назад</a>'
            : '<span class="pager-btn pager-off">← Назад</span>';

        $from = max(1, $page - 2);
        $to = min($pages, $page + 2);
        if ($from > 1) {
            $html .= '<a class="pager-btn" href="' . e(pagination_url(['page' => 1, 'per' => $per])) . '">1</a>';
            if ($from > 2) {
                $html .= '<span class="pager-gap">…</span>';
            }
        }
        for ($i = $from; $i <= $to; $i++) {
            $html .= $i === $page
                ? '<span class="pager-btn pager-current">' . $i . '</span>'
                : '<a class="pager-btn" href="' . e(pagination_url(['page' => $i, 'per' => $per])) . '">' . $i . '</a>';
        }
        if ($to < $pages) {
            if ($to < $pages - 1) {
                $html .= '<span class="pager-gap">…</span>';
            }
            $html .= '<a class="pager-btn" href="' . e(pagination_url(['page' => $pages, 'per' => $per])) . '">' . $pages . '</a>';
        }

        $html .= $page < $pages
            ? '<a class="pager-btn" href="' . e($next) . '">Вперёд →</a>'
            : '<span class="pager-btn pager-off">Вперёд →</span>';
        $html .= '</div>';
    }

    $html .= '</div>';
    return $html;
}
