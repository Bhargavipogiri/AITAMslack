CREATE TABLE IF NOT EXISTS answer_replies (
    id INT NOT NULL AUTO_INCREMENT,
    answer_id INT NOT NULL,
    user_id INT NOT NULL,
    parent_id INT DEFAULT NULL,
    content TEXT NOT NULL,
    publication_status
        ENUM('PENDING', 'APPROVED', 'REJECTED')
        NOT NULL DEFAULT 'APPROVED',
    deleted_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_answer_replies_answer_status_created (
        answer_id,
        publication_status,
        deleted_at,
        created_at
    ),
    KEY idx_answer_replies_parent (parent_id),
    KEY idx_answer_replies_user (user_id),
    CONSTRAINT fk_answer_replies_answer
        FOREIGN KEY (answer_id)
        REFERENCES answers (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_answer_replies_user
        FOREIGN KEY (user_id)
        REFERENCES users (user_id)
        ON DELETE CASCADE,
    CONSTRAINT fk_answer_replies_parent
        FOREIGN KEY (parent_id)
        REFERENCES answer_replies (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
