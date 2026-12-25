<?php
/**
 * Однократный установщик инфоблока «Вопросы и ответы» для 1С-Битрикс.
 *
 * Что делает:
 *   1. создаёт тип инфоблока faq_content (если его ещё нет);
 *   2. создаёт инфоблок с символьным кодом faq (если его ещё нет);
 *   3. добавляет свойства QUESTION (вопрос) и ANSWER (ответ, визуальный редактор).
 *
 * Как запустить:
 *   - положить файл в корень сайта и открыть в браузере под администратором:
 *       https://ваш-домен/create_faq_iblock.php
 *   - либо из консоли на сервере:
 *       php /path/to/site/create_faq_iblock.php
 *
 * После успешного запуска файл нужно УДАЛИТЬ с сервера.
 */

define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', false);
define('BX_NO_ACCELERATOR_RESET', true);

$docRoot = rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/\\');
if ($docRoot === '') {
    // Запуск из CLI: считаем, что файл лежит в корне сайта.
    $docRoot = realpath(__DIR__ . '/..') ?: __DIR__;
    $_SERVER['DOCUMENT_ROOT'] = $docRoot;
}

if (PHP_SAPI !== 'cli') {
    // Скрипт меняет структуру сайта — только для администратора.
    require $docRoot . '/bitrix/modules/main/include/prolog_before.php';
    global $USER;
    if (!is_object($USER) || !$USER->IsAdmin()) {
        http_response_code(403);
        exit('Доступ только для администратора.');
    }
} else {
    require $docRoot . '/bitrix/modules/main/include/prolog_before.php';
}

if (!CModule::IncludeModule('iblock')) {
    exit('Модуль iblock не установлен.');
}

$typeId = 'faq_content';
$iblockCode = 'faq';

function faq_out(string $message): void
{
    echo (PHP_SAPI === 'cli' ? '' : '<p>') . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . (PHP_SAPI === 'cli' ? PHP_EOL : '</p>');
}

// 1. Тип инфоблока.
$typeExists = (bool)CIBlockType::GetList([], ['=ID' => $typeId])->Fetch();
if (!$typeExists) {
    $obType = new CIBlockType();
    $typeResult = $obType->Add([
        'ID' => $typeId,
        'SECTIONS' => 'N',
        'IN_RSS' => 'N',
        'SORT' => 500,
        'LANG' => [
            'ru' => [
                'NAME' => 'FAQ',
                'SECTION_NAME' => 'Разделы',
                'ELEMENT_NAME' => 'Вопрос',
            ],
            'en' => [
                'NAME' => 'FAQ',
                'SECTION_NAME' => 'Sections',
                'ELEMENT_NAME' => 'Question',
            ],
        ],
    ]);
    if (!$typeResult) {
        exit('Не удалось создать тип инфоблока: ' . htmlspecialchars((string)$obType->LAST_ERROR, ENT_QUOTES, 'UTF-8'));
    }
    faq_out('Создан тип инфоблока ' . $typeId . '.');
} else {
    faq_out('Тип инфоблока ' . $typeId . ' уже существует.');
}

// 2. Инфоблок.
$iblock = CIBlock::GetList(['SORT' => 'ASC'], ['=CODE' => $iblockCode, '=TYPE' => $typeId])->Fetch();

if (!$iblock) {
    $siteIds = [];
    $sites = CSite::GetList('sort', 'asc', ['ACTIVE' => 'Y']);
    while ($site = $sites->Fetch()) {
        $siteIds[] = $site['ID'];
    }
    if (!$siteIds) {
        $siteIds = ['s1'];
    }

    $obIblock = new CIBlock();
    $iblockId = (int)$obIblock->Add([
        'ACTIVE' => 'Y',
        'NAME' => 'Вопросы и ответы',
        'CODE' => $iblockCode,
        'IBLOCK_TYPE_ID' => $typeId,
        'SITE_ID' => $siteIds,
        'SORT' => 500,
        'VERSION' => 2,
        'GROUP_ID' => [2 => 'R'], // все посетители — чтение
        'LIST_PAGE_URL' => '',
        'DETAIL_PAGE_URL' => '',
        'INDEX_ELEMENT' => 'N',
        'INDEX_SECTION' => 'N',
    ]);
    if (!$iblockId) {
        exit('Не удалось создать инфоблок: ' . htmlspecialchars($obIblock->LAST_ERROR ?? '', ENT_QUOTES, 'UTF-8'));
    }
    faq_out('Создан инфоблок «Вопросы и ответы» (ID ' . $iblockId . ').');
    $iblock = CIBlock::GetList([], ['ID' => $iblockId])->Fetch();
} else {
    faq_out('Инфоблок ' . $iblockCode . ' уже существует (ID ' . (int)$iblock['ID'] . ').');
}

$iblockId = (int)$iblock['ID'];

// 3. Свойства.
$existingProps = [];
$props = CIBlockProperty::GetList([], ['IBLOCK_ID' => $iblockId]);
while ($prop = $props->Fetch()) {
    $existingProps[$prop['CODE']] = true;
}

$newProps = [
    [
        'NAME' => 'Вопрос',
        'CODE' => 'QUESTION',
        'PROPERTY_TYPE' => 'S',
        'SORT' => 100,
        'IS_REQUIRED' => 'Y',
        'HINT' => 'Текст вопроса, который показывается в заголовке аккордеона.',
    ],
    [
        'NAME' => 'Ответ',
        'CODE' => 'ANSWER',
        'PROPERTY_TYPE' => 'S',
        'USER_TYPE' => 'HTML',
        'SORT' => 200,
        'IS_REQUIRED' => 'Y',
        'HINT' => 'Ответ на вопрос. Можно оформлять HTML: ссылки, списки, переносы строк.',
    ],
];

$propObj = new CIBlockProperty();
foreach ($newProps as $prop) {
    if (isset($existingProps[$prop['CODE']])) {
        faq_out('Свойство ' . $prop['CODE'] . ' уже есть.');
        continue;
    }
    $prop['IBLOCK_ID'] = $iblockId;
    if (!$propObj->Add($prop)) {
        faq_out('Не удалось создать свойство ' . $prop['CODE'] . ': ' . $propObj->LAST_ERROR);
    } else {
        faq_out('Создано свойство ' . $prop['NAME'] . ' (' . $prop['CODE'] . ').');
    }
}

faq_out('Готово. Откройте админку: Контент → Вопросы и ответы, и добавьте вопросы.');
faq_out('Не забудьте удалить этот файл с сервера.');
