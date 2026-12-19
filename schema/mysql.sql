-- codeit/payment 2.0 schema for MySQL / MariaDB.
-- Foreign keys to your `user` table are left to the application.

CREATE TABLE `subscriptionPlan` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `typeId` int unsigned NOT NULL,
  `price` decimal(9,2) NOT NULL DEFAULT 0,
  `period` enum('month','year') NOT NULL DEFAULT 'month',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `coupon` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(100) DEFAULT NULL,
  `name` varchar(45) DEFAULT NULL COMMENT 'the code users enter',
  `description` text NOT NULL,
  `firstTimeOnly` tinyint unsigned DEFAULT NULL,
  `start` int unsigned DEFAULT NULL,
  `end` int unsigned DEFAULT NULL,
  `times` int unsigned DEFAULT NULL COMMENT 'usage limit, NULL for unlimited',
  `timesUsed` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `coupon_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `couponPrice` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `couponId` int unsigned NOT NULL,
  `planId` int unsigned DEFAULT NULL,
  `periods` int unsigned NOT NULL DEFAULT 1 COMMENT 'number of discounted periods',
  `discount` decimal(9,2) NOT NULL,
  `discountType` enum('percent','amount') NOT NULL DEFAULT 'percent',
  `isActive` tinyint unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `couponPrice_coupon` (`couponId`),
  CONSTRAINT `fk_couponPrice_coupon` FOREIGN KEY (`couponId`) REFERENCES `coupon` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_couponPrice_plan` FOREIGN KEY (`planId`) REFERENCES `subscriptionPlan` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `subscription` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `userId` int unsigned NOT NULL,
  `start` int unsigned NOT NULL,
  `couponId` int unsigned DEFAULT NULL,
  `paidUntil` int unsigned NOT NULL,
  `invoicedUntil` int unsigned DEFAULT NULL,
  `plan` int unsigned NOT NULL,
  `amount` decimal(9,2) NOT NULL,
  `price` decimal(9,2) NOT NULL,
  `period` int NOT NULL DEFAULT 0 COMMENT 'current period number',
  `status` enum('new','ok','cancelled','overdue','suspended') NOT NULL DEFAULT 'new',
  `couponChanged` int unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `subscription_user` (`userId`),
  KEY `subscription_status` (`status`, `invoicedUntil`),
  CONSTRAINT `fk_subscription_coupon` FOREIGN KEY (`couponId`) REFERENCES `coupon` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_subscription_plan` FOREIGN KEY (`plan`) REFERENCES `subscriptionPlan` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `invoice` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `created` int unsigned NOT NULL,
  `paid` int unsigned DEFAULT NULL,
  `status` enum('new','pending','fail','paid','fullRefund','partialRefund') NOT NULL DEFAULT 'new',
  `amount` decimal(9,2) NOT NULL,
  `refund` decimal(9,2) NOT NULL DEFAULT 0,
  `subscription` int unsigned DEFAULT NULL,
  `period` int unsigned DEFAULT 1,
  `paidWithCardLast4Digits` char(4) DEFAULT NULL,
  `couponText` text,
  `couponValue` decimal(9,2) DEFAULT NULL,
  `userId` int unsigned DEFAULT NULL,
  `description` varchar(100) DEFAULT 'Subscription',
  PRIMARY KEY (`id`),
  KEY `invoice_subscription` (`subscription`),
  KEY `invoice_user` (`userId`),
  CONSTRAINT `fk_invoice_subscription` FOREIGN KEY (`subscription`) REFERENCES `subscription` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `transaction` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `invoiceId` int unsigned DEFAULT NULL,
  `paymentMethod` enum('PayPal','AuthorizeNet','eWay') NOT NULL DEFAULT 'PayPal',
  `txnNumber` varchar(60) NOT NULL,
  `authCode` varchar(60) DEFAULT NULL,
  `type` enum('Completed','Refunded') NOT NULL DEFAULT 'Completed',
  `paymentFee` decimal(9,2) DEFAULT NULL,
  `amount` decimal(9,2) NOT NULL COMMENT 'negative for refunds',
  `created` int unsigned NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'USD',
  PRIMARY KEY (`id`),
  KEY `transaction_invoice` (`invoiceId`),
  KEY `transaction_txn` (`txnNumber`),
  CONSTRAINT `fk_transaction_invoice` FOREIGN KEY (`invoiceId`) REFERENCES `invoice` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Saved cards, one table per gateway you use. id = user id (one card per user).
CREATE TABLE `authorizeNetCIM` (
  `id` int unsigned NOT NULL,
  `userId` int unsigned NOT NULL,
  `expires` int unsigned NOT NULL,
  `cardType` varchar(10) DEFAULT NULL,
  `cardNumber` varchar(19) NOT NULL COMMENT 'masked',
  `cardExpireMonth` char(2) NOT NULL,
  `cardExpireYear` smallint unsigned NOT NULL,
  `customerProfileId` varchar(20) NOT NULL,
  `token` varchar(45) NOT NULL COMMENT 'payment profile id',
  `name` varchar(60) DEFAULT NULL,
  `address` varchar(100) DEFAULT NULL,
  `address2` varchar(100) DEFAULT NULL,
  `city` varchar(50) DEFAULT NULL,
  `state` varchar(40) DEFAULT NULL,
  `zip` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `authorizeNetCIM_user` (`userId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `eWayToken` (
  `id` int unsigned NOT NULL,
  `userId` int unsigned NOT NULL,
  `expires` int unsigned NOT NULL,
  `cardType` varchar(10) DEFAULT NULL,
  `cardNumber` varchar(19) NOT NULL COMMENT 'masked',
  `cardExpireMonth` char(2) NOT NULL,
  `cardExpireYear` smallint unsigned NOT NULL,
  `token` varchar(45) NOT NULL COMMENT 'TokenCustomerID',
  `name` varchar(60) DEFAULT NULL,
  `address` varchar(100) DEFAULT NULL,
  `address2` varchar(100) DEFAULT NULL,
  `city` varchar(50) DEFAULT NULL,
  `state` varchar(40) DEFAULT NULL,
  `zip` varchar(40) DEFAULT NULL,
  `country` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `eWayToken_user` (`userId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `PayPalVault` (
  `id` int unsigned NOT NULL,
  `userId` int unsigned NOT NULL,
  `expires` int unsigned NOT NULL,
  `cardType` varchar(10) DEFAULT NULL,
  `cardNumber` varchar(19) NOT NULL COMMENT 'masked',
  `cardExpireMonth` char(2) NOT NULL,
  `cardExpireYear` smallint unsigned NOT NULL,
  `token` varchar(45) NOT NULL COMMENT 'vault credit card id',
  `name` varchar(60) DEFAULT NULL,
  `address` varchar(100) DEFAULT NULL,
  `address2` varchar(100) DEFAULT NULL,
  `city` varchar(50) DEFAULT NULL,
  `state` varchar(40) DEFAULT NULL,
  `zip` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `PayPalVault_user` (`userId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
