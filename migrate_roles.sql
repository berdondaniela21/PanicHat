-- Run ONCE on a database created before the role rename (phpMyAdmin > panic_hat > SQL).
-- Old admin -> supervisor, old supervisor -> worker, technician accounts and the workers table are removed.
USE `panic_hat`;
ALTER TABLE `users` MODIFY `role` enum('admin','supervisor','worker','technician') NOT NULL;
UPDATE `users` SET `role` = 'worker' WHERE `role` = 'supervisor';
UPDATE `users` SET `role` = 'supervisor' WHERE `role` = 'admin';
-- technician accounts (only safe if they own no alerts/notifications you want to keep)
DELETE FROM `notifications` WHERE `user_id` IN (SELECT `id` FROM `users` WHERE `role` = 'technician');
DELETE FROM `workers` WHERE 1;
DELETE FROM `users` WHERE `role` = 'technician';
ALTER TABLE `alerts` DROP FOREIGN KEY `alerts_ibfk_1`;
ALTER TABLE `alerts` DROP KEY `worker_id`, DROP COLUMN `worker_id`;
DROP TABLE IF EXISTS `workers`;
ALTER TABLE `users` MODIFY `role` enum('supervisor','worker') NOT NULL;
