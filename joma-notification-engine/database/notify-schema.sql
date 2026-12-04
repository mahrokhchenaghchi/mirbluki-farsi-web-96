-- =============================================================================
-- JOMA — موتور اعلان · اسکیمای پایگاه داده (فاز ۱ + ۲)
-- =============================================================================
-- مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۱۱
--
-- قواعد اجرا:
--   · همه CREATE TABLE IF NOT EXISTS — اجرای دوباره بی‌خطر است.
--   · هیچ ALTER روی جدول موجود. هیچ DROP. هیچ DELETE.
--   · جدول joma_notifications (موجود، بی‌استفاده) دست‌نخورده می‌ماند.
--   · utf8mb4 / InnoDB — هم‌راست با کل پروژه.
--
-- اجرا: یک‌بار در phpMyAdmin یا با
--   mysql -u USER -p DBNAME < notify-schema.sql
-- =============================================================================

-- -----------------------------------------------------------------------------
-- ۱) اعلان‌ها — جدول اصلی
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `joma_ntf_items` (
  `id`               bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`          int(10) UNSIGNED NOT NULL,
  `category`         varchar(24)  NOT NULL DEFAULT 'system',
  `kind`             varchar(64)  NOT NULL,
  `priority`         tinyint(3) UNSIGNED NOT NULL DEFAULT 3,
  `title`            varchar(190) NOT NULL,
  `body`             varchar(1000) NOT NULL DEFAULT '',
  `url`              varchar(255) NOT NULL DEFAULT '',
  `icon`             varchar(32)  NOT NULL DEFAULT '',
  `source_type`      varchar(24)  NOT NULL DEFAULT 'system',
  `source_id`        bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  `campaign_id`      bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  `dedupe_key`       varchar(120) DEFAULT NULL,
  `channels`         varchar(32)  NOT NULL DEFAULT 'inapp',
  `status`           varchar(16)  NOT NULL DEFAULT 'QUEUED',
  `scheduled_at`     datetime     DEFAULT NULL,
  `sent_at`          datetime     DEFAULT NULL,
  `expires_at`       datetime     DEFAULT NULL,
  `is_read`          tinyint(1)   NOT NULL DEFAULT 0,
  `read_at`          datetime     DEFAULT NULL,
  `clicked_at`       datetime     DEFAULT NULL,
  `outcome_at`       datetime     DEFAULT NULL,
  `cancel_reason`    varchar(24)  NOT NULL DEFAULT '',
  `engagement_level` tinyint(2) UNSIGNED NOT NULL DEFAULT 0,
  `next_attempt_at`  datetime     DEFAULT NULL,
  `created_by`       int(10) UNSIGNED NOT NULL DEFAULT 0,
  `created_at`       datetime     NOT NULL,
  `updated_at`       datetime     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ntf_dedupe` (`user_id`,`dedupe_key`),
  KEY `ix_ntf_user_unread` (`user_id`,`is_read`,`id`),
  KEY `ix_ntf_due` (`status`,`scheduled_at`),
  KEY `ix_ntf_campaign` (`campaign_id`),
  KEY `ix_ntf_kind` (`kind`),
  KEY `ix_ntf_outcome` (`user_id`,`kind`,`outcome_at`),
  KEY `ix_ntf_quota` (`user_id`,`created_at`,`category`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- -----------------------------------------------------------------------------
-- ۲) ترجیحات کاربر
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `joma_ntf_prefs` (
  `user_id`    int(10) UNSIGNED NOT NULL,
  `prefs_json` text NOT NULL,
  `version`    smallint(6) NOT NULL DEFAULT 1,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- -----------------------------------------------------------------------------
-- ۳) وضعیت بلندمدت — تنزل تطبیقی + سابقهٔ دائمی S1
--    ⚠️ این جدول هرگز پاک نمی‌شود (§۷.۷.۲)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `joma_ntf_engagement` (
  `user_id`           int(10) UNSIGNED NOT NULL,
  `level`             tinyint(2) UNSIGNED NOT NULL DEFAULT 0,
  `sent_30d`          smallint(6) UNSIGNED NOT NULL DEFAULT 0,
  `ignored_30d`       smallint(6) UNSIGNED NOT NULL DEFAULT 0,
  `ignore_rate`       smallint(6) UNSIGNED NOT NULL DEFAULT 0,
  `last_action_at`    datetime DEFAULT NULL,
  `last_calc_at`      datetime DEFAULT NULL,
  `entered_level_at`  datetime DEFAULT NULL,
  `last_activity_at`  datetime DEFAULT NULL,
  `activity_7d`       tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `manual_reset_at`   datetime DEFAULT NULL,
  `quota_used`        tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `quota_week_key`    char(10) NOT NULL DEFAULT '',
  `s1_sent_at`        datetime DEFAULT NULL,
  `s1_outcome_at`     datetime DEFAULT NULL,
  `s1_state`          varchar(16) NOT NULL DEFAULT 'PENDING',
  `s1_delivery_count` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `updated_at`        datetime NOT NULL,
  PRIMARY KEY (`user_id`),
  KEY `ix_ntf_eng_level` (`level`),
  KEY `ix_ntf_eng_decay` (`level`,`entered_level_at`),
  KEY `ix_ntf_eng_s1` (`s1_state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- -----------------------------------------------------------------------------
-- ۴) اشتراک Push (فاز ۲ — ساخته می‌شود، استفاده نمی‌شود تا فاز ۲)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `joma_ntf_subscriptions` (
  `id`            bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       int(10) UNSIGNED NOT NULL,
  `endpoint_hash` char(64)     NOT NULL,
  `endpoint`      varchar(500) NOT NULL,
  `p256dh`        varchar(255) NOT NULL,
  `auth`          varchar(64)  NOT NULL,
  `ua_hash`       char(32)     NOT NULL DEFAULT '',
  `device_label`  varchar(64)  NOT NULL DEFAULT '',
  `user_agent`    varchar(255) NOT NULL DEFAULT '',
  `status`        varchar(16)  NOT NULL DEFAULT 'ACTIVE',
  `fail_count`    tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `created_at`    datetime     NOT NULL,
  `last_seen_at`  datetime     DEFAULT NULL,
  `revoked_at`    datetime     DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ntf_sub_endpoint` (`endpoint_hash`),
  KEY `ix_ntf_sub_user` (`user_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- -----------------------------------------------------------------------------
-- ۵) لاگ تحویل
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `joma_ntf_deliveries` (
  `id`               bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `notification_id`  bigint(20) UNSIGNED NOT NULL,
  `user_id`          int(10) UNSIGNED NOT NULL,
  `subscription_id`  bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  `channel`          varchar(16)  NOT NULL,
  `result`           varchar(16)  NOT NULL,
  `http_code`        smallint(6)  NOT NULL DEFAULT 0,
  `error`            varchar(255) NOT NULL DEFAULT '',
  `attempt`          tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
  `next_attempt_at`  datetime     DEFAULT NULL,
  `created_at`       datetime     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ntf_del_notif` (`notification_id`),
  KEY `ix_ntf_del_retry` (`result`,`next_attempt_at`),
  KEY `ix_ntf_del_channel` (`channel`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- -----------------------------------------------------------------------------
-- ۶) کمپین مدیر
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `joma_ntf_campaigns` (
  `id`            bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`         varchar(190) NOT NULL,
  `body`          varchar(1000) NOT NULL DEFAULT '',
  `category`      varchar(24)  NOT NULL DEFAULT 'system',
  `priority`      tinyint(3) UNSIGNED NOT NULL DEFAULT 3,
  `url`           varchar(255) NOT NULL DEFAULT '',
  `target_type`   varchar(16)  NOT NULL DEFAULT 'single',
  `target_json`   text         NOT NULL,
  `target_count`  int(10) UNSIGNED NOT NULL DEFAULT 0,
  `created_count` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `status`        varchar(16)  NOT NULL DEFAULT 'DRAFT',
  `scheduled_at`  datetime     DEFAULT NULL,
  `started_at`    datetime     DEFAULT NULL,
  `finished_at`   datetime     DEFAULT NULL,
  `created_by`    int(10) UNSIGNED NOT NULL,
  `created_at`    datetime     NOT NULL,
  `updated_at`    datetime     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ntf_camp_status` (`status`,`scheduled_at`),
  KEY `ix_ntf_camp_creator` (`created_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- -----------------------------------------------------------------------------
-- ۷) حسابرسی مدیر
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `joma_ntf_admin_log` (
  `id`            bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_user_id` int(10) UNSIGNED NOT NULL,
  `action`        varchar(32)  NOT NULL,
  `campaign_id`   bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  `target_type`   varchar(16)  NOT NULL DEFAULT '',
  `target_count`  int(10) UNSIGNED NOT NULL DEFAULT 0,
  `note`          varchar(255) NOT NULL DEFAULT '',
  `ip`            varchar(45)  NOT NULL DEFAULT '',
  `created_at`    datetime     NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ntf_log_admin` (`admin_user_id`,`created_at`),
  KEY `ix_ntf_log_action` (`action`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- =============================================================================
-- پایان — ۷ جدول. هیچ داده‌ای حذف نمی‌شود.
-- =============================================================================
