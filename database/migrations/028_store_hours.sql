CREATE TABLE IF NOT EXISTS store_hour_rates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    position_id BIGINT UNSIGNED NOT NULL,
    starts_on DATE NOT NULL,
    hourly_minor BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    UNIQUE KEY store_rate_date(group_id,company_id,position_id,starts_on),
    UNIQUE KEY store_rate_scope(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,position_id) REFERENCES positions(group_id,company_id,id),
    FOREIGN KEY(group_id,created_by) REFERENCES accounts(group_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS store_time_corrections (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    shift_id BIGINT UNSIGNED NOT NULL,
    seq INT UNSIGNED NOT NULL,
    attendance_version INT UNSIGNED NOT NULL,
    actual_in BIGINT NOT NULL,
    actual_out BIGINT NOT NULL,
    reason VARCHAR(600) NOT NULL,
    submitted_by BIGINT UNSIGNED NOT NULL,
    state ENUM('pending','approved','replaced') NOT NULL DEFAULT 'pending',
    UNIQUE KEY correction_version(group_id,company_id,shift_id,seq),
    UNIQUE KEY correction_scope(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,shift_id) REFERENCES shifts(group_id,company_id,id),
    FOREIGN KEY(group_id,submitted_by) REFERENCES accounts(group_id,id),
    CHECK(actual_out>actual_in AND actual_out-actual_in<=86400)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS store_time_reviews (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    slot_id BIGINT UNSIGNED NOT NULL,
    shift_id BIGINT UNSIGNED NOT NULL,
    employment_id BIGINT UNSIGNED NOT NULL,
    workday DATE NOT NULL,
    revision INT UNSIGNED NOT NULL,
    attendance_version INT UNSIGNED NOT NULL,
    watermark BIGINT UNSIGNED NOT NULL,
    correction_id BIGINT UNSIGNED,
    worked_minutes INT UNSIGNED NOT NULL,
    home_store BIGINT UNSIGNED NOT NULL,
    receiving_store BIGINT UNSIGNED NOT NULL,
    home_share_bps INT UNSIGNED NOT NULL,
    rate_id BIGINT UNSIGNED NOT NULL,
    hourly_minor BIGINT UNSIGNED NOT NULL,
    currency CHAR(3) CHARACTER SET ascii NOT NULL,
    reviewer_id BIGINT UNSIGNED NOT NULL,
    reason VARCHAR(600) NOT NULL,
    approved_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY review_seq(group_id,company_id,shift_id,revision),
    UNIQUE KEY review_scope(group_id,company_id,id),
    UNIQUE KEY correction_once(group_id,company_id,correction_id),
    FOREIGN KEY(group_id,company_id,slot_id) REFERENCES store_slots(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,shift_id) REFERENCES shifts(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,employment_id) REFERENCES employments(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,correction_id) REFERENCES store_time_corrections(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,rate_id) REFERENCES store_hour_rates(group_id,company_id,id),
    FOREIGN KEY(group_id,reviewer_id) REFERENCES accounts(group_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS store_cost_entries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    review_id BIGINT UNSIGNED NOT NULL,
    shift_id BIGINT UNSIGNED NOT NULL,
    original_entry_id BIGINT UNSIGNED,
    source_period DATE NOT NULL,
    posting_period DATE NOT NULL,
    home_minor BIGINT NOT NULL,
    receiving_minor BIGINT NOT NULL,
    posted_by BIGINT UNSIGNED NOT NULL,
    posted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY posted_review(group_id,company_id,review_id),
    UNIQUE KEY posting_scope(group_id,company_id,id),
    KEY posting_month(group_id,company_id,posting_period,id),
    FOREIGN KEY(group_id,company_id,review_id) REFERENCES store_time_reviews(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,shift_id) REFERENCES shifts(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,original_entry_id) REFERENCES store_cost_entries(group_id,company_id,id),
    FOREIGN KEY(group_id,posted_by) REFERENCES accounts(group_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS store_trial_costs (
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    trial_id BIGINT UNSIGNED NOT NULL,
    entry_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY(group_id,company_id,trial_id,entry_id),
    FOREIGN KEY(group_id,company_id,trial_id) REFERENCES payroll_trials(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,entry_id) REFERENCES store_cost_entries(group_id,company_id,id)
) ENGINE=InnoDB;
