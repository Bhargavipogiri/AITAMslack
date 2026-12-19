ALTER TABLE answers
    ADD COLUMN submission_token TEXT DEFAULT NULL;

CREATE UNIQUE INDEX uq_answers_submission_token
    ON answers (submission_token);
