CREATE TABLE IF NOT EXISTS feedback_tickets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    author_id BIGINT UNSIGNED NOT NULL,
    author_name VARCHAR(200) NOT NULL,
    description TEXT NOT NULL,
    source_path VARCHAR(160) NOT NULL DEFAULT '',
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status ENUM('new','in_progress','awaiting_reply','answered','review','rework','closed','accepted') NOT NULL DEFAULT 'new',
    revision INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY feedback_ticket_request (author_id, request_key),
    KEY feedback_ticket_queue (status, updated_at, id),
    KEY feedback_ticket_author_queue (author_id, updated_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS feedback_ticket_events (
    ticket_id BIGINT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    actor_name VARCHAR(200) NOT NULL,
    operation VARCHAR(16) NOT NULL,
    message TEXT NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (ticket_id, revision),
    UNIQUE KEY feedback_event_request (ticket_id, request_key),
    CONSTRAINT feedback_event_ticket FOREIGN KEY (ticket_id) REFERENCES feedback_tickets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS feedback_ticket_files (
    ticket_id BIGINT UNSIGNED NOT NULL,
    position TINYINT UNSIGNED NOT NULL,
    filename VARCHAR(180) NOT NULL,
    mime VARCHAR(100) NOT NULL,
    contents_base64 MEDIUMTEXT CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (ticket_id, position),
    CONSTRAINT feedback_file_ticket FOREIGN KEY (ticket_id) REFERENCES feedback_tickets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
