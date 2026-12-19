-- SQLite version of schema/mysql.sql for the integration tests.
CREATE TABLE subscriptionPlan (id INTEGER PRIMARY KEY AUTOINCREMENT, typeId INTEGER NOT NULL DEFAULT 1,
    price NUMERIC NOT NULL DEFAULT 0, period TEXT NOT NULL DEFAULT 'month' CHECK (period IN ('month', 'year')));
CREATE TABLE coupon (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, name TEXT UNIQUE, description TEXT NOT NULL DEFAULT '',
    firstTimeOnly INTEGER, start INTEGER, "end" INTEGER, times INTEGER, timesUsed INTEGER NOT NULL DEFAULT 0);
CREATE TABLE couponPrice (id INTEGER PRIMARY KEY AUTOINCREMENT, couponId INTEGER NOT NULL, planId INTEGER,
    periods INTEGER NOT NULL DEFAULT 1, discount NUMERIC NOT NULL,
    discountType TEXT NOT NULL DEFAULT 'percent' CHECK (discountType IN ('percent', 'amount')),
    isActive INTEGER NOT NULL DEFAULT 1);
CREATE TABLE subscription (id INTEGER PRIMARY KEY AUTOINCREMENT, userId INTEGER NOT NULL, start INTEGER NOT NULL,
    couponId INTEGER, paidUntil INTEGER NOT NULL, invoicedUntil INTEGER, plan INTEGER NOT NULL,
    amount NUMERIC NOT NULL, price NUMERIC NOT NULL, period INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'new' CHECK (status IN ('new', 'ok', 'cancelled', 'overdue', 'suspended')),
    couponChanged INTEGER);
CREATE TABLE invoice (id INTEGER PRIMARY KEY AUTOINCREMENT, created INTEGER NOT NULL, paid INTEGER,
    status TEXT NOT NULL DEFAULT 'new' CHECK (status IN ('new', 'pending', 'fail', 'paid', 'fullRefund', 'partialRefund')),
    amount NUMERIC NOT NULL, refund NUMERIC NOT NULL DEFAULT 0, subscription INTEGER, period INTEGER DEFAULT 1,
    paidWithCardLast4Digits TEXT, couponText TEXT, couponValue NUMERIC, userId INTEGER,
    description TEXT DEFAULT 'Subscription');
CREATE TABLE "transaction" (id INTEGER PRIMARY KEY AUTOINCREMENT, invoiceId INTEGER,
    paymentMethod TEXT NOT NULL DEFAULT 'PayPal' CHECK (paymentMethod IN ('PayPal', 'AuthorizeNet', 'eWay')),
    txnNumber TEXT NOT NULL, authCode TEXT,
    type TEXT NOT NULL DEFAULT 'Completed' CHECK (type IN ('Completed', 'Refunded')),
    paymentFee NUMERIC, amount NUMERIC NOT NULL, created INTEGER NOT NULL, currency TEXT NOT NULL DEFAULT 'USD');
CREATE TABLE authorizeNetCIM (id INTEGER PRIMARY KEY, userId INTEGER NOT NULL, expires INTEGER NOT NULL, cardType TEXT,
    cardNumber TEXT NOT NULL, cardExpireMonth TEXT NOT NULL, cardExpireYear INTEGER NOT NULL,
    customerProfileId TEXT NOT NULL, token TEXT NOT NULL, name TEXT, address TEXT, address2 TEXT, city TEXT,
    state TEXT, zip TEXT);
CREATE TABLE eWayToken (id INTEGER PRIMARY KEY, userId INTEGER NOT NULL, expires INTEGER NOT NULL, cardType TEXT,
    cardNumber TEXT NOT NULL, cardExpireMonth TEXT NOT NULL, cardExpireYear INTEGER NOT NULL, token TEXT NOT NULL,
    name TEXT, address TEXT, address2 TEXT, city TEXT, state TEXT, zip TEXT, country TEXT);
CREATE TABLE PayPalVault (id INTEGER PRIMARY KEY, userId INTEGER NOT NULL, expires INTEGER NOT NULL, cardType TEXT,
    cardNumber TEXT NOT NULL, cardExpireMonth TEXT NOT NULL, cardExpireYear INTEGER NOT NULL, token TEXT NOT NULL,
    name TEXT, address TEXT, address2 TEXT, city TEXT, state TEXT, zip TEXT);
