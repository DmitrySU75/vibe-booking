<?php
declare(strict_types=1);

function page_services(): void
{
    $editId = q_int('id', 0);
    view('services', [
        'services' => services_all(),
        'types' => service_price_types(),
        'edit' => $editId > 0 ? service_get($editId) : null,
    ]);
}

function action_service_save(): void
{
    $id = post_int('id');
    $name = mb_substr(post('name'), 0, 120);
    if ($name === '') {
        flash('error', 'Укажите название услуги.');
        redirect('/services');
    }
    $saved = service_save($id, [
        'name' => $name,
        'description' => post('description'),
        'price' => post_float('price'),
        'price_type' => post('price_type'),
        'min_qty' => post_int('min_qty'),
        'max_qty' => post_int('max_qty', 10),
        'required' => post('required') === '1',
        'full_only' => post('full_only') === '1',
        'unavailable_weekday' => post_int('unavailable_weekday'),
        'available_from' => post('available_from'),
        'available_to' => post('available_to'),
        'excludes' => post('excludes'),
        'sort' => post_int('sort', 100),
        'active' => post('active') === '1',
    ]);
    audit_write([
        'scope' => 'service',
        'action' => $id > 0 ? 'update' : 'create',
        'entity_id' => $saved,
        'new_value' => $name,
    ]);
    flash('success', 'Услуга сохранена.');
    redirect('/services');
}

function action_service_delete(): void
{
    $id = post_int('id');
    $service = service_get($id);
    if ($service !== null) {
        try {
            service_delete($id);
        } catch (Throwable $e) {
            app_log('service delete failed', ['id' => $id, 'error' => $e->getMessage()]);
            flash('error', 'Не удалось удалить услугу: ' . $e->getMessage());
            redirect('/services');
        }
        audit_write([
            'scope' => 'service',
            'action' => 'delete',
            'entity_id' => $id,
            'old_value' => (string)$service['name'],
        ]);
    }
    flash('success', 'Услуга удалена.');
    redirect('/services');
}
