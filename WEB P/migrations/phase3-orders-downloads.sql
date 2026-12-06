-- Back up the database before running this migration.
-- Run once after the Phase 2 migration on an existing installation.
ALTER TABLE orders
    ADD COLUMN checkout_key CHAR(64) NULL UNIQUE,
    ADD COLUMN approval_url VARCHAR(1000) NULL,
    ADD INDEX idx_orders_payment_status_created(payment_status,created_at),
    ADD INDEX idx_orders_provider_order(provider_order_id),
    ADD INDEX idx_orders_provider_capture(provider_capture_id);

CREATE TABLE payment_webhook_events(
    provider_event_id VARCHAR(190) PRIMARY KEY,
    event_type VARCHAR(100) NOT NULL,
    provider_order_id VARCHAR(190) NULL,
    provider_capture_id VARCHAR(190) NULL,
    order_id BIGINT NULL,
    processing_status ENUM('processed','ignored') NOT NULL,
    received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_payment_webhook_order(order_id),
    CONSTRAINT fk_payment_webhook_order FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE SET NULL
);

CREATE TABLE download_events(
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    source_download_id BIGINT NULL UNIQUE,
    order_id BIGINT NULL,
    product_id INT NULL,
    customer_email VARCHAR(190) NULL,
    status ENUM('success','failure') NOT NULL,
    failure_reason VARCHAR(48) NULL,
    ip_hash CHAR(64) NULL,
    user_agent VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_download_events_created(created_at),
    KEY idx_download_events_order(order_id),
    KEY idx_download_events_product(product_id),
    KEY idx_download_events_email(customer_email),
    CONSTRAINT fk_download_event_order FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE SET NULL,
    CONSTRAINT fk_download_event_product FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE SET NULL
);

CREATE TABLE checkout_rate_limits(
    ip_hash CHAR(64) PRIMARY KEY,
    window_started_at DATETIME NOT NULL,
    request_count INT UNSIGNED NOT NULL DEFAULT 0,
    KEY idx_checkout_rate_window(window_started_at)
);

INSERT IGNORE INTO download_events(source_download_id,order_id,product_id,customer_email,status,created_at)
SELECT id,order_id,product_id,email,'success',downloaded_at
FROM downloads;
