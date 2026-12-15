<?php
declare(strict_types=1);

/**
 * Служебные действия разработчика: бэкап и обновление из git.
 * Доступ только у роли «Разработчик» — проверяется на сервере, не только в шаблоне.
 */

function settings_dev_guard(): void
{
    require_login();
    if (user_role() !== 'DEV') {
        http_response_code(403);
        view('denied', ['message' => 'Служебные действия доступны только роли «Разработчик».'], 'plain');
        exit;
    }
}

/** Данные для блока «Обновление из git» в настройках. */
function settings_dev_state(): array
{
    $latest = backup_latest();
    return [
        'commit' => git_head(),
        'subject' => git_subject(),
        'git' => git_available(),
        'dirty' => git_available() ? git_dirty_files() : [],
        'backup' => $latest,
        'backupFresh' => backup_is_fresh(),
        'backupMaxHours' => backup_max_age_hours(),
        'backupKeepDays' => backup_keep_days(),
        'backupDir' => backup_dir(),
    ];
}

function action_settings_backup(): void
{
    settings_dev_guard();
    $result = backup_create();
    audit_write([
        'scope' => 'settings',
        'action' => 'backup',
        'entity_id' => null,
        'new_value' => $result['ok'] ? (string)($result['name'] ?? '') : 'error',
    ]);
    if (!$result['ok']) {
        flash('error', 'Бэкап не создан: ' . (string)$result['error']);
    } else {
        flash('success', sprintf(
            'Бэкап создан: %s (%s).',
            (string)$result['name'],
            backup_size_text((int)$result['size'])
        ));
    }
    redirect('/settings');
}

function action_settings_git_check(): void
{
    settings_dev_guard();
    $fetch = git_fetch();
    if (!$fetch['ok']) {
        flash('error', 'Не удалось связаться с репозиторием: ' . $fetch['log']);
        redirect('/settings');
    }
    $incoming = git_incoming();
    if (!$incoming['ok']) {
        flash('error', 'Не удалось прочитать список обновлений: ' . (string)$incoming['error']);
        redirect('/settings');
    }
    if ($incoming['count'] === 0) {
        flash('success', 'Обновлений нет: код совпадает с origin/main.');
    } else {
        flash('success', 'Доступно обновлений: ' . $incoming['count'] . '. ' . implode('; ', array_slice($incoming['commits'], 0, 5)));
    }
    redirect('/settings');
}

function action_settings_git_update(): void
{
    settings_dev_guard();
    if (!backup_is_fresh()) {
        flash('error', 'Обновление отменено: нет свежего бэкапа. Сначала нажмите «Создать бэкап».');
        redirect('/settings');
    }

    $result = git_update();
    audit_write([
        'scope' => 'settings',
        'action' => 'git_update',
        'entity_id' => null,
        'old_value' => (string)($result['before'] ?? ''),
        'new_value' => (string)($result['after'] ?? ''),
        'payload' => ['ok' => $result['ok'], 'error' => (string)($result['error'] ?? '')],
    ]);

    if (!$result['ok']) {
        flash('error', 'Обновление не выполнено: ' . (string)$result['error']);
    } else {
        flash('success', 'Обновлено: ' . (string)($result['before'] ?? '—') . ' → ' . (string)($result['after'] ?? '—'));
    }
    redirect('/settings');
}
