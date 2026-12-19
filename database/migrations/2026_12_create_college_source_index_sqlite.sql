CREATE TABLE IF NOT EXISTS college_source_documents (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_key TEXT NOT NULL UNIQUE,
    category TEXT NOT NULL,
    source_url TEXT NOT NULL,
    page_title TEXT NOT NULL DEFAULT '',
    source_type TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'UNAVAILABLE',
    retrieved_at TEXT DEFAULT NULL,
    last_modified TEXT DEFAULT NULL,
    error_code TEXT DEFAULT NULL
);

CREATE INDEX IF NOT EXISTS idx_college_source_category_status
    ON college_source_documents(category, status, retrieved_at);

CREATE TABLE IF NOT EXISTS college_source_chunks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    document_id INTEGER NOT NULL,
    chunk_number INTEGER NOT NULL,
    chunk_text TEXT NOT NULL,
    UNIQUE(document_id, chunk_number),
    FOREIGN KEY(document_id)
        REFERENCES college_source_documents(id)
        ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_college_source_chunk_document
    ON college_source_chunks(document_id);
