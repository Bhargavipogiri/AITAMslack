BEGIN IMMEDIATE;

-- Quarantine previously published questions matching known abusive or personal-life patterns.
UPDATE questions
SET publication_status = 'REJECTED'
WHERE publication_status = 'APPROVED'
  AND (
      lower(COALESCE(question_title, '') || ' ' || COALESCE(question_description, '')) LIKE '%dobbi%'
      OR lower(COALESCE(question_title, '') || ' ' || COALESCE(question_description, '')) LIKE '%errip%'
      OR lower(COALESCE(question_title, '') || ' ' || COALESCE(question_description, '')) LIKE '%erri puv%'
      OR lower(COALESCE(question_title, '') || ' ' || COALESCE(question_description, '')) LIKE '%assalu bagod%'
      OR lower(COALESCE(question_title, '') || ' ' || COALESCE(question_description, '')) LIKE '%join avvalani%'
      OR lower(COALESCE(question_title, '') || ' ' || COALESCE(question_description, '')) LIKE '%ankunta%'
      OR lower(COALESCE(question_title, '') || ' ' || COALESCE(question_description, '')) LIKE '%college bagod%'
      OR lower(COALESCE(question_title, '') || ' ' || COALESCE(question_description, '')) LIKE '%pellam%'
      OR lower(COALESCE(question_title, '') || ' ' || COALESCE(question_description, '')) LIKE '%ammayilu andam%'
      OR lower(COALESCE(question_title, '') || ' ' || COALESCE(question_description, '')) LIKE '%lanja%'
      OR lower(COALESCE(question_title, '') || ' ' || COALESCE(question_description, '')) LIKE '%madarchod%'
  );

INSERT OR IGNORE INTO reported_questions
    (question_id, reported_by, reason, report_description, report_status, reported_at)
SELECT
    q.id,
    q.user_id,
    'AI moderation',
    'Legacy public record quarantined because it matches an abusive, personal-life or intolerant-content pattern.',
    'rejected',
    CURRENT_TIMESTAMP
FROM questions q
WHERE q.publication_status = 'REJECTED'
  AND NOT EXISTS (
      SELECT 1 FROM reported_questions rq
      WHERE rq.question_id = q.id AND rq.reported_by = q.user_id
  );

INSERT INTO moderation_events
    (content_type, content_id, event_type, ai_decision, publication_status,
     ai_reason, ai_confidence, category, detected_violations, model, api_status)
SELECT
    'question',
    q.id,
    'AI',
    'REJECTED',
    'REJECTED',
    'Legacy public record quarantined by multilingual moderation pattern safety.',
    0.9600,
    q.category,
    '["legacy_public_quarantine"]',
    'multilingual-local-precheck',
    'quarantine_migration'
FROM questions q
WHERE q.publication_status = 'REJECTED'
  AND NOT EXISTS (
      SELECT 1 FROM moderation_events me
      WHERE me.content_type = 'question'
        AND me.event_type = 'AI'
        AND me.content_id = q.id
        AND me.ai_decision = 'REJECTED'
  );

UPDATE answers
SET publication_status = 'REJECTED'
WHERE publication_status = 'APPROVED'
  AND (
      lower(COALESCE(answer_text, '')) LIKE '%dobbi%'
      OR lower(COALESCE(answer_text, '')) LIKE '%lanja%'
      OR lower(COALESCE(answer_text, '')) LIKE '%madarchod%'
      OR lower(COALESCE(answer_text, '')) LIKE '%fuck%'
  );

INSERT OR IGNORE INTO reported_answers
    (answer_id, reported_by, reason, report_description, report_status, reported_at)
SELECT
    a.id,
    a.user_id,
    'AI moderation',
    'Legacy public answer quarantined because it matches abusive or prohibited-content patterns.',
    'rejected',
    CURRENT_TIMESTAMP
FROM answers a
WHERE a.publication_status = 'REJECTED'
  AND NOT EXISTS (
      SELECT 1 FROM reported_answers ra
      WHERE ra.answer_id = a.id AND ra.reported_by = a.user_id
  );

INSERT INTO moderation_events
    (content_type, content_id, event_type, ai_decision, publication_status,
     ai_reason, ai_confidence, category, detected_violations, model, api_status)
SELECT
    'answer',
    a.id,
    'AI',
    'REJECTED',
    'REJECTED',
    'Legacy public answer quarantined by multilingual moderation pattern safety.',
    0.9600,
    'Campus Life',
    '["legacy_public_quarantine"]',
    'multilingual-local-precheck',
    'quarantine_migration'
FROM answers a
WHERE a.publication_status = 'REJECTED'
  AND NOT EXISTS (
      SELECT 1 FROM moderation_events me
      WHERE me.content_type = 'answer'
        AND me.event_type = 'AI'
        AND me.content_id = a.id
        AND me.ai_decision = 'REJECTED'
  );

UPDATE answer_replies
SET publication_status = 'REJECTED'
WHERE publication_status = 'APPROVED'
  AND (
      lower(COALESCE(content, '')) LIKE '%dobbi%'
      OR lower(COALESCE(content, '')) LIKE '%lanja%'
      OR lower(COALESCE(content, '')) LIKE '%madarchod%'
      OR lower(COALESCE(content, '')) LIKE '%fuck%'
  );

INSERT OR IGNORE INTO reported_replies
    (reply_id, reported_by, reason, report_description, report_status, reported_at)
SELECT
    r.id,
    r.user_id,
    'AI moderation',
    'Legacy public reply quarantined because it matches abusive or prohibited-content patterns.',
    'rejected',
    CURRENT_TIMESTAMP
FROM answer_replies r
WHERE r.publication_status = 'REJECTED'
  AND NOT EXISTS (
      SELECT 1 FROM reported_replies rr
      WHERE rr.reply_id = r.id AND rr.reported_by = r.user_id
  );

INSERT INTO moderation_events
    (content_type, content_id, event_type, ai_decision, publication_status,
     ai_reason, ai_confidence, category, detected_violations, model, api_status)
SELECT
    'reply',
    r.id,
    'AI',
    'REJECTED',
    'REJECTED',
    'Legacy public reply quarantined by multilingual moderation pattern safety.',
    0.9600,
    'Discussion',
    '["legacy_public_quarantine"]',
    'multilingual-local-precheck',
    'quarantine_migration'
FROM answer_replies r
WHERE r.publication_status = 'REJECTED'
  AND NOT EXISTS (
      SELECT 1 FROM moderation_events me
      WHERE me.content_type = 'reply'
        AND me.event_type = 'AI'
        AND me.content_id = r.id
        AND me.ai_decision = 'REJECTED'
  );

COMMIT;
