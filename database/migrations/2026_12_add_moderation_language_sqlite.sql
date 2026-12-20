ALTER TABLE moderation_events ADD COLUMN detected_language TEXT DEFAULT NULL;
ALTER TABLE moderation_events ADD COLUMN admin_notes TEXT DEFAULT NULL;
ALTER TABLE moderation_events ADD COLUMN translated_content TEXT DEFAULT NULL;
