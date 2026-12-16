-- =============================================================================
-- SDA Church Treasury App — Part 55: the list of receipt messages, and sending
-- a church's waiting messages from the screen.
-- Target: PostgreSQL 14+ (tested on 16). Run after 054.
--
-- When a giver says "I got no SMS", the office needs to find the message and
-- see what became of it. Until now a message was seen only on its receipt.
--
-- 1. v_receipt_messages: every message written for a receipt, with the
--    receipt, the person the giving is about, and ONE state for the screen:
--      held           waits for the teller to close the day
--      waiting        in line for the sender, or tried and will be tried again
--      sending        handed to the sender a moment ago
--      sent           the provider accepted it; no word from the network yet
--      delivered      the phone has it
--      not_delivered  the network could not deliver it
--      failed         given up after five tries
--      cancelled      never sent (the receipt was voided first, no subscription ...)
--    test_only is true where the stand-in took it: on a test copy a message to
--    a phone off the list is written to a log and reaches no phone.
--
-- 2. SENDING NOW. The message sender normally does it by itself within
--    seconds. When it is not running, the screen can do its work for one
--    church: messages_to_send_now() names the waiting messages of the current
--    church, for whoever may issue receipts, supervise tellers or manage
--    notifications, and the app hands them over one at a time through
--    claim_notification(id) and mark_notification() on the sender's own login.
--    A message is claimed by one sender only, so nothing goes twice. One that
--    failed is tried at once, without waiting for its next turn. Held messages
--    are not touched: they wait for the day close, or for "Send now" on the
--    receipt.
-- =============================================================================

CREATE INDEX notification_outbox_church_created_idx ON notification_outbox (church_id, created_at DESC);

CREATE VIEW v_receipt_messages WITH (security_invoker = true) AS
SELECT o.id, o.church_id, o.receipt_id, r.receipt_number, r.receipt_date, r.status AS receipt_status,
       o.subject_person_id, concat_ws(' ', p.first_name, p.middle_name, p.last_name) AS giver_name,
       o.event_type, o.channel, o.audience, o.recipient_name, o.recipient_address, o.rendered_body,
       CASE
           WHEN o.status = 'queued'                            THEN 'waiting'
           WHEN o.status = 'failed' AND o.attempts < 5         THEN 'waiting'
           WHEN o.status = 'sent' AND o.delivery_status = 'not_delivered' THEN 'not_delivered'
           ELSE o.status::text
       END AS state,
       coalesce(o.provider = 'standin', false) AS test_only,
       o.attempts, o.last_error, o.cancelled_reason, o.resend_of IS NOT NULL AS sent_again,
       o.created_at, o.released_at, o.sent_at, o.delivered_at
FROM notification_outbox o
JOIN receipts r ON r.id = o.receipt_id
LEFT JOIN people p ON p.id = o.subject_person_id;

CREATE OR REPLACE FUNCTION messages_to_send_now() RETURNS SETOF uuid
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NOT (has_permission('receipts.create') OR has_permission('tellers.supervise')) THEN
        PERFORM require_permission('notifications.manage', 'send the waiting messages');
    END IF;
    RETURN QUERY
    SELECT o.id FROM notification_outbox o
     WHERE o.church_id = current_church_id()
       AND o.status IN ('queued', 'failed') AND o.attempts < 5
     ORDER BY o.created_at, o.id;
END $$;

-- For the sender's login only: take one message, whether or not its next turn
-- has come. No row when another sender has it or it has gone out already.
CREATE OR REPLACE FUNCTION claim_notification(p_id uuid) RETURNS SETOF notification_outbox
LANGUAGE sql SECURITY DEFINER SET search_path = public AS $$
    UPDATE notification_outbox o
       SET status = 'sending', attempts = o.attempts + 1
     WHERE o.id = (SELECT q.id FROM notification_outbox q
                    WHERE q.id = p_id AND q.status IN ('queued', 'failed') AND q.attempts < 5
                    FOR UPDATE SKIP LOCKED)
    RETURNING o.*
$$;

GRANT SELECT ON v_receipt_messages TO app_user;
REVOKE EXECUTE ON FUNCTION messages_to_send_now(), claim_notification(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION messages_to_send_now() TO app_user;
GRANT EXECUTE ON FUNCTION claim_notification(uuid) TO notification_worker;
