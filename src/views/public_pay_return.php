<section class="done">
    <div class="done-card">
        <?php if ($status === 'PAID'): ?>
            <span class="eyebrow">Оплачено</span>
            <h1>Спасибо, платёж прошёл</h1>
            <p>Оплата зафиксирована. Мы ждём вас в назначенные даты.</p>
        <?php elseif ($status === 'CANCELLED'): ?>
            <span class="eyebrow">Платёж отменён</span>
            <h1>Оплата не прошла</h1>
            <p>Бронь сохранилась. Можно попробовать оплатить снова или оплатить на месте.</p>
        <?php else: ?>
            <span class="eyebrow">Обработка платежа</span>
            <h1>Проверяем статус оплаты</h1>
            <p>Платёж ещё обрабатывается. Обновите страницу через минуту.</p>
        <?php endif; ?>
        <?php if ($b): ?>
            <dl class="kv">
                <dt>Бронь</dt><dd class="mono"><?= e($b['code']) ?></dd>
                <dt>Даты</dt><dd class="mono"><?= e(dd((string)$b['date_in'])) ?> → <?= e(dd((string)$b['date_out'])) ?></dd>
            </dl>
        <?php endif; ?>
        <a class="btn btn-ghost" href="/book">На главную</a>
    </div>
</section>
