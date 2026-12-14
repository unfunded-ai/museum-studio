<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

function migrate(PDO $pdo): void
{
    ensure_migration_ledger($pdo);
    if (migration_is_applied($pdo, '0001_legacy_baseline')) {
        apply_platform_migrations($pdo);
        return;
    }

    $statements = [
        "CREATE TABLE IF NOT EXISTS users (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(254) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            display_name VARCHAR(120) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            last_login_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            INDEX idx_users_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS studios (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            owner_user_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(160) NOT NULL,
            slug VARCHAR(160) NOT NULL UNIQUE,
            country_code CHAR(2) NOT NULL DEFAULT 'US',
            currency_code CHAR(3) NOT NULL DEFAULT 'USD',
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            CONSTRAINT fk_studios_owner FOREIGN KEY (owner_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS studio_memberships (
            studio_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            role VARCHAR(30) NOT NULL DEFAULT 'owner',
            created_at DATETIME NOT NULL,
            PRIMARY KEY (studio_id, user_id),
            CONSTRAINT fk_membership_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_membership_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS studio_settings (
            studio_id BIGINT UNSIGNED NOT NULL,
            setting_key VARCHAR(120) NOT NULL,
            setting_value MEDIUMTEXT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (studio_id, setting_key),
            CONSTRAINT fk_setting_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS inventory_sequences (
            studio_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            `last_value` BIGINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL,
            CONSTRAINT fk_inventory_sequence_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS artworks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            created_by_user_id BIGINT UNSIGNED NOT NULL,
            inventory_id VARCHAR(40) NOT NULL,
            title VARCHAR(255) NOT NULL,
            title_locked_from_ai TINYINT(1) NOT NULL DEFAULT 1,
            category VARCHAR(50) NOT NULL,
            year_created SMALLINT UNSIGNED NOT NULL,
            height DECIMAL(10,2) NULL,
            width DECIMAL(10,2) NULL,
            depth DECIMAL(10,2) NULL,
            dimension_unit VARCHAR(10) NOT NULL DEFAULT 'in',
            medium_materials TEXT NOT NULL,
            support_materials TEXT NULL,
            edition_text VARCHAR(120) NULL,
            weight DECIMAL(10,2) NULL,
            weight_unit VARCHAR(10) NULL,
            price_minor BIGINT UNSIGNED NOT NULL,
            currency_code CHAR(3) NOT NULL,
            concept_note TEXT NULL,
            ai_guidance TEXT NULL,
            catalog_caption TEXT NULL,
            public_description MEDIUMTEXT NULL,
            public_specifications JSON NULL,
            keywords JSON NULL,
            slug VARCHAR(255) NULL,
            seo_title VARCHAR(255) NULL,
            seo_description TEXT NULL,
            visual_interpretation MEDIUMTEXT NULL,
            readiness_checks JSON NULL,
            warnings JSON NULL,
            ai_status VARCHAR(30) NOT NULL DEFAULT 'not_requested',
            ai_provider VARCHAR(50) NULL,
            ai_model VARCHAR(100) NULL,
            ai_completed_at DATETIME NULL,
            record_status VARCHAR(30) NOT NULL DEFAULT 'draft',
            availability_status VARCHAR(30) NOT NULL DEFAULT 'not_set',
            published_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_artwork_inventory (studio_id, inventory_id),
            UNIQUE KEY uq_artwork_slug (studio_id, slug),
            INDEX idx_artwork_status (studio_id, record_status),
            CONSTRAINT fk_artwork_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_artwork_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS artwork_images (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            artwork_id BIGINT UNSIGNED NOT NULL,
            image_role VARCHAR(30) NOT NULL,
            sort_order SMALLINT UNSIGNED NOT NULL,
            storage_path VARCHAR(500) NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            mime_type VARCHAR(100) NOT NULL,
            size_bytes BIGINT UNSIGNED NOT NULL,
            pixel_width INT UNSIGNED NULL,
            pixel_height INT UNSIGNED NULL,
            is_public TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            INDEX idx_artwork_images_order (artwork_id, sort_order),
            CONSTRAINT fk_image_artwork FOREIGN KEY (artwork_id) REFERENCES artworks(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS ai_completion_attempts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NOT NULL,
            requested_by_user_id BIGINT UNSIGNED NOT NULL,
            contract_version VARCHAR(80) NOT NULL,
            provider VARCHAR(80) NOT NULL,
            model VARCHAR(160) NOT NULL,
            status VARCHAR(40) NOT NULL,
            retry_number SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            input_tokens INT UNSIGNED NOT NULL DEFAULT 0,
            output_tokens INT UNSIGNED NOT NULL DEFAULT 0,
            reasoning_tokens INT UNSIGNED NOT NULL DEFAULT 0,
            cost_amount DECIMAL(14,8) NULL,
            cost_currency CHAR(3) NOT NULL DEFAULT 'USD',
            error_code VARCHAR(100) NULL,
            created_at DATETIME NOT NULL,
            completed_at DATETIME NULL,
            INDEX idx_ai_attempt_artwork (artwork_id, created_at),
            INDEX idx_ai_attempt_studio (studio_id, created_at),
            CONSTRAINT fk_ai_attempt_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_ai_attempt_artwork FOREIGN KEY (artwork_id) REFERENCES artworks(id) ON DELETE CASCADE,
            CONSTRAINT fk_ai_attempt_user FOREIGN KEY (requested_by_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS contacts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(255) NOT NULL,
            email VARCHAR(254) NULL,
            phone VARCHAR(100) NULL,
            address_line1 VARCHAR(255) NULL,
            address_line2 VARCHAR(255) NULL,
            city VARCHAR(120) NULL,
            region VARCHAR(120) NULL,
            postal_code VARCHAR(40) NULL,
            country_code CHAR(2) NOT NULL DEFAULT 'US',
            contact_type VARCHAR(40) NOT NULL DEFAULT 'interested',
            source_text VARCHAR(255) NULL,
            preferred_contact VARCHAR(20) NOT NULL DEFAULT 'email',
            personal_updates TINYINT(1) NOT NULL DEFAULT 0,
            newsletter_consent TINYINT(1) NOT NULL DEFAULT 0,
            follow_up_on DATE NULL,
            notes MEDIUMTEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            INDEX idx_contacts_studio_name (studio_id, name),
            INDEX idx_contacts_followup (studio_id, follow_up_on),
            CONSTRAINT fk_contacts_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS artwork_interests (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NOT NULL,
            contact_id BIGINT UNSIGNED NOT NULL,
            interest_level VARCHAR(30) NOT NULL DEFAULT 'interested',
            notes TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_interest_contact_artwork (contact_id, artwork_id),
            INDEX idx_interests_artwork (studio_id, artwork_id),
            CONSTRAINT fk_interests_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_interests_artwork FOREIGN KEY (artwork_id) REFERENCES artworks(id) ON DELETE CASCADE,
            CONSTRAINT fk_interests_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS private_prices (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NOT NULL,
            contact_id BIGINT UNSIGNED NOT NULL,
            public_token CHAR(48) NOT NULL,
            pricing_mode VARCHAR(30) NOT NULL DEFAULT 'exact',
            price_minor BIGINT UNSIGNED NOT NULL,
            shipping_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            discount_percent DECIMAL(5,2) NULL,
            currency_code CHAR(3) NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'draft',
            expires_on DATE NULL,
            private_note TEXT NULL,
            viewed_at DATETIME NULL,
            accepted_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_private_price_token (public_token),
            INDEX idx_private_prices_studio (studio_id, status, created_at),
            INDEX idx_private_prices_artwork (artwork_id),
            CONSTRAINT fk_private_prices_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_private_prices_artwork FOREIGN KEY (artwork_id) REFERENCES artworks(id) ON DELETE CASCADE,
            CONSTRAINT fk_private_prices_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS sales (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NOT NULL,
            contact_id BIGINT UNSIGNED NULL,
            private_price_id BIGINT UNSIGNED NULL,
            sale_uuid CHAR(36) NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'unpaid',
            payment_provider VARCHAR(50) NULL,
            provider_reference VARCHAR(255) NULL,
            artwork_minor BIGINT UNSIGNED NOT NULL,
            shipping_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            fee_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            refunded_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            currency_code CHAR(3) NOT NULL,
            fulfillment_status VARCHAR(30) NOT NULL DEFAULT 'not_started',
            carrier VARCHAR(100) NULL,
            tracking_number VARCHAR(255) NULL,
            sold_on DATE NULL,
            paid_at DATETIME NULL,
            shipped_at DATETIME NULL,
            delivered_at DATETIME NULL,
            private_note TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_sales_uuid (sale_uuid),
            INDEX idx_sales_studio_date (studio_id, created_at),
            INDEX idx_sales_artwork (artwork_id),
            INDEX idx_sales_status (studio_id, status),
            CONSTRAINT fk_sales_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_sales_artwork FOREIGN KEY (artwork_id) REFERENCES artworks(id),
            CONSTRAINT fk_sales_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL,
            CONSTRAINT fk_sales_price FOREIGN KEY (private_price_id) REFERENCES private_prices(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS sale_documents (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NOT NULL,
            sale_id BIGINT UNSIGNED NULL,
            contact_id BIGINT UNSIGNED NULL,
            document_type VARCHAR(40) NOT NULL,
            document_number VARCHAR(80) NOT NULL,
            snapshot_json MEDIUMTEXT NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_sale_document (sale_id, document_type),
            INDEX idx_documents_artwork (artwork_id, document_type),
            CONSTRAINT fk_documents_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_documents_artwork FOREIGN KEY (artwork_id) REFERENCES artworks(id),
            CONSTRAINT fk_documents_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
            CONSTRAINT fk_documents_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS artwork_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NULL,
            event_type VARCHAR(60) NOT NULL,
            note TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_artwork_history (artwork_id, created_at),
            CONSTRAINT fk_history_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_history_artwork FOREIGN KEY (artwork_id) REFERENCES artworks(id) ON DELETE CASCADE,
            CONSTRAINT fk_history_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS artwork_revisions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NULL,
            revision_label VARCHAR(255) NOT NULL,
            snapshot_json LONGTEXT NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_artwork_revisions (artwork_id, created_at),
            CONSTRAINT fk_revisions_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_revisions_artwork FOREIGN KEY (artwork_id) REFERENCES artworks(id) ON DELETE CASCADE,
            CONSTRAINT fk_revisions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS lookbooks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(255) NOT NULL,
            introduction TEXT NULL,
            public_token CHAR(48) NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'draft',
            show_price TINYINT(1) NOT NULL DEFAULT 1,
            show_size TINYINT(1) NOT NULL DEFAULT 1,
            show_medium TINYINT(1) NOT NULL DEFAULT 1,
            contact_name VARCHAR(255) NULL,
            contact_email VARCHAR(254) NULL,
            contact_phone VARCHAR(100) NULL,
            closing_line VARCHAR(255) NULL,
            published_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_lookbook_token (public_token),
            INDEX idx_lookbooks_studio (studio_id, updated_at),
            CONSTRAINT fk_lookbooks_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS lookbook_items (
            lookbook_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NOT NULL,
            sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (lookbook_id, artwork_id),
            INDEX idx_lookbook_items_order (lookbook_id, sort_order),
            CONSTRAINT fk_lookbook_items_book FOREIGN KEY (lookbook_id) REFERENCES lookbooks(id) ON DELETE CASCADE,
            CONSTRAINT fk_lookbook_items_artwork FOREIGN KEY (artwork_id) REFERENCES artworks(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS gallery_inquiries (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NULL,
            contact_id BIGINT UNSIGNED NULL,
            name VARCHAR(255) NOT NULL,
            email VARCHAR(254) NOT NULL,
            message TEXT NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'new',
            created_at DATETIME NOT NULL,
            INDEX idx_gallery_inquiries_studio (studio_id, status, created_at),
            CONSTRAINT fk_gallery_inquiries_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_gallery_inquiries_artwork FOREIGN KEY (artwork_id) REFERENCES artworks(id) ON DELETE SET NULL,
            CONSTRAINT fk_gallery_inquiries_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS password_reset_tokens (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            INDEX idx_reset_expiry (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS audit_log (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NULL,
            user_id BIGINT UNSIGNED NULL,
            event_type VARCHAR(80) NOT NULL,
            event_data JSON NULL,
            ip_address VARCHAR(45) NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_audit_studio_date (studio_id, created_at),
            INDEX idx_audit_user_date (user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS email_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            to_address VARCHAR(255) NOT NULL,
            subject VARCHAR(255) NOT NULL,
            status VARCHAR(30) NOT NULL,
            detail VARCHAR(500) NULL,
            reference VARCHAR(100) NULL,
            created_at DATETIME NOT NULL,
            KEY idx_email_log_studio (studio_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS series_text VARCHAR(255) NULL AFTER title_locked_from_ai",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS subject_text VARCHAR(255) NULL AFTER category",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS style_tags TEXT NULL AFTER support_materials",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS shipping_cost_minor BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER currency_code",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS packed_height DECIMAL(10,2) NULL AFTER shipping_cost_minor",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS packed_width DECIMAL(10,2) NULL AFTER packed_height",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS packed_depth DECIMAL(10,2) NULL AFTER packed_width",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS internal_notes MEDIUMTEXT NULL AFTER warnings",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS public_site_visible TINYINT(1) NOT NULL DEFAULT 0 AFTER availability_status",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS special_price_minor BIGINT UNSIGNED NULL AFTER price_minor",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS purchase_mode VARCHAR(40) NOT NULL DEFAULT 'site' AFTER availability_status",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS catalogue_status VARCHAR(30) NOT NULL DEFAULT 'active' AFTER purchase_mode",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS high_resolution_available TINYINT(1) NOT NULL DEFAULT 0 AFTER public_site_visible",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS packing_type VARCHAR(30) NOT NULL DEFAULT 'box' AFTER shipping_cost_minor",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS base_diameter DECIMAL(10,2) NULL AFTER packed_depth",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS panel_count SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER base_diameter",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS ready_to_hang TINYINT(1) NOT NULL DEFAULT 0 AFTER panel_count",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS decorative_frame TINYINT(1) NOT NULL DEFAULT 0 AFTER ready_to_hang",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS frame_description VARCHAR(255) NULL AFTER decorative_frame",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS location_text VARCHAR(255) NULL AFTER frame_description",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS provenance_text TEXT NULL AFTER location_text",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS exhibition_history TEXT NULL AFTER provenance_text",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS condition_notes TEXT NULL AFTER exhibition_history",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS sort_order INT NOT NULL DEFAULT 0 AFTER catalogue_status",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS secondary_size_text VARCHAR(255) NULL AFTER depth",

        "ALTER TABLE lookbooks ADD COLUMN IF NOT EXISTS orientation VARCHAR(12) NOT NULL DEFAULT 'portrait' AFTER closing_line",
        "ALTER TABLE lookbooks ADD COLUMN IF NOT EXISTS cover_names TEXT NULL AFTER orientation",
        "ALTER TABLE lookbooks ADD COLUMN IF NOT EXISTS cover_footer_kind VARCHAR(12) NOT NULL DEFAULT 'text' AFTER cover_names",
        "ALTER TABLE lookbooks ADD COLUMN IF NOT EXISTS cover_footer_text VARCHAR(255) NULL AFTER cover_footer_kind",
        "ALTER TABLE lookbooks ADD COLUMN IF NOT EXISTS cover_logo_path VARCHAR(255) NULL AFTER cover_footer_text",
        "ALTER TABLE lookbooks ADD COLUMN IF NOT EXISTS cover_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER cover_logo_path",
        "ALTER TABLE lookbooks ADD COLUMN IF NOT EXISTS show_description TINYINT(1) NOT NULL DEFAULT 1 AFTER show_medium",
        "ALTER TABLE lookbooks ADD COLUMN IF NOT EXISTS body_style VARCHAR(10) NOT NULL DEFAULT 'serif' AFTER show_description",
    ];

    foreach ($statements as $statement) {
        execute_migration_statement($pdo, $statement);
    }

    record_migration($pdo, '0001_legacy_baseline');
    apply_platform_migrations($pdo);
}

function ensure_migration_ledger(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS schema_migrations (
            migration_id VARCHAR(120) NOT NULL PRIMARY KEY,
            app_version VARCHAR(40) NOT NULL,
            applied_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

function migration_is_applied(PDO $pdo, string $migrationId): bool
{
    $statement = $pdo->prepare(
        'SELECT 1 FROM schema_migrations WHERE migration_id = :migration_id LIMIT 1'
    );
    $statement->execute(['migration_id' => $migrationId]);
    return (bool) $statement->fetchColumn();
}

function record_migration(PDO $pdo, string $migrationId): void
{
    $statement = $pdo->prepare(
        'INSERT INTO schema_migrations (migration_id, app_version, applied_at)
         VALUES (:migration_id, :app_version, :applied_at)'
    );
    $statement->execute([
        'migration_id' => $migrationId,
        'app_version' => APP_VERSION,
        'applied_at' => gmdate('Y-m-d H:i:s'),
    ]);
}

function apply_versioned_migration(PDO $pdo, string $migrationId, array $statements): void
{
    if (migration_is_applied($pdo, $migrationId)) {
        return;
    }

    foreach ($statements as $statement) {
        execute_migration_statement($pdo, $statement);
    }
    record_migration($pdo, $migrationId);
}

function apply_shared_import_product_scope_migration(PDO $pdo): void
{
    $migrationId = '0022_shared_import_product_scope';
    if (migration_is_applied($pdo, $migrationId)) {
        return;
    }
    $constraints = [
        'migration_batches' => 'chk_migration_batch_product',
        'migration_url_queue' => 'chk_migration_url_product',
        'migration_media' => 'chk_migration_media_product',
        'migration_operation_journal' => 'chk_migration_journal_product',
    ];
    $exists = $pdo->prepare(
        "SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME=? AND CONSTRAINT_TYPE='CHECK'"
    );
    $mariaDb = stripos((string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'mariadb') !== false;
    foreach ($constraints as $table => $constraint) {
        $exists->execute([$table, $constraint]);
        if ($exists->fetchColumn()) {
            $pdo->exec(
                "ALTER TABLE `{$table}` DROP " . ($mariaDb ? 'CONSTRAINT' : 'CHECK') . " `{$constraint}`, "
                . "ADD CONSTRAINT `{$constraint}` CHECK (product_scope IN ('studio','gallery'))"
            );
        } else {
            $pdo->exec("ALTER TABLE `{$table}` ADD CONSTRAINT `{$constraint}` CHECK (product_scope IN ('studio','gallery'))");
        }
    }
    foreach ($constraints as $table => $constraint) {
        $exists->execute([$table, $constraint]);
        if (!$exists->fetchColumn()) {
            throw new RuntimeException('The shared import product constraint was not installed safely.');
        }
    }
    record_migration($pdo, $migrationId);
}

/**
 * Artists outside the United States: their own country, no US state, and the
 * tax or VAT rate they type themselves. Additive and safe to run again; US
 * rows keep exactly the same state rule they had before.
 */
function apply_studio_tax_profile_international_migration(PDO $pdo): void
{
    $migrationId = '0061_studio_tax_profile_international';
    if (migration_is_applied($pdo, $migrationId)) {
        return;
    }
    foreach ([
        "ALTER TABLE studio_tax_profiles ADD COLUMN IF NOT EXISTS declared_rate_millionths INT UNSIGNED NULL AFTER verified_source_version",
        "ALTER TABLE studio_tax_profiles ADD COLUMN IF NOT EXISTS declared_rate_set_at DATETIME NULL AFTER declared_rate_millionths",
        "ALTER TABLE studio_tax_profiles ADD COLUMN IF NOT EXISTS declared_rate_set_by_user_id BIGINT UNSIGNED NULL AFTER declared_rate_set_at",
    ] as $statement) {
        execute_migration_statement($pdo, $statement);
    }
    $states = "'AL','AK','AZ','AR','CA','CO','CT','DE','DC','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD','TN','TX','UT','VT','VA','WA','WV','WI','WY'";
    $stateRule = "((country_code = 'US' AND state_code IN ({$states})) OR (country_code <> 'US' AND state_code = ''))";
    $exists = $pdo->prepare(
        "SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME=? AND CONSTRAINT_TYPE='CHECK'"
    );
    $drop = stripos((string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'mariadb') !== false ? 'CONSTRAINT' : 'CHECK';
    $exists->execute(['studio_tax_profiles', 'chk_studio_tax_profile_country']);
    if ($exists->fetchColumn()) {
        $pdo->exec("ALTER TABLE `studio_tax_profiles` DROP {$drop} `chk_studio_tax_profile_country`");
    }
    $exists->execute(['studio_tax_profiles', 'chk_studio_tax_profile_state']);
    if ($exists->fetchColumn()) {
        $pdo->exec(
            "ALTER TABLE `studio_tax_profiles` DROP {$drop} `chk_studio_tax_profile_state`, "
            . "ADD CONSTRAINT `chk_studio_tax_profile_state` CHECK {$stateRule}"
        );
    } else {
        $pdo->exec("ALTER TABLE `studio_tax_profiles` ADD CONSTRAINT `chk_studio_tax_profile_state` CHECK {$stateRule}");
    }
    $exists->execute(['studio_tax_profiles', 'chk_studio_tax_profile_state']);
    $stateInstalled = (bool) $exists->fetchColumn();
    $exists->execute(['studio_tax_profiles', 'chk_studio_tax_profile_country']);
    if (!$stateInstalled || $exists->fetchColumn() || !schema_column_exists($pdo, 'studio_tax_profiles', 'declared_rate_millionths')) {
        throw new RuntimeException('The international tax-profile change was not installed safely.');
    }
    record_migration($pdo, $migrationId);
}

function schema_column_exists(PDO $pdo, string $table, string $column): bool
{
    $statement = $pdo->prepare(
        'SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = :table_name AND column_name = :column_name
         LIMIT 1'
    );
    $statement->execute(['table_name' => $table, 'column_name' => $column]);
    return (bool) $statement->fetchColumn();
}

/**
 * MariaDB accepts ADD COLUMN IF NOT EXISTS while MySQL 8.4 does not. Keep the
 * migration definitions readable and make the idempotency check portable.
 */
function execute_migration_statement(PDO $pdo, string $sql): void
{
    if (preg_match('/^ALTER TABLE ([a-z0-9_]+) ADD COLUMN IF NOT EXISTS ([a-z0-9_]+) (.+)$/is', trim($sql), $match)) {
        $table = strtolower($match[1]);
        $column = strtolower($match[2]);
        if (schema_column_exists($pdo, $table, $column)) {
            return;
        }
        $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $match[3]);
        return;
    }
    if (preg_match('/^ALTER TABLE ([a-z0-9_]+) ADD (?:UNIQUE KEY|INDEX) ([a-z0-9_]+)\b/is', trim($sql), $match)) {
        $table = strtolower($match[1]);
        $index = strtolower($match[2]);
        if (schema_index_exists($pdo, $table, $index)) {
            return;
        }
    }
    if (preg_match('/^ALTER TABLE ([a-z0-9_]+) ADD CONSTRAINT ([a-z0-9_]+)\b/is', trim($sql), $match)) {
        $table = strtolower($match[1]);
        $constraint = strtolower($match[2]);
        if (schema_constraint_exists($pdo, $table, $constraint)) {
            return;
        }
    }
    $pdo->exec($sql);
}

/**
 * Authoritative Studio payment records. Provider credentials are deliberately
 * separated from the copy-safe connection and evidence rows.
 *
 * @return list<string>
 */
function payment_department_schema_statements(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS payment_connections (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            provider VARCHAR(32) NOT NULL,
            environment VARCHAR(12) NOT NULL,
            lifecycle_state VARCHAR(32) NOT NULL DEFAULT 'selected',
            provider_account_reference VARCHAR(255) NULL,
            display_label VARCHAR(255) NULL,
            country_code CHAR(2) NULL,
            currencies_json JSON NULL,
            granted_scopes_json JSON NULL,
            capabilities_json JSON NULL,
            restriction_code VARCHAR(80) NULL,
            restriction_message VARCHAR(255) NULL,
            authorized_at DATETIME NULL,
            last_checked_at DATETIME NULL,
            evidence_expires_at DATETIME NULL,
            token_expires_at DATETIME NULL,
            connected_at DATETIME NULL,
            restricted_at DATETIME NULL,
            disconnected_at DATETIME NULL,
            evidence_hash CHAR(64) NULL,
            row_version INT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_payment_connection_provider (studio_id, provider, environment),
            UNIQUE KEY uq_payment_connection_tenant (studio_id, id),
            INDEX idx_payment_connection_state (studio_id, lifecycle_state, evidence_expires_at),
            CONSTRAINT fk_payment_connection_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS studio_payment_preferences (
            studio_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            selected_provider VARCHAR(32) NOT NULL DEFAULT 'no_checkout',
            active_connection_id BIGINT UNSIGNED NULL,
            checkout_enabled TINYINT(1) NOT NULL DEFAULT 0,
            currency_code CHAR(3) NOT NULL,
            row_version INT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            INDEX idx_payment_preference_active (studio_id, active_connection_id, checkout_enabled),
            CONSTRAINT fk_payment_preference_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_payment_preference_connection FOREIGN KEY (studio_id, active_connection_id) REFERENCES payment_connections(studio_id, id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS payment_connection_credentials (
            connection_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            encrypted_access_token LONGTEXT NULL,
            encrypted_refresh_token LONGTEXT NULL,
            access_token_nonce VARBINARY(64) NULL,
            refresh_token_nonce VARBINARY(64) NULL,
            key_version VARCHAR(40) NOT NULL,
            access_expires_at DATETIME NULL,
            refresh_expires_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            rotated_at DATETIME NULL,
            last_used_at DATETIME NULL,
            quarantined_at DATETIME NULL,
            UNIQUE KEY uq_payment_credential_tenant (studio_id, connection_id),
            CONSTRAINT fk_payment_credential_connection FOREIGN KEY (studio_id, connection_id) REFERENCES payment_connections(studio_id, id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS payment_authorization_attempts (
            attempt_id CHAR(32) NOT NULL PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            provider VARCHAR(32) NOT NULL,
            environment VARCHAR(12) NOT NULL,
            state_hash CHAR(64) NOT NULL,
            encrypted_verifier TEXT NULL,
            verifier_nonce VARBINARY(64) NULL,
            verifier_key_version VARCHAR(40) NULL,
            return_target VARCHAR(255) NOT NULL,
            expires_at DATETIME NOT NULL,
            consumed_at DATETIME NULL,
            result_code VARCHAR(80) NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_payment_authorization_state (state_hash),
            INDEX idx_payment_authorization_expiry (studio_id, provider, environment, expires_at, consumed_at),
            CONSTRAINT fk_payment_authorization_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_payment_authorization_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS payment_test_attempts (
            attempt_id CHAR(32) NOT NULL PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            connection_id BIGINT UNSIGNED NOT NULL,
            provider VARCHAR(32) NOT NULL,
            environment VARCHAR(12) NOT NULL,
            connection_evidence_hash CHAR(64) NOT NULL,
            amount_minor BIGINT UNSIGNED NOT NULL,
            currency_code CHAR(3) NOT NULL,
            provider_checkout_reference VARCHAR(191) NULL,
            provider_redirect_url VARCHAR(500) NULL,
            provider_payment_reference VARCHAR(191) NULL,
            provider_refund_reference VARCHAR(191) NULL,
            payment_state VARCHAR(32) NOT NULL DEFAULT 'pending',
            refund_state VARCHAR(32) NOT NULL DEFAULT 'not_started',
            payment_confirmed_at DATETIME NULL,
            refund_confirmed_at DATETIME NULL,
            payment_idempotency_key VARCHAR(128) NOT NULL,
            capture_idempotency_key VARCHAR(128) NOT NULL,
            refund_idempotency_key VARCHAR(128) NOT NULL,
            failure_code VARCHAR(80) NULL,
            in_flight_lock TINYINT UNSIGNED NULL DEFAULT 1,
            completed_at DATETIME NULL,
            expires_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_payment_test_payment_key (payment_idempotency_key),
            UNIQUE KEY uq_payment_test_refund_key (refund_idempotency_key),
            UNIQUE KEY uq_payment_test_in_flight (studio_id, connection_id, environment, in_flight_lock),
            INDEX idx_payment_test_connection (studio_id, connection_id, environment, created_at),
            CONSTRAINT fk_payment_test_connection FOREIGN KEY (studio_id, connection_id) REFERENCES payment_connections(studio_id, id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS payment_webhook_events (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            provider VARCHAR(32) NOT NULL,
            environment VARCHAR(12) NOT NULL,
            external_event_id VARCHAR(191) NOT NULL,
            event_type VARCHAR(120) NOT NULL,
            signature_verified TINYINT(1) NOT NULL DEFAULT 0,
            raw_body_sha256 CHAR(64) NOT NULL,
            resource_reference VARCHAR(191) NULL,
            processing_state VARCHAR(32) NOT NULL DEFAULT 'received',
            failure_code VARCHAR(80) NULL,
            attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
            received_at DATETIME NOT NULL,
            processed_at DATETIME NULL,
            next_retry_at DATETIME NULL,
            UNIQUE KEY uq_payment_webhook_delivery (provider, environment, external_event_id),
            INDEX idx_payment_webhook_retry (processing_state, next_retry_at, received_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS payment_connection_events (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            connection_id BIGINT UNSIGNED NULL,
            actor_type VARCHAR(32) NOT NULL,
            actor_id BIGINT UNSIGNED NULL,
            from_state VARCHAR(32) NULL,
            to_state VARCHAR(32) NOT NULL,
            reason_code VARCHAR(80) NULL,
            evidence_at DATETIME NULL,
            evidence_hash CHAR(64) NULL,
            correlation_id CHAR(32) NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_payment_connection_event (studio_id, connection_id, created_at),
            INDEX idx_payment_connection_correlation (correlation_id),
            CONSTRAINT fk_payment_event_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_payment_event_connection FOREIGN KEY (studio_id, connection_id) REFERENCES payment_connections(studio_id, id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS payment_checkouts (
            checkout_id CHAR(32) NOT NULL PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NOT NULL,
            connection_id BIGINT UNSIGNED NOT NULL,
            sale_id BIGINT UNSIGNED NULL,
            provider VARCHAR(32) NOT NULL,
            environment VARCHAR(12) NOT NULL,
            checkout_state VARCHAR(32) NOT NULL DEFAULT 'created',
            payment_state VARCHAR(32) NOT NULL DEFAULT 'pending',
            refund_state VARCHAR(32) NOT NULL DEFAULT 'not_started',
            dispute_state VARCHAR(32) NOT NULL DEFAULT 'none',
            connection_evidence_hash CHAR(64) NOT NULL,
            inventory_id VARCHAR(40) NOT NULL,
            item_title VARCHAR(255) NOT NULL,
            artwork_minor BIGINT UNSIGNED NOT NULL,
            shipping_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            shipping_price_mode VARCHAR(20) NOT NULL,
            shipping_terms_note TEXT NULL,
            tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            buyer_country_code CHAR(2) NOT NULL,
            buyer_state_code CHAR(2) NULL,
            buyer_address_line1 VARCHAR(255) NOT NULL,
            buyer_city VARCHAR(120) NOT NULL,
            buyer_postal_code VARCHAR(16) NOT NULL,
            buyer_postal_fingerprint CHAR(64) NOT NULL,
            artwork_tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            shipping_tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            tax_rate_millionths INT UNSIGNED NOT NULL DEFAULT 0,
            tax_reason_code VARCHAR(80) NOT NULL,
            tax_rule_version VARCHAR(80) NOT NULL,
            tax_source_version_ids_json JSON NOT NULL,
            tax_snapshot_json JSON NOT NULL,
            tax_snapshot_sha256 CHAR(64) NOT NULL,
            amount_minor BIGINT UNSIGNED NOT NULL,
            currency_code CHAR(3) NOT NULL,
            idempotency_key VARCHAR(128) NOT NULL,
            provider_checkout_reference VARCHAR(191) NULL,
            provider_payment_reference VARCHAR(191) NULL,
            provider_refund_reference VARCHAR(191) NULL,
            failure_code VARCHAR(80) NULL,
            expires_at DATETIME NOT NULL,
            paid_at DATETIME NULL,
            refunded_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_payment_checkout_idempotency (idempotency_key),
            UNIQUE KEY uq_payment_checkout_provider (provider, environment, provider_checkout_reference),
            UNIQUE KEY uq_payment_checkout_payment (provider, environment, provider_payment_reference),
            INDEX idx_payment_checkout_artwork (studio_id, artwork_id, checkout_state),
            INDEX idx_payment_checkout_connection (studio_id, connection_id, created_at),
            CONSTRAINT fk_payment_checkout_artwork FOREIGN KEY (studio_id, artwork_id) REFERENCES artworks(studio_id, id) ON DELETE RESTRICT,
            CONSTRAINT fk_payment_checkout_connection FOREIGN KEY (studio_id, connection_id) REFERENCES payment_connections(studio_id, id) ON DELETE RESTRICT,
            CONSTRAINT fk_payment_checkout_sale FOREIGN KEY (studio_id, sale_id) REFERENCES sales(studio_id, id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
}

/**
 * Private, tenant-scoped seller location and explicit tax registrations.
 *
 * @return list<string>
 */
function studio_tax_profile_schema_statements(): array
{
    $states = "'AL','AK','AZ','AR','CA','CO','CT','DE','DC','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD','TN','TX','UT','VT','VA','WA','WV','WI','WY'";

    return [
        "CREATE TABLE IF NOT EXISTS studio_tax_profiles (
            studio_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            legal_name VARCHAR(255) NOT NULL,
            address_line1 VARCHAR(255) NOT NULL,
            address_line2 VARCHAR(255) NULL,
            city VARCHAR(120) NOT NULL,
            state_code CHAR(2) NOT NULL,
            postal_code VARCHAR(10) NOT NULL,
            country_code CHAR(2) NOT NULL DEFAULT 'US',
            address_fingerprint CHAR(64) NOT NULL,
            verification_state VARCHAR(20) NOT NULL DEFAULT 'unverified',
            verified_at DATETIME NULL,
            verified_source VARCHAR(120) NULL,
            verified_source_version VARCHAR(120) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            INDEX idx_studio_tax_profile_state (state_code),
            INDEX idx_studio_tax_profile_verification (verification_state, updated_at),
            CONSTRAINT chk_studio_tax_profile_country CHECK (country_code = 'US'),
            CONSTRAINT chk_studio_tax_profile_state CHECK (state_code IN ({$states})),
            CONSTRAINT chk_studio_tax_profile_verification CHECK (verification_state IN ('unverified','verified','stale','failed')),
            CONSTRAINT fk_studio_tax_profile_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS studio_tax_registrations (
            studio_id BIGINT UNSIGNED NOT NULL,
            state_code CHAR(2) NOT NULL,
            registration_state VARCHAR(20) NOT NULL DEFAULT 'confirmed',
            registration_reference_last4 CHAR(4) NULL,
            confirmed_by_user_id BIGINT UNSIGNED NOT NULL,
            confirmed_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (studio_id, state_code),
            INDEX idx_studio_tax_registration_state (state_code, registration_state, updated_at),
            CONSTRAINT chk_studio_tax_registration_code CHECK (state_code IN ({$states})),
            CONSTRAINT chk_studio_tax_registration_state CHECK (registration_state IN ('confirmed','removed')),
            CONSTRAINT fk_studio_tax_registration_profile FOREIGN KEY (studio_id) REFERENCES studio_tax_profiles(studio_id) ON DELETE CASCADE,
            CONSTRAINT fk_studio_tax_registration_member FOREIGN KEY (studio_id, confirmed_by_user_id) REFERENCES studio_memberships(studio_id, user_id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
}

/** @return list<string> */
function government_tax_data_schema_statements(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS tax_source_registry (
            source_key VARCHAR(120) NOT NULL PRIMARY KEY,
            jurisdiction_code CHAR(2) NOT NULL,
            source_owner VARCHAR(255) NOT NULL,
            official_landing_url VARCHAR(1000) NOT NULL,
            official_data_url VARCHAR(1000) NULL,
            source_format VARCHAR(40) NOT NULL,
            importer_id VARCHAR(120) NOT NULL,
            boundary_method VARCHAR(80) NOT NULL,
            cadence_hours INT UNSIGNED NOT NULL,
            freshness_limit_hours INT UNSIGNED NOT NULL,
            support_state VARCHAR(20) NOT NULL DEFAULT 'configured',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            INDEX idx_tax_source_jurisdiction (jurisdiction_code, support_state),
            CONSTRAINT chk_tax_source_support CHECK (support_state IN ('unsupported','configured','supported'))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS tax_source_versions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            source_key VARCHAR(120) NOT NULL,
            artifact_sha256 CHAR(64) NOT NULL,
            official_url VARCHAR(1000) NOT NULL,
            fetched_at DATETIME NOT NULL,
            effective_from DATETIME NOT NULL,
            effective_to DATETIME NULL,
            expires_at DATETIME NOT NULL,
            parser_version VARCHAR(80) NOT NULL,
            row_count BIGINT UNSIGNED NOT NULL,
            validation_state VARCHAR(20) NOT NULL DEFAULT 'staged',
            validation_evidence_sha256 CHAR(64) NULL,
            promoted_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            promoted_slot TINYINT GENERATED ALWAYS AS (CASE WHEN validation_state = 'promoted' THEN 1 ELSE NULL END) STORED,
            UNIQUE KEY uq_tax_source_artifact (source_key, artifact_sha256, parser_version),
            UNIQUE KEY uq_tax_source_promoted (source_key, promoted_slot),
            INDEX idx_tax_source_version_effective (source_key, effective_from, effective_to),
            INDEX idx_tax_source_version_expiry (validation_state, expires_at),
            CONSTRAINT chk_tax_source_validation CHECK (validation_state IN ('staged','valid','invalid','promoted','retired')),
            CONSTRAINT fk_tax_source_version_registry FOREIGN KEY (source_key) REFERENCES tax_source_registry(source_key) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS tax_jurisdictions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            version_id BIGINT UNSIGNED NOT NULL,
            state_code CHAR(2) NOT NULL,
            jurisdiction_level VARCHAR(20) NOT NULL,
            source_jurisdiction_id VARCHAR(191) NOT NULL,
            parent_source_jurisdiction_id VARCHAR(191) NULL,
            jurisdiction_name VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_tax_jurisdiction_source (version_id, jurisdiction_level, source_jurisdiction_id),
            INDEX idx_tax_jurisdiction_state (state_code, jurisdiction_level, source_jurisdiction_id),
            CONSTRAINT chk_tax_jurisdiction_level CHECK (jurisdiction_level IN ('state','county','city','special')),
            CONSTRAINT fk_tax_jurisdiction_version FOREIGN KEY (version_id) REFERENCES tax_source_versions(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS tax_postal_boundaries (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            version_id BIGINT UNSIGNED NOT NULL,
            jurisdiction_id BIGINT UNSIGNED NOT NULL,
            state_code CHAR(2) NOT NULL,
            postal_code CHAR(5) NOT NULL,
            postal_code_high CHAR(5) NOT NULL,
            plus4_low CHAR(4) NULL,
            plus4_high CHAR(4) NULL,
            effective_from DATETIME NOT NULL,
            effective_to DATETIME NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_tax_boundary_postal (state_code, postal_code, postal_code_high, plus4_low, plus4_high),
            INDEX idx_tax_boundary_version (version_id, effective_from, effective_to),
            CONSTRAINT fk_tax_boundary_version FOREIGN KEY (version_id) REFERENCES tax_source_versions(id) ON DELETE RESTRICT,
            CONSTRAINT fk_tax_boundary_jurisdiction FOREIGN KEY (jurisdiction_id) REFERENCES tax_jurisdictions(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        government_tax_address_boundary_schema_statement(),
        "CREATE TABLE IF NOT EXISTS tax_rates (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            version_id BIGINT UNSIGNED NOT NULL,
            jurisdiction_id BIGINT UNSIGNED NOT NULL,
            state_code CHAR(2) NOT NULL,
            rate_millionths INT UNSIGNED NOT NULL,
            effective_from DATETIME NOT NULL,
            effective_to DATETIME NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_tax_rate_effective (version_id, jurisdiction_id, effective_from),
            INDEX idx_tax_rate_effective (state_code, effective_from, effective_to),
            CONSTRAINT chk_tax_rate_bounds CHECK (rate_millionths <= 1000000),
            CONSTRAINT fk_tax_rate_version FOREIGN KEY (version_id) REFERENCES tax_source_versions(id) ON DELETE RESTRICT,
            CONSTRAINT fk_tax_rate_jurisdiction FOREIGN KEY (jurisdiction_id) REFERENCES tax_jurisdictions(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS tax_product_rules (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            version_id BIGINT UNSIGNED NOT NULL,
            jurisdiction_id BIGINT UNSIGNED NULL,
            state_code CHAR(2) NOT NULL,
            product_category VARCHAR(80) NOT NULL,
            taxability_state VARCHAR(20) NOT NULL,
            reason_code VARCHAR(120) NOT NULL,
            effective_from DATETIME NOT NULL,
            effective_to DATETIME NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_tax_product_rule (state_code, product_category, effective_from, effective_to),
            CONSTRAINT chk_tax_product_rule CHECK (taxability_state IN ('taxable','exempt','unsupported')),
            CONSTRAINT fk_tax_product_version FOREIGN KEY (version_id) REFERENCES tax_source_versions(id) ON DELETE RESTRICT,
            CONSTRAINT fk_tax_product_jurisdiction FOREIGN KEY (jurisdiction_id) REFERENCES tax_jurisdictions(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS tax_shipping_rules (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            version_id BIGINT UNSIGNED NOT NULL,
            jurisdiction_id BIGINT UNSIGNED NULL,
            state_code CHAR(2) NOT NULL,
            shipping_taxability VARCHAR(20) NOT NULL,
            reason_code VARCHAR(120) NOT NULL,
            effective_from DATETIME NOT NULL,
            effective_to DATETIME NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_tax_shipping_rule (state_code, effective_from, effective_to),
            CONSTRAINT chk_tax_shipping_rule CHECK (shipping_taxability IN ('taxable','exempt','conditional','unsupported')),
            CONSTRAINT fk_tax_shipping_version FOREIGN KEY (version_id) REFERENCES tax_source_versions(id) ON DELETE RESTRICT,
            CONSTRAINT fk_tax_shipping_jurisdiction FOREIGN KEY (jurisdiction_id) REFERENCES tax_jurisdictions(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS tax_update_runs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            source_key VARCHAR(120) NOT NULL,
            version_id BIGINT UNSIGNED NULL,
            run_state VARCHAR(20) NOT NULL DEFAULT 'started',
            error_code VARCHAR(120) NULL,
            fetched_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            staged_row_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
            started_at DATETIME NOT NULL,
            finished_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_tax_update_source (source_key, started_at),
            INDEX idx_tax_update_state (run_state, started_at),
            CONSTRAINT chk_tax_update_state CHECK (run_state IN ('started','downloaded','validated','promoted','failed','skipped')),
            CONSTRAINT fk_tax_update_registry FOREIGN KEY (source_key) REFERENCES tax_source_registry(source_key) ON DELETE RESTRICT,
            CONSTRAINT fk_tax_update_version FOREIGN KEY (version_id) REFERENCES tax_source_versions(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
}

function government_tax_address_boundary_schema_statement():string
{
    return "CREATE TABLE IF NOT EXISTS tax_address_boundaries (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            version_id BIGINT UNSIGNED NOT NULL,
            jurisdiction_id BIGINT UNSIGNED NOT NULL,
            state_code CHAR(2) NOT NULL,
            address_low VARCHAR(10) NOT NULL,
            address_high VARCHAR(10) NOT NULL,
            parity CHAR(1) NOT NULL,
            street_predirectional VARCHAR(2) NULL,
            street_name VARCHAR(20) NOT NULL,
            street_suffix VARCHAR(4) NULL,
            street_postdirectional VARCHAR(2) NULL,
            secondary_abbreviation VARCHAR(4) NULL,
            secondary_low VARCHAR(8) NULL,
            secondary_high VARCHAR(8) NULL,
            secondary_parity CHAR(1) NULL,
            city_name VARCHAR(28) NOT NULL,
            postal_code CHAR(5) NOT NULL,
            plus4 CHAR(4) NULL,
            effective_from DATETIME NOT NULL,
            effective_to DATETIME NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_tax_address_lookup (state_code, postal_code, street_name, city_name, address_low, address_high),
            INDEX idx_tax_address_version (version_id, effective_from, effective_to),
            CONSTRAINT chk_tax_address_parity CHECK (parity IN ('O','E','B')),
            CONSTRAINT fk_tax_address_version FOREIGN KEY (version_id) REFERENCES tax_source_versions(id) ON DELETE RESTRICT,
            CONSTRAINT fk_tax_address_jurisdiction FOREIGN KEY (jurisdiction_id) REFERENCES tax_jurisdictions(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
}

/**
 * Additive platform migrations only. MySQL commits DDL implicitly, so a
 * migration is recorded after every statement has succeeded and can safely be
 * retried because each operation is idempotent.
 */
function apply_platform_migrations(PDO $pdo): void
{
    apply_versioned_migration($pdo, '20260909_signup_samples', [
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS is_sample TINYINT(1) NOT NULL DEFAULT 0",
        "UPDATE artworks SET is_sample=1 WHERE ai_status='signup_sample'",
    ]);
    apply_versioned_migration($pdo, '0002_tenant_context', [
        "ALTER TABLE studios ADD COLUMN IF NOT EXISTS account_kind VARCHAR(20) NOT NULL DEFAULT 'artist' AFTER slug",
        "ALTER TABLE studio_memberships ADD COLUMN IF NOT EXISTS status VARCHAR(20) NOT NULL DEFAULT 'active' AFTER role",
        "ALTER TABLE studio_memberships ADD COLUMN IF NOT EXISTS version INT UNSIGNED NOT NULL DEFAULT 1 AFTER status",
        "ALTER TABLE studio_memberships ADD COLUMN IF NOT EXISTS updated_at DATETIME NULL AFTER created_at",
    ]);

    apply_versioned_migration($pdo, '0003_activity_integrity', [
        "ALTER TABLE audit_log ADD COLUMN IF NOT EXISTS entity_type VARCHAR(80) NULL AFTER event_data",
        "ALTER TABLE audit_log ADD COLUMN IF NOT EXISTS entity_id BIGINT UNSIGNED NULL AFTER entity_type",
        "ALTER TABLE audit_log ADD COLUMN IF NOT EXISTS request_id CHAR(24) NULL AFTER entity_id",
        "CREATE TABLE IF NOT EXISTS idempotency_keys (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            command_type VARCHAR(80) NOT NULL,
            idempotency_key VARCHAR(120) NOT NULL,
            request_fingerprint CHAR(64) NOT NULL,
            result_reference VARCHAR(160) NULL,
            created_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            UNIQUE KEY uq_idempotency_command (studio_id, command_type, idempotency_key),
            INDEX idx_idempotency_expiry (expires_at),
            CONSTRAINT fk_idempotency_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_idempotency_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);

    apply_versioned_migration($pdo, '0004_gallery_office_core', [
        "CREATE TABLE IF NOT EXISTS represented_artists (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            created_by_user_id BIGINT UNSIGNED NOT NULL,
            display_name VARCHAR(180) NOT NULL,
            legal_name VARCHAR(180) NULL,
            email VARCHAR(254) NULL,
            phone VARCHAR(100) NULL,
            website_url VARCHAR(500) NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            notes MEDIUMTEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_represented_artist_tenant (studio_id, id),
            INDEX idx_represented_artists_studio (studio_id, status, display_name),
            CONSTRAINT fk_represented_artist_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_represented_artist_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS locations (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(180) NOT NULL,
            location_type VARCHAR(40) NOT NULL DEFAULT 'gallery',
            address_text TEXT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_location_tenant (studio_id, id),
            INDEX idx_locations_studio (studio_id, status, name),
            CONSTRAINT fk_location_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS represented_artist_id BIGINT UNSIGNED NULL AFTER created_by_user_id",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS current_location_id BIGINT UNSIGNED NULL AFTER represented_artist_id",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS row_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER current_location_id",
        "CREATE TABLE IF NOT EXISTS artwork_movements (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NOT NULL,
            from_location_id BIGINT UNSIGNED NULL,
            to_location_id BIGINT UNSIGNED NULL,
            movement_type VARCHAR(40) NOT NULL DEFAULT 'transfer',
            note TEXT NULL,
            moved_by_user_id BIGINT UNSIGNED NOT NULL,
            moved_at DATETIME NOT NULL,
            INDEX idx_artwork_movements_artwork (studio_id, artwork_id, moved_at),
            CONSTRAINT fk_movement_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_movement_artwork FOREIGN KEY (artwork_id) REFERENCES artworks(id) ON DELETE CASCADE,
            CONSTRAINT fk_movement_from_location FOREIGN KEY (from_location_id) REFERENCES locations(id) ON DELETE SET NULL,
            CONSTRAINT fk_movement_to_location FOREIGN KEY (to_location_id) REFERENCES locations(id) ON DELETE SET NULL,
            CONSTRAINT fk_movement_user FOREIGN KEY (moved_by_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);

    // Finance tables use composite tenant foreign keys. Establish the Gallery
    // parent keys before those tables are created on a fresh installation.
    apply_gallery_tenant_constraints($pdo);
    apply_movement_tenant_constraints($pdo);

    apply_versioned_migration($pdo, '0007_gallery_finance_parent_keys', [
        "ALTER TABLE contacts ADD UNIQUE KEY uq_contact_tenant_id (studio_id, id)",
        "ALTER TABLE sales ADD UNIQUE KEY uq_sale_tenant_id (studio_id, id)",
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS represented_artist_id BIGINT UNSIGNED NULL AFTER artwork_id",
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS sale_number VARCHAR(40) NULL AFTER sale_uuid",
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS financial_status VARCHAR(30) NULL AFTER status",
        "ALTER TABLE sales ADD INDEX idx_sales_gallery_artist (studio_id, represented_artist_id, sold_on)",
    ]);

    apply_versioned_migration($pdo, '0008_gallery_sales_and_rentals', [
        "CREATE TABLE IF NOT EXISTS sale_payments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            sale_id BIGINT UNSIGNED NOT NULL,
            amount_minor BIGINT UNSIGNED NOT NULL,
            currency_code CHAR(3) NOT NULL,
            source VARCHAR(20) NOT NULL DEFAULT 'manual',
            provider VARCHAR(40) NULL,
            provider_reference VARCHAR(255) NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'received',
            paid_on DATE NOT NULL,
            cleared_at DATETIME NULL,
            entered_by_user_id BIGINT UNSIGNED NOT NULL,
            reversal_of_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_sale_payment_tenant_id (studio_id, id),
            INDEX idx_sale_payments_sale (studio_id, sale_id, paid_on),
            CONSTRAINT fk_sale_payment_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_sale_payment_sale FOREIGN KEY (studio_id, sale_id) REFERENCES sales(studio_id, id) ON DELETE CASCADE,
            CONSTRAINT fk_sale_payment_user FOREIGN KEY (entered_by_user_id) REFERENCES users(id),
            CONSTRAINT fk_sale_payment_reversal FOREIGN KEY (reversal_of_id) REFERENCES sale_payments(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS sale_financial_snapshots (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            sale_id BIGINT UNSIGNED NOT NULL,
            version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            status VARCHAR(30) NOT NULL DEFAULT 'finalized',
            currency_code CHAR(3) NOT NULL,
            artwork_price_minor BIGINT UNSIGNED NOT NULL,
            discount_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            shipping_charged_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            shipping_cost_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            insurance_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            provider_fee_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            other_deductions_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            amount_due_minor BIGINT UNSIGNED NOT NULL,
            artist_share_minor BIGINT UNSIGNED NOT NULL,
            gallery_share_minor BIGINT UNSIGNED NOT NULL,
            commission_percent DECIMAL(5,2) NOT NULL,
            terms_source VARCHAR(255) NOT NULL,
            settlement_trigger VARCHAR(40) NOT NULL DEFAULT 'payment_recorded',
            settlement_due_on DATE NULL,
            settlement_delay_days SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            snapshot_json JSON NOT NULL,
            supersedes_id BIGINT UNSIGNED NULL,
            finalized_by_user_id BIGINT UNSIGNED NOT NULL,
            finalized_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_sale_snapshot_version (studio_id, sale_id, version),
            UNIQUE KEY uq_sale_snapshot_tenant_id (studio_id, id),
            CONSTRAINT fk_sale_snapshot_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_sale_snapshot_sale FOREIGN KEY (studio_id, sale_id) REFERENCES sales(studio_id, id) ON DELETE CASCADE,
            CONSTRAINT fk_sale_snapshot_user FOREIGN KEY (finalized_by_user_id) REFERENCES users(id),
            CONSTRAINT fk_sale_snapshot_supersedes FOREIGN KEY (supersedes_id) REFERENCES sale_financial_snapshots(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS sale_financial_lines (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            snapshot_id BIGINT UNSIGNED NOT NULL,
            line_type VARCHAR(50) NOT NULL,
            label VARCHAR(160) NOT NULL,
            amount_minor BIGINT NOT NULL,
            recipient VARCHAR(30) NOT NULL DEFAULT 'transaction',
            provenance VARCHAR(255) NULL,
            sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            INDEX idx_sale_financial_lines (studio_id, snapshot_id, sort_order),
            CONSTRAINT fk_sale_line_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_sale_line_snapshot FOREIGN KEY (studio_id, snapshot_id) REFERENCES sale_financial_snapshots(studio_id, id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS sale_adjustments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            sale_id BIGINT UNSIGNED NOT NULL,
            adjustment_type VARCHAR(40) NOT NULL,
            amount_minor BIGINT NOT NULL,
            currency_code CHAR(3) NOT NULL,
            reason TEXT NOT NULL,
            created_by_user_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_sale_adjustments (studio_id, sale_id, created_at),
            CONSTRAINT fk_sale_adjustment_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_sale_adjustment_sale FOREIGN KEY (studio_id, sale_id) REFERENCES sales(studio_id, id) ON DELETE CASCADE,
            CONSTRAINT fk_sale_adjustment_user FOREIGN KEY (created_by_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS gallery_rentals (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            rental_uuid CHAR(36) NOT NULL,
            rental_number VARCHAR(40) NULL,
            client_contact_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'draft',
            start_on DATE NOT NULL,
            end_on DATE NOT NULL,
            term_months SMALLINT UNSIGNED NOT NULL,
            pricing_mode VARCHAR(30) NOT NULL DEFAULT 'per_work',
            monthly_total_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            currency_code CHAR(3) NOT NULL,
            collection_mode VARCHAR(30) NOT NULL DEFAULT 'manual',
            payment_provider VARCHAR(40) NULL,
            provider_schedule_reference VARCHAR(255) NULL,
            deposit_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            delivery_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            installation_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            insurance_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            rental_location_id BIGINT UNSIGNED NULL,
            notes MEDIUMTEXT NULL,
            activated_at DATETIME NULL,
            returned_at DATETIME NULL,
            created_by_user_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_gallery_rental_uuid (rental_uuid),
            UNIQUE KEY uq_gallery_rental_tenant_id (studio_id, id),
            INDEX idx_gallery_rentals_state (studio_id, status, end_on),
            CONSTRAINT fk_gallery_rental_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_gallery_rental_contact FOREIGN KEY (studio_id, client_contact_id) REFERENCES contacts(studio_id, id) ON DELETE RESTRICT,
            CONSTRAINT fk_gallery_rental_location FOREIGN KEY (studio_id, rental_location_id) REFERENCES locations(studio_id, id) ON DELETE RESTRICT,
            CONSTRAINT fk_gallery_rental_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS gallery_rental_items (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            rental_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NOT NULL,
            represented_artist_id BIGINT UNSIGNED NOT NULL,
            allocated_monthly_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            commission_percent DECIMAL(5,2) NULL,
            artist_share_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            gallery_share_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            terms_source VARCHAR(255) NULL,
            outgoing_condition TEXT NULL,
            return_condition TEXT NULL,
            returned_on DATE NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_rental_artwork (studio_id, rental_id, artwork_id),
            UNIQUE KEY uq_rental_item_tenant_id (studio_id, id),
            INDEX idx_rental_items_artist (studio_id, represented_artist_id, rental_id),
            CONSTRAINT fk_rental_item_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_rental_item_rental FOREIGN KEY (studio_id, rental_id) REFERENCES gallery_rentals(studio_id, id) ON DELETE CASCADE,
            CONSTRAINT fk_rental_item_artwork FOREIGN KEY (studio_id, artwork_id) REFERENCES artworks(studio_id, id) ON DELETE RESTRICT,
            CONSTRAINT fk_rental_item_artist FOREIGN KEY (studio_id, represented_artist_id) REFERENCES represented_artists(studio_id, id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS gallery_rental_periods (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            rental_id BIGINT UNSIGNED NOT NULL,
            period_number SMALLINT UNSIGNED NOT NULL,
            period_start DATE NOT NULL,
            period_end DATE NOT NULL,
            due_on DATE NOT NULL,
            fee_minor BIGINT UNSIGNED NOT NULL,
            one_time_charges_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            amount_paid_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT 'scheduled',
            provider_invoice_reference VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_rental_period (studio_id, rental_id, period_number),
            UNIQUE KEY uq_rental_period_tenant_id (studio_id, id),
            INDEX idx_rental_period_due (studio_id, status, due_on),
            CONSTRAINT fk_rental_period_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_rental_period_rental FOREIGN KEY (studio_id, rental_id) REFERENCES gallery_rentals(studio_id, id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS gallery_rental_payments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            rental_id BIGINT UNSIGNED NOT NULL,
            period_id BIGINT UNSIGNED NOT NULL,
            amount_minor BIGINT UNSIGNED NOT NULL,
            currency_code CHAR(3) NOT NULL,
            source VARCHAR(20) NOT NULL DEFAULT 'manual',
            provider VARCHAR(40) NULL,
            provider_reference VARCHAR(255) NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'received',
            paid_on DATE NOT NULL,
            entered_by_user_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_rental_payment_tenant_id (studio_id, id),
            INDEX idx_rental_payments_period (studio_id, period_id, paid_on),
            CONSTRAINT fk_rental_payment_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_rental_payment_rental FOREIGN KEY (studio_id, rental_id) REFERENCES gallery_rentals(studio_id, id) ON DELETE CASCADE,
            CONSTRAINT fk_rental_payment_period FOREIGN KEY (studio_id, period_id) REFERENCES gallery_rental_periods(studio_id, id) ON DELETE CASCADE,
            CONSTRAINT fk_rental_payment_user FOREIGN KEY (entered_by_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS gallery_artist_obligations (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            represented_artist_id BIGINT UNSIGNED NOT NULL,
            source_type VARCHAR(30) NOT NULL,
            source_id BIGINT UNSIGNED NOT NULL,
            amount_minor BIGINT NOT NULL,
            currency_code CHAR(3) NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'open',
            earned_on DATE NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_artist_obligation_source (studio_id, source_type, source_id, represented_artist_id),
            INDEX idx_artist_obligations_open (studio_id, represented_artist_id, status, earned_on),
            CONSTRAINT fk_artist_obligation_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_artist_obligation_artist FOREIGN KEY (studio_id, represented_artist_id) REFERENCES represented_artists(studio_id, id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);

    apply_versioned_migration($pdo, '0009_gallery_settlements', [
        "ALTER TABLE gallery_artist_obligations ADD UNIQUE KEY uq_artist_obligation_tenant_id (studio_id, id)",
        "CREATE TABLE IF NOT EXISTS artist_settlements (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            represented_artist_id BIGINT UNSIGNED NOT NULL,
            settlement_number VARCHAR(40) NULL,
            period_start DATE NOT NULL,
            period_end DATE NOT NULL,
            currency_code CHAR(3) NOT NULL,
            opening_balance_minor BIGINT NOT NULL DEFAULT 0,
            amount_due_minor BIGINT NOT NULL DEFAULT 0,
            amount_paid_minor BIGINT NOT NULL DEFAULT 0,
            closing_balance_minor BIGINT NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT 'draft',
            snapshot_json JSON NOT NULL,
            approved_by_user_id BIGINT UNSIGNED NULL,
            approved_at DATETIME NULL,
            issued_by_user_id BIGINT UNSIGNED NULL,
            issued_at DATETIME NULL,
            supersedes_id BIGINT UNSIGNED NULL,
            reversed_at DATETIME NULL,
            reversal_reason TEXT NULL,
            created_by_user_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_artist_settlement_tenant_id (studio_id, id),
            UNIQUE KEY uq_artist_settlement_number (studio_id, settlement_number),
            INDEX idx_artist_settlement_artist (studio_id, represented_artist_id, status, period_end),
            CONSTRAINT fk_artist_settlement_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_artist_settlement_artist FOREIGN KEY (studio_id, represented_artist_id) REFERENCES represented_artists(studio_id, id) ON DELETE RESTRICT,
            CONSTRAINT fk_artist_settlement_approver FOREIGN KEY (approved_by_user_id) REFERENCES users(id),
            CONSTRAINT fk_artist_settlement_issuer FOREIGN KEY (issued_by_user_id) REFERENCES users(id),
            CONSTRAINT fk_artist_settlement_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id),
            CONSTRAINT fk_artist_settlement_supersedes FOREIGN KEY (studio_id, supersedes_id) REFERENCES artist_settlements(studio_id, id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS settlement_items (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            settlement_id BIGINT UNSIGNED NOT NULL,
            obligation_id BIGINT UNSIGNED NOT NULL,
            source_type VARCHAR(30) NOT NULL,
            source_id BIGINT UNSIGNED NOT NULL,
            amount_minor BIGINT NOT NULL,
            currency_code CHAR(3) NOT NULL,
            earned_on DATE NOT NULL,
            snapshot_json JSON NOT NULL,
            active_lock TINYINT UNSIGNED NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_settlement_item_active (studio_id, obligation_id, active_lock),
            INDEX idx_settlement_items (studio_id, settlement_id, earned_on),
            CONSTRAINT fk_settlement_item_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_settlement_item_settlement FOREIGN KEY (studio_id, settlement_id) REFERENCES artist_settlements(studio_id, id) ON DELETE CASCADE,
            CONSTRAINT fk_settlement_item_obligation FOREIGN KEY (studio_id, obligation_id) REFERENCES gallery_artist_obligations(studio_id, id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS settlement_payments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            settlement_id BIGINT UNSIGNED NOT NULL,
            amount_minor BIGINT NOT NULL,
            currency_code CHAR(3) NOT NULL,
            paid_on DATE NOT NULL,
            method VARCHAR(80) NOT NULL,
            reference VARCHAR(255) NULL,
            entered_by_user_id BIGINT UNSIGNED NOT NULL,
            reversal_of_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_settlement_payment_tenant_id (studio_id, id),
            UNIQUE KEY uq_settlement_payment_reversal (reversal_of_id),
            INDEX idx_settlement_payments (studio_id, settlement_id, paid_on),
            CONSTRAINT fk_settlement_payment_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_settlement_payment_settlement FOREIGN KEY (studio_id, settlement_id) REFERENCES artist_settlements(studio_id, id) ON DELETE CASCADE,
            CONSTRAINT fk_settlement_payment_user FOREIGN KEY (entered_by_user_id) REFERENCES users(id),
            CONSTRAINT fk_settlement_payment_reversal FOREIGN KEY (studio_id, reversal_of_id) REFERENCES settlement_payments(studio_id, id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);

    apply_versioned_migration($pdo, '0010_gallery_rental_contracts', [
        "CREATE TABLE IF NOT EXISTS gallery_rental_contracts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            rental_id BIGINT UNSIGNED NOT NULL,
            version SMALLINT UNSIGNED NOT NULL,
            contract_type VARCHAR(40) NOT NULL DEFAULT 'rental_agreement',
            contract_number VARCHAR(60) NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'draft',
            renter_legal_name VARCHAR(255) NOT NULL,
            renter_email VARCHAR(254) NULL,
            renter_address TEXT NULL,
            production_company VARCHAR(255) NULL,
            production_title VARCHAR(255) NULL,
            production_contact VARCHAR(255) NULL,
            job_number VARCHAR(120) NULL,
            purchase_order VARCHAR(120) NULL,
            premises_address TEXT NULL,
            use_category VARCHAR(60) NOT NULL DEFAULT 'film_production',
            use_description TEXT NULL,
            media_rights_scope TEXT NULL,
            territory VARCHAR(255) NULL,
            license_start_on DATE NULL,
            license_end_on DATE NULL,
            insurance_required TINYINT(1) NOT NULL DEFAULT 1,
            coi_status VARCHAR(30) NOT NULL DEFAULT 'required',
            insurer VARCHAR(255) NULL,
            policy_number VARCHAR(160) NULL,
            coverage_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            certificate_received_on DATE NULL,
            additional_insured_text TEXT NULL,
            loss_payee_text TEXT NULL,
            damage_terms TEXT NOT NULL,
            transport_terms TEXT NOT NULL,
            cancellation_terms TEXT NOT NULL,
            purchase_option_terms TEXT NULL,
            copyright_terms TEXT NOT NULL,
            extension_months SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            proposed_end_on DATE NULL,
            snapshot_json JSON NOT NULL,
            supersedes_id BIGINT UNSIGNED NULL,
            sent_at DATETIME NULL,
            signed_by VARCHAR(255) NULL,
            signed_title VARCHAR(160) NULL,
            gallery_signed_by VARCHAR(255) NULL,
            gallery_signed_title VARCHAR(160) NULL,
            signed_at DATETIME NULL,
            locked_at DATETIME NULL,
            created_by_user_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_rental_contract_version (studio_id, rental_id, version),
            UNIQUE KEY uq_rental_contract_number (studio_id, contract_number),
            UNIQUE KEY uq_rental_contract_tenant_id (studio_id, id),
            INDEX idx_rental_contract_state (studio_id, rental_id, status),
            CONSTRAINT fk_rental_contract_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_rental_contract_rental FOREIGN KEY (studio_id, rental_id) REFERENCES gallery_rentals(studio_id, id) ON DELETE CASCADE,
            CONSTRAINT fk_rental_contract_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id),
            CONSTRAINT fk_rental_contract_supersedes FOREIGN KEY (studio_id, supersedes_id) REFERENCES gallery_rental_contracts(studio_id, id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS gallery_rental_contract_events (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            contract_id BIGINT UNSIGNED NOT NULL,
            event_type VARCHAR(50) NOT NULL,
            event_note TEXT NULL,
            actor_user_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_rental_contract_events (studio_id, contract_id, created_at),
            CONSTRAINT fk_rental_contract_event_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_rental_contract_event_contract FOREIGN KEY (studio_id, contract_id) REFERENCES gallery_rental_contracts(studio_id, id) ON DELETE CASCADE,
            CONSTRAINT fk_rental_contract_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);

    apply_versioned_migration($pdo, '0011_gallery_rental_custody_receipts', [
        "ALTER TABLE gallery_rental_contracts
            ADD COLUMN gallery_contract_text LONGTEXT NULL AFTER renter_address,
            ADD COLUMN insurance_requirements_text LONGTEXT NULL AFTER gallery_contract_text,
            ADD COLUMN custody_terms LONGTEXT NULL AFTER insurance_requirements_text,
            ADD COLUMN signature_method VARCHAR(30) NULL AFTER gallery_signed_title,
            ADD COLUMN return_condition TEXT NULL AFTER signed_at,
            ADD COLUMN return_signed_by VARCHAR(255) NULL AFTER return_condition,
            ADD COLUMN return_signed_title VARCHAR(160) NULL AFTER return_signed_by,
            ADD COLUMN return_gallery_signed_by VARCHAR(255) NULL AFTER return_signed_title,
            ADD COLUMN return_gallery_signed_title VARCHAR(160) NULL AFTER return_gallery_signed_by,
            ADD COLUMN return_signature_method VARCHAR(30) NULL AFTER return_gallery_signed_title,
            ADD COLUMN return_signed_at DATETIME NULL AFTER return_signature_method"
    ]);

    apply_versioned_migration($pdo, '0012_artist_commission_requests', [
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS commission_requests_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER high_resolution_available",
        "CREATE TABLE IF NOT EXISTS commission_requests (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NOT NULL,
            contact_id BIGINT UNSIGNED NOT NULL,
            public_token CHAR(48) NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'new',
            requested_height DECIMAL(10,2) NULL,
            requested_width DECIMAL(10,2) NULL,
            requested_depth DECIMAL(10,2) NULL,
            dimension_unit VARCHAR(10) NOT NULL DEFAULT 'in',
            budget_minor BIGINT UNSIGNED NULL,
            currency_code CHAR(3) NOT NULL,
            desired_on DATE NULL,
            colours_text VARCHAR(500) NULL,
            collector_message TEXT NULL,
            room_image_path VARCHAR(500) NULL,
            quote_minor BIGINT UNSIGNED NULL,
            deposit_percent DECIMAL(5,2) NULL,
            timeline_text VARCHAR(500) NULL,
            artist_message TEXT NULL,
            current_stage VARCHAR(30) NOT NULL DEFAULT 'request',
            viewed_at DATETIME NULL,
            quoted_at DATETIME NULL,
            accepted_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_commission_token (public_token),
            UNIQUE KEY uq_commission_tenant_id (studio_id, id),
            INDEX idx_commission_studio_status (studio_id, status, updated_at),
            INDEX idx_commission_artwork (studio_id, artwork_id, created_at),
            INDEX idx_commission_contact (studio_id, contact_id, created_at),
            CONSTRAINT chk_commission_status CHECK (status IN ('new','reviewing','quoted','accepted','declined','closed','complete')),
            CONSTRAINT chk_commission_stage CHECK (current_stage IN ('request','proposal','deposit','approval','making','complete')),
            CONSTRAINT chk_commission_stage_status CHECK (
                (current_stage='request' AND status IN ('new','reviewing','declined','closed')) OR
                (current_stage='proposal' AND status IN ('quoted','declined','closed')) OR
                (current_stage IN ('deposit','approval','making') AND status IN ('accepted','closed')) OR
                (current_stage='complete' AND status='complete')
            ),
            CONSTRAINT fk_commission_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_commission_artwork FOREIGN KEY (studio_id, artwork_id) REFERENCES artworks(studio_id, id) ON DELETE RESTRICT,
            CONSTRAINT fk_commission_contact FOREIGN KEY (studio_id, contact_id) REFERENCES contacts(studio_id, id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);

    apply_versioned_migration($pdo, '0013_artwork_wall_views', [
        "CREATE TABLE IF NOT EXISTS artwork_wall_views (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            primary_artwork_id BIGINT UNSIGNED NOT NULL,
            public_token CHAR(48) NOT NULL,
            room_image_path VARCHAR(500) NOT NULL,
            room_image_mime VARCHAR(100) NOT NULL,
            room_image_name VARCHAR(255) NOT NULL,
            wall_measurement DECIMAL(10,2) NULL,
            measurement_unit VARCHAR(10) NOT NULL DEFAULT 'in',
            calibration_json JSON NULL,
            placements_json JSON NULL,
            saved_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_wall_view_token (public_token),
            UNIQUE KEY uq_wall_view_tenant_id (studio_id, id),
            INDEX idx_wall_view_artwork (studio_id, primary_artwork_id, updated_at),
            CONSTRAINT chk_wall_view_measurement CHECK (wall_measurement IS NULL OR wall_measurement > 0),
            CONSTRAINT chk_wall_view_unit CHECK (measurement_unit IN ('in','cm')),
            CONSTRAINT fk_wall_view_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_wall_view_artwork FOREIGN KEY (studio_id, primary_artwork_id) REFERENCES artworks(studio_id, id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "ALTER TABLE gallery_inquiries ADD COLUMN IF NOT EXISTS wall_view_id BIGINT UNSIGNED NULL AFTER contact_id",
        "ALTER TABLE gallery_inquiries ADD INDEX idx_gallery_inquiry_wall_view (studio_id, wall_view_id)",
        "ALTER TABLE gallery_inquiries ADD CONSTRAINT fk_gallery_inquiry_wall_view FOREIGN KEY (studio_id, wall_view_id) REFERENCES artwork_wall_views(studio_id, id) ON DELETE RESTRICT",
    ]);

    apply_versioned_migration($pdo, '0014_automatic_studio_migrations', [
        "CREATE TABLE IF NOT EXISTS migration_batches (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            created_by_user_id BIGINT UNSIGNED NOT NULL,
            batch_token CHAR(64) NOT NULL,
            source_type VARCHAR(40) NOT NULL DEFAULT 'generic',
            source_filename VARCHAR(255) NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'uploaded',
            headers_json JSON NOT NULL,
            mapping_json JSON NULL,
            staged_images_json JSON NULL,
            total_rows INT UNSIGNED NOT NULL DEFAULT 0,
            ready_rows INT UNSIGNED NOT NULL DEFAULT 0,
            duplicate_rows INT UNSIGNED NOT NULL DEFAULT 0,
            attention_rows INT UNSIGNED NOT NULL DEFAULT 0,
            imported_rows INT UNSIGNED NOT NULL DEFAULT 0,
            skipped_rows INT UNSIGNED NOT NULL DEFAULT 0,
            committed_at DATETIME NULL,
            undone_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_migration_batch_token (batch_token),
            UNIQUE KEY uq_migration_batch_tenant_id (studio_id, id),
            INDEX idx_migration_batches_studio (studio_id, created_at),
            CONSTRAINT fk_migration_batch_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_migration_batch_user FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS migration_rows (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            batch_id BIGINT UNSIGNED NOT NULL,
            source_row_number INT UNSIGNED NOT NULL,
            raw_json JSON NOT NULL,
            normalized_json JSON NULL,
            validation_json JSON NULL,
            chosen_action VARCHAR(30) NOT NULL DEFAULT 'pending',
            duplicate_artwork_id BIGINT UNSIGNED NULL,
            result_artwork_id BIGINT UNSIGNED NULL,
            result_status VARCHAR(30) NOT NULL DEFAULT 'pending',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_migration_batch_row (batch_id, source_row_number),
            INDEX idx_migration_rows_status (studio_id, batch_id, result_status),
            INDEX idx_migration_rows_result (studio_id, result_artwork_id),
            CONSTRAINT fk_migration_row_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_migration_row_batch FOREIGN KEY (studio_id, batch_id) REFERENCES migration_batches(studio_id, id) ON DELETE CASCADE,
            CONSTRAINT fk_migration_row_duplicate FOREIGN KEY (duplicate_artwork_id) REFERENCES artworks(id) ON DELETE SET NULL,
            CONSTRAINT fk_migration_row_result FOREIGN KEY (result_artwork_id) REFERENCES artworks(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);

    apply_versioned_migration($pdo, '0019_secure_competitor_imports', [
        "ALTER TABLE migration_batches MODIFY batch_token CHAR(64) NOT NULL",
        "UPDATE migration_batches SET batch_token = SHA2(batch_token, 256) WHERE CHAR_LENGTH(batch_token) = 48",
    ]);

    apply_versioned_migration($pdo, '0020_secure_import_url_queue', [
        "ALTER TABLE migration_batches ADD COLUMN IF NOT EXISTS product_scope VARCHAR(16) NOT NULL DEFAULT 'studio' AFTER created_by_user_id",
        "ALTER TABLE migration_batches ADD COLUMN IF NOT EXISTS matrix_row_id VARCHAR(120) NOT NULL DEFAULT 'GENERIC-CSV-XLSX' AFTER source_type",
        "ALTER TABLE migration_batches ADD COLUMN IF NOT EXISTS preview_fingerprint CHAR(64) NULL AFTER matrix_row_id",
        "ALTER TABLE migration_batches ADD UNIQUE INDEX uq_migration_batch_queue_binding (studio_id, id, created_by_user_id, product_scope, matrix_row_id, preview_fingerprint)",
        "ALTER TABLE migration_batches ADD CONSTRAINT chk_migration_batch_product CHECK (product_scope = 'studio')",
        "CREATE TABLE IF NOT EXISTS migration_url_queue (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            batch_id BIGINT UNSIGNED NOT NULL,
            created_by_user_id BIGINT UNSIGNED NOT NULL,
            product_scope VARCHAR(16) NOT NULL DEFAULT 'studio',
            matrix_row_id VARCHAR(120) NOT NULL,
            source_row_number INT UNSIGNED NOT NULL,
            url_order SMALLINT UNSIGNED NOT NULL,
            preview_fingerprint CHAR(64) NOT NULL,
            opaque_reference CHAR(80) NOT NULL,
            lease_token_hash CHAR(64) NULL,
            ciphertext VARBINARY(6144) NULL,
            nonce VARBINARY(16) NULL,
            auth_tag VARBINARY(24) NULL,
            aad_hash CHAR(64) NOT NULL,
            url_sha256 CHAR(64) NOT NULL,
            origin_host VARCHAR(253) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'queued',
            attempt_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            lease_version INT UNSIGNED NOT NULL DEFAULT 0,
            lease_expires_at DATETIME NULL,
            terminal_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_migration_url_reference (opaque_reference),
            UNIQUE KEY uq_migration_url_order (studio_id, batch_id, source_row_number, url_order),
            INDEX idx_migration_url_lease (status, lease_expires_at, updated_at),
            INDEX idx_migration_url_owner (studio_id, batch_id, created_by_user_id),
            CONSTRAINT chk_migration_url_product CHECK (product_scope = 'studio'),
            CONSTRAINT chk_migration_url_status CHECK (status IN ('queued','leased','retry','ready','failed','cancelled')),
            CONSTRAINT fk_migration_url_batch_binding FOREIGN KEY (studio_id, batch_id, created_by_user_id, product_scope, matrix_row_id, preview_fingerprint) REFERENCES migration_batches(studio_id, id, created_by_user_id, product_scope, matrix_row_id, preview_fingerprint) ON DELETE CASCADE,
            CONSTRAINT fk_migration_url_membership FOREIGN KEY (studio_id, created_by_user_id) REFERENCES studio_memberships(studio_id, user_id) ON DELETE CASCADE,
            CONSTRAINT fk_migration_url_user FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);

    apply_versioned_migration($pdo, '0021_secure_import_operation_journal', [
        "ALTER TABLE migration_batches ADD COLUMN IF NOT EXISTS request_fingerprint CHAR(64) NULL AFTER preview_fingerprint",
        "ALTER TABLE migration_batches ADD COLUMN IF NOT EXISTS staging_state VARCHAR(24) NOT NULL DEFAULT 'staging' AFTER status",
        "ALTER TABLE migration_batches ADD COLUMN IF NOT EXISTS idempotency_key_hash CHAR(64) NULL AFTER staging_state",
        "ALTER TABLE migration_batches ADD COLUMN IF NOT EXISTS raw_values_expires_at DATETIME NULL AFTER idempotency_key_hash",
        "ALTER TABLE migration_batches ADD COLUMN IF NOT EXISTS outcome_expires_at DATETIME NULL AFTER raw_values_expires_at",
        "ALTER TABLE migration_rows ADD UNIQUE INDEX uq_migration_row_binding (studio_id, batch_id, id)",
        "CREATE TABLE IF NOT EXISTS migration_media (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            batch_id BIGINT UNSIGNED NOT NULL,
            created_by_user_id BIGINT UNSIGNED NOT NULL,
            product_scope VARCHAR(16) NOT NULL DEFAULT 'studio',
            matrix_row_id VARCHAR(120) NOT NULL,
            preview_fingerprint CHAR(64) NOT NULL,
            source_row_number INT UNSIGNED NOT NULL,
            source_order SMALLINT UNSIGNED NOT NULL,
            source_reference_sha256 CHAR(64) NOT NULL,
            origin_host VARCHAR(253) NULL,
            staged_path VARCHAR(512) NULL,
            content_sha256 CHAR(64) NULL,
            size_bytes BIGINT UNSIGNED NULL,
            mime_type VARCHAR(32) NULL,
            pixel_width INT UNSIGNED NULL,
            pixel_height INT UNSIGNED NULL,
            state VARCHAR(24) NOT NULL DEFAULT 'staging',
            error_code VARCHAR(80) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_migration_media_binding (studio_id, batch_id, id),
            UNIQUE KEY uq_migration_media_order (studio_id, batch_id, source_row_number, source_order),
            INDEX idx_migration_media_state (studio_id, batch_id, state, updated_at),
            CONSTRAINT chk_migration_media_product CHECK (product_scope = 'studio'),
            CONSTRAINT chk_migration_media_state CHECK (state IN ('staging','ready','failed','cancelled','prepared','cleanup_pending','purged')),
            CONSTRAINT fk_migration_media_batch_binding FOREIGN KEY (studio_id, batch_id, created_by_user_id, product_scope, matrix_row_id, preview_fingerprint) REFERENCES migration_batches(studio_id, id, created_by_user_id, product_scope, matrix_row_id, preview_fingerprint) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS migration_row_media (
            studio_id BIGINT UNSIGNED NOT NULL,
            batch_id BIGINT UNSIGNED NOT NULL,
            row_id BIGINT UNSIGNED NOT NULL,
            media_id BIGINT UNSIGNED NOT NULL,
            media_position SMALLINT UNSIGNED NOT NULL,
            is_required TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (studio_id, batch_id, row_id, media_id),
            UNIQUE KEY uq_migration_row_media_position (studio_id, batch_id, row_id, media_position),
            CONSTRAINT fk_migration_row_media_row FOREIGN KEY (studio_id, batch_id, row_id) REFERENCES migration_rows(studio_id, batch_id, id) ON DELETE CASCADE,
            CONSTRAINT fk_migration_row_media_media FOREIGN KEY (studio_id, batch_id, media_id) REFERENCES migration_media(studio_id, batch_id, id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS migration_operation_journal (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            batch_id BIGINT UNSIGNED NOT NULL,
            created_by_user_id BIGINT UNSIGNED NOT NULL,
            product_scope VARCHAR(16) NOT NULL DEFAULT 'studio',
            matrix_row_id VARCHAR(120) NOT NULL,
            preview_fingerprint CHAR(64) NOT NULL,
            request_fingerprint CHAR(64) NOT NULL,
            idempotency_key_hash CHAR(64) NOT NULL,
            state VARCHAR(24) NOT NULL DEFAULT 'staging',
            state_version INT UNSIGNED NOT NULL DEFAULT 1,
            last_error_code VARCHAR(80) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            terminal_at DATETIME NULL,
            UNIQUE KEY uq_migration_journal_batch (studio_id, batch_id),
            INDEX idx_migration_journal_state (product_scope, state, updated_at),
            CONSTRAINT chk_migration_journal_product CHECK (product_scope = 'studio'),
            CONSTRAINT chk_migration_journal_state CHECK (state IN ('staging','media_prepared','committing','committed','undoing','undone','cleanup_pending','purged','failed')),
            CONSTRAINT fk_migration_journal_batch_binding FOREIGN KEY (studio_id, batch_id, created_by_user_id, product_scope, matrix_row_id, preview_fingerprint) REFERENCES migration_batches(studio_id, id, created_by_user_id, product_scope, matrix_row_id, preview_fingerprint) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS migration_cleanup_intents (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            batch_id BIGINT UNSIGNED NOT NULL,
            media_id BIGINT UNSIGNED NOT NULL,
            canonical_path VARCHAR(512) NOT NULL,
            content_sha256 CHAR(64) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            attempt_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            next_attempt_at DATETIME NULL,
            lease_token_hash CHAR(64) NULL,
            lease_expires_at DATETIME NULL,
            last_error_code VARCHAR(80) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            completed_at DATETIME NULL,
            UNIQUE KEY uq_migration_cleanup_media (studio_id, batch_id, media_id),
            INDEX idx_migration_cleanup_due (status, next_attempt_at, lease_expires_at),
            CONSTRAINT chk_migration_cleanup_status CHECK (status IN ('pending','leased','done','alert')),
            CONSTRAINT fk_migration_cleanup_media FOREIGN KEY (studio_id, batch_id, media_id) REFERENCES migration_media(studio_id, batch_id, id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);
    apply_shared_import_product_scope_migration($pdo);


    // Archiving a closed sale only hides it from the everyday Sales view. The
    // transaction, the person on it and its history stay exactly where they are.
    apply_versioned_migration($pdo, '0016_sales_archive', [
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS archived_at DATETIME NULL AFTER private_note",
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS archive_note TEXT NULL AFTER archived_at",
        "ALTER TABLE sales ADD INDEX idx_sales_studio_archived (studio_id, archived_at)",
    ]);
    // Business choices remain subscriber-authored; never backfill buyer charges
    // from private shipping cost estimates or rewrite historical agreements.
    apply_versioned_migration($pdo, '0017_subscriber_shipping_pricing', [
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS shipping_price_mode VARCHAR(20) NOT NULL DEFAULT 'studio'",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS shipping_charge_minor BIGINT UNSIGNED NULL",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS shipping_terms_note TEXT NULL",
        "ALTER TABLE private_prices ADD COLUMN IF NOT EXISTS shipping_price_mode VARCHAR(20) NULL",
        "ALTER TABLE private_prices ADD COLUMN IF NOT EXISTS shipping_terms_note TEXT NULL",
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS shipping_price_mode VARCHAR(20) NULL",
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS shipping_terms_note TEXT NULL",
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS shipping_cost_minor BIGINT UNSIGNED NULL",
    ]);

    apply_versioned_migration($pdo, '0018_studio_payment_department', payment_department_schema_statements());
    apply_payment_safe_test_evidence_migration($pdo);
    apply_payment_checkout_snapshot_migration($pdo);
    require_once __DIR__.'/invoice_preparation.php';
    apply_versioned_migration($pdo, '0060_invoice_preparations', invoice_preparation_schema());
    apply_payment_recovery_migration($pdo);

    apply_versioned_migration($pdo, '0023_studio_tax_profiles', studio_tax_profile_schema_statements());
    apply_versioned_migration($pdo, '0024_government_tax_data', government_tax_data_schema_statements());
    apply_government_tax_postal_ranges_migration($pdo);
    apply_versioned_migration($pdo, '0026_government_tax_address_boundaries', [government_tax_address_boundary_schema_statement()]);
    apply_versioned_migration($pdo, '0027_studio_declared_tax_rate', studio_declared_tax_rate_schema_statements());
    apply_studio_tax_profile_international_migration($pdo);
    apply_versioned_migration($pdo, '0028_studio_tax_service', [
        "CREATE TABLE IF NOT EXISTS studio_tax_service_accounts (studio_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,account_id VARCHAR(120) NOT NULL UNIQUE,FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS studio_checkout_tax_receipts (checkout_id CHAR(32) NOT NULL PRIMARY KEY,studio_id BIGINT UNSIGNED NOT NULL,transaction_id VARCHAR(120) NOT NULL UNIQUE,reversal_id VARCHAR(120) NULL UNIQUE,FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);
    apply_payment_tax_snapshot_migration($pdo);
    // MySQL JSON rewrites whitespace/key order, invalidating the receipt hash.
    apply_versioned_migration($pdo, '0029_checkout_tax_receipt_bytes', [
        'ALTER TABLE payment_checkouts MODIFY tax_snapshot_json LONGTEXT NOT NULL',
    ]);

    // Cost reservations survive artwork deletion, preventing delete/recreate from bypassing a budget.
    // Deletion clears generated text; this minimal usage ledger contains no images, notes or credentials.
    apply_versioned_migration($pdo, '0030_artwork_ai_drafts', [
        "CREATE TABLE IF NOT EXISTS artwork_ai_drafts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL, artwork_id BIGINT UNSIGNED NOT NULL,
            requested_by_user_id BIGINT UNSIGNED NOT NULL, reviewed_by_user_id BIGINT UNSIGNED NULL,
            request_key CHAR(32) NOT NULL, input_hash CHAR(64) NOT NULL, source_hash CHAR(64) NOT NULL,
            primary_image_hash CHAR(64) NOT NULL, model VARCHAR(100) NOT NULL,
            status VARCHAR(20) NOT NULL, output_json LONGTEXT NULL, response_id VARCHAR(160) NULL,
            input_tokens INT UNSIGNED NOT NULL DEFAULT 0, output_tokens INT UNSIGNED NOT NULL DEFAULT 0,
            reasoning_tokens INT UNSIGNED NOT NULL DEFAULT 0, reserved_microusd INT UNSIGNED NOT NULL,
            consent_version VARCHAR(80) NOT NULL, error_code VARCHAR(80) NULL,
            created_at DATETIME NOT NULL, completed_at DATETIME NULL, reviewed_at DATETIME NULL,
            UNIQUE KEY uq_artwork_ai_request (studio_id,request_key),
            INDEX idx_artwork_ai_review (studio_id,artwork_id,status),
            INDEX idx_artwork_ai_budget (created_at,studio_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);

    // At most a few AI drafts wait on the writing service at once. One short row per running draft;
    // each row expires by itself, so a crashed request can never block the others. Additive, safe to run twice.
    apply_versioned_migration($pdo, '0071_artwork_ai_slots', [
        "CREATE TABLE IF NOT EXISTS artwork_ai_slots (
            slot_token CHAR(32) NOT NULL PRIMARY KEY,
            started_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            INDEX idx_artwork_ai_slots_expiry (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);

    // This migration positions deletion columns after artworks.row_version,
    // which is created by 0004_gallery_office_core on a clean database.
    apply_studio_security_migration($pdo);
    apply_commission_jobs_migration($pdo);
    apply_email_delivery_events_migration($pdo);
    // The checkout page asks whose name the work ships to; Square never returns one.
    // Kept apart from the payment record and removed once the sale holds it.
    apply_versioned_migration($pdo, '0062_checkout_buyer_name', [
        "CREATE TABLE IF NOT EXISTS payment_checkout_recipients (checkout_id CHAR(32) NOT NULL PRIMARY KEY,studio_id BIGINT UNSIGNED NOT NULL,recipient_name VARCHAR(255) NOT NULL,created_at DATETIME NOT NULL,FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);
    // One page per commission with a real conversation (owner decision, 15 October 2026).
    apply_commission_threads_migration($pdo);
    // Every message with a person kept in Studio (owner decision, 16 October 2026).
    apply_message_threads_migration($pdo);
    // Make an offer, and an agreed price goes straight to payment (owner decision, 16 October 2026).
    // An offer is a private price a collector proposed; a checkout remembers the price it was for.
    apply_versioned_migration($pdo, '0066_collector_offers', [
        "ALTER TABLE private_prices ADD COLUMN IF NOT EXISTS origin VARCHAR(20) NOT NULL DEFAULT 'artist'",
        "ALTER TABLE private_prices ADD COLUMN IF NOT EXISTS offered_minor BIGINT UNSIGNED NULL",
        "ALTER TABLE private_prices ADD COLUMN IF NOT EXISTS inquiry_id BIGINT UNSIGNED NULL",
        "ALTER TABLE payment_checkouts ADD COLUMN IF NOT EXISTS private_price_id BIGINT UNSIGNED NULL",
    ]);
    // Bold, italic, lists and links in the artist's replies (owner decision, 16 October 2026).
    // The plain words stay in body; the cleaned formatting sits beside them. Additive only.
    apply_versioned_migration($pdo, '0067_formatted_replies', [
        "ALTER TABLE message_thread_messages ADD COLUMN IF NOT EXISTS body_html TEXT NULL",
        "ALTER TABLE commission_messages ADD COLUMN IF NOT EXISTS body_html TEXT NULL",
    ]);
    // Photos in replies (owner decision, 16 October 2026). Kept with the conversation only,
    // as private WebP files; a commission's photos also carry its sale for its timeline. Additive only.
    apply_versioned_migration($pdo, '0068_reply_photos', [
        "CREATE TABLE IF NOT EXISTS reply_photos (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            area VARCHAR(20) NOT NULL,
            message_id BIGINT UNSIGNED NOT NULL,
            sale_id BIGINT UNSIGNED NULL,
            sender VARCHAR(20) NOT NULL,
            source VARCHAR(20) NOT NULL,
            sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
            storage_path VARCHAR(255) NOT NULL,
            pixel_width INT UNSIGNED NOT NULL,
            pixel_height INT UNSIGNED NOT NULL,
            size_bytes INT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_reply_photos_line (studio_id, area, message_id),
            INDEX idx_reply_photos_sale (studio_id, sale_id, created_at),
            CONSTRAINT chk_reply_photos_area CHECK (area IN ('message','commission')),
            CONSTRAINT fk_reply_photos_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);
    // The commission journal (issue #693): the buyer's private page of updates.
    apply_commission_journal_migration($pdo);
    // Why checkout paused, so the artist is told (issue #736).
    apply_checkout_pause_migration($pdo);
    // Sign-up drop-off counts (signup_ad.php): a day, a path, a screen and a number.
    // No email, mobile, IP address, cookie or session id is ever stored here.
    apply_versioned_migration($pdo, '0072_signup_funnel_counts', [
        "CREATE TABLE IF NOT EXISTS signup_funnel_counts (
            count_date DATE NOT NULL,
            path VARCHAR(8) NOT NULL,
            screen VARCHAR(24) NOT NULL,
            visits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (count_date, path, screen)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);
    // A new advert account must choose its password before its studio opens (signup_ad.php).
    // Set when the account is created, cleared when a password is chosen or reset. Additive only.
    apply_versioned_migration($pdo, '0073_users_password_required', [
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS password_required TINYINT(1) NOT NULL DEFAULT 0",
    ]);
    // Advert sign-up: who pressed "Send my code" but has not finished (signup_ad.php, owner decision
    // 4 November 2026). Email and mobile are encrypted; rows go when the person finishes, when the
    // account is deleted, and 30 days after they were last touched. Additive only.
    apply_versioned_migration($pdo, '0074_signup_ad_started', [
        "CREATE TABLE IF NOT EXISTS signup_ad_started (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            lookup CHAR(64) NOT NULL,
            email_lookup CHAR(64) NOT NULL,
            phone_lookup CHAR(64) NOT NULL,
            contact TEXT NOT NULL,
            step VARCHAR(16) NOT NULL,
            user_id BIGINT UNSIGNED NULL,
            started_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY signup_ad_started_lookup (lookup),
            KEY signup_ad_started_user (user_id),
            KEY signup_ad_started_email (email_lookup),
            KEY signup_ad_started_phone (phone_lookup),
            KEY signup_ad_started_updated (updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);
    // Rentals: lending works for a fee (owner decision, 14 October 2026).
    apply_studio_rentals_migration($pdo);
}

/**
 * One new table: why checkout last paused for a studio, when, and whether the
 * artist was emailed about it. The reason is a code, never English words.
 * Additive, and safe to run twice.
 */
function apply_checkout_pause_migration(PDO $pdo): void
{
    apply_versioned_migration($pdo, '0070_checkout_pause_reason', [
        "CREATE TABLE IF NOT EXISTS studio_checkout_pauses (
            studio_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            reason_code VARCHAR(40) NOT NULL,
            paused_at DATETIME NOT NULL,
            email_state VARCHAR(20) NOT NULL DEFAULT 'pending',
            emailed_at DATETIME NULL,
            cleared_at DATETIME NULL,
            CONSTRAINT chk_checkout_pause_reason CHECK (reason_code IN ('address_changed')),
            CONSTRAINT chk_checkout_pause_email CHECK (email_state IN ('pending','sending','sent','not_configured','failed','skipped')),
            CONSTRAINT fk_checkout_pause_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);
}

/**
 * The commission journal (issue #693). Additive only and safe to run twice: two
 * new tables, and three optional columns so a commission's conversation can show
 * each email Studio sent as an email (its kind, subject and delivery).
 * The layout is stored as a code, never as English words.
 */
function apply_commission_journal_migration(PDO $pdo): void
{
    apply_versioned_migration($pdo, '0069_commission_journal', [
        "CREATE TABLE IF NOT EXISTS commission_journal_entries (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            sale_id BIGINT UNSIGNED NOT NULL,
            body TEXT NOT NULL,
            layout VARCHAR(20) NOT NULL DEFAULT 'side_by_side',
            publish_key CHAR(32) NOT NULL,
            email_status VARCHAR(20) NULL,
            message_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_commission_journal_publish (studio_id, sale_id, publish_key),
            INDEX idx_commission_journal_sale (studio_id, sale_id, created_at),
            CONSTRAINT chk_commission_journal_layout CHECK (layout IN ('side_by_side','stacked')),
            CONSTRAINT fk_commission_journal_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_commission_journal_sale FOREIGN KEY (studio_id, sale_id) REFERENCES sales(studio_id, id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS commission_journal_photos (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            entry_id BIGINT UNSIGNED NOT NULL,
            sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
            storage_path VARCHAR(255) NOT NULL,
            pixel_width INT UNSIGNED NOT NULL,
            pixel_height INT UNSIGNED NOT NULL,
            size_bytes INT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_commission_journal_photos_entry (studio_id, entry_id, sort_order),
            CONSTRAINT fk_commission_journal_photo_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_commission_journal_photo_entry FOREIGN KEY (entry_id) REFERENCES commission_journal_entries(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "ALTER TABLE commission_messages ADD COLUMN IF NOT EXISTS kind VARCHAR(20) NULL",
        "ALTER TABLE commission_messages ADD COLUMN IF NOT EXISTS subject VARCHAR(255) NULL",
        "ALTER TABLE commission_messages ADD COLUMN IF NOT EXISTS email_status VARCHAR(20) NULL",
    ]);
}

function studio_security_schema_statements(): array
{
    return [
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS security_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER last_login_at",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS email_verified_at DATETIME NULL AFTER security_version",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL AFTER row_version",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS deleted_by_user_id BIGINT UNSIGNED NULL AFTER deleted_at",
        "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS delete_purge_after DATETIME NULL AFTER deleted_by_user_id",
        "CREATE TABLE IF NOT EXISTS security_attempts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            action_key VARCHAR(64) NOT NULL,
            subject_hash CHAR(64) NOT NULL,
            requester_hash CHAR(64) NOT NULL,
            outcome VARCHAR(32) NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_security_attempt_window (action_key, subject_hash, created_at),
            INDEX idx_security_requester_window (action_key, requester_hash, created_at),
            INDEX idx_security_global_window (action_key, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS account_email_changes (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            new_email VARCHAR(254) NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_email_change_user (user_id, used_at, expires_at),
            CONSTRAINT fk_email_change_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS media_cleanup_jobs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            storage_path VARCHAR(500) NOT NULL,
            reason VARCHAR(64) NOT NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'pending',
            attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            last_error VARCHAR(500) NULL,
            created_at DATETIME NOT NULL,
            completed_at DATETIME NULL,
            UNIQUE KEY uq_media_cleanup_job (studio_id, storage_path, reason),
            INDEX idx_media_cleanup_pending (status, created_at),
            CONSTRAINT fk_media_cleanup_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
}

function apply_studio_security_migration(PDO $pdo): void
{
    apply_versioned_migration($pdo, '0032_studio_security_hardening', studio_security_schema_statements());
}

/** Commissions the artist has landed: a sale paid as deposit and balance. Additive only. */
/**
 * Rentals (owner decision, 14 October 2026). Additive only: three new tables.
 * Where a work is reuses the shared locations and artwork_movements tables.
 */
function apply_studio_rentals_migration(PDO $pdo): void
{
    apply_versioned_migration($pdo, '0063_studio_rentals', [
        "CREATE TABLE IF NOT EXISTS studio_rentals (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            rental_number VARCHAR(20) NOT NULL,
            contact_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'agreed',
            production_text VARCHAR(255) NULL,
            on_camera TINYINT(1) NOT NULL DEFAULT 0,
            start_on DATE NOT NULL,
            end_on DATE NOT NULL,
            fee_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            fee_basis VARCHAR(10) NOT NULL DEFAULT 'whole',
            total_fee_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            upfront_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
            rest_due VARCHAR(10) NOT NULL DEFAULT 'return',
            rest_due_on DATE NULL,
            deposit_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            delivery_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            insurance_by VARCHAR(10) NOT NULL DEFAULT 'renter',
            insurance_certificate TINYINT(1) NOT NULL DEFAULT 0,
            insurance_coverage_minor BIGINT UNSIGNED NULL,
            payment_terms VARCHAR(240) NULL,
            terms_text MEDIUMTEXT NULL,
            private_note MEDIUMTEXT NULL,
            currency_code CHAR(3) NOT NULL,
            out_at DATETIME NULL,
            out_signed_on DATE NULL,
            returned_at DATETIME NULL,
            return_signed_on DATE NULL,
            cancelled_at DATETIME NULL,
            created_by_user_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_studio_rental_tenant (studio_id, id),
            UNIQUE KEY uq_studio_rental_number (studio_id, rental_number),
            INDEX idx_studio_rentals_state (studio_id, status, end_on),
            CONSTRAINT fk_studio_rental_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_studio_rental_contact FOREIGN KEY (studio_id, contact_id) REFERENCES contacts(studio_id, id) ON DELETE RESTRICT,
            CONSTRAINT fk_studio_rental_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS studio_rental_items (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            rental_id BIGINT UNSIGNED NOT NULL,
            artwork_id BIGINT UNSIGNED NOT NULL,
            condition_out TEXT NULL,
            condition_back TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_studio_rental_item (studio_id, rental_id, artwork_id),
            INDEX idx_studio_rental_items_artwork (studio_id, artwork_id),
            CONSTRAINT fk_studio_rental_item_rental FOREIGN KEY (studio_id, rental_id) REFERENCES studio_rentals(studio_id, id) ON DELETE CASCADE,
            CONSTRAINT fk_studio_rental_item_artwork FOREIGN KEY (studio_id, artwork_id) REFERENCES artworks(studio_id, id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS studio_rental_payments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            rental_id BIGINT UNSIGNED NOT NULL,
            kind VARCHAR(20) NOT NULL,
            sequence_number SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            sequence_total SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            amount_minor BIGINT UNSIGNED NOT NULL,
            due_on DATE NOT NULL,
            paid_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            paid_on DATE NULL,
            method VARCHAR(40) NULL,
            reference VARCHAR(120) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'due',
            returned_on DATE NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            INDEX idx_studio_rental_payments_due (studio_id, status, due_on),
            CONSTRAINT fk_studio_rental_payment_rental FOREIGN KEY (studio_id, rental_id) REFERENCES studio_rentals(studio_id, id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);
}

/**
 * Each commission gets its own page and a conversation with the collector
 * (owner decision, 15 October 2026). Additive only: two new tables.
 */
function apply_commission_threads_migration(PDO $pdo): void
{
    apply_versioned_migration($pdo, '0064_commission_threads', [
        "CREATE TABLE IF NOT EXISTS commission_threads (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            sale_id BIGINT UNSIGNED NOT NULL,
            public_token CHAR(48) NOT NULL,
            finished_at DATETIME NULL,
            artist_seen_at DATETIME NULL,
            collector_seen_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_commission_thread_sale (studio_id, sale_id),
            UNIQUE KEY uq_commission_thread_token (public_token),
            CONSTRAINT fk_commission_thread_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_commission_thread_sale FOREIGN KEY (studio_id, sale_id) REFERENCES sales(studio_id, id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS commission_messages (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            sale_id BIGINT UNSIGNED NOT NULL,
            sender VARCHAR(20) NOT NULL,
            body TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_commission_messages_sale (studio_id, sale_id, created_at),
            CONSTRAINT chk_commission_message_sender CHECK (sender IN ('artist','collector','system')),
            CONSTRAINT fk_commission_message_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_commission_message_sale FOREIGN KEY (studio_id, sale_id) REFERENCES sales(studio_id, id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);
}

/**
 * Messages with a person, kept on their record and on the work's record
 * (owner decision, 16 October 2026). Same shape as commission threads.
 * Additive only: two new tables.
 */
function apply_message_threads_migration(PDO $pdo): void
{
    apply_versioned_migration($pdo, '0065_message_threads', [
        "CREATE TABLE IF NOT EXISTS message_threads (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            contact_id BIGINT UNSIGNED NULL,
            artwork_id BIGINT UNSIGNED NULL,
            inquiry_id BIGINT UNSIGNED NULL,
            public_token CHAR(48) NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_message_thread_token (public_token),
            UNIQUE KEY uq_message_thread_inquiry (inquiry_id),
            INDEX idx_message_thread_contact (studio_id, contact_id),
            INDEX idx_message_thread_artwork (studio_id, artwork_id),
            CONSTRAINT fk_message_thread_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_message_thread_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL,
            CONSTRAINT fk_message_thread_artwork FOREIGN KEY (artwork_id) REFERENCES artworks(id) ON DELETE SET NULL,
            CONSTRAINT fk_message_thread_inquiry FOREIGN KEY (inquiry_id) REFERENCES gallery_inquiries(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS message_thread_messages (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            studio_id BIGINT UNSIGNED NOT NULL,
            thread_id BIGINT UNSIGNED NOT NULL,
            sender VARCHAR(20) NOT NULL,
            kind VARCHAR(20) NOT NULL DEFAULT 'message',
            subject VARCHAR(255) NULL,
            body TEXT NOT NULL,
            email_status VARCHAR(20) NULL,
            event_key VARCHAR(120) NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_message_thread_event (thread_id, event_key),
            INDEX idx_message_thread_messages (studio_id, thread_id, created_at),
            CONSTRAINT chk_message_thread_sender CHECK (sender IN ('artist','collector','system')),
            CONSTRAINT fk_message_thread_messages_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE,
            CONSTRAINT fk_message_thread_messages_thread FOREIGN KEY (thread_id) REFERENCES message_threads(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);
}

function apply_commission_jobs_migration(PDO $pdo): void
{
    apply_versioned_migration($pdo, '0034_artist_commission_jobs', [
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS is_commission TINYINT(1) NOT NULL DEFAULT 0",
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS commission_deposit_percent DECIMAL(5,2) NULL",
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS commission_delivery_on DATE NULL",
    ]);
}

/** Delivery reports from the mail provider (delivered, bounced, spam). Additive only; no message bodies. */
function apply_email_delivery_events_migration(PDO $pdo): void
{
    apply_versioned_migration($pdo, '0035_email_delivery_events', [
        "CREATE TABLE IF NOT EXISTS email_delivery_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            provider VARCHAR(30) NOT NULL,
            provider_event_id VARCHAR(120) NOT NULL,
            event_type VARCHAR(60) NOT NULL,
            provider_email_id VARCHAR(120) NULL,
            to_address VARCHAR(255) NULL,
            subject VARCHAR(255) NULL,
            reason VARCHAR(500) NULL,
            occurred_at DATETIME NOT NULL,
            received_at DATETIME NOT NULL,
            UNIQUE KEY uq_email_delivery_event (provider, provider_event_id),
            KEY idx_email_delivery_address (to_address, occurred_at),
            KEY idx_email_delivery_email (provider_email_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ]);
}

/** @return list<string> */
function studio_declared_tax_rate_schema_statements(): array
{
    return [
        "ALTER TABLE studio_tax_registrations ADD COLUMN IF NOT EXISTS declared_rate_millionths INT UNSIGNED NULL AFTER registration_reference_last4",
        "ALTER TABLE studio_tax_registrations ADD COLUMN IF NOT EXISTS declared_rate_set_at DATETIME NULL AFTER declared_rate_millionths",
        "ALTER TABLE studio_tax_registrations ADD COLUMN IF NOT EXISTS declared_rate_set_by_user_id BIGINT UNSIGNED NULL AFTER declared_rate_set_at",
    ];
}

function apply_payment_tax_snapshot_migration(PDO $pdo):void
{
    $migrationId='0027_payment_tax_snapshots';
    if(migration_is_applied($pdo,$migrationId))return;
    $columns=[
        'buyer_country_code'=>"ALTER TABLE payment_checkouts ADD COLUMN buyer_country_code CHAR(2) NOT NULL DEFAULT 'US' AFTER tax_minor",
        'buyer_state_code'=>"ALTER TABLE payment_checkouts ADD COLUMN buyer_state_code CHAR(2) NULL AFTER buyer_country_code",
        'buyer_address_line1'=>"ALTER TABLE payment_checkouts ADD COLUMN buyer_address_line1 VARCHAR(255) NULL AFTER buyer_state_code",
        'buyer_city'=>"ALTER TABLE payment_checkouts ADD COLUMN buyer_city VARCHAR(120) NULL AFTER buyer_address_line1",
        'buyer_postal_code'=>"ALTER TABLE payment_checkouts ADD COLUMN buyer_postal_code VARCHAR(16) NULL AFTER buyer_city",
        'buyer_postal_fingerprint'=>"ALTER TABLE payment_checkouts ADD COLUMN buyer_postal_fingerprint CHAR(64) NOT NULL DEFAULT '' AFTER buyer_postal_code",
        'artwork_tax_minor'=>"ALTER TABLE payment_checkouts ADD COLUMN artwork_tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER buyer_postal_fingerprint",
        'shipping_tax_minor'=>"ALTER TABLE payment_checkouts ADD COLUMN shipping_tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER artwork_tax_minor",
        'tax_rate_millionths'=>"ALTER TABLE payment_checkouts ADD COLUMN tax_rate_millionths INT UNSIGNED NOT NULL DEFAULT 0 AFTER shipping_tax_minor",
        'tax_reason_code'=>"ALTER TABLE payment_checkouts ADD COLUMN tax_reason_code VARCHAR(80) NOT NULL DEFAULT 'legacy_no_tax_snapshot' AFTER tax_rate_millionths",
        'tax_rule_version'=>"ALTER TABLE payment_checkouts ADD COLUMN tax_rule_version VARCHAR(80) NOT NULL DEFAULT 'legacy-v0' AFTER tax_reason_code",
        'tax_source_version_ids_json'=>"ALTER TABLE payment_checkouts ADD COLUMN tax_source_version_ids_json JSON NULL AFTER tax_rule_version",
        'tax_snapshot_json'=>"ALTER TABLE payment_checkouts ADD COLUMN tax_snapshot_json JSON NULL AFTER tax_source_version_ids_json",
        'tax_snapshot_sha256'=>"ALTER TABLE payment_checkouts ADD COLUMN tax_snapshot_sha256 CHAR(64) NOT NULL DEFAULT '' AFTER tax_snapshot_json",
    ];
    foreach($columns as$name=>$sql)if(!schema_column_exists($pdo,'payment_checkouts',$name))$pdo->exec($sql);
    $pdo->exec("UPDATE payment_checkouts SET tax_source_version_ids_json=COALESCE(tax_source_version_ids_json,JSON_ARRAY()),tax_snapshot_json=COALESCE(tax_snapshot_json,JSON_OBJECT('reason_code','legacy_no_tax_snapshot','tax_minor',tax_minor))");
    $pdo->exec('ALTER TABLE payment_checkouts MODIFY tax_source_version_ids_json JSON NOT NULL, MODIFY tax_snapshot_json JSON NOT NULL');
    record_migration($pdo,$migrationId);
}

function apply_government_tax_postal_ranges_migration(PDO $pdo):void
{
    $migrationId='0025_government_tax_postal_ranges';
    if(migration_is_applied($pdo,$migrationId))return;
    if(!schema_column_exists($pdo,'tax_postal_boundaries','postal_code_high'))$pdo->exec('ALTER TABLE tax_postal_boundaries ADD COLUMN postal_code_high CHAR(5) NOT NULL AFTER postal_code');
    if(schema_index_exists($pdo,'tax_postal_boundaries','idx_tax_boundary_postal'))$pdo->exec('ALTER TABLE tax_postal_boundaries DROP INDEX idx_tax_boundary_postal');
    $pdo->exec('ALTER TABLE tax_postal_boundaries ADD INDEX idx_tax_boundary_postal (state_code, postal_code, postal_code_high, plus4_low, plus4_high)');
    record_migration($pdo,$migrationId);
}

function apply_payment_safe_test_evidence_migration(PDO $pdo): void
{
    $migrationId='0019_payment_safe_test_evidence';
    if(migration_is_applied($pdo,$migrationId))return;
    $columns=[
        'provider'=>"ALTER TABLE payment_test_attempts ADD COLUMN provider VARCHAR(32) NOT NULL DEFAULT 'stripe' AFTER connection_id",
        'connection_evidence_hash'=>"ALTER TABLE payment_test_attempts ADD COLUMN connection_evidence_hash CHAR(64) NOT NULL DEFAULT '' AFTER environment",
        'capture_idempotency_key'=>"ALTER TABLE payment_test_attempts ADD COLUMN capture_idempotency_key VARCHAR(128) NOT NULL DEFAULT '' AFTER payment_idempotency_key",
        'in_flight_lock'=>"ALTER TABLE payment_test_attempts ADD COLUMN in_flight_lock TINYINT UNSIGNED NULL DEFAULT 1 AFTER failure_code",
        'completed_at'=>"ALTER TABLE payment_test_attempts ADD COLUMN completed_at DATETIME NULL AFTER in_flight_lock",
    ];
    foreach($columns as$name=>$sql)if(!schema_column_exists($pdo,'payment_test_attempts',$name))$pdo->exec($sql);
    if(!schema_index_exists($pdo,'payment_test_attempts','uq_payment_test_in_flight'))$pdo->exec('ALTER TABLE payment_test_attempts ADD UNIQUE KEY uq_payment_test_in_flight (studio_id, connection_id, environment, in_flight_lock)');
    record_migration($pdo,$migrationId);
}

function apply_payment_checkout_snapshot_migration(PDO $pdo):void
{
    $migrationId='0020_payment_checkout_snapshots';if(migration_is_applied($pdo,$migrationId))return;
    $columns=[
        'connection_evidence_hash'=>"ALTER TABLE payment_checkouts ADD COLUMN connection_evidence_hash CHAR(64) NOT NULL DEFAULT '' AFTER dispute_state",
        'inventory_id'=>"ALTER TABLE payment_checkouts ADD COLUMN inventory_id VARCHAR(40) NOT NULL DEFAULT '' AFTER connection_evidence_hash",
        'artwork_minor'=>"ALTER TABLE payment_checkouts ADD COLUMN artwork_minor BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER item_title",
        'shipping_minor'=>"ALTER TABLE payment_checkouts ADD COLUMN shipping_minor BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER artwork_minor",
        'shipping_price_mode'=>"ALTER TABLE payment_checkouts ADD COLUMN shipping_price_mode VARCHAR(20) NOT NULL DEFAULT 'not_set' AFTER shipping_minor",
        'shipping_terms_note'=>"ALTER TABLE payment_checkouts ADD COLUMN shipping_terms_note TEXT NULL AFTER shipping_price_mode",
        'tax_minor'=>"ALTER TABLE payment_checkouts ADD COLUMN tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER shipping_terms_note",
        'failure_code'=>"ALTER TABLE payment_checkouts ADD COLUMN failure_code VARCHAR(80) NULL AFTER provider_refund_reference",
        'provider_redirect_url'=>"ALTER TABLE payment_checkouts ADD COLUMN provider_redirect_url VARCHAR(500) NULL AFTER provider_checkout_reference",
    ];
    foreach($columns as$name=>$sql)if(!schema_column_exists($pdo,'payment_checkouts',$name))$pdo->exec($sql);
    $pdo->exec('UPDATE payment_checkouts SET artwork_minor=amount_minor WHERE artwork_minor=0');
    if(!schema_index_exists($pdo,'payment_checkouts','uq_payment_checkout_payment'))$pdo->exec('ALTER TABLE payment_checkouts ADD UNIQUE KEY uq_payment_checkout_payment (provider, environment, provider_payment_reference)');
    record_migration($pdo,$migrationId);
}

function apply_payment_recovery_migration(PDO $pdo):void
{
    $migrationId='0021_payment_recovery_controls';if(migration_is_applied($pdo,$migrationId))return;
    if(!schema_column_exists($pdo,'payment_connection_credentials','quarantined_at'))$pdo->exec('ALTER TABLE payment_connection_credentials ADD COLUMN quarantined_at DATETIME NULL AFTER last_used_at');
    record_migration($pdo,$migrationId);
}

function schema_index_exists(PDO $pdo, string $table, string $index): bool
{
    $statement = $pdo->prepare(
        'SELECT 1 FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND table_name = :table_name AND index_name = :index_name
         LIMIT 1'
    );
    $statement->execute(['table_name' => $table, 'index_name' => $index]);
    return (bool) $statement->fetchColumn();
}

function schema_constraint_exists(PDO $pdo, string $table, string $constraint): bool
{
    $statement = $pdo->prepare(
        'SELECT 1 FROM information_schema.table_constraints
         WHERE constraint_schema = DATABASE() AND table_name = :table_name AND constraint_name = :constraint_name
         LIMIT 1'
    );
    $statement->execute(['table_name' => $table, 'constraint_name' => $constraint]);
    return (bool) $statement->fetchColumn();
}

function apply_gallery_tenant_constraints(PDO $pdo): void
{
    $migrationId = '0005_gallery_tenant_constraints';
    if (migration_is_applied($pdo, $migrationId)) {
        return;
    }

    if (!schema_index_exists($pdo, 'represented_artists', 'uq_represented_artist_tenant')) {
        $pdo->exec('ALTER TABLE represented_artists ADD UNIQUE KEY uq_represented_artist_tenant (studio_id, id)');
    }
    if (!schema_index_exists($pdo, 'locations', 'uq_location_tenant')) {
        $pdo->exec('ALTER TABLE locations ADD UNIQUE KEY uq_location_tenant (studio_id, id)');
    }
    if (!schema_index_exists($pdo, 'artworks', 'idx_artwork_represented_artist')) {
        $pdo->exec('ALTER TABLE artworks ADD INDEX idx_artwork_represented_artist (studio_id, represented_artist_id)');
    }
    if (!schema_index_exists($pdo, 'artworks', 'idx_artwork_current_location')) {
        $pdo->exec('ALTER TABLE artworks ADD INDEX idx_artwork_current_location (studio_id, current_location_id)');
    }
    if (!schema_constraint_exists($pdo, 'artworks', 'fk_artwork_represented_artist')) {
        $pdo->exec(
            'ALTER TABLE artworks ADD CONSTRAINT fk_artwork_represented_artist
             FOREIGN KEY (studio_id, represented_artist_id)
             REFERENCES represented_artists (studio_id, id) ON DELETE RESTRICT'
        );
    }
    if (!schema_constraint_exists($pdo, 'artworks', 'fk_artwork_current_location')) {
        $pdo->exec(
            'ALTER TABLE artworks ADD CONSTRAINT fk_artwork_current_location
             FOREIGN KEY (studio_id, current_location_id)
             REFERENCES locations (studio_id, id) ON DELETE RESTRICT'
        );
    }
    record_migration($pdo, $migrationId);
}

function apply_movement_tenant_constraints(PDO $pdo): void
{
    $migrationId = '0006_movement_tenant_constraints';
    if (migration_is_applied($pdo, $migrationId)) {
        return;
    }

    if (!schema_index_exists($pdo, 'artworks', 'uq_artwork_tenant_id')) {
        $pdo->exec('ALTER TABLE artworks ADD UNIQUE KEY uq_artwork_tenant_id (studio_id, id)');
    }

    foreach (['fk_movement_artwork', 'fk_movement_from_location', 'fk_movement_to_location'] as $constraint) {
        if (schema_constraint_exists($pdo, 'artwork_movements', $constraint)) {
            $pdo->exec('ALTER TABLE artwork_movements DROP FOREIGN KEY `' . $constraint . '`');
        }
        if (schema_index_exists($pdo, 'artwork_movements', $constraint)) {
            $pdo->exec('ALTER TABLE artwork_movements DROP INDEX `' . $constraint . '`');
        }
    }
    if (!schema_index_exists($pdo, 'artwork_movements', 'idx_movement_tenant_from')) {
        $pdo->exec('ALTER TABLE artwork_movements ADD INDEX idx_movement_tenant_from (studio_id, from_location_id)');
    }
    if (!schema_index_exists($pdo, 'artwork_movements', 'idx_movement_tenant_to')) {
        $pdo->exec('ALTER TABLE artwork_movements ADD INDEX idx_movement_tenant_to (studio_id, to_location_id)');
    }

    $pdo->exec(
        'ALTER TABLE artwork_movements ADD CONSTRAINT fk_movement_artwork
         FOREIGN KEY (studio_id, artwork_id)
         REFERENCES artworks (studio_id, id) ON DELETE CASCADE'
    );
    $pdo->exec(
        'ALTER TABLE artwork_movements ADD CONSTRAINT fk_movement_from_location
         FOREIGN KEY (studio_id, from_location_id)
         REFERENCES locations (studio_id, id) ON DELETE RESTRICT'
    );
    $pdo->exec(
        'ALTER TABLE artwork_movements ADD CONSTRAINT fk_movement_to_location
         FOREIGN KEY (studio_id, to_location_id)
         REFERENCES locations (studio_id, id) ON DELETE RESTRICT'
    );
    record_migration($pdo, $migrationId);
}

function create_initial_account(PDO $pdo, array $input): void
{
    $now = gmdate('Y-m-d H:i:s');
    $pdo->beginTransaction();

    try {
        $user = $pdo->prepare(
            'INSERT INTO users (email, password_hash, display_name, status, created_at, updated_at)
             VALUES (:email, :password_hash, :display_name, :status, :created_at, :updated_at)'
        );
        $user->execute([
            'email' => strtolower(trim((string) $input['email'])),
            'password_hash' => password_hash((string) $input['password'], PASSWORD_DEFAULT),
            'display_name' => trim((string) $input['display_name']),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = (int) $pdo->lastInsertId();

        $slug = studio_slug((string) $input['studio_name']);
        $studio = $pdo->prepare(
            'INSERT INTO studios (owner_user_id, name, slug, country_code, currency_code, status, created_at, updated_at)
             VALUES (:owner_user_id, :name, :slug, :country_code, :currency_code, :status, :created_at, :updated_at)'
        );
        $studio->execute([
            'owner_user_id' => $userId,
            'name' => trim((string) $input['studio_name']),
            'slug' => $slug,
            'country_code' => 'US',
            'currency_code' => 'USD',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $studioId = (int) $pdo->lastInsertId();

        $membership = $pdo->prepare(
            'INSERT INTO studio_memberships (studio_id, user_id, role, created_at)
             VALUES (:studio_id, :user_id, :role, :created_at)'
        );
        $membership->execute([
            'studio_id' => $studioId,
            'user_id' => $userId,
            'role' => 'owner',
            'created_at' => $now,
        ]);

        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function studio_slug(string $name): string
{
    $slug = strtolower(trim($name));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    return ($slug !== '' ? $slug : 'studio') . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
}
