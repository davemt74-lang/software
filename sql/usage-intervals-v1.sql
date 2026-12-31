CREATE TABLE IF NOT EXISTS vp3_usage_intervals_v1 (
    login_id CHAR(32) NOT NULL,
    tab_key CHAR(24) NOT NULL,
    first_seq INT UNSIGNED NOT NULL,
    last_seq INT UNSIGNED NOT NULL,
    start_at BIGINT UNSIGNED NOT NULL,
    end_at BIGINT UNSIGNED NOT NULL,
    is_active TINYINT UNSIGNED NOT NULL DEFAULT 0,
    has_gap TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (login_id,tab_key,first_seq),
    KEY vp3_usage_expiry_v1 (end_at),
    CONSTRAINT vp3_usage_login_v1 FOREIGN KEY (login_id)
        REFERENCES vp3_web_logins_v1(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
