BEGIN IMMEDIATE;

CREATE TABLE IF NOT EXISTS reported_replies (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    reply_id INTEGER NOT NULL,
    reported_by INTEGER NOT NULL,
    reason TEXT NOT NULL,
    report_description TEXT,
    report_status TEXT NOT NULL DEFAULT 'pending'
        CHECK (report_status IN (
            'pending',
            'under_review',
            'reviewed',
            'dismissed',
            'resolved',
            'rejected'
        )),
    admin_note TEXT,
    reported_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at TEXT,
    UNIQUE (reply_id, reported_by),
    FOREIGN KEY (reply_id) REFERENCES answer_replies (id) ON DELETE RESTRICT,
    FOREIGN KEY (reported_by) REFERENCES users (user_id) ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS idx_reported_replies_status_date
    ON reported_replies (report_status, reported_at);

COMMIT;
