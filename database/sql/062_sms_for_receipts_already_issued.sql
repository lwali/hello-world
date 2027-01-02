-- =============================================================================
-- SDA Church Treasury App — Part 62: the SMS for receipts already issued.
-- Target: PostgreSQL 14+ (tested on 16). Run after 061.
--
-- Part 61 makes the receipt SMS the rule for receipts issued from then on. A
-- receipt issued before it, for a giver who had no SMS switched on, has no
-- message at all. This part writes that message afterwards, for the receipts
-- issued on or after a date the office chooses:
--
--   receipts_missing_sms(from)          the receipts, and the phone each SMS
--                                       would go to
--   missing_receipt_sms_preview(from)   the same in numbers, before anything
--                                       is written
--   write_missing_receipt_sms(from)     writes the messages; returns how many
--
-- A receipt is taken when it is issued (not voided, not waiting for a void),
-- has a giver on record who gets the receipt SMS today (part 61: not switched
-- off, a usable phone, not marked as wanting no SMS), and no SMS was ever
-- written for that receipt to the giver or to that phone. So nobody gets a
-- message twice, and doing it again writes nothing. Only the giver's own SMS
-- is written: parents and guardians, WhatsApp and email are left as they are.
--
-- The wording is the church's receipt SMS, as for a new receipt. A message
-- for a receipt whose teller has closed that day goes in line for the sender
-- at once; one whose day is still open waits for the day close like the rest
-- (unless the church sends immediately). Sending uses the church's SMS units
-- as always.
--
-- For whoever supervises tellers or manages notifications.
-- =============================================================================

CREATE OR REPLACE FUNCTION require_missing_receipt_sms_permission() RETURNS void
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF NOT has_permission('tellers.supervise') THEN
        PERFORM require_permission('notifications.manage', 'write the SMS for receipts already issued');
    END IF;
END $$;

CREATE OR REPLACE FUNCTION receipts_missing_sms(p_from date)
RETURNS TABLE (receipt_id uuid, person_id uuid, address text)
LANGUAGE sql STABLE AS $$
    SELECT r.id, r.person_id, a.address
    FROM receipts r
    CROSS JOIN LATERAL (
        SELECT CASE (SELECT np.enabled FROM notification_preferences np
                      WHERE np.church_id = r.church_id AND np.person_id = r.person_id
                        AND np.channel = 'sms' AND np.event_type = 'receipt_issued')
                   WHEN true  THEN person_address(r.person_id, 'sms')
                   WHEN false THEN NULL
                   ELSE default_receipt_sms_address(r.person_id)
               END AS address) a
    WHERE r.church_id = current_church_id()
      AND r.status = 'issued' AND r.receipt_date >= p_from
      AND r.person_id IS NOT NULL AND a.address IS NOT NULL
      AND NOT EXISTS (SELECT 1 FROM notification_outbox o
                       WHERE o.church_id = r.church_id AND o.receipt_id = r.id
                         AND o.event_type = 'receipt_issued' AND o.channel = 'sms'
                         AND (o.audience = 'giver' OR o.recipient_address = a.address))
$$;

CREATE OR REPLACE FUNCTION missing_receipt_sms_preview(p_from date)
RETURNS TABLE (receipts integer, people integer, has_service boolean, balance integer)
LANGUAGE plpgsql STABLE AS $$
BEGIN
    PERFORM require_missing_receipt_sms_permission();
    RETURN QUERY
    SELECT count(*)::int, count(DISTINCT m.person_id)::int,
           church_has_service(current_church_id(), 'sms'),
           (SELECT s.balance FROM sms_credit_status() s)
    FROM receipts_missing_sms(p_from) m;
END $$;

CREATE OR REPLACE FUNCTION write_missing_receipt_sms(p_from date)
RETURNS integer LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$   -- app users cannot write the outbox
DECLARE
    v_church churches;
    v_hold   boolean;
    v_n      integer;
BEGIN
    PERFORM require_church_access();
    PERFORM require_missing_receipt_sms_permission();
    IF p_from IS NULL THEN RAISE EXCEPTION 'Choose the date to start from'; END IF;
    IF p_from > church_today() THEN RAISE EXCEPTION 'The date to start from cannot be after today'; END IF;
    SELECT * INTO v_church FROM churches WHERE id = current_church_id();
    IF NOT church_has_service(v_church.id, 'sms') THEN
        RAISE EXCEPTION 'This church does not send SMS messages at present';
    END IF;
    v_hold := church_setting(v_church.id, 'notifications.send_mode', '"teller_close"') #>> '{}' = 'teller_close';

    INSERT INTO notification_outbox (church_id, event_type, channel, audience, reason,
        recipient_person_id, recipient_name, recipient_address, subject_person_id, receipt_id,
        language, payload, status, released_at)
    SELECT r.church_id, 'receipt_issued', 'sms', 'giver', 'own_preference',
           r.person_id, g.name, m.address, r.person_id, r.id,
           coalesce((SELECT np.language FROM notification_preferences np
                      WHERE np.church_id = r.church_id AND np.person_id = r.person_id
                        AND np.channel = 'sms' AND np.event_type = 'receipt_issued'), v_church.default_language),
           jsonb_build_object(
               'giver_name',     g.name,
               'receipt_number', r.receipt_number,
               'date',           to_char(r.receipt_date, 'DD/MM/YYYY'),
               'total',          to_char(r.total_amount, 'FM999,999,999,990.00'),
               'currency',       v_church.currency_code,
               'church_name',    v_church.name,
               'lines', (SELECT string_agg(coalesce(gc.name_local, gc.name) || ' ' ||
                                           to_char(rl.amount, 'FM999,999,999,990.00'), ', ' ORDER BY rl.line_no)
                         FROM receipt_lines rl JOIN giving_categories gc ON gc.id = rl.category_id
                         WHERE rl.receipt_id = r.id)),
           CASE WHEN d.open THEN 'held' ELSE 'queued' END::notification_status_type,
           CASE WHEN d.open THEN NULL ELSE now() END
    FROM receipts_missing_sms(p_from) m
    JOIN receipts r ON r.id = m.receipt_id
    JOIN people p ON p.id = r.person_id
    CROSS JOIN LATERAL (SELECT coalesce(p.preferred_name, p.first_name) || ' ' || p.last_name AS name) g
    -- the teller's day of that receipt is still open: the message waits for its close
    CROSS JOIN LATERAL (SELECT v_hold AND NOT EXISTS (
                            SELECT 1 FROM teller_day_closures c
                             WHERE c.church_id = r.church_id AND c.teller_user_id = r.issued_by
                               AND c.business_date >= r.receipt_date) AS open) d
    ON CONFLICT DO NOTHING;
    GET DIAGNOSTICS v_n = ROW_COUNT;
    RETURN v_n;
END $$;

REVOKE EXECUTE ON FUNCTION require_missing_receipt_sms_permission(), receipts_missing_sms(date),
    missing_receipt_sms_preview(date), write_missing_receipt_sms(date) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION require_missing_receipt_sms_permission(), receipts_missing_sms(date),
    missing_receipt_sms_preview(date), write_missing_receipt_sms(date) TO app_user;
