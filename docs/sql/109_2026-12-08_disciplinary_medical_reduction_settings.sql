CREATE TABLE IF NOT EXISTS disciplinary_medical_reduction_settings (
    reduction_type VARCHAR(40) NOT NULL,
    reduction_points INT UNSIGNED NOT NULL DEFAULT 0,
    updated_by INT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (reduction_type),
    KEY idx_dmrs_updated_by (updated_by),
    CONSTRAINT fk_dmrs_updated_by
        FOREIGN KEY (updated_by) REFERENCES user_rh (id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS disciplinary_medical_reduction_settings_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reduction_type VARCHAR(40) NOT NULL,
    old_points INT UNSIGNED NOT NULL,
    new_points INT UNSIGNED NOT NULL,
    changed_by INT NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_dmrs_audit_type_date (reduction_type, changed_at),
    KEY idx_dmrs_audit_changed_by (changed_by),
    CONSTRAINT fk_dmrs_audit_changed_by
        FOREIGN KEY (changed_by) REFERENCES user_rh (id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO disciplinary_medical_reduction_settings
    (reduction_type, reduction_points)
VALUES
    ('social_service', 2),
    ('assistant_minor', 2),
    ('assistant_major', 4),
    ('dpjp_minor', 6),
    ('dpjp_major', 8);
