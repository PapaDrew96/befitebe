CREATE TABLE auth_sessions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    device_name VARCHAR(100) NOT NULL DEFAULT 'pwa',
    last_used_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    idle_expires_at DATETIME NOT NULL,
    absolute_expires_at DATETIME NOT NULL,
    revoked_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_auth_sessions_user (user_id),
    KEY idx_auth_sessions_idle (idle_expires_at),
    KEY idx_auth_sessions_expiry (absolute_expires_at),
    KEY idx_auth_sessions_revoked (revoked_at),
    CONSTRAINT fk_auth_sessions_user
        FOREIGN KEY (user_id)
        REFERENCES users (id)
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_refresh_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    auth_session_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_auth_refresh_token_hash (token_hash),
    KEY idx_auth_refresh_session (auth_session_id),
    KEY idx_auth_refresh_expiry (expires_at),
    CONSTRAINT fk_auth_refresh_session
        FOREIGN KEY (auth_session_id)
        REFERENCES auth_sessions (id)
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

ALTER TABLE api_tokens
    ADD COLUMN auth_session_id BIGINT UNSIGNED
        DEFAULT NULL AFTER user_id,
    ADD KEY idx_api_tokens_auth_session (auth_session_id),
    ADD CONSTRAINT fk_api_tokens_auth_session
        FOREIGN KEY (auth_session_id)
        REFERENCES auth_sessions (id)
        ON DELETE CASCADE;

ALTER TABLE web_push_subscriptions
    ADD COLUMN auth_session_id BIGINT UNSIGNED
        DEFAULT NULL AFTER user_id,
    ADD KEY idx_web_push_auth_session (auth_session_id),
    ADD CONSTRAINT fk_web_push_auth_session
        FOREIGN KEY (auth_session_id)
        REFERENCES auth_sessions (id)
        ON DELETE CASCADE;
