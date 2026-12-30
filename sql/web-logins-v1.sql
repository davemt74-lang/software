CREATE TABLE IF NOT EXISTS vp3_web_logins_v1 (
    id CHAR(32) NOT NULL PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    credential_hash CHAR(64) NOT NULL,
    previous_hash CHAR(64) DEFAULT NULL,
    previous_until BIGINT UNSIGNED DEFAULT NULL,
    password_revision CHAR(64) NOT NULL,
    device VARCHAR(32) NOT NULL,
    browser VARCHAR(32) NOT NULL,
    platform VARCHAR(32) NOT NULL,
    signed_in_at BIGINT UNSIGNED NOT NULL,
    last_seen_at BIGINT UNSIGNED NOT NULL,
    expires_at BIGINT UNSIGNED NOT NULL,
    restored_at BIGINT UNSIGNED DEFAULT NULL,
    last_active_at BIGINT UNSIGNED DEFAULT NULL,
    revoked_at BIGINT UNSIGNED DEFAULT NULL,
    revoke_reason VARCHAR(32) NOT NULL DEFAULT '',
    KEY vp3_browser_owner_v1 (user_id, revoked_at, expires_at),
    KEY vp3_browser_expiry_v1 (expires_at),
    KEY vp3_browser_revoked_v1 (revoked_at),
    CONSTRAINT vp3_browser_owner_v1 FOREIGN KEY (user_id)
        REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
