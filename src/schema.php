<?php
declare(strict_types=1);

/**
 * Схема БД. Массив отдельных DDL-запросов — надёжнее, чем разбор SQL-файла.
 * Все таблицы InnoDB / utf8mb4.
 */

return [
    "CREATE TABLE IF NOT EXISTS objects (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        address VARCHAR(255) NOT NULL DEFAULT '',
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS room_types (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        object_id INT UNSIGNED NOT NULL,
        name VARCHAR(120) NOT NULL,
        code VARCHAR(32) NOT NULL DEFAULT '',
        capacity_adults TINYINT UNSIGNED NOT NULL DEFAULT 2,
        capacity_children TINYINT UNSIGNED NOT NULL DEFAULT 0,
        capacity_extra TINYINT UNSIGNED NOT NULL DEFAULT 0,
        base_price DECIMAL(12,2) NOT NULL DEFAULT 0,
        weekend_price DECIMAL(12,2) NOT NULL DEFAULT 0,
        extra_price DECIMAL(12,2) NOT NULL DEFAULT 0,
        min_stay TINYINT UNSIGNED NOT NULL DEFAULT 1,
        prepay_required TINYINT(1) NOT NULL DEFAULT 0,
        prepay_type VARCHAR(8) NOT NULL DEFAULT 'PERCENT',
        prepay_value DECIMAL(12,2) NOT NULL DEFAULT 30,
        amenities VARCHAR(255) NOT NULL DEFAULT '',
        description TEXT NULL,
        sort INT NOT NULL DEFAULT 100,
        active TINYINT(1) NOT NULL DEFAULT 1,
        KEY idx_type_object (object_id),
        CONSTRAINT fk_type_object FOREIGN KEY (object_id) REFERENCES objects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS services (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        description TEXT NULL,
        price DECIMAL(12,2) NOT NULL DEFAULT 0,
        price_type VARCHAR(24) NOT NULL DEFAULT 'ONCE',
        min_qty SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        max_qty SMALLINT UNSIGNED NOT NULL DEFAULT 10,
        required TINYINT(1) NOT NULL DEFAULT 0,
        full_only TINYINT(1) NOT NULL DEFAULT 0,
        unavailable_weekday TINYINT UNSIGNED NOT NULL DEFAULT 0,
        available_from DATE NULL,
        available_to DATE NULL,
        excludes VARCHAR(255) NOT NULL DEFAULT '',
        sort INT NOT NULL DEFAULT 100,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_services_sort (sort)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS room_type_services (
        room_type_id INT UNSIGNED NOT NULL,
        service_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (room_type_id, service_id),
        CONSTRAINT fk_rts_type FOREIGN KEY (room_type_id) REFERENCES room_types(id) ON DELETE CASCADE,
        CONSTRAINT fk_rts_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS amenities (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(40) NOT NULL UNIQUE,
        location_id INT UNSIGNED NULL,
        name VARCHAR(80) NOT NULL,
        icon VARCHAR(32) NOT NULL DEFAULT 'star',
        icon_file VARCHAR(120) NOT NULL DEFAULT '',
        description VARCHAR(255) NOT NULL DEFAULT '',
        sort INT NOT NULL DEFAULT 100,
        active TINYINT(1) NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS room_type_amenities (
        room_type_id INT UNSIGNED NOT NULL,
        amenity_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (room_type_id, amenity_id),
        CONSTRAINT fk_rta_type FOREIGN KEY (room_type_id) REFERENCES room_types(id) ON DELETE CASCADE,
        CONSTRAINT fk_rta_amenity FOREIGN KEY (amenity_id) REFERENCES amenities(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS rooms (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        room_type_id INT UNSIGNED NOT NULL,
        name VARCHAR(60) NOT NULL,
        floor VARCHAR(20) NOT NULL DEFAULT '',
        building VARCHAR(40) NOT NULL DEFAULT '',
        status VARCHAR(16) NOT NULL DEFAULT 'ACTIVE',
        housekeeping_status VARCHAR(16) NOT NULL DEFAULT 'CLEAN',
        housekeeping_at DATETIME NULL,
        hourly_enabled TINYINT(1) NOT NULL DEFAULT 0,
        hourly_from VARCHAR(5) NOT NULL DEFAULT '08:00',
        hourly_to VARCHAR(5) NOT NULL DEFAULT '22:00',
        hourly_block_hours TINYINT UNSIGNED NOT NULL DEFAULT 2,
        hourly_step_min SMALLINT UNSIGNED NOT NULL DEFAULT 30,
        hourly_price DECIMAL(12,2) NOT NULL DEFAULT 0,
        hourly_price_next DECIMAL(12,2) NOT NULL DEFAULT 0,
        sort INT NOT NULL DEFAULT 100,
        KEY idx_room_type (room_type_id),
        CONSTRAINT fk_room_type FOREIGN KEY (room_type_id) REFERENCES room_types(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS hourly_rules (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        room_id INT UNSIGNED NULL,
        room_type_id INT UNSIGNED NULL,
        mode VARCHAR(16) NOT NULL DEFAULT 'WEEKDAYS',
        weekdays VARCHAR(20) NOT NULL DEFAULT '',
        date_from DATE NULL,
        date_to DATE NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_hr_room (room_id),
        KEY idx_hr_type (room_type_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS rate_periods (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        room_type_id INT UNSIGNED NULL,
        location_id INT UNSIGNED NULL,
        name VARCHAR(120) NOT NULL DEFAULT '',
        date_from DATE NOT NULL,
        date_to DATE NOT NULL,
        price DECIMAL(12,2) NOT NULL,
        min_stay TINYINT UNSIGNED NOT NULL DEFAULT 1,
        priority INT NOT NULL DEFAULT 10,
        KEY idx_rp_dates (date_from, date_to),
        KEY idx_rp_type (room_type_id),
        KEY idx_rp_location (location_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS tariffs (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        location_id INT UNSIGNED NULL,
        name VARCHAR(120) NOT NULL,
        description VARCHAR(255) NOT NULL DEFAULT '',
        active TINYINT(1) NOT NULL DEFAULT 1,
        is_default TINYINT(1) NOT NULL DEFAULT 0,
        sort INT NOT NULL DEFAULT 10,
        min_stay TINYINT UNSIGNED NOT NULL DEFAULT 1,
        max_stay TINYINT UNSIGNED NOT NULL DEFAULT 0,
        arrive_days VARCHAR(20) NOT NULL DEFAULT '',
        depart_days VARCHAR(20) NOT NULL DEFAULT '',
        days_before_arrival SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        prepay_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_tariffs_location (location_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS tariff_room_types (
        tariff_id INT UNSIGNED NOT NULL,
        room_type_id INT UNSIGNED NOT NULL,
        UNIQUE KEY uq_tariff_type (tariff_id, room_type_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS tariff_periods (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        tariff_id INT UNSIGNED NOT NULL,
        room_type_id INT UNSIGNED NULL,
        name VARCHAR(120) NOT NULL DEFAULT '',
        date_from DATE NOT NULL,
        date_to DATE NOT NULL,
        price DECIMAL(12,2) NOT NULL,
        priority INT NOT NULL DEFAULT 10,
        KEY idx_tp_dates (date_from, date_to),
        KEY idx_tp_tariff (tariff_id),
        KEY idx_tp_type (room_type_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS tariff_conditions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        tariff_id INT UNSIGNED NOT NULL,
        name VARCHAR(120) NOT NULL DEFAULT '',
        price_type VARCHAR(16) NOT NULL DEFAULT 'PERCENT_BASE',
        value DECIMAL(12,2) NOT NULL DEFAULT 0,
        date_from DATE NULL,
        date_to DATE NULL,
        min_nights TINYINT UNSIGNED NULL,
        max_nights TINYINT UNSIGNED NULL,
        arrive_days VARCHAR(20) NOT NULL DEFAULT '',
        adults TINYINT UNSIGNED NULL,
        room_type_id INT UNSIGNED NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        priority INT NOT NULL DEFAULT 10,
        KEY idx_tc_tariff (tariff_id),
        KEY idx_tc_dates (date_from, date_to)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS tariff_closures (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        tariff_id INT UNSIGNED NOT NULL,
        close_date DATE NOT NULL,
        no_checkin TINYINT(1) NOT NULL DEFAULT 0,
        no_checkout TINYINT(1) NOT NULL DEFAULT 0,
        KEY idx_tcl_tariff (tariff_id),
        KEY idx_tcl_date (close_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS promo_codes (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(40) NOT NULL,
        name VARCHAR(120) NOT NULL DEFAULT '',
        discount_type VARCHAR(10) NOT NULL DEFAULT 'PERCENT',
        value DECIMAL(12,2) NOT NULL DEFAULT 0,
        active TINYINT(1) NOT NULL DEFAULT 1,
        limit_total INT UNSIGNED NOT NULL DEFAULT 0,
        used INT UNSIGNED NOT NULL DEFAULT 0,
        valid_from DATE NULL,
        valid_to DATE NULL,
        stay_from DATE NULL,
        stay_to DATE NULL,
        min_nights TINYINT UNSIGNED NOT NULL DEFAULT 0,
        max_nights TINYINT UNSIGNED NOT NULL DEFAULT 0,
        days_before_arrival SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_promo_code (code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS guests (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        last_name VARCHAR(255) NOT NULL DEFAULT '',
        first_name VARCHAR(255) NOT NULL DEFAULT '',
        middle_name VARCHAR(255) NOT NULL DEFAULT '',
        phone VARCHAR(32) NOT NULL DEFAULT '',
        email VARCHAR(120) NOT NULL DEFAULT '',
        country VARCHAR(80) NOT NULL DEFAULT '',
        b24_contact_id INT UNSIGNED NULL,
        note TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        KEY idx_guest_phone (phone),
        KEY idx_guest_name (last_name, first_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS channels (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(32) NOT NULL UNIQUE,
        name VARCHAR(120) NOT NULL,
        kind VARCHAR(16) NOT NULL DEFAULT 'OTA',
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        api_key_hash VARCHAR(255) NOT NULL DEFAULT '',
        push_url VARCHAR(255) NOT NULL DEFAULT '',
        last_sync_at DATETIME NULL,
        notes VARCHAR(255) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS channel_rooms (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        channel_id INT UNSIGNED NOT NULL,
        external_id VARCHAR(64) NOT NULL,
        external_name VARCHAR(190) NOT NULL DEFAULT '',
        room_type_id INT UNSIGNED NULL,
        markup_percent DECIMAL(6,2) NOT NULL DEFAULT 0,
        active TINYINT(1) NOT NULL DEFAULT 1,
        updated_at DATETIME NULL,
        UNIQUE KEY uniq_channel_room (channel_id, external_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS channel_rates (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        channel_id INT UNSIGNED NOT NULL,
        external_id VARCHAR(64) NOT NULL,
        external_name VARCHAR(190) NOT NULL DEFAULT '',
        room_type_id INT UNSIGNED NULL,
        price_type VARCHAR(16) NOT NULL DEFAULT 'BASE',
        markup_percent DECIMAL(6,2) NOT NULL DEFAULT 0,
        active TINYINT(1) NOT NULL DEFAULT 1,
        updated_at DATETIME NULL,
        UNIQUE KEY uniq_channel_rate (channel_id, external_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS channel_sync_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        channel_id INT UNSIGNED NULL,
        action VARCHAR(32) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'OK',
        message VARCHAR(500) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_channel_log (channel_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS bookings (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(16) NOT NULL UNIQUE,
        group_code VARCHAR(16) NOT NULL DEFAULT '',
        group_id INT UNSIGNED NULL,
        object_id INT UNSIGNED NOT NULL,
        room_id INT UNSIGNED NOT NULL,
        room_type_id INT UNSIGNED NOT NULL,
        guest_id INT UNSIGNED NULL,
        date_in DATE NOT NULL,
        date_out DATE NOT NULL,
        kind VARCHAR(8) NOT NULL DEFAULT 'NIGHT',
        time_from VARCHAR(5) NOT NULL DEFAULT '',
        time_to VARCHAR(5) NOT NULL DEFAULT '',
        adults TINYINT UNSIGNED NOT NULL DEFAULT 1,
        children TINYINT UNSIGNED NOT NULL DEFAULT 0,
        status VARCHAR(16) NOT NULL DEFAULT 'PENDING',
        lodging_total DECIMAL(12,2) NOT NULL DEFAULT 0,
        total DECIMAL(12,2) NOT NULL DEFAULT 0,
        tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
        tax_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        tariff_id INT UNSIGNED NULL,
        promo_code VARCHAR(40) NOT NULL DEFAULT '',
        discount DECIMAL(12,2) NOT NULL DEFAULT 0,
        extra_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
        extra_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        payment_option_id INT UNSIGNED NULL,
        prepaid DECIMAL(12,2) NOT NULL DEFAULT 0,
        prepay_required DECIMAL(12,2) NOT NULL DEFAULT 0,
        prepay_due_at DATETIME NULL,
        source VARCHAR(16) NOT NULL DEFAULT 'MANUAL',
        channel_id INT UNSIGNED NULL,
        external_id VARCHAR(120) NULL,
        roistat_visit VARCHAR(64) NOT NULL DEFAULT '',
        b24_entity_id INT UNSIGNED NULL,
        b24_entity_type VARCHAR(8) NOT NULL DEFAULT '',
        comment TEXT NULL,
        created_by VARCHAR(120) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        cancelled_at DATETIME NULL,
        cancel_reason VARCHAR(255) NOT NULL DEFAULT '',
        KEY idx_b_dates (date_in, date_out),
        KEY idx_b_room (room_id, date_in, date_out),
        KEY idx_b_status (status),
        KEY idx_b_guest (guest_id),
        KEY idx_b_group (group_code),
        KEY idx_b_group_id (group_id),
        UNIQUE KEY uq_b_ext (channel_id, external_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS booking_services (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        booking_id INT UNSIGNED NOT NULL,
        service_id INT UNSIGNED NULL,
        name VARCHAR(120) NOT NULL DEFAULT '',
        price_type VARCHAR(24) NOT NULL DEFAULT 'ONCE',
        qty SMALLINT UNSIGNED NOT NULL DEFAULT 1,
        price DECIMAL(12,2) NOT NULL DEFAULT 0,
        amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_bs_booking (booking_id),
        CONSTRAINT fk_bs_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS booking_guests (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        booking_id INT UNSIGNED NOT NULL,
        name VARCHAR(255) NOT NULL DEFAULT '',
        last_name VARCHAR(255) NOT NULL DEFAULT '',
        first_name VARCHAR(255) NOT NULL DEFAULT '',
        middle_name VARCHAR(255) NOT NULL DEFAULT '',
        birth_date DATE NULL,
        phone VARCHAR(32) NOT NULL DEFAULT '',
        doc_type VARCHAR(32) NOT NULL DEFAULT '',
        doc_series VARCHAR(16) NOT NULL DEFAULT '',
        doc_number VARCHAR(32) NOT NULL DEFAULT '',
        doc_issued_by VARCHAR(255) NOT NULL DEFAULT '',
        doc_issue_date DATE NULL,
        country VARCHAR(80) NOT NULL DEFAULT '',
        sort SMALLINT UNSIGNED NOT NULL DEFAULT 100,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_bg_booking (booking_id),
        CONSTRAINT fk_bg_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS booking_groups (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(16) NOT NULL UNIQUE,
        name VARCHAR(255) NOT NULL DEFAULT '',
        guest_id INT UNSIGNED NULL,
        b24_entity_id INT UNSIGNED NULL,
        b24_entity_type VARCHAR(8) NOT NULL DEFAULT '',
        location_id INT UNSIGNED NULL,
        direction_id INT UNSIGNED NULL,
        date_in DATE NOT NULL,
        date_out DATE NOT NULL,
        kind VARCHAR(8) NOT NULL DEFAULT 'NIGHT',
        time_from VARCHAR(5) NOT NULL DEFAULT '',
        time_to VARCHAR(5) NOT NULL DEFAULT '',
        adults TINYINT UNSIGNED NOT NULL DEFAULT 1,
        children TINYINT UNSIGNED NOT NULL DEFAULT 0,
        status VARCHAR(16) NOT NULL DEFAULT 'DRAFT',
        total DECIMAL(12,2) NOT NULL DEFAULT 0,
        discount_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
        prepay_required DECIMAL(12,2) NOT NULL DEFAULT 0,
        prepay_due_at DATETIME NULL,
        source VARCHAR(16) NOT NULL DEFAULT 'MANUAL',
        comment TEXT NULL,
        created_by VARCHAR(120) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        cancelled_at DATETIME NULL,
        cancel_reason VARCHAR(255) NOT NULL DEFAULT '',
        KEY idx_bg_dates (date_in, date_out),
        KEY idx_bg_status (status),
        KEY idx_bg_guest (guest_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS holds (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        hold_code VARCHAR(24) NOT NULL,
        group_code VARCHAR(16) NOT NULL DEFAULT '',
        room_id INT UNSIGNED NOT NULL,
        date_from DATE NOT NULL,
        date_to DATE NOT NULL,
        kind VARCHAR(8) NOT NULL DEFAULT 'NIGHT',
        time_from VARCHAR(5) NOT NULL DEFAULT '',
        time_to VARCHAR(5) NOT NULL DEFAULT '',
        expires_at DATETIME NOT NULL,
        created_by VARCHAR(120) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_hold_code (hold_code),
        KEY idx_hold_room (room_id, date_from, date_to),
        KEY idx_hold_exp (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS blocks (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        room_id INT UNSIGNED NOT NULL,
        date_from DATE NOT NULL,
        date_to DATE NOT NULL,
        reason VARCHAR(255) NOT NULL DEFAULT '',
        created_by VARCHAR(120) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_blk (room_id, date_from, date_to)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS payments (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        booking_id INT UNSIGNED NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        method VARCHAR(16) NOT NULL DEFAULT 'CASH',
        provider VARCHAR(32) NOT NULL DEFAULT '',
        status VARCHAR(16) NOT NULL DEFAULT 'PAID',
        external_id VARCHAR(120) NOT NULL DEFAULT '',
        paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        comment VARCHAR(255) NOT NULL DEFAULT '',
        created_by VARCHAR(120) NOT NULL DEFAULT '',
        KEY idx_pay_booking (booking_id),
        KEY idx_pay_date (paid_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS payment_intents (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        booking_id INT UNSIGNED NOT NULL,
        provider VARCHAR(32) NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'PENDING',
        external_id VARCHAR(120) NOT NULL DEFAULT '',
        pay_url VARCHAR(500) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        KEY idx_pi_booking (booking_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS payment_options (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        description VARCHAR(500) NOT NULL DEFAULT '',
        instruction TEXT NULL,
        pay_mode VARCHAR(16) NOT NULL DEFAULT 'FULL',
        fixed_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        percent DECIMAL(5,2) NOT NULL DEFAULT 0,
        active TINYINT(1) NOT NULL DEFAULT 1,
        sort INT NOT NULL DEFAULT 100,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS staff (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        vibe_user_id BIGINT UNSIGNED NULL,
        login VARCHAR(64) NULL,
        pass_hash VARCHAR(255) NOT NULL DEFAULT '',
        name VARCHAR(120) NOT NULL DEFAULT '',
        email VARCHAR(120) NOT NULL DEFAULT '',
        position VARCHAR(160) NOT NULL DEFAULT '',
        role VARCHAR(16) NOT NULL DEFAULT 'FRONTDESK',
        active TINYINT(1) NOT NULL DEFAULT 1,
        b24_imported_at DATETIME NULL,
        last_seen_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_staff_vibe (vibe_user_id),
        UNIQUE KEY uq_staff_login (login)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS staff_directions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        staff_id INT UNSIGNED NOT NULL,
        direction_id INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_staff_dir (staff_id, direction_id),
        KEY idx_sd_staff (staff_id),
        KEY idx_sd_dir (direction_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS booking_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        booking_id INT UNSIGNED NOT NULL,
        user_label VARCHAR(120) NOT NULL DEFAULT '',
        action VARCHAR(32) NOT NULL,
        payload TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_log_booking (booking_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS sync_outbox (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        channel_id INT UNSIGNED NULL,
        event VARCHAR(32) NOT NULL,
        payload MEDIUMTEXT NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'NEW',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        last_error VARCHAR(500) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        KEY idx_out_status (status),
        KEY idx_out_channel (channel_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS settings (
        k VARCHAR(64) NOT NULL PRIMARY KEY,
        v MEDIUMTEXT NULL,
        updated_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS throttle (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        k VARCHAR(64) NOT NULL,
        ts DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_throttle (k, ts)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS audit_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        actor_id INT UNSIGNED NULL,
        actor_name VARCHAR(120) NOT NULL DEFAULT '',
        actor_role VARCHAR(24) NOT NULL DEFAULT '',
        scope VARCHAR(32) NOT NULL DEFAULT '',
        entity_id INT UNSIGNED NULL,
        action VARCHAR(24) NOT NULL DEFAULT '',
        field VARCHAR(64) NULL,
        old_value TEXT NULL,
        new_value TEXT NULL,
        payload TEXT NULL,
        ip VARCHAR(45) NULL,
        KEY idx_audit_created (created_at),
        KEY idx_audit_scope (scope, entity_id),
        KEY idx_audit_actor (actor_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS companies (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        full_name VARCHAR(255) NOT NULL DEFAULT '',
        inn VARCHAR(12) NOT NULL DEFAULT '',
        kpp VARCHAR(9) NOT NULL DEFAULT '',
        ogrn VARCHAR(15) NOT NULL DEFAULT '',
        legal_address VARCHAR(255) NOT NULL DEFAULT '',
        actual_address VARCHAR(255) NOT NULL DEFAULT '',
        phone VARCHAR(40) NOT NULL DEFAULT '',
        email VARCHAR(120) NOT NULL DEFAULT '',
        tax_system VARCHAR(16) NOT NULL DEFAULT 'USN',
        contract_prefix VARCHAR(16) NOT NULL DEFAULT '',
        notes TEXT NULL,
        sort INT NOT NULL DEFAULT 100,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS bank_accounts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        company_id INT UNSIGNED NOT NULL,
        bank_name VARCHAR(160) NOT NULL DEFAULT '',
        bik VARCHAR(9) NOT NULL DEFAULT '',
        corr_account VARCHAR(20) NOT NULL DEFAULT '',
        account VARCHAR(20) NOT NULL DEFAULT '',
        currency VARCHAR(3) NOT NULL DEFAULT 'RUB',
        purpose VARCHAR(40) NOT NULL DEFAULT 'Основной',
        is_default TINYINT(1) NOT NULL DEFAULT 0,
        active TINYINT(1) NOT NULL DEFAULT 1,
        KEY idx_bank_company (company_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS payment_methods (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        company_id INT UNSIGNED NOT NULL,
        code VARCHAR(24) NOT NULL DEFAULT '',
        name VARCHAR(80) NOT NULL,
        bank_account_id INT UNSIGNED NULL,
        commission_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
        allow_prepay TINYINT(1) NOT NULL DEFAULT 1,
        instructions TEXT NULL,
        sort INT NOT NULL DEFAULT 100,
        active TINYINT(1) NOT NULL DEFAULT 1,
        KEY idx_pm_company (company_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS setting_values (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        scope_type VARCHAR(16) NOT NULL DEFAULT 'global',
        scope_id INT UNSIGNED NOT NULL DEFAULT 0,
        `key` VARCHAR(64) NOT NULL,
        value MEDIUMTEXT NULL,
        updated_at DATETIME NULL,
        updated_by INT UNSIGNED NULL,
        UNIQUE KEY uq_setting_scope (`scope_type`, `scope_id`, `key`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS notifications (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        booking_id INT UNSIGNED NULL,
        event VARCHAR(32) NOT NULL,
        recipient VARCHAR(190) NOT NULL,
        subject VARCHAR(255) NOT NULL DEFAULT '',
        body MEDIUMTEXT NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'NEW',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        last_error VARCHAR(500) NOT NULL DEFAULT '',
        sent_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_notif_status (status),
        KEY idx_notif_booking (booking_id, event)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS one_c_outbox (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        event VARCHAR(32) NOT NULL,
        payload MEDIUMTEXT NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'NEW',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        last_error VARCHAR(500) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        KEY idx_1c_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS b24_outbox (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        booking_id INT UNSIGNED NULL,
        event VARCHAR(32) NOT NULL,
        payload MEDIUMTEXT NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'NEW',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        last_error VARCHAR(500) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        KEY idx_b24_status (status),
        KEY idx_b24_booking (booking_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS locations (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        code VARCHAR(32) NOT NULL DEFAULT '',
        domains VARCHAR(255) NOT NULL DEFAULT '',
        sort INT NOT NULL DEFAULT 100,
        active TINYINT(1) NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS amenity_location_icons (
        amenity_id INT UNSIGNED NOT NULL,
        location_id INT UNSIGNED NOT NULL,
        icon_file VARCHAR(120) NOT NULL DEFAULT '',
        PRIMARY KEY (amenity_id, location_id),
        CONSTRAINT fk_ali_amenity FOREIGN KEY (amenity_id) REFERENCES amenities(id) ON DELETE CASCADE,
        CONSTRAINT fk_ali_location FOREIGN KEY (location_id) REFERENCES locations(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS directions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        location_id INT UNSIGNED NOT NULL,
        name VARCHAR(120) NOT NULL,
        code VARCHAR(32) NOT NULL DEFAULT '',
        kind VARCHAR(8) NOT NULL DEFAULT 'HOUR',
        checkin_time VARCHAR(5) NOT NULL DEFAULT '',
        checkout_time VARCHAR(5) NOT NULL DEFAULT '',
        min_stay_min SMALLINT UNSIGNED NOT NULL DEFAULT 120,
        step_min SMALLINT UNSIGNED NOT NULL DEFAULT 60,
        buffer_min SMALLINT UNSIGNED NOT NULL DEFAULT 60,
        prepay_required TINYINT(1) NOT NULL DEFAULT 0,
        prepay_type VARCHAR(8) NOT NULL DEFAULT 'PERCENT',
        prepay_value DECIMAL(12,2) NOT NULL DEFAULT 30,
        sort INT NOT NULL DEFAULT 100,
        active TINYINT(1) NOT NULL DEFAULT 1,
        KEY idx_dir_location (location_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS direction_seasons (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        direction_id INT UNSIGNED NOT NULL,
        name VARCHAR(60) NOT NULL DEFAULT '',
        date_from DATE NULL,
        date_to DATE NULL,
        open_time VARCHAR(5) NOT NULL DEFAULT '10:00',
        close_time VARCHAR(5) NOT NULL DEFAULT '22:00',
        priority INT NOT NULL DEFAULT 10,
        KEY idx_season_dir (direction_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS attributes (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        code VARCHAR(32) NOT NULL DEFAULT '',
        value_type VARCHAR(8) NOT NULL DEFAULT 'BOOL',
        options VARCHAR(500) NOT NULL DEFAULT '',
        sort INT NOT NULL DEFAULT 100
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS attribute_values (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        attribute_id INT UNSIGNED NOT NULL,
        entity VARCHAR(16) NOT NULL DEFAULT 'room',
        entity_id INT UNSIGNED NOT NULL,
        value VARCHAR(255) NOT NULL DEFAULT '',
        KEY idx_av_entity (entity, entity_id),
        KEY idx_av_attr (attribute_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS schema_meta (
        k VARCHAR(64) NOT NULL PRIMARY KEY,
        v VARCHAR(255) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS import_map (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        source VARCHAR(24) NOT NULL,
        entity VARCHAR(24) NOT NULL,
        external_id VARCHAR(64) NOT NULL,
        local_id INT UNSIGNED NOT NULL,
        updated_at DATETIME NULL,
        UNIQUE KEY uq_import_map (source, entity, external_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS invoices (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        number VARCHAR(32) NOT NULL,
        booking_id INT UNSIGNED NULL,
        company_id INT UNSIGNED NULL,
        payer_name VARCHAR(255) NOT NULL DEFAULT '',
        payer_inn VARCHAR(12) NOT NULL DEFAULT '',
        payer_kpp VARCHAR(9) NOT NULL DEFAULT '',
        payer_address VARCHAR(255) NOT NULL DEFAULT '',
        amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        paid DECIMAL(12,2) NOT NULL DEFAULT 0,
        status VARCHAR(16) NOT NULL DEFAULT 'DRAFT',
        issued_at DATE NULL,
        due_date DATE NULL,
        comment VARCHAR(255) NOT NULL DEFAULT '',
        created_by VARCHAR(120) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_invoice_number (number),
        KEY idx_invoice_booking (booking_id),
        KEY idx_invoice_company (company_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];
