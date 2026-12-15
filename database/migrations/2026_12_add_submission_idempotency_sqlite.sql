ALTER TABLE answers
    ADD COLUMN submission_token TEXT DEFAULT NULL;

CREATE UNIQUE INDEX uq_answers_submission_token
    ON answers (submission_token);

ALTER TABLE answer_replies
    ADD COLUMN submission_token TEXT DEFAULT NULL;

CREATE UNIQUE INDEX uq_answer_replies_submission_token
    ON answer_replies (submission_token);
