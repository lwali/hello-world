-- =============================================================================
-- SDA Church Treasury App — Part 52: receipt messages by SMS switched on or off
-- for many people at once.
-- Target: PostgreSQL 14+ (tested on 16). Run after 051.
--
-- A giver gets a receipt message by SMS only where it is switched on for them
-- (notification_preferences; part 41 sets it one person at a time). A church
-- that has just loaded its members needs to do it for all of them.
--
--   receipt_sms_audience(on, who, groups, include_switched_off)
--       everyone active the choice covers, with the reason where a person
--       stays as they are
--   receipt_sms_preview(...)   the same in numbers, before anything changes
--   set_receipt_sms_for_many(...)   does it; returns how many people changed
--
-- "who" is 'everyone' (every active person), 'members' (active people on the
-- church's roll) or 'groups' (active people in the groups given today).
--
-- Switching ON leaves as they are, and counts:
--   already       it is on for them
--   no_phone      no mobile phone on record
--   bad_phone     the number cannot be a phone number
--   opted_out     the number is marked as wanting no SMS
--   switched_off  it was switched off for them before, by the person in the
--                 member app or by the office; included only when asked for
-- The preview also says how many of those who would change share their phone
-- with someone else: what one of them gave would be read on a shared phone.
--
-- Switching OFF covers everyone who has it on. Only SMS changes: a person's
-- WhatsApp and email choices stay as they are. Nothing is sent by this, and it
-- holds for receipts issued from then on.
--
-- The permission is the one for a single person: 'notifications.manage' or
-- 'members.manage' (the guard on notification_preferences asks again).
-- =============================================================================

CREATE OR REPLACE FUNCTION require_receipt_message_permission() RETURNS void
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF NOT has_permission('notifications.manage') THEN
        PERFORM require_permission('members.manage', 'change how receipt messages come');
    END IF;
END $$;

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
    )
    SELECT n.id, n.number,
           CASE
               WHEN NOT p_on THEN CASE WHEN n.is_on THEN NULL ELSE 'already' END
               WHEN n.is_on                         THEN 'already'
               WHEN nullif(btrim(n.address), '') IS NULL THEN 'no_phone'
               WHEN n.number IS NULL                THEN 'bad_phone'
               WHEN EXISTS (SELECT 1 FROM contact_points cp
                             WHERE cp.church_id = n.church_id AND cp.person_id = n.id
                               AND cp.channel = 'sms' AND cp.opted_out_at IS NOT NULL
                               AND phone_key(cp.address) = phone_key(n.number)) THEN 'opted_out'
               WHEN n.is_on = false AND NOT p_include_switched_off THEN 'switched_off'
           END
    FROM numbered n
$$;

CREATE OR REPLACE FUNCTION receipt_sms_preview(p_on boolean, p_who text, p_group_ids uuid[] DEFAULT '{}',
                                               p_include_switched_off boolean DEFAULT false)
RETURNS TABLE (chosen integer, will_change integer, already integer, no_phone integer, bad_phone integer,
               opted_out integer, switched_off integer, shared_phone integer)
LANGUAGE plpgsql STABLE AS $$
BEGIN
    PERFORM require_receipt_message_permission();
    RETURN QUERY
    WITH a AS MATERIALIZED (
        SELECT * FROM receipt_sms_audience(p_on, p_who, p_group_ids, p_include_switched_off)
    ), phones AS MATERIALIZED (
        -- how many active people of the church have each phone
        SELECT sms_phone(person_address(p.id, 'sms'), c.country_code) AS number, count(*) AS people
        FROM people p JOIN churches c ON c.id = p.church_id
        WHERE p.church_id = current_church_id() AND p.is_active
        GROUP BY 1
    )
    SELECT count(*)::int,
           (count(*) FILTER (WHERE a.problem IS NULL))::int,
           (count(*) FILTER (WHERE a.problem = 'already'))::int,
           (count(*) FILTER (WHERE a.problem = 'no_phone'))::int,
           (count(*) FILTER (WHERE a.problem = 'bad_phone'))::int,
           (count(*) FILTER (WHERE a.problem = 'opted_out'))::int,
           (count(*) FILTER (WHERE a.problem = 'switched_off'))::int,
           (count(*) FILTER (WHERE a.problem IS NULL AND ph.people > 1))::int
    FROM a LEFT JOIN phones ph ON ph.number = a.phone;
END $$;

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

    IF p_on THEN
        INSERT INTO notification_preferences AS np (church_id, person_id, event_type, channel, enabled)
        SELECT v_church, x, e, 'sms', true
        FROM unnest(v_people) x
        CROSS JOIN unnest(ARRAY['receipt_issued', 'receipt_voided']::notification_event_type[]) e
        ON CONFLICT (church_id, person_id, event_type, channel) DO UPDATE
           SET enabled = true, updated_at = now()
         WHERE NOT np.enabled;
    ELSE
        UPDATE notification_preferences
           SET enabled = false, updated_at = now()
         WHERE church_id = v_church AND person_id = ANY (v_people) AND channel = 'sms'
           AND event_type IN ('receipt_issued', 'receipt_voided') AND enabled;
    END IF;
    RETURN cardinality(v_people);
END $$;

REVOKE EXECUTE ON FUNCTION require_receipt_message_permission(),
    receipt_sms_audience(boolean, text, uuid[], boolean), receipt_sms_preview(boolean, text, uuid[], boolean),
    set_receipt_sms_for_many(boolean, text, uuid[], boolean) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION require_receipt_message_permission(),
    receipt_sms_audience(boolean, text, uuid[], boolean), receipt_sms_preview(boolean, text, uuid[], boolean),
    set_receipt_sms_for_many(boolean, text, uuid[], boolean) TO app_user;
