ALTER TABLE company_roles
    DROP CHECK company_roles_chk_1,
    ADD CONSTRAINT company_roles_chk_1 CHECK (
        role IN ('hr','recruiter','manager','payroll_maker','payroll_reviewer','employee','onboarding_support')
    );

CREATE TABLE IF NOT EXISTS hiring_funding (
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    position_id BIGINT UNSIGNED NOT NULL,
    requisition_id BIGINT UNSIGNED NOT NULL,
    request_id BIGINT UNSIGNED NOT NULL,
    approval_revision INT UNSIGNED NOT NULL,
    PRIMARY KEY (group_id,company_id,position_id,requisition_id),
    KEY ix_hiring_funding_request (group_id,company_id,request_id),
    FOREIGN KEY (group_id,company_id,position_id,requisition_id) REFERENCES requisitions (group_id,company_id,position_id,id),
    FOREIGN KEY (group_id,company_id,request_id,approval_revision) REFERENCES workforce_budget_history (group_id,company_id,request_id,revision)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS onboarding_templates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    position_id BIGINT UNSIGNED NOT NULL,
    site VARCHAR(48) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    revision INT UNSIGNED NOT NULL,
    steps JSON NOT NULL,
    UNIQUE KEY uq_onboarding_template_revision (group_id,company_id,position_id,site,revision),
    UNIQUE KEY uq_onboarding_template_scope (group_id,company_id,position_id,id),
    FOREIGN KEY (group_id,company_id,position_id) REFERENCES positions (group_id,company_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS onboarding_plans (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    position_id BIGINT UNSIGNED NOT NULL,
    offer_id BIGINT UNSIGNED NOT NULL,
    offer_version INT UNSIGNED NOT NULL,
    template_id BIGINT UNSIGNED NOT NULL,
    starts_on DATE NOT NULL,
    employee_code VARCHAR(48) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    contract_ref VARCHAR(48) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    employee_account BIGINT UNSIGNED NOT NULL,
    manager_account BIGINT UNSIGNED NOT NULL,
    support_account BIGINT UNSIGNED NULL,
    document_ref VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL,
    state ENUM('awaiting_documents','ready','effective','cancelled') NOT NULL DEFAULT 'awaiting_documents',
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    employment_id BIGINT UNSIGNED NULL,
    UNIQUE KEY uq_onboarding_plan_scope (group_id,company_id,id),
    UNIQUE KEY uq_onboarding_offer (group_id,company_id,position_id,offer_id),
    KEY ix_onboarding_due (group_id,company_id,state,starts_on,id),
    FOREIGN KEY (group_id,company_id,position_id,offer_id) REFERENCES offers (group_id,company_id,position_id,id),
    FOREIGN KEY (group_id,company_id,position_id,template_id) REFERENCES onboarding_templates (group_id,company_id,position_id,id),
    FOREIGN KEY (group_id,employee_account) REFERENCES accounts (group_id,id),
    FOREIGN KEY (group_id,manager_account) REFERENCES accounts (group_id,id),
    FOREIGN KEY (group_id,support_account) REFERENCES accounts (group_id,id),
    FOREIGN KEY (group_id,company_id,employment_id) REFERENCES employments (group_id,company_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS onboarding_tasks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    step_code VARCHAR(48) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    owner_role ENUM('employee','manager','onboarding_support') NOT NULL,
    owner_id BIGINT UNSIGNED NULL,
    title VARCHAR(160) NOT NULL,
    due_on DATE NOT NULL,
    state ENUM('assigned','failed','completed') NOT NULL,
    evidence_ref VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL,
    failure VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL,
    UNIQUE KEY uq_onboarding_task_step (group_id,company_id,plan_id,step_code),
    KEY ix_onboarding_task_owner (group_id,company_id,owner_id,id),
    FOREIGN KEY (group_id,company_id,plan_id) REFERENCES onboarding_plans (group_id,company_id,id),
    FOREIGN KEY (group_id,owner_id) REFERENCES accounts (group_id,id)
) ENGINE=InnoDB;
