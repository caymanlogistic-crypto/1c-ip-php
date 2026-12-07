ALTER TABLE feedback_ticket_max_deliveries
    ADD COLUMN ticket_revision INT UNSIGNED NOT NULL DEFAULT 0 AFTER ticket_id,
    DROP PRIMARY KEY,
    ADD PRIMARY KEY (ticket_id, ticket_revision);
