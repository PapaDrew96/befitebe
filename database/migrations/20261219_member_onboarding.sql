CREATE TABLE IF NOT EXISTS `member_onboarding_queue` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `email` VARCHAR(190) NOT NULL,
  `encrypted_password` TEXT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
  `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `scheduled_at` DATETIME NOT NULL,
  `processing_at` DATETIME NULL,
  `sent_at` DATETIME NULL,
  `last_error` TEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_member_onboarding_user` (`user_id`),
  UNIQUE KEY `uq_member_onboarding_email` (`email`),
  KEY `idx_member_onboarding_schedule` (`status`, `scheduled_at`),
  CONSTRAINT `fk_member_onboarding_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE,
  CONSTRAINT `chk_member_onboarding_status`
    CHECK (`status` IN ('pending','processing','sent','failed','uncertain','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
