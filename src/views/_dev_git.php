<section class="card">
    <h2>Обновление из git</h2>
    <p class="muted small">Блок виден только роли «Разработчик». Обновление возможно лишь при свежем бэкапе.</p>

    <?php if (empty($dev['git'])): ?>
        <p>Каталог приложения не связан с git или git недоступен на хостинге — обновление из интерфейса
            недоступно. Обновляйте код в консоли.</p>
    <?php else: ?>
        <table class="kv">
            <tr><th>Текущий коммит</th><td><?= e((string)($dev['commit'] ?? '—')) ?>
                <?php if (($dev['subject'] ?? '') !== ''): ?><span class="muted small">· <?= e((string)$dev['subject']) ?></span><?php endif; ?>
            </td></tr>
            <tr><th>Последний бэкап</th>
                <td>
                    <?php if (!empty($dev['backup'])): ?>
                        <?= e((string)$dev['backup']['name']) ?>
                        · <?= e(date('d.m.Y H:i', (int)$dev['backup']['time'])) ?>
                        · <?= e(backup_size_text((int)$dev['backup']['size'])) ?>
                        <?php if (!empty($dev['backupFresh'])): ?>
                            <span class="muted small">(свежий)</span>
                        <?php else: ?>
                            <span class="muted small">(старше <?= (int)$dev['backupMaxHours'] ?> ч — обновление закрыто)</span>
                        <?php endif; ?>
                    <?php else: ?>
                        бэкапов нет
                    <?php endif; ?>
                </td>
            </tr>
            <tr><th>Каталог бэкапов</th><td class="muted small"><?= e((string)$dev['backupDir']) ?> · хранение <?= (int)$dev['backupKeepDays'] ?> дн.</td></tr>
        </table>

        <?php if (!empty($dev['dirty'])): ?>
            <p class="muted small">Незакоммиченные изменения на сервере (обновление будет отменено):
                <?= e(implode(', ', array_slice((array)$dev['dirty'], 0, 5))) ?></p>
        <?php endif; ?>

        <div class="row">
            <form class="stack" method="post" action="/settings/backup">
                <?= csrf_field() ?>
                <button class="btn btn-ghost" type="submit">Создать бэкап</button>
            </form>
            <form class="stack" method="post" action="/settings/git/check">
                <?= csrf_field() ?>
                <button class="btn btn-ghost" type="submit">Проверить обновления</button>
            </form>
            <form class="stack" method="post" action="/settings/git/update" data-confirm="Обновить код из origin/main? Перед этим будет проверен свежий бэкап.">
                <?= csrf_field() ?>
                <button class="btn" type="submit" <?= empty($dev['backupFresh']) ? 'disabled' : '' ?>>Обновить до origin/main</button>
            </form>
        </div>

        <p class="muted small">Консольные команды: ежедневный бэкап —
            <code>php bin/backup.php --quiet</code>, восстановление —
            <code>php bin/restore.php &lt;архив&gt; --yes</code>.</p>
    <?php endif; ?>
</section>
