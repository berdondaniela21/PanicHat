# PanicHat

# How it Works:

# For 'MySQL' tab in phpMyAdmin
For the Xampp Database 'MySQL' file

Just copy and Paste na lang guys, para 'di na kayo mahirapan.

CREATE DATABASE IF NOT EXISTS `panic_hat` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE `panic_hat`;


-- ===================== For all of accounts and workers =====================

-- lahat ng pwedeng mag-login (admin, supervisor at technician)
CREATE TABLE IF NOT EXISTS `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(32) NOT NULL,
  `name` varchar(100) NOT NULL,
  `role` enum('admin','supervisor','technician') NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `must_change` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- para sa mga hats
CREATE TABLE IF NOT EXISTS `devices` (
  `id` varchar(32) NOT NULL,
  `label` varchar(100) DEFAULT NULL,
  `secret` varchar(64) NOT NULL,
  `firmware` varchar(32) DEFAULT NULL,
  `battery` tinyint(4) DEFAULT NULL,
  `last_seen` datetime DEFAULT NULL,
  `rssi` float DEFAULT NULL,
  `snr` float DEFAULT NULL,
  `voice_status` enum('ok','down') DEFAULT NULL,
  `gateway_id` varchar(32) DEFAULT NULL,
  `last_ctr` bigint(20) NOT NULL DEFAULT 0,
  `lost_warned` tinyint(1) NOT NULL DEFAULT 0,
  `low_batt_warned` tinyint(1) NOT NULL DEFAULT 0,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- para sa mga workers, bawat isa may technician login at minsan may hat
CREATE TABLE IF NOT EXISTS `workers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `worker_code` varchar(32) NOT NULL,
  `user_id` int(11) NOT NULL,
  `worker_type` varchar(20) NOT NULL,
  `device_id` varchar(32) DEFAULT NULL,
  `assigned_area` varchar(150) DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `worker_code` (`worker_code`),
  UNIQUE KEY `user_id` (`user_id`),
  UNIQUE KEY `device_id` (`device_id`),
  CONSTRAINT `workers_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `workers_ibfk_2` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- ===================== For the alerts =====================

-- dito yung lahat ng SOS or fall alert
CREATE TABLE IF NOT EXISTS `alerts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `worker_id` int(11) DEFAULT NULL,
  `device_id` varchar(32) NOT NULL,
  `type` enum('sos','fall') NOT NULL,
  `status` enum('NEW','ESCALATED','ACKNOWLEDGED','RESPONDING','RESOLVED','FALSE_ALARM') NOT NULL,
  `triggered_at` datetime NOT NULL,
  `received_at` datetime NOT NULL,
  `visible_after` datetime NOT NULL,
  `announced` tinyint(1) NOT NULL DEFAULT 0,
  `acknowledged_at` datetime DEFAULT NULL,
  `responding_at` datetime DEFAULT NULL,
  `escalated_at` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `worker_ok_at` datetime DEFAULT NULL,
  `ack_by` int(11) DEFAULT NULL,
  `handler_id` int(11) DEFAULT NULL,
  `resolved_by` int(11) DEFAULT NULL,
  `loc_source` enum('gps','ble') DEFAULT NULL,
  `lat` double DEFAULT NULL,
  `lon` double DEFAULT NULL,
  `room` varchar(100) DEFAULT NULL,
  `loc_time` datetime DEFAULT NULL,
  `impact_g` float DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_alerts_status` (`status`),
  KEY `idx_alerts_triggered` (`triggered_at`),
  KEY `worker_id` (`worker_id`),
  KEY `ack_by` (`ack_by`),
  KEY `handler_id` (`handler_id`),
  KEY `resolved_by` (`resolved_by`),
  CONSTRAINT `alerts_ibfk_1` FOREIGN KEY (`worker_id`) REFERENCES `workers` (`id`),
  CONSTRAINT `alerts_ibfk_2` FOREIGN KEY (`ack_by`) REFERENCES `users` (`id`),
  CONSTRAINT `alerts_ibfk_3` FOREIGN KEY (`handler_id`) REFERENCES `users` (`id`),
  CONSTRAINT `alerts_ibfk_4` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- para sa timeline ng bawat alert (ano nangyari at kailan)
CREATE TABLE IF NOT EXISTS `alert_events` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `alert_id` int(11) NOT NULL,
  `time` datetime NOT NULL,
  `event` varchar(150) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `detail` varchar(500) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_alert_events_alert` (`alert_id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `alert_events_ibfk_1` FOREIGN KEY (`alert_id`) REFERENCES `alerts` (`id`),
  CONSTRAINT `alert_events_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- dito naman yung notes na sinusulat ng staff sa alert
CREATE TABLE IF NOT EXISTS `alert_notes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `alert_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `time` datetime NOT NULL,
  `text` text NOT NULL,
  PRIMARY KEY (`id`),
  KEY `alert_id` (`alert_id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `alert_notes_ibfk_1` FOREIGN KEY (`alert_id`) REFERENCES `alerts` (`id`),
  CONSTRAINT `alert_notes_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- para sa kung sino yung na-inform pag walang sumagot sa alert on time
CREATE TABLE IF NOT EXISTS `escalations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `alert_id` int(11) NOT NULL,
  `recipient_id` int(11) DEFAULT NULL,
  `time_sent` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `alert_id` (`alert_id`),
  KEY `recipient_id` (`recipient_id`),
  CONSTRAINT `escalations_ibfk_1` FOREIGN KEY (`alert_id`) REFERENCES `alerts` (`id`),
  CONSTRAINT `escalations_ibfk_2` FOREIGN KEY (`recipient_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ang notifications na nakikita ng bawat user
CREATE TABLE IF NOT EXISTS `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `time` datetime NOT NULL,
  `kind` varchar(20) NOT NULL,
  `text` varchar(500) NOT NULL,
  `alert_id` int(11) DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_notifications_user` (`user_id`,`is_read`),
  CONSTRAINT `notifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- ===================== For the location at map =====================

-- kung nasaan yung bawat hat (GPS pag outside, BLE beacon pag inside basta ganorn)
CREATE TABLE IF NOT EXISTS `locations` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `device_id` varchar(32) NOT NULL,
  `source` enum('gps','ble') NOT NULL,
  `lat` double DEFAULT NULL,
  `lon` double DEFAULT NULL,
  `beacon_id` varchar(64) DEFAULT NULL,
  `room` varchar(100) DEFAULT NULL,
  `time` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_locations_device_time` (`device_id`,`time`),
  CONSTRAINT `locations_ibfk_1` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- para sa BLE beacons at kung saang room sila naka-stay
CREATE TABLE IF NOT EXISTS `beacons` (
  `id` varchar(64) NOT NULL,
  `room_name` varchar(100) NOT NULL,
  `x` float DEFAULT NULL,
  `y` float DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- ===================== For the gateway =====================

-- para sa LoRa gateways na nagpapasa ng messages ng hats papunta sa server
CREATE TABLE IF NOT EXISTS `gateways` (
  `id` varchar(32) NOT NULL,
  `source` varchar(60) DEFAULT NULL,
  `last_seen` datetime DEFAULT NULL,
  `packets` int(11) NOT NULL DEFAULT 0,
  `rejected` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- dito naman yung messages na na-reject at kung bakit
CREATE TABLE IF NOT EXISTS `packet_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `time` datetime NOT NULL,
  `gateway_id` varchar(32) DEFAULT NULL,
  `device_id` varchar(32) DEFAULT NULL,
  `reason` varchar(200) NOT NULL,
  `raw` varchar(300) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- ===================== for the system =====================

-- dito yung settings na galing sa settings page (pag wala dito, default yung gagamitin)
CREATE TABLE IF NOT EXISTS `settings` (
  `key` varchar(64) NOT NULL,
  `value` text NOT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- para sa audit log (example: sino gumawa ng ano, no hiding like that)
CREATE TABLE IF NOT EXISTS `audit_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `time` datetime NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `who` varchar(32) DEFAULT NULL,
  `action` varchar(50) NOT NULL,
  `detail` varchar(1000) DEFAULT NULL,
  `ip` varchar(45) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_audit_time` (`time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- dito naman kung saan binibilang yung maling passwords para ma-lock muna saglit
CREATE TABLE IF NOT EXISTS `login_failures` (
  `key` varchar(120) NOT NULL,
  `count` int(11) NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- dito ay yung mga fake hats para sa simulator
CREATE TABLE IF NOT EXISTS `sim_hats` (
  `device_id` varchar(32) NOT NULL,
  `battery` tinyint(4) NOT NULL DEFAULT 100,
  `voice` tinyint(1) NOT NULL DEFAULT 1,
  `silent` tinyint(1) NOT NULL DEFAULT 0,
  `gps` tinyint(1) NOT NULL DEFAULT 0,
  `lat` double DEFAULT NULL,
  `lon` double DEFAULT NULL,
  `beacon_idx` int(11) NOT NULL DEFAULT 0,
  `last_frame` varchar(400) DEFAULT NULL,
  `last_sent` datetime DEFAULT NULL,
  PRIMARY KEY (`device_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

# Instructions:
- I slid some 'database.sql' file sa folder, just copy na lang po yung loob nun. Thank You!!!

