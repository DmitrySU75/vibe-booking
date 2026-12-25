<?php
/**
 * Диагностика: где 1С-Битрикс ищет шаблон faq и что реально лежит на диске.
 *
 * Положить в корень сайта, открыть под администратором:
 *   https://ваш-домен/find_faq_template.php
 * Скопировать вывод и удалить файл.
 */

define('NO_KEEP_STATISTIC', true);
define('BX_NO_ACCELERATOR_RESET', true);

$docRoot = rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/\\');
if ($docRoot === '') {
    $docRoot = realpath(__DIR__ . '/..') ?: __DIR__;
    $_SERVER['DOCUMENT_ROOT'] = $docRoot;
}

require $docRoot . '/bitrix/modules/main/include/prolog_before.php';

if (PHP_SAPI !== 'cli') {
    global $USER;
    if (!is_object($USER) || !$USER->IsAdmin()) {
        http_response_code(403);
        exit('Доступ только для администратора.');
    }
    echo '<pre style="font:13px/1.5 monospace">';
}

function out(string $line): void
{
    echo $line . PHP_EOL;
}

out('DOCUMENT_ROOT: ' . $docRoot);
out('SITE_TEMPLATE_PATH: ' . (defined('SITE_TEMPLATE_PATH') ? SITE_TEMPLATE_PATH : '(не определено)'));
out('SITE_TEMPLATE_ID: ' . (defined('SITE_TEMPLATE_ID') ? SITE_TEMPLATE_ID : '(не определено)'));
out('');

$templatePath = defined('SITE_TEMPLATE_PATH') ? SITE_TEMPLATE_PATH : '';
$tplId = defined('SITE_TEMPLATE_ID') ? SITE_TEMPLATE_ID : '';

$candidates = [
    $templatePath . '/components/bitrix/news.list/faq/template.php',
    '/local/templates/' . $tplId . '/components/bitrix/news.list/faq/template.php',
    '/bitrix/templates/' . $tplId . '/components/bitrix/news.list/faq/template.php',
    '/local/templates/.default/components/bitrix/news.list/faq/template.php',
    '/bitrix/templates/.default/components/bitrix/news.list/faq/template.php',
    '/bitrix/components/bitrix/news.list/templates/faq/template.php',
];

out('Проверка ожидаемых путей (от корня сайта):');
foreach (array_unique($candidates) as $rel) {
    if ($rel === '' || strpos($rel, '//') !== false) {
        continue;
    }
    $abs = $docRoot . $rel;
    $exists = file_exists($abs);
    out(($exists ? '  [ЕСТЬ]      ' : '  [НЕТ ФАЙЛА] ') . $rel);
    if ($exists) {
        out('               размер: ' . filesize($abs) . ' байт, изменён: ' . date('Y-m-d H:i', (int)filemtime($abs)));
    }
}

out('');
out('Все найденные папки faq внутри шаблонов (/local/templates, /bitrix/templates):');
$found = 0;
foreach (['/local/templates', '/bitrix/templates'] as $base) {
    $baseAbs = $docRoot . $base;
    if (!is_dir($baseAbs)) {
        continue;
    }
    $templates = scandir($baseAbs) ?: [];
    foreach ($templates as $tpl) {
        if ($tpl === '.' || $tpl === '..') {
            continue;
        }
        $newsList = $baseAbs . '/' . $tpl . '/components/bitrix/news.list';
        if (!is_dir($newsList)) {
            continue;
        }
        foreach (scandir($newsList) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $code = mb_strtolower($name, 'UTF-8');
            if ($code !== 'faq' && strpos($code, 'faq') === false) {
                continue;
            }
            $found++;
            $dir = $newsList . '/' . $name;
            out('  ' . $base . '/' . $tpl . '/components/bitrix/news.list/' . $name . ($name !== $code ? '  <-- регистр отличается!' : ''));
            if (is_dir($dir)) {
                foreach (scandir($dir) ?: [] as $file) {
                    if ($file === '.' || $file === '..') {
                        continue;
                    }
                    out('     - ' . $file . (is_dir($dir . '/' . $file) ? '/' : ''));
                }
            }
        }
    }
}
if ($found === 0) {
    out('  (ничего не найдено — файлы лежат не в шаблонах сайта)');
}

out('');
out('Инфоблоки с кодом faq:');
if (CModule::IncludeModule('iblock')) {
    $res = CIBlock::GetList([], ['=CODE' => 'faq']);
    $any = false;
    while ($ib = $res->Fetch()) {
        $any = true;
        $countRes = CIBlockElement::GetList([], ['IBLOCK_ID' => (int)$ib['ID']], false, false, ['ID']);
        $count = 0;
        $active = 0;
        $elements = CIBlockElement::GetList([], ['IBLOCK_ID' => (int)$ib['ID']], false, false, ['ID', 'ACTIVE']);
        while ($el = $elements->Fetch()) {
            $count++;
            if ($el['ACTIVE'] === 'Y') {
                $active++;
            }
        }
        out('  ID ' . $ib['ID'] . ', тип ' . $ib['IBLOCK_TYPE_ID'] . ', активность ' . $ib['ACTIVE']
            . ', элементов: ' . $count . ' (активных: ' . $active . ')');
    }
    if (!$any) {
        out('  (инфоблок faq не найден)');
    }
} else {
    out('  модуль iblock недоступен');
}

if (PHP_SAPI !== 'cli') {
    echo '</pre>';
}
