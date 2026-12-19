-- From 1.x / 0.x to 2.0 (MySQL / MariaDB). Back up first.
ALTER TABLE `transaction` MODIFY `paymentMethod` enum('PayPal','AuthorizeNet','eWay') NOT NULL DEFAULT 'PayPal';
ALTER TABLE `invoice` MODIFY `paidWithCardLast4Digits` char(4) DEFAULT NULL;
