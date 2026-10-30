-- ─────────────────────────────────────────────────────────────────────────────
--  Biometric Service – DB migration
--  Run ONCE in phpMyAdmin > SQL tab (or mysql CLI)
--  against your turboproject2 database.
-- ─────────────────────────────────────────────────────────────────────────────

USE turboproject2;

-- 1. Add bio_user_id column to employees (maps device user-id → employee)
ALTER TABLE `employees`
  ADD COLUMN IF NOT EXISTS `bio_user_id` VARCHAR(40) DEFAULT NULL
    COMMENT 'Biometric device user-id (ZK user_id field)'
  AFTER `id`;

ALTER TABLE `employees`
  ADD UNIQUE KEY IF NOT EXISTS `uniq_bio_user` (`bio_user_id`);

-- 2. Biometric punch log (created by biometric_migration.sql — safe to re-run)
CREATE TABLE IF NOT EXISTS `biometric_punches` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `deviceSn`    VARCHAR(40)  NOT NULL DEFAULT '',
  `bioUserId`   VARCHAR(40)  NOT NULL,
  `punchTime`   DATETIME     NOT NULL,
  `verifyMode`  TINYINT      DEFAULT NULL,
  `inOutState`  TINYINT      DEFAULT NULL,
  `direction`   ENUM('in','out') DEFAULT NULL,
  `empId`       VARCHAR(40)  DEFAULT NULL,
  `companyId`   VARCHAR(20)  DEFAULT NULL,
  `processed`   TINYINT(1)   NOT NULL DEFAULT 0,
  `createdAt`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_punch` (`deviceSn`, `bioUserId`, `punchTime`),
  KEY `idx_bio_user`  (`bioUserId`),
  KEY `idx_emp_date`  (`empId`, `punchTime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 3. Device registry (also in biometric_migration.sql — safe to re-run)
CREATE TABLE IF NOT EXISTS `biometric_devices` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`       VARCHAR(100) NOT NULL DEFAULT '',
  `deviceSn`   VARCHAR(40)  NOT NULL,
  `ip`         VARCHAR(45)  DEFAULT '',
  `port`       INT          DEFAULT 4370,
  `location`   VARCHAR(100) DEFAULT '',
  `companyId`  VARCHAR(20)  DEFAULT '',
  `lastSyncAt` DATETIME     DEFAULT NULL,
  `createdAt`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_sn` (`deviceSn`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 4. Map your employees to their device user-ids
--    Replace the values below with your actual employee ids and device user-ids.
--    The device user-id is the number shown on the device screen when you enroll a finger.
--
--    UPDATE employees SET bio_user_id = '1' WHERE id = 'EMP-C1-1';
--    UPDATE employees SET bio_user_id = '2' WHERE id = 'EMP-C1-2';
--    -- ... repeat for each employee
