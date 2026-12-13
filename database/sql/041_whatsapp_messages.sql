-- =============================================================================
-- SDA Church Treasury App — Part 41: WhatsApp messages.
-- Target: PostgreSQL 14+ (tested on 16). Run after 040.
--
-- Parts 6 and 7 made room for WhatsApp: it is a channel of a notification and
-- a service a church subscribes to. Nothing could go out on it yet. This part
-- adds what a real WhatsApp sender needs, beside SMS and not in place of it.
--
-- 1. THE WORDING IS THE PLATFORM'S, AND WHATSAPP APPROVES IT FIRST. A message
--    a business starts on WhatsApp must use a wording ("template") that
--    WhatsApp has approved beforehand, registered in the account of the number
--    it is sent from. All churches send from the platform's one number, so
--    the WhatsApp wordings are the platform's (whatsapp_templates), one per
--    event, audience and language, and a church cannot write its own as it
--    can for SMS and email.
--
--    A wording is written with the same names as the SMS wordings
--    ({{giver_name}}, {{total}} ...). WhatsApp wants them numbered:
--    whatsapp_template_numbered() gives the wording as it is registered
--    ({{1}}, {{2}} ...), and whatsapp_template_fields() the names in that
--    order. A platform admin keeps the wordings (save_whatsapp_template) and
--    records WhatsApp's answer (set_whatsapp_template_status). Only an
--    'approved' wording is used; changing its text sets it back to 'draft'.
--
--    When a WhatsApp message is written, its final wording is fixed as for
--    every message, and with it what the sender must hand to WhatsApp: the
--    template's name, its language and the values in order
--    (notification_outbox.whatsapp_template). With no approved wording the
--    message is cancelled and says why.
--
-- 2. A PERSON CHOOSES HOW THEIR RECEIPT MESSAGES COME. Part 6 sends a giver
--    their own message on each channel they opted into, but no step set that
--    choice. set_receipt_messages(person, channels) is the office's step
--    ('notifications.manage' or 'members.manage', checked by the table's own
--    guard) and set_my_receipt_messages(channels) the member's own, in the
--    member app. The choice covers the receipt and its cancellation. A
--    channel is refused when the person has no phone or email for it, or the
--    church does not have that service. Ticking WhatsApp is the person's
--    consent to be written to there, which WhatsApp requires.
--
-- 3. UNITS. A WhatsApp message uses the church's message units, the same
--    units an SMS uses (sms_credit_ledger): 'whatsapp.units_per_message'
--    units each (platform setting, 1 to start; set_whatsapp_units). So a
--    church buys one kind of unit, and the platform prices WhatsApp against
--    SMS with that one number. A church still needs the WhatsApp service
--    (part 7) for a WhatsApp message to be written at all.
--
-- 4. WHETHER IT REACHED THE PHONE. WhatsApp is not asked; it tells: the web
--    site receives its delivery reports and hands them to
--    mark_provider_delivery(), which finds the message by the provider's
--    reference.
--
-- Not here: a WhatsApp message to many people. WhatsApp allows no free text
-- from a business, so that needs its own approved wordings; SMS to many
-- people (part 33) stays the way to tell everyone something.
-- =============================================================================


-- =============================================================================
-- 1. THE WHATSAPP WORDINGS
-- =============================================================================
CREATE TABLE whatsapp_templates (
    id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    event_type     notification_event_type NOT NULL,
    audience       text NOT NULL CHECK (audience IN ('giver', 'contact')),
    language       text NOT NULL CHECK (language ~ '^[a-z]{2}$'),            -- the app's language: en, sw
    template_name  text NOT NULL CHECK (template_name ~ '^[a-z0-9_]{1,100}$'), -- as registered with WhatsApp
    language_code  text NOT NULL CHECK (language_code ~ '^[a-z]{2,3}(_[A-Z]{2})?$'),   -- WhatsApp's: en, sw, en_US
    body           text NOT NULL CHECK (btrim(body) <> '' AND char_length(body) <= 1024),
    status         text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'submitted', 'approved', 'rejected')),
    status_note    text,
    updated_by     uuid REFERENCES users(id),
    updated_at     timestamptz NOT NULL DEFAULT now(),
    UNIQUE (event_type, audience, language)
);

-- WhatsApp refuses a wording that starts or ends with a value, so these do not.
INSERT INTO whatsapp_templates (event_type, audience, language, template_name, language_code, body) VALUES
 ('receipt_issued', 'giver',   'en', 'ghala_receipt_issued_giver',   'en',
  'Thank you {{giver_name}}. {{church_name}} has received your giving. Receipt {{receipt_number}} of {{date}}: {{lines}}. Total {{currency}} {{total}}. God bless you.'),
 ('receipt_issued', 'contact', 'en', 'ghala_receipt_issued_contact', 'en',
  'Dear {{recipient_name}}, {{giver_name}} gave {{currency}} {{total}} at {{church_name}} on {{date}} ({{lines}}). Receipt {{receipt_number}} was issued.'),
 ('receipt_voided', 'giver',   'en', 'ghala_receipt_voided_giver',   'en',
  'Dear {{giver_name}}, receipt {{receipt_number}} of {{currency}} {{total}} from {{church_name}} has been cancelled. Please contact the treasurer if this is unexpected.'),
 ('receipt_voided', 'contact', 'en', 'ghala_receipt_voided_contact', 'en',
  'Dear {{recipient_name}}, receipt {{receipt_number}} for {{giver_name}} ({{currency}} {{total}}) from {{church_name}} has been cancelled.'),
 ('receipt_issued', 'giver',   'sw', 'ghala_receipt_issued_giver',   'sw',
  'Asante {{giver_name}}. {{church_name}} limepokea matoleo yako. Risiti {{receipt_number}} ya tarehe {{date}}: {{lines}}. Jumla {{currency}} {{total}}. Mungu akubariki.'),
 ('receipt_issued', 'contact', 'sw', 'ghala_receipt_issued_contact', 'sw',
  'Ndugu {{recipient_name}}, {{giver_name}} ametoa {{currency}} {{total}} katika {{church_name}} tarehe {{date}} ({{lines}}). Risiti namba {{receipt_number}} imetolewa.'),
 ('receipt_voided', 'giver',   'sw', 'ghala_receipt_voided_giver',   'sw',
  'Ndugu {{giver_name}}, risiti {{receipt_number}} ya {{currency}} {{total}} kutoka {{church_name}} imefutwa. Wasiliana na mhazini kama hukutarajia.'),
 ('receipt_voided', 'contact', 'sw', 'ghala_receipt_voided_contact', 'sw',
  'Ndugu {{recipient_name}}, risiti {{receipt_number}} ya {{giver_name}} ({{currency}} {{total}}) kutoka {{church_name}} imefutwa.');

-- The names in a wording, in the order they first appear: {{1}}, {{2}} ... for WhatsApp.
CREATE OR REPLACE FUNCTION whatsapp_template_fields(p_body text) RETURNS text[]
LANGUAGE sql IMMUTABLE AS $$
    SELECT coalesce(array_agg(s.field ORDER BY s.first_at), '{}')
    FROM (SELECT x.m[1] AS field, min(x.n) AS first_at
          FROM regexp_matches(p_body, '\{\{(\w+)\}\}', 'g') WITH ORDINALITY AS x(m, n)
          GROUP BY x.m[1]) s
$$;

-- The wording as it is registered with WhatsApp.
CREATE OR REPLACE FUNCTION whatsapp_template_numbered(p_body text) RETURNS text
LANGUAGE plpgsql IMMUTABLE AS $$
DECLARE f text; i int := 0;
BEGIN
    FOREACH f IN ARRAY whatsapp_template_fields(p_body) LOOP
        i := i + 1;
        p_body := replace(p_body, '{{' || f || '}}', '{{' || i || '}}');
    END LOOP;
    RETURN p_body;
END $$;

-- A value as WhatsApp takes it: one line, no runs of spaces, never empty.
CREATE OR REPLACE FUNCTION whatsapp_text(p_value text) RETURNS text
LANGUAGE sql IMMUTABLE AS $$
    SELECT coalesce(nullif(btrim(regexp_replace(coalesce(p_value, ''), '\s+', ' ', 'g')), ''), '-')
$$;

-- Platform admin writes or changes a wording. A change of the text, the name
-- or WhatsApp's language sets it back to 'draft': WhatsApp must approve it again.
CREATE OR REPLACE FUNCTION save_whatsapp_template(p_event text, p_audience text, p_language text,
                                                  p_template_name text, p_language_code text, p_body text)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_id      uuid;
    v_body    text := btrim(coalesce(p_body, ''));
    v_unknown text[];
BEGIN
    PERFORM require_platform_admin();
    IF p_event IS NULL OR p_event NOT IN ('receipt_issued', 'receipt_voided') THEN
        RAISE EXCEPTION 'A WhatsApp wording is for a receipt or for a cancelled receipt';
    END IF;
    IF p_audience IS NULL OR p_audience NOT IN ('giver', 'contact') THEN
        RAISE EXCEPTION 'A WhatsApp wording is for the giver or for someone told about the giving';
    END IF;
    IF coalesce(p_language, '') !~ '^[a-z]{2}$' THEN
        RAISE EXCEPTION 'Give the language of the wording';
    END IF;
    IF coalesce(btrim(p_template_name), '') !~ '^[a-z0-9_]{1,100}$' THEN
        RAISE EXCEPTION 'The name of a WhatsApp wording has small letters, digits and _ only';
    END IF;
    IF coalesce(btrim(p_language_code), '') !~ '^[a-z]{2,3}(_[A-Z]{2})?$' THEN
        RAISE EXCEPTION 'Give the language as WhatsApp writes it, for example en, sw or en_US';
    END IF;
    IF v_body = '' THEN RAISE EXCEPTION 'Write the wording'; END IF;
    IF char_length(v_body) > 1024 THEN
        RAISE EXCEPTION 'A WhatsApp wording has 1024 characters at most';
    END IF;
    IF v_body ~ '^\{\{' OR v_body ~ '\}\}$' THEN
        RAISE EXCEPTION 'WhatsApp does not accept a wording that starts or ends with a name in {{ }}; put a word before and after';
    END IF;

    SELECT array_agg(f) INTO v_unknown
    FROM unnest(whatsapp_template_fields(v_body)) f
    WHERE f NOT IN ('giver_name', 'receipt_number', 'date', 'total', 'currency', 'lines', 'church_name')
      AND NOT (f = 'recipient_name' AND p_audience = 'contact');
    IF v_unknown IS NOT NULL THEN
        RAISE EXCEPTION 'The database does not fill in % in this wording', '{{' || array_to_string(v_unknown, '}}, {{') || '}}';
    END IF;
    IF v_body ~ '\{\{' AND regexp_replace(v_body, '\{\{\w+\}\}', '', 'g') ~ '[{}]' THEN
        RAISE EXCEPTION 'A name in the wording is written {{name}}, with no spaces';
    END IF;

    INSERT INTO whatsapp_templates AS t (event_type, audience, language, template_name, language_code, body, updated_by)
    VALUES (p_event::notification_event_type, p_audience, p_language, btrim(p_template_name), btrim(p_language_code),
            v_body, current_app_user_id())
    ON CONFLICT (event_type, audience, language) DO UPDATE
       SET status        = CASE WHEN (t.template_name, t.language_code, t.body)
                                     IS DISTINCT FROM (EXCLUDED.template_name, EXCLUDED.language_code, EXCLUDED.body)
                                THEN 'draft' ELSE t.status END,
           status_note   = CASE WHEN (t.template_name, t.language_code, t.body)
                                     IS DISTINCT FROM (EXCLUDED.template_name, EXCLUDED.language_code, EXCLUDED.body)
                                THEN NULL ELSE t.status_note END,
           template_name = EXCLUDED.template_name, language_code = EXCLUDED.language_code, body = EXCLUDED.body,
           updated_by    = EXCLUDED.updated_by, updated_at = now()
    RETURNING t.id INTO v_id;
    RETURN v_id;
END $$;

-- Platform admin records where the wording stands with WhatsApp.
CREATE OR REPLACE FUNCTION set_whatsapp_template_status(p_id uuid, p_status text, p_note text DEFAULT NULL)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    PERFORM require_platform_admin();
    IF p_status IS NULL OR p_status NOT IN ('draft', 'submitted', 'approved', 'rejected') THEN
        RAISE EXCEPTION 'A WhatsApp wording is a draft, sent to WhatsApp, approved or refused';
    END IF;
    UPDATE whatsapp_templates
       SET status = p_status, status_note = nullif(btrim(p_note), ''),
           updated_by = current_app_user_id(), updated_at = now()
     WHERE id = p_id;
    IF NOT FOUND THEN RAISE EXCEPTION 'WhatsApp wording not found'; END IF;
END $$;


-- =============================================================================
-- 2. A WHATSAPP MESSAGE IS WRITTEN FROM THE APPROVED WORDING
-- outbox_render (part 6) with the WhatsApp case added. The values are kept in
-- the order WhatsApp numbers them, and the final wording is those same values
-- in the same text, so what the screens show is what the phone shows.
-- =============================================================================
ALTER TABLE notification_outbox
    ADD COLUMN whatsapp_template jsonb;      -- {"name": ..., "language": ..., "parameters": [...]}; fixed with the wording

CREATE OR REPLACE FUNCTION outbox_render() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    t        whatsapp_templates;
    f        text;
    v_value  text;
    v_values text[] := '{}';
BEGIN
    NEW.whatsapp_template := NULL;
    IF NEW.resend_of IS NOT NULL THEN
        -- a resend says exactly what the original said
        SELECT o.rendered_subject, o.rendered_body, o.whatsapp_template
          INTO NEW.rendered_subject, NEW.rendered_body, NEW.whatsapp_template
        FROM notification_outbox o WHERE o.id = NEW.resend_of;
    ELSIF NEW.channel = 'whatsapp' THEN
        -- the platform's approved wording: the asked language first, then English
        NEW.rendered_subject := NULL;
        NEW.rendered_body := NULL;
        SELECT * INTO t FROM whatsapp_templates w
         WHERE w.event_type = NEW.event_type AND w.audience = NEW.audience AND w.status = 'approved'
           AND w.language IN (NEW.language, 'en')
         ORDER BY (w.language = NEW.language) DESC
         LIMIT 1;
        IF FOUND THEN
            NEW.rendered_body := t.body;
            FOREACH f IN ARRAY whatsapp_template_fields(t.body) LOOP
                v_value := whatsapp_text(NEW.payload ->> f);
                v_values := v_values || v_value;
                NEW.rendered_body := replace(NEW.rendered_body, '{{' || f || '}}', v_value);
            END LOOP;
            NEW.whatsapp_template := jsonb_build_object('name', t.template_name, 'language', t.language_code,
                                                        'parameters', to_jsonb(v_values));
        END IF;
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
        NEW.cancelled_reason := CASE WHEN NEW.channel = 'whatsapp'
            THEN format('no approved WhatsApp wording for %s / %s', NEW.event_type, NEW.audience)
            ELSE format('no template for %s / %s / %s', NEW.event_type, NEW.channel, NEW.audience) END;
    END IF;
    RETURN NEW;
END $$;


-- =============================================================================
-- 3. UNITS: A WHATSAPP MESSAGE USES THE SAME UNITS AS AN SMS
-- =============================================================================
INSERT INTO platform_settings (key, value) VALUES ('whatsapp.units_per_message', '1')
ON CONFLICT (key) DO NOTHING;

CREATE OR REPLACE FUNCTION whatsapp_units() RETURNS integer
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT coalesce((SELECT (value #>> '{}')::int FROM platform_settings WHERE key = 'whatsapp.units_per_message'), 1)
$$;

CREATE OR REPLACE FUNCTION set_whatsapp_units(p_units integer) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    PERFORM require_platform_admin();
    IF p_units IS NULL OR p_units < 1 OR p_units > 20 THEN
        RAISE EXCEPTION 'A WhatsApp message uses between 1 and 20 units';
    END IF;
    INSERT INTO platform_settings (key, value, updated_by)
    VALUES ('whatsapp.units_per_message', to_jsonb(p_units), current_app_user_id())
    ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now();
END $$;

-- Charge a message when the sender reports it sent (part 7, with WhatsApp added).
CREATE OR REPLACE FUNCTION outbox_charge_sms_credit() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NEW.channel IN ('sms', 'whatsapp') AND NEW.status IN ('sent', 'delivered')
       AND OLD.status NOT IN ('sent', 'delivered') THEN
        INSERT INTO sms_credit_ledger (church_id, entry_type, units, outbox_id, created_by)
        VALUES (NEW.church_id, 'usage',
                -CASE WHEN NEW.channel = 'sms' THEN greatest(sms_parts(NEW.rendered_body), 1) ELSE whatsapp_units() END,
                NEW.id, NULL)
        ON CONFLICT DO NOTHING;
    END IF;
    RETURN NULL;
END $$;

-- The low-units alert is for a church that has SMS or WhatsApp today.
CREATE OR REPLACE VIEW v_sms_credit WITH (security_invoker = true) AS
SELECT c.id AS church_id, c.name AS church_name,
       coalesce(l.balance, 0)                  AS balance,
       t.threshold,
       church_has_service(c.id, 'sms')         AS has_sms_service,
       ((church_has_service(c.id, 'sms') OR church_has_service(c.id, 'whatsapp'))
        AND coalesce(l.balance, 0) <= t.threshold) AS is_low,
       l.last_top_up_at,
       coalesce(l.used_this_month, 0)          AS used_this_month
FROM churches c
LEFT JOIN LATERAL (
    SELECT sum(units)::int AS balance,
           max(created_at) FILTER (WHERE entry_type = 'top_up') AS last_top_up_at,
           (-sum(units) FILTER (WHERE entry_type = 'usage'
                                  AND created_at >= date_trunc('month', now())))::int AS used_this_month
    FROM sms_credit_ledger WHERE church_id = c.id) l ON true
CROSS JOIN LATERAL (
    SELECT coalesce((SELECT (value #>> '{}')::int FROM church_settings
                     WHERE church_id = c.id AND key = 'sms.low_credit_threshold'),
                    (SELECT (value #>> '{}')::int FROM platform_settings
                     WHERE key = 'sms.low_credit_threshold'), 100) AS threshold) t;


-- =============================================================================
-- 4. HOW A PERSON'S RECEIPT MESSAGES COME
-- =============================================================================
-- For the screens: each channel, whether the person has chosen it, the phone
-- or email it would go to, and whether the church sends on it today.
CREATE OR REPLACE FUNCTION receipt_message_choices(p_person_id uuid)
RETURNS TABLE (channel text, enabled boolean, address text, available boolean)
LANGUAGE sql STABLE AS $$
    SELECT c.channel::text,
           coalesce((SELECT np.enabled FROM notification_preferences np
                      WHERE np.church_id = p.church_id AND np.person_id = p.id
                        AND np.channel = c.channel AND np.event_type = 'receipt_issued'), false),
           person_address(p.id, c.channel),
           NOT EXISTS (SELECT 1 FROM platform_services ps WHERE ps.channel = c.channel)
           OR EXISTS (SELECT 1 FROM platform_services ps
                       WHERE ps.channel = c.channel AND church_has_service(p.church_id, ps.code))
    FROM people p
    CROSS JOIN unnest(ARRAY['sms', 'whatsapp', 'email']::contact_channel_type[]) WITH ORDINALITY AS c(channel, n)
    WHERE p.id = p_person_id AND p.church_id = current_church_id()
    ORDER BY c.n
$$;

-- The office sets the choice: p_channels is the whole list the person wants
-- ('sms', 'whatsapp', 'email'); a channel left out is switched off. It writes
-- notification_preferences, whose guard asks for 'notifications.manage' or
-- 'members.manage'.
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
        ELSE
            UPDATE notification_preferences
               SET enabled = false, updated_at = now()
             WHERE church_id = v_church AND person_id = p_person_id
               AND channel = c.channel::contact_channel_type
               AND event_type IN ('receipt_issued', 'receipt_voided') AND enabled;
        END IF;
    END LOOP;
END $$;

-- The member app: the member's own choice.
CREATE OR REPLACE FUNCTION my_receipt_messages()
RETURNS TABLE (channel text, enabled boolean, address text, available boolean)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT * FROM receipt_message_choices(my_person_id())
$$;

CREATE OR REPLACE FUNCTION set_my_receipt_messages(p_channels text[])
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_me     uuid := my_person_id();
    v_before text[];
    v_after  text[];
BEGIN
    IF v_me IS NULL THEN RAISE EXCEPTION 'You do not have member access in this church'; END IF;
    PERFORM require_church_access();

    SELECT coalesce(array_agg(m.channel ORDER BY m.channel) FILTER (WHERE m.enabled), '{}') INTO v_before
    FROM receipt_message_choices(v_me) m;
    PERFORM set_receipt_messages(v_me, p_channels);
    SELECT coalesce(array_agg(m.channel ORDER BY m.channel) FILTER (WHERE m.enabled), '{}') INTO v_after
    FROM receipt_message_choices(v_me) m;

    -- the office sees it in the member's chat
    IF v_after IS DISTINCT FROM v_before THEN
        PERFORM add_member_message(member_conversation_for(current_church_id(), v_me), 'system',
            'Receipt messages changed in the member app: '
            || CASE WHEN cardinality(v_after) = 0 THEN 'none' ELSE array_to_string(v_after, ', ') END || '.');
    END IF;
END $$;


-- =============================================================================
-- 5. A DELIVERY REPORT THE PROVIDER SENDS BY ITSELF
-- The web site receives it and calls this as the message sender. True when a
-- message was found for that reference. 'delivered' closes the message; a
-- failure after sending leaves it 'sent' with the reason, as for SMS (part 33).
-- =============================================================================
CREATE INDEX notification_outbox_provider_message_idx ON notification_outbox (provider_message_id)
    WHERE provider_message_id IS NOT NULL;

CREATE OR REPLACE FUNCTION mark_provider_delivery(p_provider text, p_provider_message_id text, p_delivered boolean,
                                                  p_at timestamptz DEFAULT NULL, p_detail text DEFAULT NULL)
RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF p_provider IS NULL OR p_provider_message_id IS NULL OR p_delivered IS NULL THEN RETURN false; END IF;
    UPDATE notification_outbox
       SET status          = CASE WHEN p_delivered THEN 'delivered'::notification_status_type ELSE status END,
           delivered_at    = CASE WHEN p_delivered THEN least(coalesce(p_at, now()), now()) ELSE delivered_at END,
           delivery_status = CASE WHEN p_delivered THEN 'delivered' ELSE 'not_delivered' END,
           last_error      = CASE WHEN p_delivered THEN last_error ELSE left(coalesce(p_detail, 'Not delivered'), 500) END
     WHERE provider = p_provider AND provider_message_id = p_provider_message_id AND status = 'sent';
    IF FOUND THEN RETURN true; END IF;
    -- already closed by an earlier report (delivered, then read): nothing to change
    RETURN EXISTS (SELECT 1 FROM notification_outbox
                    WHERE provider = p_provider AND provider_message_id = p_provider_message_id);
END $$;


-- =============================================================================
-- 6. AUDIT, GRANTS
-- =============================================================================
SELECT enable_audit('whatsapp_templates');

-- read by every church (the Message wording screen shows them); written by the platform admin's steps
GRANT SELECT ON whatsapp_templates TO app_user;
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON whatsapp_templates FROM app_user;

REVOKE EXECUTE ON FUNCTION whatsapp_template_fields(text), whatsapp_template_numbered(text), whatsapp_text(text),
    save_whatsapp_template(text, text, text, text, text, text), set_whatsapp_template_status(uuid, text, text),
    whatsapp_units(), set_whatsapp_units(integer),
    receipt_message_choices(uuid), set_receipt_messages(uuid, text[]),
    my_receipt_messages(), set_my_receipt_messages(text[]),
    mark_provider_delivery(text, text, boolean, timestamptz, text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION whatsapp_template_fields(text), whatsapp_template_numbered(text), whatsapp_text(text),
    save_whatsapp_template(text, text, text, text, text, text), set_whatsapp_template_status(uuid, text, text),
    whatsapp_units(), set_whatsapp_units(integer),
    receipt_message_choices(uuid), set_receipt_messages(uuid, text[]) TO app_user;
GRANT EXECUTE ON FUNCTION my_receipt_messages(), set_my_receipt_messages(text[]) TO member_app;
GRANT EXECUTE ON FUNCTION mark_provider_delivery(text, text, boolean, timestamptz, text) TO notification_worker;
