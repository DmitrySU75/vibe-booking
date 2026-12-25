<?php
/**
 * Шаблон компонента bitrix:news.list для вывода FAQ.
 *
 * Ожидает элементы инфоблока с свойствами:
 *   QUESTION — текст вопроса (если пусто, берётся NAME элемента);
 *   ANSWER   — ответ (если пусто, берётся PREVIEW_TEXT).
 * Сортировка задаётся полем SORT элемента в админке.
 */
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

$arItems = [];
if (!empty($arResult['ITEMS']) && is_array($arResult['ITEMS'])) {
    foreach ($arResult['ITEMS'] as $arItem) {
        $question = '';
        if (!empty($arItem['PROPERTIES']['QUESTION']['VALUE'])) {
            $question = (string)$arItem['PROPERTIES']['QUESTION']['VALUE'];
        } elseif (!empty($arItem['NAME'])) {
            $question = (string)$arItem['NAME'];
        }

        $answer = '';
        if (!empty($arItem['PROPERTIES']['ANSWER']['VALUE'])) {
            $answerValue = $arItem['PROPERTIES']['ANSWER']['VALUE'];
            $answer = is_array($answerValue) ? (string)($answerValue['TEXT'] ?? '') : (string)$answerValue;
        }
        if (trim($answer) === '' && !empty($arItem['PREVIEW_TEXT'])) {
            $answer = (string)$arItem['PREVIEW_TEXT'];
        }

        $question = trim($question);
        if ($question === '' && trim(strip_tags($answer)) === '') {
            continue;
        }

        $arItems[] = [
            'ID' => (int)($arItem['ID'] ?? 0),
            'QUESTION' => $question,
            'ANSWER' => $answer,
        ];
    }
}

if (!$arItems) {
    return;
}

$accordionId = 'accordionQuestions';
?>
<div class="accordion" id="<?= $accordionId ?>">
    <?php foreach ($arItems as $index => $item):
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
                 data-bs-parent="#<?= $accordionId ?>">
                <div class="accordion-body">
                    <?= $item['ANSWER'] ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
