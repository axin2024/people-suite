CREATE TABLE IF NOT EXISTS store_managers (
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    store_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY(group_id,company_id,store_id,account_id),
    FOREIGN KEY(group_id,company_id,store_id) REFERENCES departments(group_id,company_id,id),
    FOREIGN KEY(group_id,account_id) REFERENCES accounts(group_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS store_rosters (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    store_id BIGINT UNSIGNED NOT NULL,
    week_start DATE NOT NULL,
    timezone VARCHAR(64) CHARACTER SET ascii NOT NULL,
    rest_minutes INT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    state ENUM('draft','published') NOT NULL DEFAULT 'draft',
    published_at DATETIME(6),
    UNIQUE KEY roster_week(group_id,company_id,store_id,week_start),
    UNIQUE KEY roster_scope(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,store_id) REFERENCES departments(group_id,company_id,id),
    CHECK(rest_minutes<=2880)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS store_demand (
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    roster_id BIGINT UNSIGNED NOT NULL,
    position_id BIGINT UNSIGNED NOT NULL,
    starts_at BIGINT NOT NULL,
    required_count INT UNSIGNED NOT NULL,
    PRIMARY KEY(group_id,company_id,roster_id,position_id,starts_at),
    FOREIGN KEY(group_id,company_id,roster_id) REFERENCES store_rosters(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,position_id) REFERENCES positions(group_id,company_id,id),
    CHECK(required_count<=1000)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS store_slots (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    roster_id BIGINT UNSIGNED NOT NULL,
    position_id BIGINT UNSIGNED NOT NULL,
    starts_at BIGINT NOT NULL,
    ends_at BIGINT NOT NULL,
    break_minutes INT UNSIGNED NOT NULL DEFAULT 0,
    employment_id BIGINT UNSIGNED,
    shift_id BIGINT UNSIGNED,
    UNIQUE KEY store_slot_scope(group_id,company_id,id),
    UNIQUE KEY store_shift_link(group_id,company_id,shift_id),
    KEY roster_position_time(group_id,company_id,roster_id,position_id,starts_at,ends_at),
    FOREIGN KEY(group_id,company_id,roster_id) REFERENCES store_rosters(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,position_id) REFERENCES positions(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,employment_id) REFERENCES employments(group_id,company_id,id),
    FOREIGN KEY(group_id,company_id,shift_id) REFERENCES shifts(group_id,company_id,id),
    CHECK(ends_at>starts_at AND ends_at-starts_at<=86400 AND break_minutes*60<ends_at-starts_at)
) ENGINE=InnoDB;
