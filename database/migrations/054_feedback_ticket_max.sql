CREATE TABLE IF NOT EXISTS feedback_ticket_max_deliveries (
    ticket_id BIGINT UNSIGNED PRIMARY KEY,
    activation CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status ENUM('queued','sending','accepted','failed','uncertain') NOT NULL DEFAULT 'queued',
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    available_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    remote_id VARCHAR(200) NULL,
    result_code VARCHAR(64) CHARACTER SET ascii NULL,
    KEY feedback_ticket_max_pending (activation, status, available_at, ticket_id),
    CONSTRAINT feedback_ticket_max_ticket FOREIGN KEY (ticket_id) REFERENCES feedback_tickets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
