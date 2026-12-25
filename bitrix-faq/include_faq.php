<?php
/**
 * Запасной вариант без компонента: вывести FAQ прямо в шаблоне страницы.
 *
 * Использование в файле страницы (после prolog_before.php):
 *   $APPLICATION->IncludeFile('/local/include/faq.php');
 * либо:
 *   require $_SERVER['DOCUMENT_ROOT'] . '/local/include/faq.php';
 *
 * Требует инфоблок с кодом faq (создаётся скриптом install/create_faq_iblock.php).
 */

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

if (!CModule::IncludeModule('iblock')) {
    return;
}

$iblock = CIBlock::GetList([], ['=CODE' => 'faq', '=TYPE' => 'faq_content', 'ACTIVE' => 'Y'])->Fetch();
if (!$iblock) {
    $iblock = CIBlock::GetList([], ['=CODE' => 'faq', 'ACTIVE' => 'Y'])->Fetch();
}
if (!$iblock) {
    return;
}

$items = [];
$res = CIBlockElement::GetList(
    ['SORT' => 'ASC', 'ID' => 'ASC'],
    ['IBLOCK_ID' => (int)$iblock['ID'], 'ACTIVE' => 'Y'],
    false,
    false,
    ['ID', 'NAME', 'PREVIEW_TEXT', 'PROPERTY_QUESTION', 'PROPERTY_ANSWER']
);
while ($row = $res->GetNext()) {
    $question = trim((string)($row['PROPERTY_QUESTION_VALUE'] ?? ''));
    if ($question === '') {
        $question = trim((string)($row['NAME'] ?? ''));
    }
    $propAnswer = $row['PROPERTY_ANSWER_VALUE'] ?? '';
    if (is_array($propAnswer)) {
        $answer = (string)($propAnswer['TEXT'] ?? '');
    } else {
        $answer = (string)$propAnswer;
    }
    if (trim($answer) === '') {
        $answer = (string)($row['PREVIEW_TEXT'] ?? '');
    }
    if ($question === '' && trim(strip_tags($answer)) === '') {
        continue;
    }
    $items[] = [
        'ID' => (int)$row['ID'],
        'QUESTION' => $question,
        'ANSWER' => $answer,
    ];
}

if (!$items) {
    return;
}
?>
<div class="accordion" id="accordionQuestions">
    <?php foreach ($items as $index => $item):
        $isFirst = ($index === 0);
        $collapseId = 'faqCollapse' . $item['ID'];
        ?>
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button<?= $isFirst ? '' : ' collapsed' ?>"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#<?= $collapseId ?>"
                        aria-expanded="<?= $isFirst ? 'true' : 'false' ?>"
                        aria-controls="<?= $collapseId ?>">
                    <?= htmlspecialchars($item['QUESTION'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                </button>
            </h2>
            <div id="<?= $collapseId ?>"
                 class="accordion-collapse collapse<?= $isFirst ? ' show' : '' ?>"
                 data-bs-parent="#accordionQuestions">
                <div class="accordion-body">
                    <?= $item['ANSWER'] ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
