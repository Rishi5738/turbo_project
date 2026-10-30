-- Biometric attendance integration: raw punch log from the device.
-- Run this once (phpMyAdmin > SQL tab, or `mysql -u root turboproject2 < biometric_migration.sql`).

CREATE TABLE IF NOT EXISTS `biometric_punches` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `deviceSn` VARCHAR(40) NOT NULL DEFAULT '',
  `bioUserId` VARCHAR(40) NOT NULL,
  `punchTime` DATETIME NOT NULL,
  `verifyMode` TINYINT DEFAULT NULL,
  `inOutState` TINYINT DEFAULT NULL,
  `direction` ENUM('in','out') DEFAULT NULL,
  `empId` VARCHAR(40) DEFAULT NULL,
  `companyId` VARCHAR(20) DEFAULT NULL,
  `processed` TINYINT(1) NOT NULL DEFAULT 0,
  `createdAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_punch` (`deviceSn`, `bioUserId`, `punchTime`),
  KEY `idx_bio_user` (`bioUserId`),
  KEY `idx_emp_date` (`empId`, `punchTime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Outbound command queue: lets the app push data TO the device (e.g. enroll an employee's
-- name/PIN) via the same ADMS channel — the device polls api/adms/getrequest.php and we
-- hand it any 'pending' rows here, then mark them from api/adms/devicecmd.php's ack.
CREATE TABLE IF NOT EXISTS `biometric_commands` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `deviceSn` VARCHAR(40) NOT NULL DEFAULT '',
  `command` TEXT NOT NULL,
  `status` ENUM('pending','sent','done','failed') NOT NULL DEFAULT 'pending',
  `empId` VARCHAR(40) DEFAULT NULL,
  `createdAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `sentAt` DATETIME DEFAULT NULL,
  `ackAt` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Known physical scanners, auto-registered the first time a device talks to api/adms/cdata.php,
-- editable from Attendance > Manage Devices. Connected/Disconnected is derived from lastSyncAt.
CREATE TABLE IF NOT EXISTS `biometric_devices` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL DEFAULT '',
  `deviceSn` VARCHAR(40) NOT NULL,
  `ip` VARCHAR(45) DEFAULT '',
  `port` INT DEFAULT 4370,
  `location` VARCHAR(100) DEFAULT '',
  `companyId` VARCHAR(20) DEFAULT '',
  `lastSyncAt` DATETIME DEFAULT NULL,
  `createdAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_sn` (`deviceSn`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
