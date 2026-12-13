ALTER TABLE reported_answers
    MODIFY COLUMN report_status ENUM('pending', 'under_review', 'resolved', 'rejected', 'reviewed', 'dismissed')
        NOT NULL DEFAULT 'pending';

ALTER TABLE reported_questions
    MODIFY COLUMN report_status ENUM('pending', 'under_review', 'resolved', 'rejected', 'reviewed', 'dismissed')
        NOT NULL DEFAULT 'pending';

ALTER TABLE reported_answers
    ADD UNIQUE INDEX uq_reported_answer (answer_id, reported_by);

ALTER TABLE reported_questions
    ADD UNIQUE INDEX uq_reported_question (question_id, reported_by);
