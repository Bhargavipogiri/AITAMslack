ALTER TABLE answer_replies
    ADD COLUMN submission_token CHAR(64)
        CHARACTER SET ascii
        COLLATE ascii_bin
        DEFAULT NULL,
    ADD UNIQUE KEY uq_answer_replies_submission_token (submission_token);
