CREATE TABLE IF NOT EXISTS paystack_subscriptions (
    order_id CHAR(32) PRIMARY KEY,
    userid INT NOT NULL,
    product VARCHAR(16) NOT NULL,
    email VARCHAR(255) NOT NULL,
    plan_code VARCHAR(90) NOT NULL,
    customer_code VARCHAR(90),
    subscription_code VARCHAR(90) UNIQUE,
    access_code VARCHAR(120),
    state VARCHAR(24) NOT NULL DEFAULT 'pending',
    open_slot TINYINT DEFAULT 1,
    UNIQUE KEY one_current_subscription (userid,product,open_slot),
    KEY identify_signup (email,plan_code)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS paystack_subscription_invoices (
    reference VARCHAR(150) PRIMARY KEY,
    order_id CHAR(32) NOT NULL,
    period_end BIGINT NOT NULL
) ENGINE=InnoDB;
