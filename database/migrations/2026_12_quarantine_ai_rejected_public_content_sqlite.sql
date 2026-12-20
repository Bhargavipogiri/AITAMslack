BEGIN IMMEDIATE;

UPDATE questions
SET publication_status = 'REJECTED'
WHERE publication_status = 'APPROVED'
  AND EXISTS (
      SELECT 1
      FROM moderation_events me
      WHERE me.content_type = 'question'
        AND me.event_type = 'AI'
        AND me.content_id = questions.id
        AND me.id = (
            SELECT MAX(latest.id)
            FROM moderation_events latest
            WHERE latest.content_type = 'question'
              AND latest.event_type = 'AI'
              AND latest.content_id = questions.id
        )
        AND me.ai_decision = 'REJECTED'
  );

UPDATE answers
SET publication_status = 'REJECTED'
WHERE publication_status = 'APPROVED'
  AND EXISTS (
      SELECT 1
      FROM moderation_events me
      WHERE me.content_type = 'answer'
        AND me.event_type = 'AI'
        AND me.content_id = answers.id
        AND me.id = (
            SELECT MAX(latest.id)
            FROM moderation_events latest
            WHERE latest.content_type = 'answer'
              AND latest.event_type = 'AI'
              AND latest.content_id = answers.id
        )
        AND me.ai_decision = 'REJECTED'
  );

UPDATE answer_replies
SET publication_status = 'REJECTED'
WHERE publication_status = 'APPROVED'
  AND EXISTS (
      SELECT 1
      FROM moderation_events me
      WHERE me.content_type = 'reply'
        AND me.event_type = 'AI'
        AND me.content_id = answer_replies.id
        AND me.id = (
            SELECT MAX(latest.id)
            FROM moderation_events latest
            WHERE latest.content_type = 'reply'
              AND latest.event_type = 'AI'
              AND latest.content_id = answer_replies.id
        )
        AND me.ai_decision = 'REJECTED'
  );

COMMIT;
