-- Run explicitly in an isolated MySQL >=8.4 domain database after installing the Outbox schema.
CREATE TABLE example_records (
    id BIGINT PRIMARY KEY,
    processed_count BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE example_receipts (
    job_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    record_id BIGINT NOT NULL
) ENGINE=InnoDB;
