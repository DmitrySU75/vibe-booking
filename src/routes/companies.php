<?php
declare(strict_types=1);

/**
 * Юрлица: реквизиты, счета, способы оплаты.
 * Владелец и Разработчик — все юрлица; управляющий — только свои
 * (по направлениям своих локаций).
 */

function companies_guard(?int $companyId = null): void
{
    require_login();
    if ($companyId === null) {
        if (user_company_ids() === []) {
            http_response_code(403);
            view('denied', ['message' => 'Нет доступа к юрлицам. Обратитесь к разработчику.'], 'plain');
            exit;
        }
        return;
    }
    if (!can_manage_company($companyId)) {
        http_response_code(403);
        view('denied', ['message' => 'Это юрлицо вам не доступно.'], 'plain');
        exit;
    }
}

function page_companies(): void
{
    companies_guard();
    $allowed = user_company_ids();
    $companies = array_values(array_filter(companies_all(), static fn(array $c): bool => in_array((int)$c['id'], $allowed, true)));
    $accounts = [];
    $methods = [];
    foreach ($companies as $c) {
        $accounts[(int)$c['id']] = bank_accounts_all((int)$c['id']);
        $methods[(int)$c['id']]  = payment_methods_all((int)$c['id']);
    }
    view('companies', [
        'companies' => $companies,
        'accounts'  => $accounts,
        'methods'   => $methods,
        'canCreate' => user_role() === 'DEV' || is_owner(),
    ], 'layout');
}

function action_company_save(): void
{
    require_login();
    $id = post_int('id');
    if ($id > 0) {
        companies_guard($id);
    } elseif (user_role() !== 'DEV' && !is_owner()) {
        http_response_code(403);
        view('denied', ['message' => 'Создавать юрлица может только разработчик.'], 'plain');
        exit;
    }

    $name = mb_substr(trim(post('name')), 0, 120);
    if ($name === '') {
        flash('error', 'Название юрлица обязательно.');
        redirect('/companies');
    }
    $before = $id > 0 ? company_get($id) : null;
    $fields = [
        'full_name'       => mb_substr(trim(post('full_name')), 0, 255),
        'inn'             => mb_substr(trim(post('inn')), 0, 12),
        'kpp'             => mb_substr(trim(post('kpp')), 0, 9),
        'ogrn'            => mb_substr(trim(post('ogrn')), 0, 15),
        'legal_address'   => mb_substr(trim(post('legal_address')), 0, 255),
        'actual_address'  => mb_substr(trim(post('actual_address')), 0, 255),
        'phone'           => mb_substr(trim(post('phone')), 0, 40),
        'email'           => mb_substr(trim(post('email')), 0, 120),
        'tax_system'      => in_array(post('tax_system'), ['USN', 'OSNO'], true) ? post('tax_system') : 'USN',
        'contract_prefix' => mb_substr(trim(post('contract_prefix')), 0, 16),
        'notes'           => mb_substr(trim(post('notes')), 0, 2000),
        'sort'            => post_int('sort') ?: 100,
        'active'          => post('active') === '0' ? 0 : 1,
    ];

    if ($id > 0) {
        db()->prepare('UPDATE companies SET name=?, full_name=?, inn=?, kpp=?, ogrn=?, legal_address=?,
            actual_address=?, phone=?, email=?, tax_system=?, contract_prefix=?, notes=?, sort=?, active=?
            WHERE id=?')
            ->execute([$name, ...array_values($fields), $id]);
        if ($before !== null) {
            foreach ($fields as $field => $value) {
                $old = (string)($before[$field] ?? '');
                $new = (string)$value;
                if ($old !== $new) {
                    audit_write([
                        'scope' => 'company', 'action' => 'update', 'entity_id' => $id,
                        'field' => $field, 'old_value' => $old, 'new_value' => $new,
                    ]);
                }
            }
        }
        flash('success', 'Юрлицо сохранено.');
    } else {
        db()->prepare('INSERT INTO companies (name, full_name, inn, kpp, ogrn, legal_address,
            actual_address, phone, email, tax_system, contract_prefix, notes, sort, active)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$name, ...array_values($fields)]);
        $newId = (int)db()->lastInsertId();
        audit_write(['scope' => 'company', 'action' => 'create', 'entity_id' => $newId, 'new_value' => $name]);
        flash('success', 'Юрлицо добавлено. Добавьте счёт и способы оплаты.');
    }
    redirect('/companies');
}

function action_bank_save(): void
{
    require_login();
    $id = post_int('id');
    $companyId = post_int('company_id');
    companies_guard($companyId);

    $before = null;
    if ($id > 0) {
        $stmt = db()->prepare('SELECT * FROM bank_accounts WHERE id = ? AND company_id = ?');
        $stmt->execute([$id, $companyId]);
        $before = $stmt->fetch() ?: null;
        if ($before === null) {
            flash('error', 'Счёт не найден.');
            redirect('/companies');
        }
    }
    $data = [
        mb_substr(trim(post('bank_name')), 0, 160),
        mb_substr(trim(post('bik')), 0, 9),
        mb_substr(trim(post('corr_account')), 0, 20),
        mb_substr(trim(post('account')), 0, 20),
        mb_substr(trim(post('currency')), 0, 3) ?: 'RUB',
        mb_substr(trim(post('purpose')), 0, 40),
        post('is_default') === '1' ? 1 : 0,
        post('active') === '0' ? 0 : 1,
    ];
    if ($data[3] === '') {
        flash('error', 'Расчётный счёт обязателен.');
        redirect('/companies');
    }
    if ($data[6] === 1) {
        db()->prepare('UPDATE bank_accounts SET is_default = 0 WHERE company_id = ?')->execute([$companyId]);
    }
    if ($id > 0) {
        db()->prepare('UPDATE bank_accounts SET bank_name=?, bik=?, corr_account=?, account=?,
            currency=?, purpose=?, is_default=?, active=? WHERE id=? AND company_id=?')
            ->execute([...$data, $id, $companyId]);
        $fields = ['bank_name', 'bik', 'corr_account', 'account', 'currency', 'purpose', 'is_default', 'active'];
        foreach ($fields as $i => $field) {
            if ($before !== null && (string)$before[$field] !== (string)$data[$i]) {
                audit_write([
                    'scope' => 'bank_account', 'action' => 'update', 'entity_id' => $id,
                    'field' => $field, 'old_value' => (string)$before[$field], 'new_value' => (string)$data[$i],
                ]);
            }
        }
        flash('success', 'Счёт сохранён.');
    } else {
        db()->prepare('INSERT INTO bank_accounts (bank_name, bik, corr_account, account,
            currency, purpose, is_default, active, company_id) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([...$data, $companyId]);
        audit_write([
            'scope' => 'bank_account', 'action' => 'create', 'entity_id' => (int)db()->lastInsertId(),
            'new_value' => $data[0] . ' / ' . $data[3],
        ]);
        flash('success', 'Счёт добавлен.');
    }
    redirect('/companies');
}

function action_bank_toggle(): void
{
    require_login();
    $id = post_int('id');
    $stmt = db()->prepare('SELECT * FROM bank_accounts WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        flash('error', 'Счёт не найден.');
        redirect('/companies');
    }
    companies_guard((int)$row['company_id']);
    $active = (int)$row['active'] === 1 ? 0 : 1;
    db()->prepare('UPDATE bank_accounts SET active = ? WHERE id = ?')->execute([$active, $id]);
    audit_write([
        'scope' => 'bank_account', 'action' => $active ? 'update' : 'deactivate',
        'entity_id' => $id, 'field' => 'active', 'old_value' => (string)$row['active'], 'new_value' => (string)$active,
    ]);
    flash('success', $active ? 'Счёт включён.' : 'Счёт отключён.');
    redirect('/companies');
}

function action_payment_method_save(): void
{
    require_login();
    $id = post_int('id');
    $companyId = post_int('company_id');
    companies_guard($companyId);

    $before = null;
    if ($id > 0) {
        $stmt = db()->prepare('SELECT * FROM payment_methods WHERE id = ? AND company_id = ?');
        $stmt->execute([$id, $companyId]);
        $before = $stmt->fetch() ?: null;
        if ($before === null) {
            flash('error', 'Способ оплаты не найден.');
            redirect('/companies');
        }
    }
    $name = mb_substr(trim(post('name')), 0, 80);
    if ($name === '') {
        flash('error', 'Название способа оплаты обязательно.');
        redirect('/companies');
    }
    $bankId = post_int('bank_account_id');
    if ($bankId > 0) {
        $chk = db()->prepare('SELECT id FROM bank_accounts WHERE id = ? AND company_id = ?');
        $chk->execute([$bankId, $companyId]);
        if ($chk->fetchColumn() === false) {
            $bankId = 0;
        }
    }
    $data = [
        mb_substr(trim(post('code')), 0, 24),
        $name,
        $bankId > 0 ? $bankId : null,
        max(0, min(100, post_float('commission_percent'))),
        post('allow_prepay') === '1' ? 1 : 0,
        mb_substr(trim(post('instructions')), 0, 2000),
        post_int('sort') ?: 100,
        post('active') === '0' ? 0 : 1,
    ];
    if ($id > 0) {
        db()->prepare('UPDATE payment_methods SET code=?, name=?, bank_account_id=?, commission_percent=?,
            allow_prepay=?, instructions=?, sort=?, active=? WHERE id=? AND company_id=?')
            ->execute([...$data, $id, $companyId]);
        audit_write([
            'scope' => 'payment_method', 'action' => 'update', 'entity_id' => $id,
            'field' => 'name', 'old_value' => (string)($before['name'] ?? ''), 'new_value' => $name,
        ]);
        flash('success', 'Способ оплаты сохранён.');
    } else {
        db()->prepare('INSERT INTO payment_methods (code, name, bank_account_id, commission_percent,
            allow_prepay, instructions, sort, active, company_id) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([...$data, $companyId]);
        audit_write([
            'scope' => 'payment_method', 'action' => 'create', 'entity_id' => (int)db()->lastInsertId(),
            'new_value' => $name,
        ]);
        flash('success', 'Способ оплаты добавлен.');
    }
    redirect('/companies');
}

function action_payment_method_toggle(): void
{
    require_login();
    $id = post_int('id');
    $stmt = db()->prepare('SELECT * FROM payment_methods WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        flash('error', 'Способ оплаты не найден.');
        redirect('/companies');
    }
    companies_guard((int)$row['company_id']);
    $active = (int)$row['active'] === 1 ? 0 : 1;
    db()->prepare('UPDATE payment_methods SET active = ? WHERE id = ?')->execute([$active, $id]);
    audit_write([
        'scope' => 'payment_method', 'action' => $active ? 'update' : 'deactivate',
        'entity_id' => $id, 'field' => 'active', 'old_value' => (string)$row['active'], 'new_value' => (string)$active,
    ]);
    flash('success', $active ? 'Способ оплаты включён.' : 'Способ оплаты отключён.');
    redirect('/companies');
}
