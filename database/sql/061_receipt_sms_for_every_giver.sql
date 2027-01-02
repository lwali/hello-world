-- =============================================================================
-- SDA Church Treasury App — Part 61: a receipt message by SMS for every giver,
-- unless it was switched off for them.
-- Target: PostgreSQL 14+ (tested on 16). Run after 060.
--
-- Until now a giver got a receipt message by SMS only where it had been
-- switched on for them (notification_preferences). From this part on SMS is
-- the rule: a giver for whom nothing was ever said about SMS gets one, whether
-- they get paper receipts or not (people.wants_paper_receipt is not looked at),
-- provided
--   * the church has the SMS service,
--   * the person has a mobile phone on record that can be a phone number, and
--   * that number is not marked as wanting no SMS.
-- Everyone starts on the rule: where SMS had been switched off for a person
-- before this part, that "no" is taken away once, here (section 4). A "no"
-- said afterwards, by the person in the member app or by the office, is kept,
-- and nothing is sent to them. A number marked as wanting no SMS stays so.
-- WhatsApp and email stay a choice, off until switched on.
--
--   default_receipt_sms_address(person)  the phone such an SMS goes to, or NULL
--   enqueue_receipt_notifications        (part 6) sends by that rule
--   receipt_message_choices              (part 41) shows SMS as on by that rule
--   set_receipt_messages                 (part 41) a channel left out is written
--                                        down as switched off
--   receipt_sms_audience, set_receipt_sms_for_many  (part 52) count and change
--                                        by that rule
--
-- Nothing is sent by this part. It holds for receipts issued from then on.
-- =============================================================================

-- The phone a receipt SMS goes to when nothing was ever said about SMS for the
-- person; NULL when there is none to use.
CREATE OR REPLACE FUNCTION default_receipt_sms_address(p_person_id uuid) RETURNS text
LANGUAGE sql STABLE AS $$
    SELECT a.address
    FROM people p
    JOIN churches c ON c.id = p.church_id
    CROSS JOIN LATERAL (SELECT person_address(p.id, 'sms') AS address) a
    WHERE p.id = p_person_id
      AND sms_phone(a.address, coalesce(c.country_code, 'TZ')) IS NOT NULL
      AND NOT EXISTS (SELECT 1 FROM contact_points cp
                       WHERE cp.church_id = p.church_id AND cp.person_id = p.id
                         AND cp.channel = 'sms' AND cp.opted_out_at IS NOT NULL
                         AND phone_key(cp.address) = phone_key(sms_phone(a.address, coalesce(c.country_code, 'TZ'))))
$$;


-- =============================================================================
-- 1. WHO IS TOLD WHEN A RECEIPT IS ISSUED OR VOIDED (part 6, with the new rule)
-- =============================================================================
CREATE OR REPLACE FUNCTION enqueue_receipt_notifications(p_receipt_id uuid, p_event notification_event_type)
RETURNS int LANGUAGE plpgsql AS $$
DECLARE
    r          receipts;
    v_giver    people;
    v_church   churches;
    v_payload  jsonb;
    v_lang     text;
    v_minor_age int;
    v_count    int := 0;
    v_n        int;
    v_status   notification_status_type := 'queued';
    c          record;
BEGIN
    SELECT * INTO r FROM receipts WHERE id = p_receipt_id;
    IF r.person_id IS NULL THEN RETURN 0; END IF;          -- anonymous / group / external: nobody to tell
    SELECT * INTO v_giver  FROM people   WHERE id = r.person_id;
    SELECT * INTO v_church FROM churches WHERE id = r.church_id;
    v_lang := v_church.default_language;
    -- receipt messages wait for the teller's day close unless the church sends immediately
    IF p_event = 'receipt_issued'
       AND church_setting(r.church_id, 'notifications.send_mode', '"teller_close"') #>> '{}' = 'teller_close' THEN
        v_status := 'held';
    END IF;

    v_payload := jsonb_build_object(
        'giver_name',     coalesce(v_giver.preferred_name, v_giver.first_name) || ' ' || v_giver.last_name,
        'receipt_number', r.receipt_number,
        'date',           to_char(r.receipt_date, 'DD/MM/YYYY'),
        'total',          to_char(r.total_amount, 'FM999,999,999,990.00'),
        'currency',       v_church.currency_code,
        'church_name',    v_church.name,
        'lines', (SELECT string_agg(coalesce(gc.name_local, gc.name) || ' ' ||
                                    to_char(rl.amount, 'FM999,999,999,990.00'), ', ' ORDER BY rl.line_no)
                  FROM receipt_lines rl JOIN giving_categories gc ON gc.id = rl.category_id
                  WHERE rl.receipt_id = r.id));

    -- 1. the giver: every channel switched on for them, and SMS where nothing
    --    was ever said about it (part 61)
    FOR c IN
        SELECT np.channel, coalesce(np.language, v_lang) AS lang, person_address(r.person_id, np.channel) AS addr
        FROM notification_preferences np
        WHERE np.person_id = r.person_id AND np.event_type = p_event AND np.enabled
        UNION ALL
        SELECT 'sms'::contact_channel_type, v_lang, default_receipt_sms_address(r.person_id)
        WHERE church_has_service(r.church_id, 'sms')
          AND NOT EXISTS (SELECT 1 FROM notification_preferences np
                           WHERE np.person_id = r.person_id AND np.event_type = p_event AND np.channel = 'sms')
    LOOP
        CONTINUE WHEN c.addr IS NULL;
        INSERT INTO notification_outbox (church_id, event_type, channel, audience, reason,
            recipient_person_id, recipient_name, recipient_address, subject_person_id, receipt_id,
            language, payload, status)
        VALUES (r.church_id, p_event, c.channel, 'giver', 'own_preference',
            r.person_id, v_payload ->> 'giver_name', c.addr, r.person_id, r.id, c.lang, v_payload, v_status)
        ON CONFLICT DO NOTHING;
        GET DIAGNOSTICS v_n = ROW_COUNT; v_count := v_count + v_n;
    END LOOP;

    -- 2. explicit contacts (parent, guardian, spouse ...)
    FOR c IN
        SELECT nc.channel, nc.recipient_person_id,
               coalesce(nc.recipient_name, rp.first_name || ' ' || rp.last_name) AS name,
               coalesce(nc.address, person_address(nc.recipient_person_id, nc.channel)) AS addr
        FROM notification_contacts nc
        LEFT JOIN people rp ON rp.id = nc.recipient_person_id
        WHERE nc.subject_person_id = r.person_id AND nc.is_active
          AND p_event = ANY (nc.events)
          AND (nc.valid_until IS NULL OR nc.valid_until >= r.receipt_date)
    LOOP
        CONTINUE WHEN c.addr IS NULL;
        INSERT INTO notification_outbox (church_id, event_type, channel, audience, reason,
            recipient_person_id, recipient_name, recipient_address, subject_person_id, receipt_id,
            language, payload, status)
        VALUES (r.church_id, p_event, c.channel, 'contact', 'contact',
            c.recipient_person_id, c.name, c.addr, r.person_id, r.id, v_lang,
            v_payload || jsonb_build_object('recipient_name', c.name), v_status)
        ON CONFLICT DO NOTHING;
        GET DIAGNOSTICS v_n = ROW_COUNT; v_count := v_count + v_n;
    END LOOP;

    -- 3. default for minors with no explicit contacts: current parents/guardians
    v_minor_age := (church_setting(r.church_id, 'notifications.minor_age', '18'))::text::int;
    IF (church_setting(r.church_id, 'notifications.guardians_of_minors', 'true'))::text::boolean
       AND v_giver.date_of_birth IS NOT NULL
       AND age(r.receipt_date, v_giver.date_of_birth) < make_interval(years => v_minor_age)
       AND NOT EXISTS (SELECT 1 FROM notification_contacts nc
                       WHERE nc.subject_person_id = r.person_id AND nc.is_active)
    THEN
        FOR c IN
            SELECT pc.parent_id, par.first_name || ' ' || par.last_name AS name,
                   CASE WHEN person_address(pc.parent_id, 'sms') IS NOT NULL THEN 'sms'
                        ELSE 'email' END::contact_channel_type AS ch,
                   coalesce(person_address(pc.parent_id, 'sms'), person_address(pc.parent_id, 'email')) AS addr
            FROM parent_child pc
            JOIN people par ON par.id = pc.parent_id
            WHERE pc.church_id = r.church_id AND pc.child_id = r.person_id
              AND (pc.end_date IS NULL OR pc.end_date >= r.receipt_date)
              AND par.date_of_death IS NULL
        LOOP
            CONTINUE WHEN c.addr IS NULL;
            INSERT INTO notification_outbox (church_id, event_type, channel, audience, reason,
                recipient_person_id, recipient_name, recipient_address, subject_person_id, receipt_id,
                language, payload, status)
            VALUES (r.church_id, p_event, c.ch, 'contact', 'guardian_of_minor',
                c.parent_id, c.name, c.addr, r.person_id, r.id, v_lang,
                v_payload || jsonb_build_object('recipient_name', c.name), v_status)
            ON CONFLICT DO NOTHING;
            GET DIAGNOSTICS v_n = ROW_COUNT; v_count := v_count + v_n;
        END LOOP;
    END IF;

    RETURN v_count;
END $$;


-- =============================================================================
-- 2. ONE PERSON'S CHOICE (part 41)
-- =============================================================================
CREATE OR REPLACE FUNCTION receipt_message_choices(p_person_id uuid)
RETURNS TABLE (channel text, enabled boolean, address text, available boolean)
LANGUAGE sql STABLE AS $$
    SELECT c.channel::text,
           coalesce((SELECT np.enabled FROM notification_preferences np
                      WHERE np.church_id = p.church_id AND np.person_id = p.id
                        AND np.channel = c.channel AND np.event_type = 'receipt_issued'),
                    c.channel = 'sms' AND default_receipt_sms_address(p.id) IS NOT NULL),
           person_address(p.id, c.channel),
           NOT EXISTS (SELECT 1 FROM platform_services ps WHERE ps.channel = c.channel)
           OR EXISTS (SELECT 1 FROM platform_services ps
                       WHERE ps.channel = c.channel AND church_has_service(p.church_id, ps.code))
    FROM people p
    CROSS JOIN unnest(ARRAY['sms', 'whatsapp', 'email']::contact_channel_type[]) WITH ORDINALITY AS c(channel, n)
    WHERE p.id = p_person_id AND p.church_id = current_church_id()
    ORDER BY c.n
$$;

-- A channel left out is written down as switched off, so that SMS stays off
-- for someone who said no. A channel that was not on is left as it is.
CREATE OR REPLACE FUNCTION set_receipt_messages(p_person_id uuid, p_channels text[])
RETURNS void LANGUAGE plpgsql AS $$
DECLARE
    v_church   uuid := current_church_id();
    v_channels text[] := coalesce(p_channels, '{}');
    c          record;
BEGIN
    IF NOT EXISTS (SELECT 1 FROM people WHERE id = p_person_id AND church_id = v_church) THEN
        RAISE EXCEPTION 'Person not found';
    END IF;
    IF EXISTS (SELECT 1 FROM unnest(v_channels) x WHERE x IS NULL OR x NOT IN ('sms', 'whatsapp', 'email')) THEN
        RAISE EXCEPTION 'Receipt messages come by SMS, WhatsApp or email';
    END IF;

    FOR c IN SELECT * FROM receipt_message_choices(p_person_id) LOOP
        IF c.channel = ANY (v_channels) THEN
            IF NOT c.enabled THEN
                IF c.address IS NULL AND c.channel = 'email' THEN
                    RAISE EXCEPTION 'There is no email address on record for this person';
                ELSIF c.address IS NULL THEN
                    RAISE EXCEPTION 'There is no mobile phone number on record for this person';
                ELSIF NOT c.available AND c.channel = 'whatsapp' THEN
                    RAISE EXCEPTION 'This church does not send WhatsApp messages at present';
                ELSIF NOT c.available THEN
                    RAISE EXCEPTION 'This church does not send SMS messages at present';
                END IF;
            END IF;
            INSERT INTO notification_preferences AS np (church_id, person_id, event_type, channel, enabled)
            SELECT v_church, p_person_id, e, c.channel::contact_channel_type, true
            FROM unnest(ARRAY['receipt_issued', 'receipt_voided']::notification_event_type[]) e
            ON CONFLICT (church_id, person_id, event_type, channel) DO UPDATE
               SET enabled = true, updated_at = now()
             WHERE NOT np.enabled;
        ELSIF c.enabled THEN
            INSERT INTO notification_preferences AS np (church_id, person_id, event_type, channel, enabled)
            SELECT v_church, p_person_id, e, c.channel::contact_channel_type, false
            FROM unnest(ARRAY['receipt_issued', 'receipt_voided']::notification_event_type[]) e
            ON CONFLICT (church_id, person_id, event_type, channel) DO UPDATE
               SET enabled = false, updated_at = now()
             WHERE np.enabled;
        END IF;
    END LOOP;
END $$;


-- =============================================================================
-- 3. MANY PEOPLE AT ONCE (part 52)
-- =============================================================================
-- Switching ON now changes only people for whom it was switched off before
-- (when asked for): everyone else with a usable phone has it already.
--   already       it is on for them, by the rule or because it was switched on
--   no_phone, bad_phone, opted_out, switched_off   as before
-- Switching OFF covers everyone who would get an SMS today, and writes the
-- "no" down for each of them.
CREATE OR REPLACE FUNCTION receipt_sms_audience(p_on boolean, p_who text, p_group_ids uuid[] DEFAULT '{}',
                                                p_include_switched_off boolean DEFAULT false)
RETURNS TABLE (person_id uuid, phone text, problem text)
LANGUAGE sql STABLE AS $$
    WITH chosen AS (
        SELECT p.id, p.church_id, person_address(p.id, 'sms') AS address,
               (SELECT np.enabled FROM notification_preferences np
                 WHERE np.church_id = p.church_id AND np.person_id = p.id
                   AND np.channel = 'sms' AND np.event_type = 'receipt_issued') AS is_on,
               coalesce(c.country_code, 'TZ') AS country
        FROM people p
        JOIN churches c ON c.id = p.church_id
        WHERE p.church_id = current_church_id() AND p.is_active
          AND CASE p_who
                  WHEN 'everyone' THEN true
                  WHEN 'members'  THEN p.membership_status = 'member'
                  WHEN 'groups'   THEN EXISTS (
                      SELECT 1 FROM group_memberships gm
                      WHERE gm.church_id = p.church_id AND gm.person_id = p.id
                        AND gm.group_id = ANY (coalesce(p_group_ids, '{}'))
                        AND gm.start_date <= church_today()
                        AND (gm.end_date IS NULL OR gm.end_date >= church_today()))
                  ELSE false
              END
    ), numbered AS (
        SELECT ch.*, sms_phone(ch.address, ch.country) AS number FROM chosen ch
    ), checked AS (
        SELECT n.*,
               CASE
                   WHEN nullif(btrim(n.address), '') IS NULL THEN 'no_phone'
                   WHEN n.number IS NULL                     THEN 'bad_phone'
                   WHEN EXISTS (SELECT 1 FROM contact_points cp
                                 WHERE cp.church_id = n.church_id AND cp.person_id = n.id
                                   AND cp.channel = 'sms' AND cp.opted_out_at IS NOT NULL
                                   AND phone_key(cp.address) = phone_key(n.number)) THEN 'opted_out'
               END AS phone_problem
        FROM numbered n
    )
    SELECT k.id, k.number,
           CASE
               WHEN NOT p_on THEN
                   CASE WHEN k.is_on OR (k.is_on IS NULL AND k.phone_problem IS NULL) THEN NULL ELSE 'already' END
               WHEN k.is_on                    THEN 'already'
               WHEN k.phone_problem IS NOT NULL THEN k.phone_problem
               WHEN k.is_on IS NULL            THEN 'already'
               WHEN NOT p_include_switched_off THEN 'switched_off'
           END
    FROM checked k
$$;

CREATE OR REPLACE FUNCTION set_receipt_sms_for_many(p_on boolean, p_who text, p_group_ids uuid[] DEFAULT '{}',
                                                    p_include_switched_off boolean DEFAULT false)
RETURNS integer LANGUAGE plpgsql AS $$
DECLARE
    v_church uuid := current_church_id();
    v_groups uuid[] := coalesce(p_group_ids, '{}');
    v_people uuid[];
BEGIN
    PERFORM require_church_access();
    PERFORM require_receipt_message_permission();
    IF p_on IS NULL OR p_who IS NULL OR p_who NOT IN ('everyone', 'members', 'groups') THEN
        RAISE EXCEPTION 'Choose everyone, the members or some groups';
    END IF;
    IF p_who = 'groups' THEN
        IF cardinality(v_groups) = 0 THEN RAISE EXCEPTION 'Choose at least one group'; END IF;
        IF (SELECT count(*) FROM groups g WHERE g.church_id = v_church AND g.id = ANY (v_groups))
           <> (SELECT count(DISTINCT x) FROM unnest(v_groups) AS x) THEN
            RAISE EXCEPTION 'One of the groups chosen is not a group of this church';
        END IF;
    END IF;
    IF p_on AND NOT church_has_service(v_church, 'sms') THEN
        RAISE EXCEPTION 'This church does not send SMS messages at present';
    END IF;

    SELECT coalesce(array_agg(a.person_id), '{}') INTO v_people
    FROM receipt_sms_audience(p_on, p_who, v_groups, p_include_switched_off) a
    WHERE a.problem IS NULL;

    INSERT INTO notification_preferences AS np (church_id, person_id, event_type, channel, enabled)
    SELECT v_church, x, e, 'sms', p_on
    FROM unnest(v_people) x
    CROSS JOIN unnest(ARRAY['receipt_issued', 'receipt_voided']::notification_event_type[]) e
    ON CONFLICT (church_id, person_id, event_type, channel) DO UPDATE
       SET enabled = EXCLUDED.enabled, updated_at = now()
     WHERE np.enabled IS DISTINCT FROM EXCLUDED.enabled;
    RETURN cardinality(v_people);
END $$;



-- =============================================================================
-- 4. EVERYONE STARTS ON THE RULE
-- =============================================================================
-- Once, when this part is installed: a receipt SMS that had been switched off
-- for a person is no longer off. Nothing is sent by it.
DELETE FROM notification_preferences
 WHERE channel = 'sms' AND event_type IN ('receipt_issued', 'receipt_voided') AND NOT enabled;

REVOKE EXECUTE ON FUNCTION default_receipt_sms_address(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION default_receipt_sms_address(uuid) TO app_user;
REVOKE EXECUTE ON FUNCTION enqueue_receipt_notifications(uuid, notification_event_type) FROM PUBLIC, app_user;
