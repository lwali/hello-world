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
-- 3. WHATSAPP UNITS, APART FROM SMS UNITS. WhatsApp and SMS are priced
--    differently, so each has its own units and its own balance; one is never
--    used for the other. A WhatsApp message that goes out uses one WhatsApp
--    unit (whatsapp_credit_ledger). A platform admin adds units by hand
--    (add_whatsapp_credit) or a church buys them on an invoice: the new line
--    kind 'whatsapp_units', and the included units of a WhatsApp package,
--    are added when the invoice is paid in full, as part 40 does for SMS. As
--    with SMS, running out does not stop messages: the balance goes below
--    zero and the church sees the alert (whatsapp_credit_status). A church
--    still needs the WhatsApp service (part 7) for a WhatsApp message to be
--    written at all.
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
-- 3. WHATSAPP UNITS (a balance of its own, apart from SMS units)
-- The same shape as the SMS credit of part 7: every WhatsApp message that
-- goes out uses one unit, a platform admin adds units, and the balance is the
-- sum of the ledger, never a stored number. The church is alerted once its
-- balance is at or below its threshold: the church setting
-- 'whatsapp.low_credit_threshold' if set, else the platform setting of the
-- same name (100 units). Running out does not stop messages.
-- =============================================================================
CREATE TABLE whatsapp_credit_ledger (
    id            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id     uuid NOT NULL REFERENCES churches(id),
    entry_type    text NOT NULL CHECK (entry_type IN ('top_up', 'usage', 'refund', 'adjustment')),
    units         integer NOT NULL CHECK (units <> 0),     -- + added, - used
    outbox_id     uuid,                                     -- usage: the message that used it
    reference     text,                                     -- top-up: invoice / payment reference
    note          text,
    created_by    uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    created_at    timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    CHECK (entry_type <> 'usage'  OR (units < 0 AND outbox_id IS NOT NULL)),
    CHECK (entry_type <> 'top_up' OR units > 0),
    CHECK (entry_type <> 'adjustment' OR note IS NOT NULL),
    FOREIGN KEY (church_id, outbox_id) REFERENCES notification_outbox (church_id, id)
);
-- a message is charged once
CREATE UNIQUE INDEX whatsapp_credit_ledger_one_usage ON whatsapp_credit_ledger (outbox_id) WHERE entry_type = 'usage';
CREATE INDEX whatsapp_credit_ledger_church_idx ON whatsapp_credit_ledger (church_id, created_at);

CREATE OR REPLACE FUNCTION whatsapp_credit_ledger_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'WhatsApp unit entries are a permanent record; correct them with an adjustment';
END $$;
CREATE TRIGGER trg_whatsapp_credit_ledger_guard BEFORE UPDATE OR DELETE ON whatsapp_credit_ledger
    FOR EACH ROW EXECUTE FUNCTION whatsapp_credit_ledger_guard();

INSERT INTO platform_settings (key, value) VALUES ('whatsapp.low_credit_threshold', '100')
ON CONFLICT (key) DO NOTHING;

-- Charge a WhatsApp message when the sender reports it sent: one unit. (An SMS
-- is charged by part 7's trigger, to the SMS credit; neither touches the other.)
CREATE OR REPLACE FUNCTION outbox_charge_whatsapp_credit() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NEW.channel = 'whatsapp' AND NEW.status IN ('sent', 'delivered')
       AND OLD.status NOT IN ('sent', 'delivered') THEN
        INSERT INTO whatsapp_credit_ledger (church_id, entry_type, units, outbox_id, created_by)
        VALUES (NEW.church_id, 'usage', -1, NEW.id, NULL)
        ON CONFLICT DO NOTHING;
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER trg_outbox_charge_whatsapp_credit AFTER UPDATE OF status ON notification_outbox
    FOR EACH ROW EXECUTE FUNCTION outbox_charge_whatsapp_credit();

-- Platform admin adds units (top_up, refund) or corrects the balance
-- (adjustment, + or -, with a note). Returns the new balance.
CREATE OR REPLACE FUNCTION add_whatsapp_credit(p_church_id uuid, p_units integer,
                                               p_entry_type text DEFAULT 'top_up',
                                               p_reference text DEFAULT NULL, p_note text DEFAULT NULL)
RETURNS integer LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE v_balance int;
BEGIN
    PERFORM require_platform_admin();
    IF p_entry_type NOT IN ('top_up', 'refund', 'adjustment') THEN
        RAISE EXCEPTION 'Credit is added as top_up, refund or adjustment (usage is recorded by the sender)';
    END IF;
    IF p_entry_type = 'adjustment' AND nullif(trim(p_note), '') IS NULL THEN
        RAISE EXCEPTION 'Give a note for an adjustment';
    END IF;
    INSERT INTO whatsapp_credit_ledger (church_id, entry_type, units, reference, note)
    VALUES (p_church_id, p_entry_type, p_units, p_reference, p_note);
    SELECT coalesce(sum(units), 0) INTO v_balance FROM whatsapp_credit_ledger WHERE church_id = p_church_id;
    RETURN v_balance;
END $$;

-- Balance, threshold and the alert flag per church. is_low is only true for a
-- church that has the WhatsApp service today.
CREATE VIEW v_whatsapp_credit WITH (security_invoker = true) AS
SELECT c.id AS church_id, c.name AS church_name,
       coalesce(l.balance, 0)                  AS balance,
       t.threshold,
       church_has_service(c.id, 'whatsapp')    AS has_whatsapp_service,
       (church_has_service(c.id, 'whatsapp') AND coalesce(l.balance, 0) <= t.threshold) AS is_low,
       l.last_top_up_at,
       coalesce(l.used_this_month, 0)          AS used_this_month
FROM churches c
LEFT JOIN LATERAL (
    SELECT sum(units)::int AS balance,
           max(created_at) FILTER (WHERE entry_type = 'top_up') AS last_top_up_at,
           (-sum(units) FILTER (WHERE entry_type = 'usage'
                                  AND created_at >= date_trunc('month', now())))::int AS used_this_month
    FROM whatsapp_credit_ledger WHERE church_id = c.id) l ON true
CROSS JOIN LATERAL (
    SELECT coalesce((SELECT (value #>> '{}')::int FROM church_settings
                     WHERE church_id = c.id AND key = 'whatsapp.low_credit_threshold'),
                    (SELECT (value #>> '{}')::int FROM platform_settings
                     WHERE key = 'whatsapp.low_credit_threshold'), 100) AS threshold) t;

-- For the app's banner and screens: one row for the current church.
CREATE OR REPLACE FUNCTION whatsapp_credit_status(p_church_id uuid DEFAULT current_church_id())
RETURNS TABLE (balance integer, threshold integer, is_low boolean, used_this_month integer, has_service boolean)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT v.balance, v.threshold, v.is_low, v.used_this_month, v.has_whatsapp_service
    FROM v_whatsapp_credit v
    WHERE v.church_id = p_church_id
      AND (p_church_id = current_church_id() OR is_platform_admin())
$$;

ALTER TABLE whatsapp_credit_ledger ENABLE ROW LEVEL SECURITY;
CREATE POLICY whatsapp_credit_read ON whatsapp_credit_ledger FOR SELECT
    USING (church_id = current_church_id() OR is_platform_admin());


-- =============================================================================
-- 3b. WHATSAPP UNITS ON AN INVOICE
-- Part 40's invoice gains a line kind:
--   {"kind": "whatsapp_units", "units": 1000, "amount": 12000}
--        or "plan_code" of a WhatsApp package with included units
-- Paid in full, the units are added to the church's WhatsApp units, and so
-- are the included units of a WhatsApp package on a subscription line. The
-- two functions below are part 40's with those cases added and nothing else
-- changed.
-- =============================================================================
ALTER TABLE platform_invoice_lines
    DROP CONSTRAINT platform_invoice_lines_kind_check,
    ADD CONSTRAINT platform_invoice_lines_kind_check
        CHECK (kind IN ('subscription', 'sms_units', 'whatsapp_units', 'other')),
    ADD CONSTRAINT platform_invoice_lines_whatsapp_units_check
        CHECK (kind <> 'whatsapp_units' OR units IS NOT NULL);

CREATE OR REPLACE FUNCTION billing_issue_invoice(p_church_id uuid, p_lines jsonb, p_due_on date, p_notes text,
                                                 p_currency_code text, p_source text)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_church    churches;
    v_today     date;
    v_currency  char(3);
    v_id        uuid := gen_random_uuid();
    v_number    text;
    v_total     numeric(14,2) := 0;
    v_no        int := 0;
    l           jsonb;
    v_kind      text;
    v_plan      service_plans;
    v_sub       church_subscriptions;
    v_service   text;
    v_from      date;
    v_to        date;
    v_amount    numeric(14,2);
    v_period    text;
    v_included  integer;
    v_units     integer;
    v_days      integer;
    v_line_currency text;
    v_clash     text;
    v_rows      jsonb := '[]'::jsonb;
BEGIN
    SELECT * INTO v_church FROM churches WHERE id = p_church_id;
    IF NOT FOUND THEN RAISE EXCEPTION 'Church not found'; END IF;
    IF p_lines IS NULL OR jsonb_typeof(p_lines) <> 'array' OR jsonb_array_length(p_lines) = 0 THEN
        RAISE EXCEPTION 'An invoice needs at least one line';
    END IF;
    v_today := church_today(p_church_id);
    v_currency := upper(coalesce(nullif(btrim(p_currency_code), ''), v_church.currency_code));
    IF p_due_on IS NOT NULL AND p_due_on < v_today THEN
        RAISE EXCEPTION 'The day an invoice is due cannot be before today';
    END IF;

    FOR l IN SELECT * FROM jsonb_array_elements(p_lines) LOOP
        v_no := v_no + 1;
        v_kind := l ->> 'kind';
        v_plan := NULL; v_sub := NULL; v_service := NULL; v_from := NULL; v_to := NULL;
        v_period := NULL; v_included := NULL; v_units := NULL; v_days := NULL; v_line_currency := NULL;
        v_amount := nullif(l ->> 'amount', '')::numeric;
        IF v_amount < 0 THEN RAISE EXCEPTION 'An invoice line cannot be below zero'; END IF;

        IF v_kind = 'subscription' THEN
            v_service := l ->> 'service_code';
            IF NOT EXISTS (SELECT 1 FROM platform_services WHERE code = v_service AND is_active) THEN
                RAISE EXCEPTION 'Service % does not exist or is no longer offered', coalesce(v_service, '?');
            END IF;
            SELECT * INTO v_sub FROM church_subscriptions
             WHERE church_id = p_church_id AND service_code = v_service
               AND status IN ('trial', 'active', 'past_due', 'suspended');
            IF nullif(l ->> 'plan_code', '') IS NOT NULL THEN
                SELECT * INTO v_plan FROM service_plans
                 WHERE service_code = v_service AND code = l ->> 'plan_code' AND is_active;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Plan % is not offered for service %', l ->> 'plan_code', v_service;
                END IF;
                v_period := v_plan.billing_period; v_days := v_plan.duration_days;
                v_included := v_plan.included_units; v_line_currency := v_plan.currency_code;
                v_amount := coalesce(v_amount, v_plan.price);
            ELSIF v_sub.id IS NOT NULL THEN
                v_period := v_sub.billing_period; v_included := v_sub.included_units;
                v_line_currency := v_sub.currency_code;
                v_amount := coalesce(v_amount, v_sub.price);
                SELECT * INTO v_plan FROM service_plans WHERE id = v_sub.plan_id;
                v_days := v_plan.duration_days;
            ELSE
                RAISE EXCEPTION 'Choose a package for the % line: the church has no open subscription to take the terms from', v_service;
            END IF;
            IF v_amount IS NULL THEN
                RAISE EXCEPTION 'Give the amount of the % line: its subscription has no agreed price', v_service;
            END IF;
            v_from := coalesce(nullif(l ->> 'period_from', '')::date,
                               CASE WHEN v_sub.id IS NULL THEN v_today
                                    WHEN v_sub.ends_on IS NULL THEN NULL
                                    ELSE greatest(v_sub.ends_on + 1, v_today) END);
            IF v_from IS NULL THEN
                RAISE EXCEPTION 'The church''s % subscription has no end date; give the first day this invoice covers', v_service;
            END IF;
            v_to := coalesce(nullif(l ->> 'period_to', '')::date, billing_period_end(v_from, v_period, v_days));
            IF v_to IS NULL THEN
                RAISE EXCEPTION 'Give the last day the % line covers', v_service;
            END IF;
            IF v_to < v_from THEN
                RAISE EXCEPTION 'The last day of the % line is before its first day', v_service;
            END IF;
            SELECT i.invoice_number INTO v_clash
              FROM platform_invoice_lines x JOIN platform_invoices i ON i.id = x.invoice_id
             WHERE x.church_id = p_church_id AND x.kind = 'subscription' AND x.service_code = v_service
               AND i.status = 'issued' AND x.period_from <= v_to AND x.period_to >= v_from
             LIMIT 1;
            IF v_clash IS NOT NULL OR EXISTS (SELECT 1 FROM jsonb_array_elements(v_rows) r
                                               WHERE r ->> 'service_code' = v_service
                                                 AND (r ->> 'period_from')::date <= v_to AND (r ->> 'period_to')::date >= v_from) THEN
                RAISE EXCEPTION 'The church already has an unpaid invoice for % in that period (%)', v_service, coalesce(v_clash, 'this one');
            END IF;
        ELSIF v_kind = 'sms_units' THEN
            v_service := 'sms';
            IF nullif(l ->> 'plan_code', '') IS NOT NULL THEN
                SELECT * INTO v_plan FROM service_plans
                 WHERE service_code = 'sms' AND code = l ->> 'plan_code' AND is_active;
                IF NOT FOUND OR v_plan.included_units IS NULL THEN
                    RAISE EXCEPTION 'Plan % is not an SMS package with units', l ->> 'plan_code';
                END IF;
                v_units := v_plan.included_units; v_line_currency := v_plan.currency_code;
                v_amount := coalesce(v_amount, v_plan.price);
            END IF;
            v_units := coalesce(nullif(l ->> 'units', '')::integer, v_units);
            IF coalesce(v_units, 0) <= 0 THEN RAISE EXCEPTION 'Give how many SMS units the line is for'; END IF;
            IF v_amount IS NULL THEN RAISE EXCEPTION 'Give the amount of the SMS units line'; END IF;
        ELSIF v_kind = 'whatsapp_units' THEN
            v_service := 'whatsapp';
            IF nullif(l ->> 'plan_code', '') IS NOT NULL THEN
                SELECT * INTO v_plan FROM service_plans
                 WHERE service_code = 'whatsapp' AND code = l ->> 'plan_code' AND is_active;
                IF NOT FOUND OR v_plan.included_units IS NULL THEN
                    RAISE EXCEPTION 'Plan % is not a WhatsApp package with units', l ->> 'plan_code';
                END IF;
                v_units := v_plan.included_units; v_line_currency := v_plan.currency_code;
                v_amount := coalesce(v_amount, v_plan.price);
            END IF;
            v_units := coalesce(nullif(l ->> 'units', '')::integer, v_units);
            IF coalesce(v_units, 0) <= 0 THEN RAISE EXCEPTION 'Give how many WhatsApp units the line is for'; END IF;
            IF v_amount IS NULL THEN RAISE EXCEPTION 'Give the amount of the WhatsApp units line'; END IF;
        ELSIF v_kind = 'other' THEN
            IF nullif(btrim(l ->> 'description'), '') IS NULL THEN
                RAISE EXCEPTION 'Say in words what the line is for';
            END IF;
            IF v_amount IS NULL THEN RAISE EXCEPTION 'Give the amount of the line'; END IF;
        ELSE
            RAISE EXCEPTION 'An invoice line is a subscription, SMS units, WhatsApp units or something else in words';
        END IF;

        IF v_amount > 0 AND v_line_currency IS NOT NULL AND upper(v_line_currency) <> v_currency THEN
            RAISE EXCEPTION 'A line is priced in % but the invoice is in %', upper(v_line_currency), v_currency;
        END IF;
        v_total := v_total + v_amount;
        v_rows := v_rows || jsonb_build_object(
            'line_no', v_no, 'kind', v_kind, 'description', nullif(btrim(l ->> 'description'), ''),
            'service_code', v_service, 'plan_id', v_plan.id, 'period_from', v_from, 'period_to', v_to,
            'billing_period', v_period, 'included_units', v_included, 'units', v_units, 'amount', v_amount);
    END LOOP;

    IF v_total <= 0 THEN RAISE EXCEPTION 'An invoice of nothing is not issued; subscribe the church to a free package instead'; END IF;

    v_number := format('INV-%s-%s', to_char(v_today, 'YYYY'), lpad(nextval('platform_invoice_number_seq')::text, 5, '0'));
    INSERT INTO platform_invoices (id, church_id, invoice_number, source, issued_on, due_on, currency_code, total, notes, created_by)
    VALUES (v_id, p_church_id, v_number, p_source, v_today,
            coalesce(p_due_on, v_today + coalesce(billing_setting('due_days')::int, 14)),
            v_currency, v_total, nullif(btrim(p_notes), ''), current_app_user_id());
    INSERT INTO platform_invoice_lines (church_id, invoice_id, line_no, kind, description, service_code, plan_id,
                                        period_from, period_to, billing_period, included_units, units, amount)
    SELECT p_church_id, v_id, r.line_no, r.kind, r.description, r.service_code, r.plan_id,
           r.period_from, r.period_to, r.billing_period, r.included_units, r.units, r.amount
      FROM jsonb_to_recordset(v_rows) AS r(line_no smallint, kind text, description text, service_code text, plan_id uuid,
           period_from date, period_to date, billing_period text, included_units integer, units integer, amount numeric);
    RETURN v_id;
END $$;

CREATE OR REPLACE FUNCTION billing_apply_invoice(p_invoice_id uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    i  platform_invoices;
    l  platform_invoice_lines;
    s  church_subscriptions;
    v_plan_changed boolean;
BEGIN
    SELECT * INTO i FROM platform_invoices WHERE id = p_invoice_id;
    FOR l IN SELECT * FROM platform_invoice_lines WHERE invoice_id = p_invoice_id AND applied_at IS NULL ORDER BY line_no LOOP
        IF l.kind = 'subscription' THEN
            SELECT * INTO s FROM church_subscriptions
             WHERE church_id = i.church_id AND service_code = l.service_code
               AND status IN ('trial', 'active', 'past_due', 'suspended')
             FOR UPDATE;
            IF FOUND THEN
                v_plan_changed := l.plan_id IS DISTINCT FROM s.plan_id;
                UPDATE church_subscriptions
                   SET ends_on = CASE WHEN ends_on IS NULL THEN NULL ELSE greatest(ends_on, l.period_to) END,
                       status = 'active',
                       plan_id = coalesce(l.plan_id, plan_id),
                       billing_period = coalesce(l.billing_period, billing_period),
                       included_units = coalesce(l.included_units, included_units),
                       -- the agreed price stays unless the package changed (a one-time discount is not repeated)
                       price = CASE WHEN v_plan_changed OR price IS NULL THEN l.amount ELSE price END,
                       currency_code = CASE WHEN v_plan_changed OR price IS NULL THEN i.currency_code ELSE currency_code END,
                       status_reason = 'paid: ' || i.invoice_number,
                       status_changed_by = current_app_user_id(), status_changed_at = now()
                 WHERE id = s.id;
            ELSE
                INSERT INTO church_subscriptions (church_id, service_code, plan_id, status, starts_on, ends_on,
                    billing_period, price, currency_code, included_units, status_reason, status_changed_by, created_by)
                VALUES (i.church_id, l.service_code, l.plan_id, 'active', l.period_from, l.period_to,
                    l.billing_period, l.amount, i.currency_code, l.included_units, 'paid: ' || i.invoice_number,
                    current_app_user_id(), current_app_user_id())
                RETURNING * INTO s;
            END IF;
            IF l.service_code = 'sms' AND l.included_units IS NOT NULL THEN
                INSERT INTO sms_credit_ledger (church_id, entry_type, units, reference, note)
                VALUES (i.church_id, 'top_up', l.included_units, i.invoice_number, 'included in the package');
            END IF;
            IF l.service_code = 'whatsapp' AND l.included_units IS NOT NULL THEN
                INSERT INTO whatsapp_credit_ledger (church_id, entry_type, units, reference, note)
                VALUES (i.church_id, 'top_up', l.included_units, i.invoice_number, 'included in the package');
            END IF;
            UPDATE platform_invoice_lines SET applied_at = now(), subscription_id = s.id WHERE id = l.id;
        ELSIF l.kind = 'whatsapp_units' THEN
            INSERT INTO whatsapp_credit_ledger (church_id, entry_type, units, reference)
            VALUES (i.church_id, 'top_up', l.units, i.invoice_number);
            UPDATE platform_invoice_lines SET applied_at = now() WHERE id = l.id;
        ELSIF l.kind = 'sms_units' THEN
            INSERT INTO sms_credit_ledger (church_id, entry_type, units, reference)
            VALUES (i.church_id, 'top_up', l.units, i.invoice_number);
            UPDATE platform_invoice_lines SET applied_at = now() WHERE id = l.id;
        ELSE
            UPDATE platform_invoice_lines SET applied_at = now() WHERE id = l.id;
        END IF;
    END LOOP;
END $$;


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
SELECT enable_audit('whatsapp_templates', 'whatsapp_credit_ledger');

-- read by every church (the Message wording screen shows them); written by the platform admin's steps
GRANT SELECT ON whatsapp_templates, whatsapp_credit_ledger, v_whatsapp_credit TO app_user;
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON whatsapp_templates, whatsapp_credit_ledger FROM app_user;

REVOKE EXECUTE ON FUNCTION whatsapp_template_fields(text), whatsapp_template_numbered(text), whatsapp_text(text),
    save_whatsapp_template(text, text, text, text, text, text), set_whatsapp_template_status(uuid, text, text),
    outbox_charge_whatsapp_credit(), whatsapp_credit_ledger_guard(),
    add_whatsapp_credit(uuid, integer, text, text, text), whatsapp_credit_status(uuid),
    receipt_message_choices(uuid), set_receipt_messages(uuid, text[]),
    my_receipt_messages(), set_my_receipt_messages(text[]),
    mark_provider_delivery(text, text, boolean, timestamptz, text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION whatsapp_template_fields(text), whatsapp_template_numbered(text), whatsapp_text(text),
    save_whatsapp_template(text, text, text, text, text, text), set_whatsapp_template_status(uuid, text, text),
    add_whatsapp_credit(uuid, integer, text, text, text), whatsapp_credit_status(uuid),
    receipt_message_choices(uuid), set_receipt_messages(uuid, text[]) TO app_user;
GRANT EXECUTE ON FUNCTION my_receipt_messages(), set_my_receipt_messages(text[]) TO member_app;
GRANT EXECUTE ON FUNCTION mark_provider_delivery(text, text, boolean, timestamptz, text) TO notification_worker;
