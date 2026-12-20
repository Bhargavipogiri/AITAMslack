ALTER TABLE moderation_events
    ADD COLUMN detected_language VARCHAR(80) DEFAULT NULL AFTER api_status;

ALTER TABLE moderation_events
    ADD COLUMN admin_notes TEXT DEFAULT NULL AFTER admin_decision;
ALTER TABLE moderation_events
    ADD COLUMN translated_content LONGTEXT DEFAULT NULL AFTER detected_language;
