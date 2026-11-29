ALTER TABLE applications
    ADD COLUMN next_interview_at DATETIME NULL,
    ADD COLUMN next_interview_location VARCHAR(240) NULL,
    ADD CONSTRAINT ck_applications_next_interview CHECK (
        (next_interview_at IS NULL AND next_interview_location IS NULL)
        OR (next_interview_at IS NOT NULL AND next_interview_location IS NOT NULL)
    );
