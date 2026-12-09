-- =============================================================================
-- SDA Church Treasury App — Part 6: Notifications (SMS / email / WhatsApp)
-- Target: PostgreSQL 14+ (tested on 16). Run after 005.
--
-- Covers the deferred request: "notify a parent or guardian when a child gives".
--
-- Who gets told when a receipt is issued or voided:
--   1. The giver, on each channel they opted into (notification_preferences).
--   2. Everyone listed in notification_contacts for that giver (a parent,
--      guardian, spouse ...), on the channel given there.
--   3. If the giver is a minor and has NO explicit contacts, their current
--      parents/guardians from the family tree (parent_child), by SMS, else
--      email. Turn off with church setting 'notifications.guardians_of_minors'.
-- Messages go into notification_outbox; a worker sends them and records the
-- provider's reply. Rows are queued by a trigger, so no app code can forget.
--
-- When they go out (church setting 'notifications.send_mode'):
--   'teller_close' (default): receipt messages are written as 'held' and
--      only released to the worker when the teller who issued the receipt
--      closes their day with close_teller_day(). A receipt voided before
--      then has its held messages cancelled and nothing is sent, so the
--      giver only ever sees the corrected receipt that replaces it.
--   'immediate': messages are queued as soon as the receipt is issued.
-- A void after the original message went out still sends the cancellation.
-- =============================================================================

CREATE TYPE notification_event_type AS ENUM
    ('receipt_issued', 'receipt_voided', 'pledge_reminder', 'giving_statement', 'general');
CREATE TYPE notification_status_type AS ENUM
    ('held', 'queued', 'sending', 'sent', 'delivered', 'failed', 'cancelled');


-- =============================================================================
-- 1. A PERSON'S OWN PREFERENCES (opt-in per event and channel)
-- =============================================================================
CREATE TABLE notification_preferences (
    church_id     uuid NOT NULL,
    person_id     uuid NOT NULL,
    event_type    notification_event_type NOT NULL,
    channel       contact_channel_type NOT NULL,
    enabled       boolean NOT NULL DEFAULT true,
    language      text,                       -- overrides churches.default_language
    updated_at    timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (church_id, person_id, event_type, channel),
    FOREIGN KEY (church_id, person_id) REFERENCES people (church_id, id) ON DELETE CASCADE
);


-- =============================================================================
-- 2. EXTRA PEOPLE TO NOTIFY ABOUT SOMEONE'S GIVING (parent, guardian ...)
-- The recipient can be a person in the church (address taken from their
-- contact points) or someone outside it (name + address typed in).
-- =============================================================================
CREATE TABLE notification_contacts (
    id                   uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id            uuid NOT NULL,
    subject_person_id    uuid NOT NULL,          -- whose giving triggers it (the child)
    recipient_person_id  uuid,                   -- the parent / guardian, if in people
    recipient_name       text,                   -- if not in people
    relationship         text NOT NULL DEFAULT 'guardian'
                         CHECK (relationship IN ('parent', 'guardian', 'spouse', 'sponsor', 'other')),
    channel              contact_channel_type NOT NULL DEFAULT 'sms',
    address              text,                   -- phone/email; NULL = use recipient's primary
    events               notification_event_type[] NOT NULL DEFAULT '{receipt_issued}',
    valid_until          date,                   -- e.g. the child's 18th birthday
    consent_given_at     timestamptz,            -- when the recipient agreed to receive messages
    is_active            boolean NOT NULL DEFAULT true,
    notes                text,
    created_by           uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    created_at           timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    CHECK (recipient_person_id IS NOT NULL OR (recipient_name IS NOT NULL AND address IS NOT NULL)),
    CHECK (recipient_person_id IS DISTINCT FROM subject_person_id),
    FOREIGN KEY (church_id, subject_person_id)   REFERENCES people (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, recipient_person_id) REFERENCES people (church_id, id) ON DELETE CASCADE
);
CREATE INDEX notification_contacts_subject_idx ON notification_contacts (church_id, subject_person_id) WHERE is_active;


-- =============================================================================
-- 3. TEMPLATES (church_id NULL = built-in default; a church can override)
-- Placeholders: {{giver_name}} {{receipt_number}} {{date}} {{total}} {{currency}}
--               {{lines}} {{church_name}} {{recipient_name}}
-- =============================================================================
CREATE TABLE notification_templates (
    id            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id     uuid REFERENCES churches(id),
    event_type    notification_event_type NOT NULL,
    channel       contact_channel_type NOT NULL,
    language      text NOT NULL DEFAULT 'en',
    audience      text NOT NULL DEFAULT 'giver' CHECK (audience IN ('giver', 'contact')),
    subject       text,                       -- email only
    body          text NOT NULL,
    is_active     boolean NOT NULL DEFAULT true,
    UNIQUE NULLS NOT DISTINCT (church_id, event_type, channel, language, audience)
);

INSERT INTO notification_templates (church_id, event_type, channel, language, audience, subject, body) VALUES
 (NULL, 'receipt_issued', 'sms',   'en', 'giver',   NULL,
  '{{church_name}}: Thank you {{giver_name}}. Receipt {{receipt_number}} {{date}}: {{lines}}. Total {{currency}} {{total}}.'),
 (NULL, 'receipt_issued', 'sms',   'en', 'contact', NULL,
  '{{church_name}}: {{giver_name}} returned/gave {{currency}} {{total}} on {{date}} ({{lines}}). Receipt {{receipt_number}}.'),
 (NULL, 'receipt_issued', 'email', 'en', 'giver',   'Your receipt {{receipt_number}} from {{church_name}}',
  'Dear {{giver_name}},\n\nThank you for your faithfulness. Receipt {{receipt_number}} dated {{date}}:\n{{lines}}\nTotal: {{currency}} {{total}}\n\n{{church_name}} Treasury'),
 (NULL, 'receipt_issued', 'email', 'en', 'contact', '{{giver_name}} gave at {{church_name}}',
  'Dear {{recipient_name}},\n\n{{giver_name}} gave {{currency}} {{total}} on {{date}}:\n{{lines}}\nReceipt {{receipt_number}}.\n\n{{church_name}} Treasury'),
 (NULL, 'receipt_voided', 'sms',   'en', 'giver',   NULL,
  '{{church_name}}: Receipt {{receipt_number}} of {{currency}} {{total}} has been cancelled. Please contact the treasurer if this is unexpected.'),
 (NULL, 'receipt_voided', 'sms',   'en', 'contact', NULL,
  '{{church_name}}: Receipt {{receipt_number}} for {{giver_name}} ({{currency}} {{total}}) has been cancelled.'),
 (NULL, 'receipt_voided', 'email', 'en', 'giver',   'Receipt {{receipt_number}} from {{church_name}} cancelled',
  'Dear {{giver_name}},\n\nReceipt {{receipt_number}} dated {{date}} for {{currency}} {{total}} has been cancelled. Please contact the treasurer if this is unexpected.\n\n{{church_name}} Treasury'),
 (NULL, 'receipt_voided', 'email', 'en', 'contact', 'Receipt for {{giver_name}} at {{church_name}} cancelled',
  'Dear {{recipient_name}},\n\nReceipt {{receipt_number}} for {{giver_name}} ({{currency}} {{total}}) has been cancelled.\n\n{{church_name}} Treasury'),
 (NULL, 'receipt_issued', 'sms',   'sw', 'giver',   NULL,
  '{{church_name}}: Asante {{giver_name}}. Risiti {{receipt_number}} {{date}}: {{lines}}. Jumla {{currency}} {{total}}.'),
 (NULL, 'receipt_issued', 'sms',   'sw', 'contact', NULL,
  '{{church_name}}: {{giver_name}} ametoa {{currency}} {{total}} tarehe {{date}} ({{lines}}). Risiti {{receipt_number}}.'),
 (NULL, 'receipt_voided', 'sms',   'sw', 'giver',   NULL,
  '{{church_name}}: Risiti {{receipt_number}} ya {{currency}} {{total}} imefutwa. Wasiliana na mhazini kama hukutarajia.'),
 (NULL, 'receipt_voided', 'sms',   'sw', 'contact', NULL,
  '{{church_name}}: Risiti {{receipt_number}} ya {{giver_name}} ({{currency}} {{total}}) imefutwa.');


-- =============================================================================
-- 4. OUTBOX (one row per message to send)
-- =============================================================================
CREATE TABLE notification_outbox (
    id                   uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id            uuid NOT NULL REFERENCES churches(id),
    event_type           notification_event_type NOT NULL,
    channel              contact_channel_type NOT NULL,
    audience             text NOT NULL CHECK (audience IN ('giver', 'contact')),
    reason               text NOT NULL CHECK (reason IN ('own_preference', 'contact', 'guardian_of_minor', 'manual')),
    recipient_person_id  uuid,
    recipient_name       text,
    recipient_address    text NOT NULL,
    subject_person_id    uuid,                     -- whose giving it is about
    receipt_id           uuid,
    language             text NOT NULL DEFAULT 'en',
    payload              jsonb NOT NULL,           -- values for the template placeholders
    rendered_subject     text,                     -- final wording, written once when the row is
    rendered_body        text,                     -- created (trg_outbox_render); never changes
    status               notification_status_type NOT NULL DEFAULT 'queued',
    released_at          timestamptz,              -- when a held row was let out to the worker
    cancelled_reason     text,                     -- e.g. 'receipt voided before teller close'
    resend_of            uuid,                     -- the message this one re-sends
    sms_sender_id        text,                     -- SMS only: the sender name it goes out under (locked)
    requested_by         uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    attempts             smallint NOT NULL DEFAULT 0,
    next_attempt_at      timestamptz NOT NULL DEFAULT now(),
    provider             text,                     -- 'africastalking', 'twilio', 'smtp' ...
    provider_message_id  text,
    last_error           text,
    cost                 numeric(10,4),
    sent_at              timestamptz,
    delivered_at         timestamptz,
    created_at           timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, recipient_person_id) REFERENCES people (church_id, id),
    FOREIGN KEY (church_id, subject_person_id)   REFERENCES people (church_id, id),
    FOREIGN KEY (church_id, receipt_id)          REFERENCES receipts (church_id, id),
    FOREIGN KEY (church_id, resend_of)           REFERENCES notification_outbox (church_id, id)
);
-- the same message never goes to the same address twice for one receipt event
-- (a deliberate resend_notification() is the only exception)
CREATE UNIQUE INDEX notification_outbox_dedupe
    ON notification_outbox (church_id, receipt_id, event_type, channel, recipient_address)
    WHERE receipt_id IS NOT NULL AND resend_of IS NULL;
CREATE INDEX notification_outbox_pending ON notification_outbox (next_attempt_at)
    WHERE status IN ('queued', 'failed');
CREATE INDEX notification_outbox_held ON notification_outbox (church_id, receipt_id)
    WHERE status = 'held';


-- =============================================================================
-- 3b. SMS SENDER IDS (the name an SMS shows as coming from)
-- A church can have its own sender ID (e.g. 'TEMEKE SDA'). Providers must
-- register it first, so it is used only once a platform admin has marked it
-- approved. Until then, and for churches without one, SMS go out under the
-- generic sender ID in platform_settings 'sms.default_sender_id'. If that is
-- not set either, sms_sender_id stays NULL and the provider account default
-- is used. App users can only read these tables; changes go through the
-- functions below.
-- =============================================================================
CREATE TABLE platform_settings (                 -- not per church; set by the platform operator
    key          text PRIMARY KEY,
    value        jsonb NOT NULL,
    updated_by   uuid REFERENCES users(id),
    updated_at   timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE church_sms_sender_ids (
    church_id     uuid PRIMARY KEY REFERENCES churches(id),
    sender_id     text NOT NULL CHECK (sender_id ~ '^[A-Za-z0-9][A-Za-z0-9 .-]{0,10}$'),   -- 11 characters max
    status        text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'rejected')),
    provider      text,                          -- where it is registered: 'africastalking' ...
    requested_by  uuid REFERENCES users(id),
    requested_at  timestamptz NOT NULL DEFAULT now(),
    reviewed_by   uuid REFERENCES users(id),
    reviewed_at   timestamptz,
    review_note   text
);

-- Church admin (settings.manage) asks for a sender ID, or changes it. A
-- change goes back to 'pending', so the generic ID is used until approved.
-- NULL removes the church's own ID.
CREATE OR REPLACE FUNCTION request_sms_sender_id(p_sender_id text) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF current_church_id() IS NULL THEN RAISE EXCEPTION 'app.current_church_id is not set'; END IF;
    IF NOT has_permission('settings.manage') THEN
        RAISE EXCEPTION 'Only a church admin can set the SMS sender ID';
    END IF;
    IF nullif(trim(p_sender_id), '') IS NULL THEN
        DELETE FROM church_sms_sender_ids WHERE church_id = current_church_id();
        RETURN;
    END IF;
    INSERT INTO church_sms_sender_ids (church_id, sender_id, requested_by)
    VALUES (current_church_id(), trim(p_sender_id), current_app_user_id())
    ON CONFLICT (church_id) DO UPDATE
       SET sender_id = EXCLUDED.sender_id, status = 'pending', requested_by = EXCLUDED.requested_by,
           requested_at = now(), reviewed_by = NULL, reviewed_at = NULL, review_note = NULL
     WHERE church_sms_sender_ids.sender_id IS DISTINCT FROM EXCLUDED.sender_id;
END $$;

-- Platform admin records the provider's answer.
CREATE OR REPLACE FUNCTION review_sms_sender_id(p_church_id uuid, p_approved boolean,
                                                p_provider text DEFAULT NULL, p_note text DEFAULT NULL)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM users WHERE id = current_app_user_id() AND is_platform_admin AND is_active) THEN
        RAISE EXCEPTION 'Only a platform admin can approve a sender ID';
    END IF;
    UPDATE church_sms_sender_ids
       SET status = CASE WHEN p_approved THEN 'approved' ELSE 'rejected' END,
           provider = coalesce(p_provider, provider), reviewed_by = current_app_user_id(),
           reviewed_at = now(), review_note = p_note
     WHERE church_id = p_church_id;
    IF NOT FOUND THEN RAISE EXCEPTION 'That church has not asked for a sender ID'; END IF;
END $$;

-- Platform admin sets the generic sender ID (NULL clears it).
CREATE OR REPLACE FUNCTION set_default_sms_sender_id(p_sender_id text) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM users WHERE id = current_app_user_id() AND is_platform_admin AND is_active) THEN
        RAISE EXCEPTION 'Only a platform admin can set the generic sender ID';
    END IF;
    IF nullif(trim(p_sender_id), '') IS NULL THEN
        DELETE FROM platform_settings WHERE key = 'sms.default_sender_id';
    ELSE
        INSERT INTO platform_settings (key, value, updated_by)
        VALUES ('sms.default_sender_id', to_jsonb(trim(p_sender_id)), current_app_user_id())
        ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now();
    END IF;
END $$;

-- The sender ID an SMS from this church goes out under right now.
CREATE OR REPLACE FUNCTION sms_sender_id_for(p_church_id uuid) RETURNS text
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT coalesce(
        (SELECT sender_id FROM church_sms_sender_ids WHERE church_id = p_church_id AND status = 'approved'),
        (SELECT value #>> '{}' FROM platform_settings WHERE key = 'sms.default_sender_id'))
$$;


-- =============================================================================
-- 4a. MESSAGE CONTENT IS FIXED AT CREATION
-- The wording is rendered from the template when the row is written, so a
-- later template edit only affects new messages. A resend copies the original
-- wording. After that, nobody can change what a message says or who it is
-- about: only the delivery columns (status, attempts, provider reply ...) move.
-- App users cannot insert, update or delete outbox rows directly at all; rows
-- come only from the receipt trigger and the functions below.
-- =============================================================================
CREATE OR REPLACE FUNCTION render_notification(p_church_id uuid, p_event notification_event_type,
                                               p_channel contact_channel_type, p_language text,
                                               p_audience text, p_payload jsonb,
                                               OUT subject text, OUT body text)
LANGUAGE plpgsql STABLE AS $$
DECLARE kv record;
BEGIN
    -- church's own wording first, then built-in; asked language first, then English;
    -- WhatsApp falls back to the SMS wording
    SELECT t.subject, t.body INTO subject, body
    FROM notification_templates t
    WHERE t.event_type = p_event AND t.audience = p_audience AND t.is_active
      AND (t.church_id = p_church_id OR t.church_id IS NULL)
      AND t.channel IN (p_channel, CASE WHEN p_channel = 'whatsapp' THEN 'sms'::contact_channel_type END)
      AND t.language IN (p_language, 'en')
    ORDER BY (t.channel = p_channel) DESC, (t.language = p_language) DESC, (t.church_id IS NOT NULL) DESC
    LIMIT 1;
    IF body IS NULL THEN RETURN; END IF;
    body := replace(body, '\n', E'\n');
    FOR kv IN SELECT key, value FROM jsonb_each_text(p_payload) LOOP
        subject := replace(subject, '{{' || kv.key || '}}', coalesce(kv.value, ''));
        body    := replace(body,    '{{' || kv.key || '}}', coalesce(kv.value, ''));
    END LOOP;
END $$;

CREATE OR REPLACE FUNCTION outbox_render() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.resend_of IS NOT NULL THEN
        -- a resend says exactly what the original said
        SELECT o.rendered_subject, o.rendered_body INTO NEW.rendered_subject, NEW.rendered_body
        FROM notification_outbox o WHERE o.id = NEW.resend_of;
    ELSE
        -- whatever the caller passed is ignored: the wording comes from the template only
        SELECT r.subject, r.body INTO NEW.rendered_subject, NEW.rendered_body
        FROM render_notification(NEW.church_id, NEW.event_type, NEW.channel, NEW.language,
                                 NEW.audience, NEW.payload) r;
    END IF;
    -- the sender ID is fixed with the message too (a resend uses the current one)
    NEW.sms_sender_id := CASE WHEN NEW.channel = 'sms' THEN sms_sender_id_for(NEW.church_id) END;
    IF NEW.rendered_body IS NULL THEN
        NEW.status := 'cancelled';
        NEW.cancelled_reason := format('no template for %s / %s / %s', NEW.event_type, NEW.channel, NEW.audience);
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_outbox_render BEFORE INSERT ON notification_outbox
    FOR EACH ROW EXECUTE FUNCTION outbox_render();

CREATE OR REPLACE FUNCTION outbox_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    v_delivery text[] := ARRAY['status', 'attempts', 'next_attempt_at', 'released_at', 'cancelled_reason',
                               'provider', 'provider_message_id', 'last_error', 'cost',
                               'sent_at', 'delivered_at'];
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Notification messages are a permanent record and cannot be deleted';
    END IF;
    IF (to_jsonb(NEW) - v_delivery) <> (to_jsonb(OLD) - v_delivery) THEN
        RAISE EXCEPTION 'The content of a notification cannot be changed; only its delivery status moves';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_outbox_guard BEFORE UPDATE OR DELETE ON notification_outbox
    FOR EACH ROW EXECUTE FUNCTION outbox_guard();


-- =============================================================================
-- 4b. TELLER DAY CLOSURES (the moment held messages are released)
-- One row per teller per business day. Closing again later the same day is
-- allowed and releases anything issued since (closed_at moves forward).
-- Can point at the 'teller_close' money transfer that moved the cash.
-- =============================================================================
CREATE TABLE teller_day_closures (
    id                      uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id               uuid NOT NULL REFERENCES churches(id),
    teller_user_id          uuid NOT NULL REFERENCES users(id),
    business_date           date NOT NULL,
    closed_by               uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    closed_at               timestamptz NOT NULL DEFAULT now(),
    times_closed            smallint NOT NULL DEFAULT 1,
    receipts_count          int NOT NULL DEFAULT 0,      -- issued receipts on the day
    receipts_total          numeric(14,2) NOT NULL DEFAULT 0,
    cash_total              numeric(14,2) NOT NULL DEFAULT 0,   -- part of receipts_total paid in cash:
    non_cash_total          numeric(14,2) NOT NULL DEFAULT 0,   -- what the teller should hand over / the rest
    notifications_released  int NOT NULL DEFAULT 0,      -- running total over all closes
    money_transfer_id       uuid,
    notes                   text,
    UNIQUE (church_id, id),
    UNIQUE (church_id, teller_user_id, business_date),
    FOREIGN KEY (church_id, money_transfer_id) REFERENCES money_transfers (church_id, id)
);


-- =============================================================================
-- 5. RESOLVING ADDRESSES AND QUEUEING
-- =============================================================================
-- Best address for a person on a channel: primary verified contact point,
-- then any contact point, then people.phone_mobile / people.email.
CREATE OR REPLACE FUNCTION person_address(p_person_id uuid, p_channel contact_channel_type)
RETURNS text LANGUAGE sql STABLE AS $$
    SELECT coalesce(
        (SELECT address FROM contact_points
          WHERE person_id = p_person_id AND channel = p_channel AND opted_out_at IS NULL
          ORDER BY is_primary DESC, verified_at IS NULL, created_at LIMIT 1),
        (SELECT CASE WHEN p_channel IN ('sms', 'whatsapp') THEN p.phone_mobile
                     WHEN p_channel = 'email' THEN p.email::text END
           FROM people p WHERE p.id = p_person_id)
    )
$$;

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

    -- 1. the giver's own opt-ins
    FOR c IN
        SELECT np.channel, coalesce(np.language, v_lang) AS lang, person_address(r.person_id, np.channel) AS addr
        FROM notification_preferences np
        WHERE np.person_id = r.person_id AND np.event_type = p_event AND np.enabled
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

-- Queue automatically when a receipt is issued or voided
CREATE OR REPLACE FUNCTION receipts_notify() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$   -- app users cannot write the outbox
BEGIN
    IF NEW.status = 'issued' AND OLD.status = 'draft' THEN
        -- 'held' until the teller closes the day (or 'queued' in immediate mode)
        PERFORM enqueue_receipt_notifications(NEW.id, 'receipt_issued');

    ELSIF NEW.status = 'voided' AND OLD.status <> 'voided' THEN
        -- Withdraw every message about this receipt that has not gone out yet.
        UPDATE notification_outbox
           SET status = 'cancelled', cancelled_reason = 'receipt voided before the message went out'
         WHERE receipt_id = NEW.id AND event_type = 'receipt_issued'
           AND status IN ('held', 'queued', 'failed');
        -- Send a cancellation only if the original may already have reached someone.
        IF EXISTS (SELECT 1 FROM notification_outbox
                   WHERE receipt_id = NEW.id AND event_type = 'receipt_issued'
                     AND status IN ('sending', 'sent', 'delivered')) THEN
            PERFORM enqueue_receipt_notifications(NEW.id, 'receipt_voided');
        END IF;

    ELSIF NEW.status = 'issued' AND OLD.status = 'void_requested' THEN
        -- Void request rejected. If the teller already closed that day, the
        -- messages that were kept back while the request was open go out now.
        IF EXISTS (SELECT 1 FROM teller_day_closures
                   WHERE church_id = NEW.church_id AND teller_user_id = NEW.issued_by
                     AND business_date >= NEW.receipt_date) THEN
            UPDATE notification_outbox
               SET status = 'queued', released_at = now(), next_attempt_at = now()
             WHERE receipt_id = NEW.id AND status = 'held';
        END IF;
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER trg_receipts_notify AFTER UPDATE OF status ON receipts
    FOR EACH ROW EXECUTE FUNCTION receipts_notify();


-- The teller ends the day: their held receipt messages go to the worker.
-- Covers every receipt the teller issued on or before p_business_date that is
-- still 'issued' (a receipt with an open void request stays held until the
-- request is approved or rejected). Returns the number of messages released.
-- Closing someone else's day needs 'tellers.supervise' (a supervisor).
-- Replaced in part 16 (016_...sql): the close carries the cash count
CREATE OR REPLACE FUNCTION close_teller_day(p_business_date     date DEFAULT church_today(),
                                            p_teller_user_id    uuid DEFAULT NULL,
                                            p_money_transfer_id uuid DEFAULT NULL,
                                            p_notes             text DEFAULT NULL)
RETURNS int LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_teller uuid := coalesce(p_teller_user_id, current_app_user_id());
    v_n      int;
    v_cnt    int;
    v_total  numeric(14,2);
    v_cash   numeric(14,2);
BEGIN
    IF v_teller IS NULL THEN
        RAISE EXCEPTION 'No teller given and app.current_user_id is not set';
    END IF;
    IF v_teller IS DISTINCT FROM current_app_user_id() AND NOT has_permission('tellers.supervise') THEN
        RAISE EXCEPTION 'Only a supervisor can close another teller''s day';
    END IF;

    UPDATE notification_outbox o
       SET status = 'queued', released_at = now(), next_attempt_at = now()
      FROM receipts r
     WHERE o.receipt_id = r.id AND o.status = 'held' AND r.church_id = current_church_id()
       AND r.issued_by = v_teller AND r.receipt_date <= p_business_date AND r.status = 'issued';
    GET DIAGNOSTICS v_n = ROW_COUNT;

    SELECT count(*), coalesce(sum(total_amount), 0),
           coalesce(sum(total_amount) FILTER (WHERE payment_method = 'cash'), 0)
      INTO v_cnt, v_total, v_cash
    FROM receipts
    WHERE church_id = current_church_id()
      AND issued_by = v_teller AND receipt_date = p_business_date AND status IN ('issued', 'void_requested');

    INSERT INTO teller_day_closures (church_id, teller_user_id, business_date, receipts_count,
                                     receipts_total, cash_total, non_cash_total,
                                     notifications_released, money_transfer_id, notes)
    VALUES (current_church_id(), v_teller, p_business_date, v_cnt, v_total, v_cash, v_total - v_cash,
            v_n, p_money_transfer_id, p_notes)
    ON CONFLICT (church_id, teller_user_id, business_date) DO UPDATE
       SET closed_at              = now(),
           closed_by              = current_app_user_id(),
           times_closed           = teller_day_closures.times_closed + 1,
           receipts_count         = EXCLUDED.receipts_count,
           receipts_total         = EXCLUDED.receipts_total,
           cash_total             = EXCLUDED.cash_total,
           non_cash_total         = EXCLUDED.non_cash_total,
           notifications_released = teller_day_closures.notifications_released + EXCLUDED.notifications_released,
           money_transfer_id      = coalesce(EXCLUDED.money_transfer_id, teller_day_closures.money_transfer_id),
           notes                  = coalesce(EXCLUDED.notes, teller_day_closures.notes);
    RETURN v_n;
END $$;


-- ONE BY ONE: send one receipt's held messages now, without closing the day
-- (e.g. a giver standing at the desk who wants the SMS before leaving).
-- Allowed for the teller who issued the receipt, or a supervisor with
-- 'tellers.supervise'. Only for a receipt that is 'issued' (not one with
-- an open void request). Returns the number of messages released.
CREATE OR REPLACE FUNCTION release_held_notifications(p_receipt_id uuid)
RETURNS int LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE r receipts; v_n int;
BEGIN
    SELECT * INTO r FROM receipts WHERE id = p_receipt_id AND church_id = current_church_id();
    IF NOT FOUND THEN RAISE EXCEPTION 'Receipt not found'; END IF;
    IF r.issued_by IS DISTINCT FROM current_app_user_id() AND NOT has_permission('tellers.supervise') THEN
        RAISE EXCEPTION 'Only the teller who issued receipt % or a supervisor can send its messages early', r.receipt_number;
    END IF;
    IF r.status <> 'issued' THEN
        RAISE EXCEPTION 'Receipt % is %; its messages cannot be sent', r.receipt_number, r.status;
    END IF;
    UPDATE notification_outbox
       SET status = 'queued', released_at = now(), next_attempt_at = now()
     WHERE receipt_id = p_receipt_id AND status = 'held';
    GET DIAGNOSTICS v_n = ROW_COUNT;
    RETURN v_n;
END $$;

-- RESEND: queue a fresh copy of a message that already went out (sent /
-- delivered) or that the sender gave up on (failed after 5 attempts).
-- Optionally to a corrected address; the wording is copied unchanged from
-- the original (trg_outbox_render). The copy goes straight to the worker,
-- is linked through resend_of, and the original row is left as it was.
-- Allowed for the teller who issued the receipt, or anyone with
-- 'tellers.supervise' or 'notifications.manage'. Not for a voided
-- receipt, and not while the receipt has an open void request.
CREATE OR REPLACE FUNCTION resend_notification(p_outbox_id uuid, p_new_address text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE o notification_outbox; r receipts; v_id uuid;
BEGIN
    SELECT * INTO o FROM notification_outbox WHERE id = p_outbox_id AND church_id = current_church_id();
    IF NOT FOUND THEN RAISE EXCEPTION 'Message not found'; END IF;
    IF o.receipt_id IS NOT NULL THEN
        SELECT * INTO r FROM receipts WHERE id = o.receipt_id;
    END IF;
    IF r.issued_by IS DISTINCT FROM current_app_user_id()
       AND NOT has_permission('tellers.supervise') AND NOT has_permission('notifications.manage') THEN
        RAISE EXCEPTION 'Only the teller who issued the receipt or a supervisor can resend a message';
    END IF;
    IF NOT (o.status IN ('sent', 'delivered') OR (o.status = 'failed' AND o.attempts >= 5)) THEN
        RAISE EXCEPTION 'Only a sent message, or one that failed for good, can be resent (this one is %)', o.status;
    END IF;
    IF o.event_type = 'receipt_issued' AND r.status <> 'issued' THEN
        RAISE EXCEPTION 'Receipt % is %; its message cannot be resent', r.receipt_number, r.status;
    END IF;

    INSERT INTO notification_outbox (church_id, event_type, channel, audience, reason,
        recipient_person_id, recipient_name, recipient_address, subject_person_id, receipt_id,
        language, payload, status, released_at, resend_of)
    VALUES (o.church_id, o.event_type, o.channel, o.audience, o.reason,
        o.recipient_person_id, o.recipient_name, coalesce(nullif(trim(p_new_address), ''), o.recipient_address),
        o.subject_person_id, o.receipt_id, o.language, o.payload, 'queued', now(), o.id)
    RETURNING id INTO v_id;
    RETURN v_id;
END $$;


-- =============================================================================
-- 6. WORKER ACCESS (cross-church sender process)
-- The sender runs as role notification_worker: it claims a batch with
-- claim_notifications() and reports back with mark_notification().
-- =============================================================================
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'notification_worker') THEN
        CREATE ROLE notification_worker NOLOGIN;
    END IF;
END $$;

CREATE OR REPLACE FUNCTION claim_notifications(p_limit int DEFAULT 50)
RETURNS SETOF notification_outbox
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    -- Safety net for a forgotten day close: a church can set
    -- 'notifications.auto_release_hours' (0 = never) to let held messages out.
    UPDATE notification_outbox o
       SET status = 'queued', released_at = now()
      FROM church_settings s, receipts r
     WHERE o.status = 'held'
       AND s.church_id = o.church_id AND s.key = 'notifications.auto_release_hours'
       AND (s.value #>> '{}')::numeric > 0
       AND o.created_at < now() - (s.value #>> '{}')::numeric * interval '1 hour'
       AND r.id = o.receipt_id AND r.status = 'issued';

    RETURN QUERY
    UPDATE notification_outbox o
       SET status = 'sending', attempts = attempts + 1
     WHERE o.id IN (SELECT id FROM notification_outbox
                    WHERE status IN ('queued', 'failed') AND attempts < 5 AND next_attempt_at <= now()
                    ORDER BY next_attempt_at
                    LIMIT p_limit
                    FOR UPDATE SKIP LOCKED)
    RETURNING o.*;
END $$;

CREATE OR REPLACE FUNCTION mark_notification(p_id uuid, p_ok boolean, p_provider text DEFAULT NULL,
                                             p_provider_message_id text DEFAULT NULL,
                                             p_error text DEFAULT NULL, p_cost numeric DEFAULT NULL,
                                             p_rendered_subject text DEFAULT NULL,
                                             p_rendered_body text DEFAULT NULL)   -- ignored: wording is fixed
RETURNS void LANGUAGE sql SECURITY DEFINER SET search_path = public AS $$
    UPDATE notification_outbox
       SET status              = CASE WHEN p_ok THEN 'sent' ELSE 'failed' END::notification_status_type,
           provider            = coalesce(p_provider, provider),
           provider_message_id = coalesce(p_provider_message_id, provider_message_id),
           last_error          = p_error,
           cost                = coalesce(p_cost, cost),
           sent_at             = CASE WHEN p_ok THEN now() END,
           next_attempt_at     = CASE WHEN p_ok THEN next_attempt_at
                                      ELSE now() + make_interval(mins => 5 * attempts * attempts) END
     WHERE id = p_id;
$$;

REVOKE ALL ON FUNCTION claim_notifications(int) FROM PUBLIC;
REVOKE ALL ON FUNCTION mark_notification(uuid, boolean, text, text, text, numeric, text, text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION claim_notifications(int) TO notification_worker;
GRANT EXECUTE ON FUNCTION mark_notification(uuid, boolean, text, text, text, numeric, text, text) TO notification_worker;
GRANT SELECT ON notification_templates, churches TO notification_worker;


-- =============================================================================
-- 7. ONE CALL TO SET UP A NEW CHURCH
-- =============================================================================
CREATE OR REPLACE FUNCTION setup_church(p_church_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM seed_church_defaults(p_church_id);     -- 001: group types and roles
    PERFORM seed_church_roles(p_church_id);        -- 002: user roles and permissions
    PERFORM seed_ledger_defaults(p_church_id);     -- 003: chart of accounts and funds
    PERFORM seed_giving_defaults(p_church_id);     -- 004: giving categories and splits
    PERFORM seed_expense_defaults(p_church_id);    -- 005: expense categories
    INSERT INTO church_settings (church_id, key, value) VALUES
        (p_church_id, 'notifications.guardians_of_minors', 'true'),
        (p_church_id, 'notifications.minor_age',           '18'),
        (p_church_id, 'notifications.send_mode',           '"teller_close"'),
        (p_church_id, 'notifications.auto_release_hours',  '0')
    ON CONFLICT DO NOTHING;
END $$;


-- =============================================================================
-- 8. RLS, audit, grants
-- =============================================================================
DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY['notification_preferences', 'notification_contacts', 'notification_outbox',
                             'teller_day_closures', 'church_sms_sender_ids'] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON %I
                 USING (church_id = current_church_id())
                 WITH CHECK (church_id = current_church_id())', t);
    END LOOP;
END $$;

-- templates: built-ins readable by all and changeable by nobody in the app;
-- a church's own wording can be added, changed or removed only by its admins
-- ('notifications.templates', held by the Administrator role only)
ALTER TABLE notification_templates ENABLE ROW LEVEL SECURITY;
CREATE POLICY templates_read  ON notification_templates FOR SELECT
    USING (church_id IS NULL OR church_id = current_church_id());
CREATE POLICY templates_write ON notification_templates FOR ALL
    USING      (church_id = current_church_id() AND has_permission('notifications.templates'))
    WITH CHECK (church_id = current_church_id() AND has_permission('notifications.templates'));
CREATE POLICY worker_read ON notification_templates FOR SELECT TO notification_worker USING (true);

SELECT enable_audit('notification_preferences', 'notification_contacts', 'notification_templates',
                    'teller_day_closures', 'church_sms_sender_ids', 'platform_settings');

GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO app_user;
REVOKE INSERT, UPDATE, DELETE ON organizations, permissions FROM app_user;
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON audit_log FROM app_user;
REVOKE UPDATE, DELETE ON approval_actions FROM app_user;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO app_user;
REVOKE EXECUTE ON FUNCTION claim_notifications(int) FROM app_user;
REVOKE EXECUTE ON FUNCTION mark_notification(uuid, boolean, text, text, text, numeric, text, text) FROM app_user;
-- messages are read-only to the app: they are written by the receipt trigger and
-- by close_teller_day / release_held_notifications / resend_notification
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON notification_outbox FROM app_user;
-- sender IDs: read-only to the app; changed through request_ / review_ / set_default_sms_sender_id
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON platform_settings, church_sms_sender_ids FROM app_user;
REVOKE EXECUTE ON FUNCTION enqueue_receipt_notifications(uuid, notification_event_type) FROM PUBLIC, app_user;
