CREATE TABLE IF NOT EXISTS question_hashtags (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    question_id INTEGER NOT NULL,
    hashtag TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (question_id, hashtag),
    FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_question_hashtags_hashtag
    ON question_hashtags(hashtag);

CREATE INDEX IF NOT EXISTS idx_question_hashtags_question
    ON question_hashtags(question_id);
