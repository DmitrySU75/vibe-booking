<section class="done">
    <div class="done-card">
        <span class="eyebrow">Заявка принята</span>
        <h1>Бронь <span class="mono"><?= e($b['code']) ?></span></h1>
        <p>Мы получили вашу заявку и свяжемся для подтверждения.
            <?php if (!empty($b['phone'])): ?>Телефон в заявке: <b><?= e($b['phone']) ?></b>.<?php endif; ?></p>
        <dl class="kv">
            <dt>Категория</dt><dd><?= e($b['type_name']) ?></dd>
            <dt>Даты</dt><dd class="mono"><?= e(dd((string)$b['date_in'])) ?> → <?= e(dd((string)$b['date_out'])) ?></dd>
            <dt>Ночей</dt><dd><?= (int)$nights ?></dd>
            <dt>Сумма</dt><dd><b><?= e(money((float)$b['total'])) ?></b></dd>
            <?php if ((float)($b['prepay_required'] ?? 0) > 0): ?>
                <dt>К оплате сейчас</dt><dd><b><?= e(money((float)$b['prepay_required'])) ?></b></dd>
            <?php endif; ?>
        </dl>

        <?php if (!empty($paymentOption)): ?>
            <div class="box done-payment">
                <b><?= e((string)$paymentOption['name']) ?></b>
                <?php if ((string)$paymentOption['description'] !== ''): ?>
                    <p class="muted small"><?= e((string)$paymentOption['description']) ?></p>
                <?php endif; ?>
                <?php if ((string)$paymentOption['instruction'] !== ''): ?>
                    <p><?= nl2br(e((string)$paymentOption['instruction'])) ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($providers)): ?>
            <form method="post" action="/pay" class="stack">
                <?= csrf_field() ?>
                <p>Можно сразу оплатить онлайн:</p>
                <button class="btn" type="submit">Перейти к оплате</button>
            </form>
        <?php endif; ?>
        <a class="btn btn-ghost" href="/book">Забронировать ещё</a>
    </div>
</section>
