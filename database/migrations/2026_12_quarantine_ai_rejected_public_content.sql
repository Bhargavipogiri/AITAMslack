UPDATE questions q
JOIN moderation_events me
  ON me.content_type = 'question'
 AND me.event_type = 'AI'
 AND me.content_id = q.id
 AND me.ai_decision = 'REJECTED'
 AND me.id = (
     SELECT MAX(latest.id)
     FROM moderation_events latest
     WHERE latest.content_type = 'question'
       AND latest.event_type = 'AI'
       AND latest.content_id = q.id
 )
SET q.publication_status = 'REJECTED'
WHERE q.publication_status = 'APPROVED';

UPDATE answers a
JOIN moderation_events me
  ON me.content_type = 'answer'
 AND me.event_type = 'AI'
 AND me.content_id = a.id
 AND me.ai_decision = 'REJECTED'
 AND me.id = (
     SELECT MAX(latest.id)
     FROM moderation_events latest
     WHERE latest.content_type = 'answer'
       AND latest.event_type = 'AI'
       AND latest.content_id = a.id
 )
SET a.publication_status = 'REJECTED'
WHERE a.publication_status = 'APPROVED';

UPDATE answer_replies r
JOIN moderation_events me
  ON me.content_type = 'reply'
 AND me.event_type = 'AI'
 AND me.content_id = r.id
 AND me.ai_decision = 'REJECTED'
 AND me.id = (
     SELECT MAX(latest.id)
     FROM moderation_events latest
     WHERE latest.content_type = 'reply'
       AND latest.event_type = 'AI'
       AND latest.content_id = r.id
 )
SET r.publication_status = 'REJECTED'
WHERE r.publication_status = 'APPROVED';
