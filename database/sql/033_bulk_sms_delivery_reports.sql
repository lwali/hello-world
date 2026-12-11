-- =============================================================================
-- SDA Church Treasury App — Part 33: an SMS to many people, and whether a
-- message reached the phone.
-- Target: PostgreSQL 14+ (tested on 16). Run after 032.
--
-- Written with the first real SMS provider. Two things were missing.
--
-- 1. AN SMS TO MANY PEOPLE. Until now every message was about a receipt, with
--    wording from a template. A church also needs to tell its members things:
--    a meeting, a camp, a reminder. send_bulk_sms(body, groups, list, ...)
--    sends one wording to everyone in the chosen groups and to a list of
--    names and phones (loaded from a spreadsheet by the screen), each phone
--    once. {{name}} in the wording becomes each person's first name.
--
--    Who gets it and who does not is the database's rule, the same for the
--    preview (bulk_sms_preview) and the sending:
--      * a group gives the active people who are in it today;
--      * a phone is written the international way for the church's country
--        (sms_phone); one that cannot be is left out and counted;
--      * a person with no mobile phone is left out and counted;
--      * a person whose SMS number is marked opted out is left out;
--      * the same phone twice gets the message once;
--      * a wording with {{name}} leaves out a list row that has no name.
--
--    A bulk message is ONE SMS to each phone: the wording is at most 154
--    characters, and it is refused when, with a name filled in or with
--    letters outside the plain SMS alphabet, it would take more than one SMS
--    unit for anyone.
--
--    It needs the new permission 'sms.bulk', an SMS subscription, and enough
--    SMS units: unlike a receipt message, a bulk message the church cannot
--    afford is refused (units the church has, less what bulk messages still
--    waiting will use). Units are charged as each SMS is sent, in the same
--    sms_credit_ledger.
--
--    The message sender claims the recipients with claim_bulk_sms() and
--    reports with mark_bulk_sms(): three tries each, then given up. What is
--    still waiting can be stopped with cancel_bulk_sms().
--
-- 2. WHETHER IT REACHED THE PHONE. 'sent' means the provider accepted the
--    message. The sender now asks the provider afterwards what the network
--    said: claim_delivery_checks(providers) hands out the sent SMS (receipt
--    messages and bulk recipients) still without an answer, a little later
--    each time (1 minute after sending, then 4, 16, 64 minutes ..., six times
--    at most), and mark_delivery() records the answer: 'delivered' with the
--    time, or 'not_delivered' with the network's reason. A message that was
--    not delivered stays 'sent' with delivery_status 'not_delivered': it is
--    not sent again by itself, and its units stay used (the provider charged
--    for it).
--
-- Who may send to many: the Administrator, the Treasurer, the Clerk and the
-- Pastor / Elder get 'sms.bulk'. A church changes that under Users and roles.
-- =============================================================================


-- =============================================================================
-- 1. THE PERMISSION
-- =============================================================================
INSERT INTO permissions (code, module, description) VALUES
    ('sms.bulk', 'notify', 'Send an SMS to many people at once: to groups or to a list')
ON CONFLICT (code) DO NOTHING;

CREATE OR REPLACE FUNCTION administrator_permissions() RETURNS text[]
LANGUAGE sql IMMUTABLE AS $$
    SELECT ARRAY['users.manage', 'settings.manage', 'notifications.templates', 'audit.view',
                 'members.view', 'members.manage', 'members.portal', 'notifications.manage',
                 'receipts.view', 'ledger.view', 'sms.bulk']
$$;

CREATE OR REPLACE FUNCTION seed_church_roles(p_church_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO roles (church_id, name, description, is_system) VALUES
        (p_church_id, 'Administrator',       'Sets up the church, its users and money accounts; records no money', true),
        (p_church_id, 'Treasurer',           'Runs the treasury', true),
        (p_church_id, 'Assistant Treasurer', 'Records giving, prepares payments, and is a second person on approvals', true),
        (p_church_id, 'Receiver / Teller',   'Records tithes and offerings only', true),
        (p_church_id, 'Clerk',               'Keeps the membership records', true),
        (p_church_id, 'Pastor / Elder',      'Views members and reports; a second person on approvals', true),
        (p_church_id, 'Auditor',             'Read-only access to everything incl. audit log', true)
    ON CONFLICT DO NOTHING;

    INSERT INTO role_permissions (church_id, role_id, permission_code)
    SELECT p_church_id, r.id, p.code
    FROM roles r
    JOIN permissions p ON
        (r.name = 'Administrator'       AND p.code = ANY (administrator_permissions()))
     OR (r.name = 'Treasurer'           AND p.module NOT IN ('admin') )
     OR (r.name = 'Treasurer'           AND p.code = 'audit.view')
     OR (r.name = 'Assistant Treasurer' AND p.code IN ('members.view', 'receipts.view', 'receipts.create',
                                                      'receipts.void.request', 'receipts.void.approve',
                                                      'tellers.supervise', 'receipts.print', 'batches.close',
                                                      'members.chat', 'expenses.request', 'payments.create',
                                                      'payments.approve', 'transfers.create', 'transfers.approve',
                                                      'funds.transfer.request', 'funds.transfer.approve',
                                                      'ledger.view', 'pledges.manage'))
     OR (r.name = 'Receiver / Teller'   AND p.code IN ('members.view', 'receipts.view', 'receipts.create',
                                                      'receipts.void.request', 'receipts.print', 'batches.close',
                                                      'members.chat'))
     OR (r.name = 'Clerk'               AND p.code IN ('members.view', 'members.manage', 'members.portal',
                                                      'notifications.manage', 'sms.bulk'))
     OR (r.name = 'Pastor / Elder'      AND p.code IN ('members.view', 'receipts.view', 'expenses.request',
                                                      'expenses.approve', 'budgets.approve', 'ledger.view',
                                                      'receipts.void.approve', 'payments.approve',
                                                      'funds.transfer.approve', 'transfers.approve', 'sms.bulk'))
     OR (r.name = 'Auditor'             AND (p.code LIKE '%.view'))
    WHERE r.church_id = p_church_id
    ON CONFLICT DO NOTHING;
END $$;

-- churches that already exist
INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, 'sms.bulk' FROM roles r
 WHERE r.is_system AND r.name IN ('Administrator', 'Treasurer', 'Clerk', 'Pastor / Elder')
ON CONFLICT DO NOTHING;


-- =============================================================================
-- 2. THE TABLES
-- =============================================================================
CREATE TABLE bulk_sms (
    id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id        uuid NOT NULL REFERENCES churches(id),
    body             text NOT NULL CHECK (btrim(body) <> '' AND char_length(body) <= 154),   -- as typed, {{name}} and all
    sms_sender_id    text,                      -- the sender name it goes out under (fixed when it is sent)
    group_ids        uuid[] NOT NULL DEFAULT '{}',
    audience         text NOT NULL,             -- who it was for, in words: the groups' names and the list
    list_name        text,                      -- the file the list came from
    recipient_count  integer NOT NULL CHECK (recipient_count > 0),
    units            integer NOT NULL CHECK (units > 0),      -- SMS units it needed when it was sent
    left_out         jsonb NOT NULL DEFAULT '{}',             -- how many were left out, by reason
    requested_by     uuid NOT NULL REFERENCES users(id),
    created_at       timestamptz NOT NULL DEFAULT now(),
    cancelled_by     uuid REFERENCES users(id),
    cancelled_at     timestamptz,
    UNIQUE (church_id, id)
);
CREATE INDEX bulk_sms_church_idx ON bulk_sms (church_id, created_at DESC);

CREATE TABLE bulk_sms_recipients (
    id                   uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id            uuid NOT NULL REFERENCES churches(id),
    bulk_sms_id          uuid NOT NULL,
    person_id            uuid,                  -- who it was, when they are on record (no foreign key: the
                                                -- name and phone are copied, and a person can still be removed)
    name                 text,
    phone                text NOT NULL,         -- international, digits only: 2557...
    body                 text NOT NULL,         -- the final wording for this phone
    status               notification_status_type NOT NULL DEFAULT 'queued',
    attempts             smallint NOT NULL DEFAULT 0,
    next_attempt_at      timestamptz NOT NULL DEFAULT now(),
    provider             text,
    provider_message_id  text,
    last_error           text,
    cost                 numeric(10,4),
    sent_at              timestamptz,
    delivered_at         timestamptz,
    delivery_status      text CHECK (delivery_status IN ('delivered', 'not_delivered')),
    delivery_checked_at  timestamptz,
    delivery_checks      smallint NOT NULL DEFAULT 0,
    UNIQUE (church_id, id),
    UNIQUE (bulk_sms_id, phone),
    FOREIGN KEY (church_id, bulk_sms_id) REFERENCES bulk_sms (church_id, id)
);
CREATE INDEX bulk_sms_recipients_pending ON bulk_sms_recipients (next_attempt_at)
    WHERE status IN ('queued', 'failed');
CREATE INDEX bulk_sms_recipients_person_idx ON bulk_sms_recipients (church_id, person_id);

-- a bulk message and its recipients are a record: nothing is deleted
CREATE OR REPLACE FUNCTION bulk_sms_no_delete() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Messages that were sent are a permanent record and cannot be deleted';
END $$;
CREATE TRIGGER trg_bulk_sms_no_delete BEFORE DELETE ON bulk_sms
    FOR EACH ROW EXECUTE FUNCTION bulk_sms_no_delete();
CREATE TRIGGER trg_bulk_sms_recipients_no_delete BEFORE DELETE ON bulk_sms_recipients
    FOR EACH ROW EXECUTE FUNCTION bulk_sms_no_delete();

-- the delivery report of a receipt message
ALTER TABLE notification_outbox
    ADD COLUMN delivery_status      text CHECK (delivery_status IN ('delivered', 'not_delivered')),
    ADD COLUMN delivery_checked_at  timestamptz,
    ADD COLUMN delivery_checks      smallint NOT NULL DEFAULT 0;

-- the three new columns move with the delivery; the content still cannot change
CREATE OR REPLACE FUNCTION outbox_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    v_delivery text[] := ARRAY['status', 'attempts', 'next_attempt_at', 'released_at', 'cancelled_reason',
                               'provider', 'provider_message_id', 'last_error', 'cost',
                               'sent_at', 'delivered_at',
                               'delivery_status', 'delivery_checked_at', 'delivery_checks'];
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Notification messages are a permanent record and cannot be deleted';
    END IF;
    IF (to_jsonb(NEW) - v_delivery) <> (to_jsonb(OLD) - v_delivery) THEN
        RAISE EXCEPTION 'The content of a notification cannot be changed; only its delivery status moves';
    END IF;
    RETURN NEW;
END $$;

-- SMS units used by a bulk recipient sit in the same ledger as a receipt message's
ALTER TABLE sms_credit_ledger
    ADD COLUMN bulk_sms_recipient_id uuid,
    ADD FOREIGN KEY (church_id, bulk_sms_recipient_id) REFERENCES bulk_sms_recipients (church_id, id),
    DROP CONSTRAINT sms_credit_ledger_check,
    ADD CONSTRAINT sms_credit_ledger_usage_check
        CHECK (entry_type <> 'usage' OR (units < 0 AND num_nonnulls(outbox_id, bulk_sms_recipient_id) = 1));
CREATE UNIQUE INDEX sms_credit_ledger_one_bulk_usage ON sms_credit_ledger (bulk_sms_recipient_id)
    WHERE entry_type = 'usage';


-- =============================================================================
-- 3. WHO GETS IT
-- =============================================================================
-- A phone written the international way, digits only (255712000001), for the
-- country it is used in. NULL when it cannot be: too short, too long, or a
-- local number of the wrong length.
CREATE OR REPLACE FUNCTION sms_phone(p_phone text, p_country text DEFAULT 'TZ') RETURNS text
LANGUAGE plpgsql IMMUTABLE AS $$
DECLARE
    v_raw    text := btrim(coalesce(p_phone, ''));
    v_digits text := regexp_replace(v_raw, '[^0-9]', '', 'g');
    v_code   text;
    v_len    int;
BEGIN
    IF v_digits = '' THEN RETURN NULL; END IF;
    IF v_raw LIKE '+%' OR v_digits LIKE '00%' THEN
        v_digits := regexp_replace(v_digits, '^00', '');
        RETURN CASE WHEN length(v_digits) BETWEEN 10 AND 15 THEN v_digits END;
    END IF;
    SELECT c.code, c.len INTO v_code, v_len
    FROM (VALUES ('TZ', '255', 9), ('KE', '254', 9), ('UG', '256', 9), ('RW', '250', 9),
                 ('BI', '257', 8), ('MW', '265', 9), ('ZM', '260', 9)) AS c(country, code, len)
    WHERE c.country = upper(coalesce(p_country, 'TZ'));
    IF v_code IS NULL THEN
        RETURN CASE WHEN length(v_digits) BETWEEN 10 AND 15 AND v_digits NOT LIKE '0%' THEN v_digits END;
    END IF;
    IF v_digits LIKE '0%' AND length(v_digits) = v_len + 1 THEN RETURN v_code || substr(v_digits, 2); END IF;
    IF length(v_digits) = v_len AND v_digits NOT LIKE '0%' THEN RETURN v_code || v_digits; END IF;
    IF v_digits LIKE v_code || '%' AND length(v_digits) = length(v_code) + v_len THEN RETURN v_digits; END IF;
    RETURN NULL;
END $$;

-- Everyone a bulk message would go to, and everyone left out with the reason.
-- p_list is a JSON array of {"name": ..., "phone": ...}. Not called by the app:
-- the preview and the sending read it, for the current church only.
CREATE OR REPLACE FUNCTION bulk_sms_audience(p_group_ids uuid[], p_list jsonb, p_needs_name boolean DEFAULT false)
RETURNS TABLE (person_id uuid, name text, first_name text, phone text, problem text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    WITH church AS (
        SELECT c.id, coalesce(c.country_code, 'TZ') AS country FROM churches c WHERE c.id = current_church_id()
    ), from_groups AS (
        SELECT DISTINCT p.id AS person_id,
               concat_ws(' ', p.first_name, p.last_name) AS name,
               coalesce(nullif(btrim(p.preferred_name), ''), p.first_name) AS first_name,
               p.phone_mobile AS raw_phone,
               sms_phone(p.phone_mobile, ch.country) AS phone
        FROM church ch
        JOIN group_memberships gm ON gm.church_id = ch.id AND gm.group_id = ANY (coalesce(p_group_ids, '{}'))
                                 AND gm.start_date <= church_today(ch.id)
                                 AND (gm.end_date IS NULL OR gm.end_date >= church_today(ch.id))
        JOIN people p ON p.church_id = ch.id AND p.id = gm.person_id AND p.is_active
    ), from_list AS (
        SELECT NULL::uuid AS person_id,
               nullif(btrim(r.value ->> 'name'), '') AS name,
               nullif(split_part(btrim(coalesce(r.value ->> 'name', '')), ' ', 1), '') AS first_name,
               nullif(btrim(r.value ->> 'phone'), '') AS raw_phone,
               sms_phone(r.value ->> 'phone', ch.country) AS phone
        FROM church ch
        CROSS JOIN jsonb_array_elements(CASE WHEN jsonb_typeof(p_list) = 'array' THEN p_list ELSE '[]'::jsonb END) AS r(value)
    ), everyone AS (
        SELECT 1 AS source, g.* FROM from_groups g
        UNION ALL
        SELECT 2, l.* FROM from_list l
    ), checked AS (
        SELECT e.*,
               CASE
                   WHEN e.raw_phone IS NULL THEN 'no_phone'
                   WHEN e.phone IS NULL     THEN 'bad_phone'
                   WHEN e.person_id IS NOT NULL AND EXISTS (
                            SELECT 1 FROM contact_points cp
                            WHERE cp.church_id = current_church_id() AND cp.person_id = e.person_id
                              AND cp.channel = 'sms' AND cp.opted_out_at IS NOT NULL
                              AND phone_key(cp.address) = phone_key(e.phone)) THEN 'opted_out'
                   WHEN p_needs_name AND e.first_name IS NULL THEN 'no_name'
               END AS fault
        FROM everyone e
    ), numbered AS (
        SELECT c.*,
               row_number() OVER (PARTITION BY c.phone ORDER BY c.source, c.name NULLS LAST, c.person_id) AS nth
        FROM checked c
    )
    SELECT n.person_id, n.name, n.first_name, n.phone,
           coalesce(n.fault, CASE WHEN n.nth > 1 THEN 'duplicate' END)
    FROM numbered n
$$;

-- The wording for one person: {{name}} becomes their first name.
CREATE OR REPLACE FUNCTION bulk_sms_body(p_body text, p_first_name text) RETURNS text
LANGUAGE sql IMMUTABLE AS $$
    SELECT btrim(replace(p_body, '{{name}}', coalesce(p_first_name, '')))
$$;

-- SMS units that bulk messages still waiting to go out will use.
CREATE OR REPLACE FUNCTION bulk_sms_units_waiting(p_church_id uuid DEFAULT current_church_id()) RETURNS integer
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT coalesce(sum(greatest(sms_parts(r.body), 1)), 0)::int
    FROM bulk_sms_recipients r
    WHERE r.church_id = p_church_id
      AND (p_church_id = current_church_id() OR is_platform_admin())
      AND (r.status IN ('queued', 'sending') OR (r.status = 'failed' AND r.attempts < 3))
$$;

-- What sending would do, before anything is sent.
CREATE OR REPLACE FUNCTION bulk_sms_preview(p_body text, p_group_ids uuid[] DEFAULT '{}', p_list jsonb DEFAULT '[]')
RETURNS TABLE (recipients integer, units integer, most_parts integer, balance integer, free_units integer,
               enough boolean, has_sms_service boolean,
               no_phone integer, bad_phone integer, opted_out integer, no_name integer, duplicates integer,
               sample jsonb)
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public AS $$
DECLARE v_balance int; v_waiting int;
BEGIN
    PERFORM require_permission('sms.bulk', 'send an SMS to many people');
    SELECT coalesce(sum(l.units), 0) INTO v_balance FROM sms_credit_ledger l WHERE l.church_id = current_church_id();
    v_waiting := bulk_sms_units_waiting();
    RETURN QUERY
    WITH a AS (
        SELECT x.*, bulk_sms_body(p_body, x.first_name) AS text
        FROM bulk_sms_audience(p_group_ids, p_list, coalesce(p_body, '') LIKE '%{{name}}%') x
    ), good AS (
        SELECT a.*, greatest(sms_parts(a.text), 1) AS parts FROM a WHERE a.problem IS NULL
    )
    SELECT (SELECT count(*) FROM good)::int,
           (SELECT coalesce(sum(parts), 0) FROM good)::int,
           (SELECT coalesce(max(parts), 0) FROM good)::int,
           v_balance, v_balance - v_waiting,
           (SELECT coalesce(sum(parts), 0) FROM good) <= v_balance - v_waiting,
           church_has_service(current_church_id(), 'sms', church_today()),
           (SELECT count(*) FROM a WHERE a.problem = 'no_phone')::int,
           (SELECT count(*) FROM a WHERE a.problem = 'bad_phone')::int,
           (SELECT count(*) FROM a WHERE a.problem = 'opted_out')::int,
           (SELECT count(*) FROM a WHERE a.problem = 'no_name')::int,
           (SELECT count(*) FROM a WHERE a.problem = 'duplicate')::int,
           (SELECT coalesce(jsonb_agg(jsonb_build_object('name', s.name, 'phone', s.phone, 'text', s.text, 'parts', s.parts)), '[]'::jsonb)
              FROM (SELECT * FROM good ORDER BY name NULLS LAST, phone LIMIT 5) s);
END $$;


-- =============================================================================
-- 4. SENDING AND STOPPING
-- =============================================================================
CREATE OR REPLACE FUNCTION send_bulk_sms(p_body text, p_group_ids uuid[] DEFAULT '{}', p_list jsonb DEFAULT '[]',
                                         p_list_name text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_church    uuid := current_church_id();
    v_body      text := btrim(coalesce(p_body, ''));
    v_groups    uuid[] := coalesce(p_group_ids, '{}');
    v_list      jsonb := CASE WHEN jsonb_typeof(p_list) = 'array' THEN p_list ELSE '[]'::jsonb END;
    v_id        uuid := gen_random_uuid();
    v_names     text;
    v_count     int;
    v_units     int;
    v_most      int;
    v_free      int;
    v_left_out  jsonb;
    v_rows      jsonb;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('sms.bulk', 'send an SMS to many people');
    IF v_body = '' THEN RAISE EXCEPTION 'Write the message to send'; END IF;
    IF char_length(v_body) > 154 THEN
        RAISE EXCEPTION 'The message is % characters long; the most is 154, so that it goes as one SMS', char_length(v_body);
    END IF;
    IF cardinality(v_groups) = 0 AND jsonb_array_length(v_list) = 0 THEN
        RAISE EXCEPTION 'Choose at least one group, or load a list of phone numbers';
    END IF;
    IF jsonb_array_length(v_list) > 5000 THEN
        RAISE EXCEPTION 'A list holds at most 5,000 phone numbers; send it in parts';
    END IF;
    IF (SELECT count(*) FROM groups g WHERE g.church_id = v_church AND g.id = ANY (v_groups))
       <> (SELECT count(DISTINCT x) FROM unnest(v_groups) AS x) THEN
        RAISE EXCEPTION 'One of the groups chosen is not a group of this church';
    END IF;
    IF NOT church_has_service(v_church, 'sms', church_today()) THEN
        RAISE EXCEPTION 'This church has no active SMS subscription';
    END IF;

    -- one bulk message at a time for a church, so two cannot both count on the same units
    PERFORM pg_advisory_xact_lock(hashtext('bulk_sms:' || v_church::text));

    -- everyone once, with the wording each would get, kept for the steps below
    SELECT coalesce(jsonb_agg(jsonb_build_object('person_id', a.person_id, 'name', a.name, 'phone', a.phone,
                                                 'body', bulk_sms_body(v_body, a.first_name), 'problem', a.problem)), '[]'::jsonb)
      INTO v_rows
    FROM bulk_sms_audience(v_groups, v_list, v_body LIKE '%{{name}}%') a;

    SELECT count(*), coalesce(sum(greatest(sms_parts(w.body), 1)), 0), coalesce(max(sms_parts(w.body)), 0)
      INTO v_count, v_units, v_most
    FROM jsonb_to_recordset(v_rows) AS w(body text, problem text) WHERE w.problem IS NULL;
    IF v_count = 0 THEN
        RAISE EXCEPTION 'Nobody chosen has a mobile phone number the message can go to';
    END IF;
    IF v_most > 1 THEN
        RAISE EXCEPTION 'The message would take % SMS for some people; shorten it so that it goes as one SMS', v_most;
    END IF;

    SELECT coalesce(sum(l.units), 0) - bulk_sms_units_waiting(v_church) INTO v_free
    FROM sms_credit_ledger l WHERE l.church_id = v_church;
    IF v_units > v_free THEN
        RAISE EXCEPTION 'This message needs % SMS units and the church has % to use; ask for a top-up first', v_units, v_free;
    END IF;

    SELECT coalesce(jsonb_object_agg(x.problem, x.n), '{}'::jsonb) INTO v_left_out
    FROM (SELECT w.problem, count(*) AS n FROM jsonb_to_recordset(v_rows) AS w(problem text)
          WHERE w.problem IS NOT NULL GROUP BY w.problem) x;

    SELECT string_agg(g.name, ', ' ORDER BY g.name) INTO v_names
    FROM groups g WHERE g.church_id = v_church AND g.id = ANY (v_groups);

    INSERT INTO bulk_sms (id, church_id, body, sms_sender_id, group_ids, audience, list_name,
                          recipient_count, units, left_out, requested_by)
    VALUES (v_id, v_church, v_body, sms_sender_id_for(v_church), v_groups,
            concat_ws('; ', v_names,
                      CASE WHEN jsonb_array_length(v_list) > 0
                           THEN 'list' || coalesce(' ' || nullif(btrim(p_list_name), ''), '') END),
            nullif(btrim(p_list_name), ''), v_count, v_units, v_left_out, current_app_user_id());

    INSERT INTO bulk_sms_recipients (church_id, bulk_sms_id, person_id, name, phone, body)
    SELECT v_church, v_id, w.person_id, w.name, w.phone, w.body
    FROM jsonb_to_recordset(v_rows) AS w(person_id uuid, name text, phone text, body text, problem text)
    WHERE w.problem IS NULL;

    RETURN v_id;
END $$;

-- Stop what has not gone out yet. Returns how many were stopped.
CREATE OR REPLACE FUNCTION cancel_bulk_sms(p_id uuid) RETURNS integer
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE v_stopped int;
BEGIN
    PERFORM require_church_access(true);
    PERFORM require_permission('sms.bulk', 'stop an SMS to many people');
    PERFORM 1 FROM bulk_sms b WHERE b.id = p_id AND b.church_id = current_church_id() FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'No such message to many people in this church'; END IF;

    UPDATE bulk_sms_recipients r
       SET status = 'cancelled'
     WHERE r.bulk_sms_id = p_id AND r.church_id = current_church_id() AND r.status IN ('queued', 'failed');
    GET DIAGNOSTICS v_stopped = ROW_COUNT;
    IF v_stopped = 0 THEN
        RAISE EXCEPTION 'Nothing is left to stop: every SMS of this message has gone out or was already stopped';
    END IF;

    UPDATE bulk_sms SET cancelled_by = current_app_user_id(), cancelled_at = now()
     WHERE id = p_id AND cancelled_at IS NULL;
    RETURN v_stopped;
END $$;

-- A bulk message with who sent it and how far it has got.
CREATE VIEW v_bulk_sms WITH (security_invoker = true) AS
SELECT b.id, b.church_id, b.body, b.sms_sender_id, b.audience, b.list_name, b.recipient_count, b.units,
       b.left_out, b.requested_by, u.full_name AS requested_by_name, b.created_at,
       b.cancelled_by, cu.full_name AS cancelled_by_name, b.cancelled_at,
       coalesce(r.waiting, 0)        AS waiting,
       coalesce(r.sent, 0)           AS sent,
       coalesce(r.delivered, 0)      AS delivered,
       coalesce(r.not_delivered, 0)  AS not_delivered,
       coalesce(r.failed, 0)         AS failed,
       coalesce(r.cancelled, 0)      AS cancelled,
       coalesce(r.units_used, 0)     AS units_used
FROM bulk_sms b
JOIN users u ON u.id = b.requested_by
LEFT JOIN users cu ON cu.id = b.cancelled_by
LEFT JOIN LATERAL (
    SELECT count(*) FILTER (WHERE x.status IN ('queued', 'sending') OR (x.status = 'failed' AND x.attempts < 3))::int AS waiting,
           count(*) FILTER (WHERE x.status IN ('sent', 'delivered'))::int                                            AS sent,
           count(*) FILTER (WHERE x.status = 'delivered')::int                                                        AS delivered,
           count(*) FILTER (WHERE x.delivery_status = 'not_delivered')::int                                           AS not_delivered,
           count(*) FILTER (WHERE x.status = 'failed' AND x.attempts >= 3)::int                                       AS failed,
           count(*) FILTER (WHERE x.status = 'cancelled')::int                                                        AS cancelled,
           coalesce(sum(greatest(sms_parts(x.body), 1)) FILTER (WHERE x.status IN ('sent', 'delivered')), 0)::int     AS units_used
    FROM bulk_sms_recipients x WHERE x.bulk_sms_id = b.id
) r ON true;


-- =============================================================================
-- 5. THE MESSAGE SENDER (role notification_worker)
-- =============================================================================
CREATE OR REPLACE FUNCTION claim_bulk_sms(p_limit int DEFAULT 50)
RETURNS TABLE (recipient_id uuid, phone text, sender_id text, body text)
LANGUAGE sql SECURITY DEFINER SET search_path = public AS $$
    UPDATE bulk_sms_recipients r
       SET status = 'sending', attempts = r.attempts + 1
      FROM bulk_sms b
     WHERE b.id = r.bulk_sms_id
       AND r.id IN (SELECT q.id FROM bulk_sms_recipients q
                    WHERE q.status IN ('queued', 'failed') AND q.attempts < 3 AND q.next_attempt_at <= now()
                    ORDER BY q.next_attempt_at
                    LIMIT p_limit
                    FOR UPDATE SKIP LOCKED)
    RETURNING r.id, r.phone, b.sms_sender_id, r.body
$$;

-- Report back. A sent SMS uses the church's units at once.
CREATE OR REPLACE FUNCTION mark_bulk_sms(p_recipient_id uuid, p_ok boolean, p_provider text DEFAULT NULL,
                                         p_provider_message_id text DEFAULT NULL,
                                         p_error text DEFAULT NULL, p_cost numeric DEFAULT NULL)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE r bulk_sms_recipients;
BEGIN
    UPDATE bulk_sms_recipients x
       SET status              = CASE WHEN p_ok THEN 'sent' ELSE 'failed' END::notification_status_type,
           provider            = coalesce(p_provider, x.provider),
           provider_message_id = coalesce(p_provider_message_id, x.provider_message_id),
           last_error          = p_error,
           cost                = coalesce(p_cost, x.cost),
           sent_at             = CASE WHEN p_ok THEN now() END,
           next_attempt_at     = CASE WHEN p_ok THEN x.next_attempt_at
                                      ELSE now() + make_interval(mins => 5 * x.attempts * x.attempts) END
     WHERE x.id = p_recipient_id AND x.status = 'sending'
    RETURNING x.* INTO r;
    IF FOUND AND p_ok THEN
        INSERT INTO sms_credit_ledger (church_id, entry_type, units, bulk_sms_recipient_id, created_by)
        VALUES (r.church_id, 'usage', -greatest(sms_parts(r.body), 1), r.id, NULL)
        ON CONFLICT DO NOTHING;
    END IF;
END $$;

-- Sent SMS that still have no answer from the network, for the providers that
-- can be asked. Each is handed out a little later every time, six times at most.
CREATE OR REPLACE FUNCTION claim_delivery_checks(p_providers text[], p_limit int DEFAULT 50)
RETURNS TABLE (kind text, id uuid, provider text, provider_message_id text)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    RETURN QUERY
    UPDATE notification_outbox o
       SET delivery_checks = o.delivery_checks + 1, delivery_checked_at = now()
     WHERE o.id IN (SELECT q.id FROM notification_outbox q
                    WHERE q.channel = 'sms' AND q.status = 'sent' AND q.delivery_status IS NULL
                      AND q.provider_message_id IS NOT NULL AND q.provider = ANY (p_providers)
                      AND q.delivery_checks < 6 AND q.sent_at > now() - interval '3 days'
                      AND coalesce(q.delivery_checked_at, q.sent_at)
                          <= now() - make_interval(mins => (4 ^ q.delivery_checks)::int)
                    ORDER BY q.sent_at
                    LIMIT p_limit
                    FOR UPDATE SKIP LOCKED)
    RETURNING 'notification'::text, o.id, o.provider, o.provider_message_id;

    RETURN QUERY
    UPDATE bulk_sms_recipients r
       SET delivery_checks = r.delivery_checks + 1, delivery_checked_at = now()
     WHERE r.id IN (SELECT q.id FROM bulk_sms_recipients q
                    WHERE q.status = 'sent' AND q.delivery_status IS NULL
                      AND q.provider_message_id IS NOT NULL AND q.provider = ANY (p_providers)
                      AND q.delivery_checks < 6 AND q.sent_at > now() - interval '3 days'
                      AND coalesce(q.delivery_checked_at, q.sent_at)
                          <= now() - make_interval(mins => (4 ^ q.delivery_checks)::int)
                    ORDER BY q.sent_at
                    LIMIT p_limit
                    FOR UPDATE SKIP LOCKED)
    RETURNING 'bulk'::text, r.id, r.provider, r.provider_message_id;
END $$;

-- What the network said: p_delivered true with the time, or false with the reason.
CREATE OR REPLACE FUNCTION mark_delivery(p_kind text, p_id uuid, p_delivered boolean,
                                         p_at timestamptz DEFAULT NULL, p_detail text DEFAULT NULL)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF p_kind = 'notification' THEN
        UPDATE notification_outbox
           SET status          = CASE WHEN p_delivered THEN 'delivered'::notification_status_type ELSE status END,
               delivered_at    = CASE WHEN p_delivered THEN coalesce(p_at, now()) END,
               delivery_status = CASE WHEN p_delivered THEN 'delivered' ELSE 'not_delivered' END,
               last_error      = CASE WHEN p_delivered THEN last_error ELSE left(coalesce(p_detail, 'Not delivered'), 500) END
         WHERE id = p_id AND status = 'sent';
    ELSIF p_kind = 'bulk' THEN
        UPDATE bulk_sms_recipients
           SET status          = CASE WHEN p_delivered THEN 'delivered'::notification_status_type ELSE status END,
               delivered_at    = CASE WHEN p_delivered THEN coalesce(p_at, now()) END,
               delivery_status = CASE WHEN p_delivered THEN 'delivered' ELSE 'not_delivered' END,
               last_error      = CASE WHEN p_delivered THEN last_error ELSE left(coalesce(p_detail, 'Not delivered'), 500) END
         WHERE id = p_id AND status = 'sent';
    ELSE
        RAISE EXCEPTION 'A delivery report is for a notification or a bulk recipient, not %', p_kind;
    END IF;
END $$;


-- =============================================================================
-- 6. RLS, AUDIT, GRANTS
-- =============================================================================
DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY['bulk_sms', 'bulk_sms_recipients'] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON %I
                 USING (church_id = current_church_id())
                 WITH CHECK (church_id = current_church_id())', t);
        -- read by those who may send, and by those who read the audit log
        EXECUTE format(
            'CREATE POLICY bulk_sms_permission ON %I AS RESTRICTIVE FOR SELECT
                 USING (has_permission(''sms.bulk'') OR has_permission(''audit.view''))', t);
    END LOOP;
END $$;

SELECT enable_audit('bulk_sms');

-- read-only to the app: written by send_bulk_sms / cancel_bulk_sms and the sender
GRANT SELECT ON bulk_sms, bulk_sms_recipients, v_bulk_sms TO app_user;

REVOKE EXECUTE ON FUNCTION sms_phone(text, text), bulk_sms_audience(uuid[], jsonb, boolean),
    bulk_sms_body(text, text), bulk_sms_units_waiting(uuid), bulk_sms_preview(text, uuid[], jsonb),
    send_bulk_sms(text, uuid[], jsonb, text), cancel_bulk_sms(uuid), bulk_sms_no_delete(),
    claim_bulk_sms(int), mark_bulk_sms(uuid, boolean, text, text, text, numeric),
    claim_delivery_checks(text[], int), mark_delivery(text, uuid, boolean, timestamptz, text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION sms_phone(text, text), bulk_sms_body(text, text), bulk_sms_units_waiting(uuid),
    bulk_sms_preview(text, uuid[], jsonb), send_bulk_sms(text, uuid[], jsonb, text),
    cancel_bulk_sms(uuid) TO app_user;
GRANT EXECUTE ON FUNCTION claim_bulk_sms(int), mark_bulk_sms(uuid, boolean, text, text, text, numeric),
    claim_delivery_checks(text[], int), mark_delivery(text, uuid, boolean, timestamptz, text) TO notification_worker;
