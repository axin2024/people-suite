CREATE TABLE IF NOT EXISTS store_availability (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    employment_id BIGINT UNSIGNED NOT NULL,
    starts_at BIGINT NOT NULL,
    ends_at BIGINT NOT NULL,
    UNIQUE KEY availability(group_id,company_id,employment_id,starts_at,ends_at),
    FOREIGN KEY(group_id,company_id,employment_id) REFERENCES employments(group_id,company_id,id),
    CHECK(ends_at>starts_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS store_loans (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    employment_id BIGINT UNSIGNED NOT NULL,
    home_store BIGINT UNSIGNED NOT NULL,
    receiving_store BIGINT UNSIGNED NOT NULL,
    position_id BIGINT UNSIGNED NOT NULL,
    starts_on DATE NOT NULL,
    ends_on DATE NOT NULL,
    home_share_bps INT UNSIGNED NOT NULL,
    offered_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED,
    state ENUM('offered','active','revoked') NOT NULL DEFAULT 'offered',
    UNIQUE KEY loan_scope(group_id,company_id,id),
    KEY loan_lookup(group_id,company_id,employment_id,receiving_store,position_id,starts_on,ends_on),
    FOREIGN KEY(group_id,company_id,home_store) REFERENCES departments(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,receiving_store) REFERENCES departments(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,position_id) REFERENCES positions(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,employment_id) REFERENCES employments(group_id,company_id,id),
    FOREIGN KEY(group_id,offered_by) REFERENCES accounts(group_id,id),
    FOREIGN KEY(group_id,approved_by) REFERENCES accounts(group_id,id),
    CHECK(home_store<>receiving_store AND ends_on>=starts_on AND home_share_bps<=10000)
) ENGINE=InnoDB;

ALTER TABLE store_slots ADD COLUMN loan_id BIGINT UNSIGNED,
    ADD FOREIGN KEY(group_id,company_id,loan_id) REFERENCES store_loans(group_id,company_id,id);
