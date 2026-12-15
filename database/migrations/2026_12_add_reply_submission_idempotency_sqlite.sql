ALTER TABLE answer_replies
    ADD COLUMN submission_token TEXT DEFAULT NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_answer_replies_submission_token
    ON answer_replies (submission_token);
