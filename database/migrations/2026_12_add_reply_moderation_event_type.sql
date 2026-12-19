ALTER TABLE moderation_events
    MODIFY content_type ENUM('question', 'answer', 'reply') NOT NULL;
