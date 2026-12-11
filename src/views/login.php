<div class="center-card login">
    <h1>Вход в систему</h1>
    <p class="muted">Локальный вход доступен на этом хосте. В опубликованном приложении
        сотрудники входят через Битрикс24 автоматически.</p>
    <?php if (!empty($error)): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="/login" class="stack">
        <?= csrf_field() ?>
        <label>Логин<input name="login" autocomplete="username" required></label>
        <label>Пароль<input type="password" name="password" autocomplete="current-password" required></label>
        <button class="btn" type="submit">Войти</button>
    </form>
</div>
