<div class="center-card">
    <h1>Доступ закрыт</h1>
    <p><?= e($message ?? 'Недостаточно прав.') ?></p>
    <?php if (function_exists('is_owner') && is_owner() && (function_exists('user_role') && user_role() !== 'DEV')): ?>
        <form method="post" action="/recover/dev">
            <?= csrf_field() ?>
            <button class="btn" type="submit">Вернуть себе роль Разработчик</button>
        </form>
        <p class="muted small">Кнопка доступна только владельцу приложения.</p>
    <?php endif; ?>
    <a class="btn" href="/">На главную</a>
</div>
