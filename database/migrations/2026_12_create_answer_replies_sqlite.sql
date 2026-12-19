CREATE TABLE IF NOT EXISTS answer_replies (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    answer_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    parent_id INTEGER DEFAULT NULL,
    content TEXT NOT NULL,
    publication_status TEXT NOT NULL DEFAULT 'APPROVED'
        CHECK (publication_status IN ('APPROVED', 'REJECTED')),
    submission_token TEXT DEFAULT NULL,
    deleted_at TEXT DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id, answer_id),
    FOREIGN KEY (answer_id) REFERENCES answers (id) ON DELETE RESTRICT,
    FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE RESTRICT,
    FOREIGN KEY (parent_id, answer_id)
        REFERENCES answer_replies (id, answer_id)
        ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS idx_answer_replies_answer_status_created
    ON answer_replies (
        answer_id,
        publication_status,
        deleted_at,
        created_at
    );

CREATE INDEX IF NOT EXISTS idx_answer_replies_parent
    ON answer_replies (parent_id, answer_id);

CREATE INDEX IF NOT EXISTS idx_answer_replies_user
    ON answer_replies (user_id);

CREATE UNIQUE INDEX IF NOT EXISTS uq_answer_replies_submission_token
    ON answer_replies (submission_token);
