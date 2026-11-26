CREATE TABLE IF NOT EXISTS products (
    id INT NOT NULL PRIMARY KEY,
    product_code VARCHAR(255) NULL,
    category VARCHAR(255) NULL,
    name VARCHAR(255) NULL,
    price DECIMAL(12,2) NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS product_versions (
    product_id INT NOT NULL PRIMARY KEY,
    version BIGINT UNSIGNED NOT NULL DEFAULT 1,
    CONSTRAINT fk_product_versions_product
        FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS replication_events (
    event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    product_id INT NOT NULL,
    target_node TINYINT UNSIGNED NOT NULL,
    version BIGINT UNSIGNED NOT NULL,
    product_code VARCHAR(255) NULL,
    category VARCHAR(255) NULL,
    name VARCHAR(255) NULL,
    price DECIMAL(12,2) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_replication_target (target_node, event_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS replication_outbox (
    event_id BIGINT UNSIGNED NOT NULL,
    target_node TINYINT UNSIGNED NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    delivered_at TIMESTAMP NULL,
    PRIMARY KEY (event_id, target_node),
    CONSTRAINT fk_outbox_event
        FOREIGN KEY (event_id) REFERENCES replication_events(event_id)
) ENGINE=InnoDB;
