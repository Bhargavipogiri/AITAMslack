CREATE TABLE IF NOT EXISTS college_source_documents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    source_key CHAR(64) NOT NULL,
    category ENUM('Admissions', 'Academics', 'Placements', 'Campus Life') NOT NULL,
    source_url VARCHAR(768) NOT NULL,
    page_title VARCHAR(255) NOT NULL DEFAULT '',
    source_type ENUM('HTML', 'PDF') NOT NULL,
    status ENUM('AVAILABLE', 'UNAVAILABLE') NOT NULL DEFAULT 'UNAVAILABLE',
    retrieved_at DATETIME DEFAULT NULL,
    last_modified VARCHAR(100) DEFAULT NULL,
    error_code VARCHAR(40) DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_college_source_key (source_key),
    KEY idx_college_source_category_status (category, status, retrieved_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS college_source_chunks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    document_id BIGINT UNSIGNED NOT NULL,
    chunk_number SMALLINT UNSIGNED NOT NULL,
    chunk_text TEXT NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_college_source_chunk (document_id, chunk_number),
    KEY idx_college_source_chunk_document (document_id),
    FULLTEXT KEY ft_college_source_chunk_text (chunk_text),
    CONSTRAINT fk_college_source_chunk_document
        FOREIGN KEY (document_id)
        REFERENCES college_source_documents (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
