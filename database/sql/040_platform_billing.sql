-- =============================================================================
-- SDA Church Treasury App — Part 40: platform billing.
-- Target: PostgreSQL 14+ (tested on 16). Run after 039.
--
-- Part 7 recorded which church has which service and until when, and left
-- the money side for later: "invoices, payments from churches, payment
-- gateways, automatic renewal, crediting a plan's included units
-- automatically". This part builds it, except the gateway itself, which waits
-- for the choice of a provider (a payment already has the fields for one).
--
-- This is the platform's own business with a church, so as in part 7 nothing
-- here touches a church's ledger. A church that pays its invoice records that
-- payment in its own books as any other expense.
--
-- 1. AN INVOICE (platform_invoices, platform_invoice_lines) is issued to a
--    church by a platform admin (issue_invoice) or by the daily renewal job.
--    A line is one of:
--      subscription : a service for a period, on a package's terms or on the
--                     terms the church already has
--      sms_units    : a number of SMS units
--      other        : anything else, in words
--    Invoices are numbered INV-<year>-<number> across the platform.
--
-- 2. A PAYMENT (platform_payments) is recorded against one invoice by a
--    platform admin (record_invoice_payment): what the church paid, when, how
--    and the bank or mobile money reference. An invoice may be paid in parts;
--    a payment is never more than what is left. A payment is a permanent
--    record: a wrong one is reversed with a reason (reverse_invoice_payment).
--
-- 3. PAID IN FULL, THE INVOICE DOES ITS WORK, in the same step:
--      subscription : the church's subscription to that service runs to the
--                     line's last day and is active again (a church with no
--                     open subscription is subscribed from the line's first
--                     day); an SMS package's included units are credited
--      sms_units    : the units are added to the church's SMS credit
--    Each line is applied once. Reversing a payment afterwards reopens the
--    invoice but takes nothing back: the platform admin suspends the
--    subscription or corrects the SMS credit by hand if that is wanted.
--
-- 4. AUTOMATIC RENEWAL. Every day billing_issue_renewals() issues the invoice
--    for the next period of each subscription that ends within
--    'billing.invoice_days_before' days (14), has a price and is billed by
--    the month, quarter or year, at the price agreed with that church, due on
--    the subscription's last day. Paying it renews the subscription with no
--    one touching it. Not paying it changes nothing here: the subscription
--    ends on its date and the rules of parts 7 and 18 apply (14 days to
--    finish open work, then read-only).
--    A church on the free default package (or on a trial) is invoiced for
--    the package named in 'billing.plan_after_trial', if one is named.
--    Renewal is switched off for the platform ('billing.auto_renew') or for
--    one subscription (church_subscriptions.auto_renew). A renewal invoice
--    that was cancelled is not issued again.
--
-- 5. WHO SEES WHAT. A church reads its own invoices, lines and payments with
--    the new permission 'billing.view' (Administrator, Treasurer, Auditor);
--    platform admins read every church's and make every change. Every change
--    is in the audit log.
-- =============================================================================


-- =============================================================================
-- 1. THE PERMISSION
-- =============================================================================
INSERT INTO permissions (code, module, description) VALUES
    ('billing.view', 'billing', 'See the church''s subscriptions, its invoices from the platform and what it has paid')
ON CONFLICT (code) DO NOTHING;

-- New churches: the Treasurer gets every permission outside administration and
-- the Auditor every '.view' (seed_church_roles, part 33); the Administrator's
-- list is this one.
CREATE OR REPLACE FUNCTION administrator_permissions() RETURNS text[]
LANGUAGE sql IMMUTABLE AS $$
    SELECT ARRAY['users.manage', 'settings.manage', 'notifications.templates', 'audit.view',
                 'members.view', 'members.manage', 'members.portal', 'notifications.manage',
                 'receipts.view', 'ledger.view', 'sms.bulk', 'billing.view']
$$;

-- churches that already exist
INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, 'billing.view' FROM roles r
 WHERE r.is_system AND r.name IN ('Administrator', 'Treasurer', 'Auditor')
ON CONFLICT DO NOTHING;


-- =============================================================================
-- 2. THE TABLES
-- =============================================================================
ALTER TABLE church_subscriptions
    ADD COLUMN auto_renew boolean NOT NULL DEFAULT true;    -- false: the renewal job leaves it alone

CREATE SEQUENCE platform_invoice_number_seq;

CREATE TABLE platform_invoices (
    id                uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id         uuid NOT NULL REFERENCES churches(id),
    invoice_number    text NOT NULL UNIQUE,                  -- INV-2026-00001
    status            text NOT NULL DEFAULT 'issued' CHECK (status IN ('issued', 'paid', 'cancelled')),
    source            text NOT NULL DEFAULT 'manual' CHECK (source IN ('manual', 'renewal')),
    issued_on         date NOT NULL,
    due_on            date NOT NULL,
    currency_code     char(3) NOT NULL,
    total             numeric(14,2) NOT NULL CHECK (total > 0),
    notes             text,
    paid_at           timestamptz,
    cancelled_at      timestamptz,
    cancelled_by      uuid REFERENCES users(id),
    cancelled_reason  text,
    created_by        uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    created_at        timestamptz NOT NULL DEFAULT now(),
    updated_at        timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    CHECK (due_on >= issued_on),
    CHECK (status <> 'cancelled' OR cancelled_reason IS NOT NULL)
);
CREATE INDEX platform_invoices_church_idx ON platform_invoices (church_id, issued_on DESC);
CREATE INDEX platform_invoices_open_idx ON platform_invoices (due_on) WHERE status = 'issued';
CREATE TRIGGER trg_platform_invoices_updated BEFORE UPDATE ON platform_invoices
    FOR EACH ROW EXECUTE FUNCTION set_updated_at();

CREATE TABLE platform_invoice_lines (
    id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id        uuid NOT NULL REFERENCES churches(id),
    invoice_id       uuid NOT NULL,
    line_no          smallint NOT NULL,
    kind             text NOT NULL CHECK (kind IN ('subscription', 'sms_units', 'other')),
    description      text,                                   -- in words; needed for 'other'
    service_code     text REFERENCES platform_services(code),
    plan_id          uuid REFERENCES service_plans(id),
    subscription_id  uuid REFERENCES church_subscriptions(id),   -- the subscription it renewed or made, once paid
    period_from      date,
    period_to        date,
    -- the terms the subscription takes when the line is paid
    billing_period   text CHECK (billing_period IN ('month', 'quarter', 'year', 'one_off')),
    included_units   integer CHECK (included_units > 0),
    units            integer CHECK (units > 0),              -- sms_units: how many
    amount           numeric(14,2) NOT NULL CHECK (amount >= 0),
    applied_at       timestamptz,                            -- when the paid line did its work
    UNIQUE (invoice_id, line_no),
    FOREIGN KEY (church_id, invoice_id) REFERENCES platform_invoices (church_id, id),
    CHECK (kind <> 'subscription' OR (service_code IS NOT NULL AND period_from IS NOT NULL
                                      AND period_to IS NOT NULL AND period_to >= period_from)),
    CHECK (kind <> 'sms_units' OR units IS NOT NULL),
    CHECK (kind <> 'other' OR nullif(btrim(description), '') IS NOT NULL)
);
CREATE INDEX platform_invoice_lines_service_idx ON platform_invoice_lines (church_id, service_code, period_from)
    WHERE kind = 'subscription';

CREATE TABLE platform_payments (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id           uuid NOT NULL REFERENCES churches(id),
    invoice_id          uuid NOT NULL,
    received_on         date NOT NULL,
    amount              numeric(14,2) NOT NULL CHECK (amount > 0),
    currency_code       char(3) NOT NULL,
    method              text NOT NULL CHECK (method IN ('bank', 'mobile_money', 'cash', 'cheque', 'gateway', 'other')),
    reference           text,                                -- the bank's or mobile money's reference
    provider            text,                                -- gateway: which one
    provider_reference  text,                                -- gateway: its own id of the payment
    note                text,
    recorded_by         uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    created_at          timestamptz NOT NULL DEFAULT now(),
    reversed_at         timestamptz,
    reversed_by         uuid REFERENCES users(id),
    reversal_reason     text,
    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, invoice_id) REFERENCES platform_invoices (church_id, id),
    CHECK (method <> 'gateway' OR (provider IS NOT NULL AND provider_reference IS NOT NULL)),
    CHECK (reversed_at IS NULL OR reversal_reason IS NOT NULL)
);
CREATE INDEX platform_payments_invoice_idx ON platform_payments (invoice_id);
-- a gateway reports a payment once
CREATE UNIQUE INDEX platform_payments_provider_reference ON platform_payments (provider, provider_reference)
    WHERE provider_reference IS NOT NULL;

-- Invoices and payments are a permanent record
CREATE OR REPLACE FUNCTION platform_billing_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Invoices and payments are a permanent record; cancel an invoice or reverse a payment instead';
    END IF;
    -- one IF inside the other: the fields are looked up only for the table that has them
    IF TG_TABLE_NAME = 'platform_payments' THEN
        IF (NEW.amount, NEW.received_on, NEW.invoice_id, NEW.church_id, NEW.currency_code)
           IS DISTINCT FROM (OLD.amount, OLD.received_on, OLD.invoice_id, OLD.church_id, OLD.currency_code) THEN
            RAISE EXCEPTION 'A recorded payment does not change; reverse it and record it again';
        END IF;
    ELSIF TG_TABLE_NAME = 'platform_invoices' THEN
        IF (NEW.total, NEW.invoice_number, NEW.church_id, NEW.currency_code, NEW.issued_on)
           IS DISTINCT FROM (OLD.total, OLD.invoice_number, OLD.church_id, OLD.currency_code, OLD.issued_on) THEN
            RAISE EXCEPTION 'An issued invoice does not change; cancel it and issue another';
        END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_platform_invoices_guard BEFORE UPDATE OR DELETE ON platform_invoices
    FOR EACH ROW EXECUTE FUNCTION platform_billing_guard();
CREATE TRIGGER trg_platform_invoice_lines_guard BEFORE DELETE ON platform_invoice_lines
    FOR EACH ROW EXECUTE FUNCTION platform_billing_guard();
CREATE TRIGGER trg_platform_payments_guard BEFORE UPDATE OR DELETE ON platform_payments
    FOR EACH ROW EXECUTE FUNCTION platform_billing_guard();


-- =============================================================================
-- 3. BILLING SETTINGS (platform_settings)
--   billing.seller_name, billing.seller_address, billing.seller_tax_id :
--       who the invoice is from, as printed on it
--   billing.payment_instructions : how a church pays (bank account, mobile
--       money number), shown to the church and printed on the invoice
--   billing.due_days           : days a hand-issued invoice is given (14)
--   billing.invoice_days_before: how long before a subscription ends its
--       renewal invoice is issued (14)
--   billing.auto_renew         : true / false
--   billing.plan_after_trial   : the platform package a church is invoiced
--       for when its free default package or trial ends ('' = none)
-- =============================================================================
INSERT INTO platform_settings (key, value) VALUES
    ('billing.due_days', '14'), ('billing.invoice_days_before', '14'), ('billing.auto_renew', 'true')
ON CONFLICT (key) DO NOTHING;

CREATE OR REPLACE FUNCTION billing_setting(p_key text) RETURNS text
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT nullif(btrim(value #>> '{}'), '') FROM platform_settings WHERE key = 'billing.' || p_key
$$;

CREATE OR REPLACE FUNCTION set_billing_settings(p_settings jsonb) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE k text; v jsonb; t text;
BEGIN
    PERFORM require_platform_admin();
    FOR k, v IN SELECT * FROM jsonb_each(coalesce(p_settings, '{}'::jsonb)) LOOP
        t := btrim(coalesce(v #>> '{}', ''));
        IF k IN ('seller_name', 'seller_address', 'seller_tax_id', 'payment_instructions') THEN
            v := to_jsonb(t);
        ELSIF k IN ('due_days', 'invoice_days_before') THEN
            IF t !~ '^\d{1,3}$' OR t::int > 90 OR (k = 'invoice_days_before' AND t::int < 1) THEN
                RAISE EXCEPTION 'The number of days is between 0 and 90 (at least 1 before a renewal)';
            END IF;
            v := to_jsonb(t::int);
        ELSIF k = 'auto_renew' THEN
            IF t NOT IN ('true', 'false') THEN RAISE EXCEPTION 'Automatic renewal is on or off'; END IF;
            v := to_jsonb(t::boolean);
        ELSIF k = 'plan_after_trial' THEN
            IF t <> '' AND NOT EXISTS (SELECT 1 FROM service_plans WHERE service_code = 'platform' AND code = t
                                          AND is_active AND price > 0 AND billing_period IN ('month', 'quarter', 'year')) THEN
                RAISE EXCEPTION 'The package after the free period must be a platform package on offer, with a price, billed by the month, quarter or year';
            END IF;
            v := to_jsonb(t);
        ELSE
            RAISE EXCEPTION 'There is no billing setting called %', k;
        END IF;
        INSERT INTO platform_settings (key, value, updated_by) VALUES ('billing.' || k, v, current_app_user_id())
        ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now();
    END LOOP;
END $$;

-- Who an invoice is from and how to pay it: for the church's screen and the printed invoice
CREATE OR REPLACE FUNCTION billing_details() RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT jsonb_build_object(
        'seller_name', billing_setting('seller_name'), 'seller_address', billing_setting('seller_address'),
        'seller_tax_id', billing_setting('seller_tax_id'), 'payment_instructions', billing_setting('payment_instructions'))
    WHERE current_app_user_id() IS NOT NULL
$$;

-- The last day of a period that starts on a date
CREATE OR REPLACE FUNCTION billing_period_end(p_from date, p_billing_period text, p_duration_days integer DEFAULT NULL)
RETURNS date LANGUAGE sql IMMUTABLE AS $$
    SELECT CASE p_billing_period
        WHEN 'month'   THEN (p_from + interval '1 month')::date - 1
        WHEN 'quarter' THEN (p_from + interval '3 months')::date - 1
        WHEN 'year'    THEN (p_from + interval '1 year')::date - 1
        ELSE p_from + p_duration_days - 1 END
$$;


-- =============================================================================
-- 4. ISSUING AN INVOICE
-- p_lines is a list of
--   {"kind": "subscription", "service_code": "platform", "plan_code": "yearly",
--    "period_from": "2027-01-01", "period_to": "2027-12-31", "amount": 120000}
--        plan_code   : left out = the terms the church's subscription has now
--        period_from : left out = the day after the subscription ends, or
--                      today when it has ended or there is none
--        period_to   : left out = one billing period (or the package's length)
--        amount      : left out = the package's price, or the agreed price
--   {"kind": "sms_units", "units": 1000, "amount": 25000}
--        or "plan_code" of an SMS package with included units, for its units and price
--   {"kind": "other", "description": "Training day", "amount": 50000}
-- =============================================================================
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
        ELSIF v_kind = 'other' THEN
            IF nullif(btrim(l ->> 'description'), '') IS NULL THEN
                RAISE EXCEPTION 'Say in words what the line is for';
            END IF;
            IF v_amount IS NULL THEN RAISE EXCEPTION 'Give the amount of the line'; END IF;
        ELSE
            RAISE EXCEPTION 'An invoice line is a subscription, SMS units or something else in words';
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

CREATE OR REPLACE FUNCTION issue_invoice(p_church_id uuid, p_lines jsonb, p_due_on date DEFAULT NULL,
                                         p_notes text DEFAULT NULL, p_currency_code text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    PERFORM require_platform_admin();
    RETURN billing_issue_invoice(p_church_id, p_lines, p_due_on, p_notes, p_currency_code, 'manual');
END $$;

CREATE OR REPLACE FUNCTION cancel_invoice(p_invoice_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE i platform_invoices;
BEGIN
    PERFORM require_platform_admin();
    SELECT * INTO i FROM platform_invoices WHERE id = p_invoice_id FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Invoice not found'; END IF;
    IF i.status = 'cancelled' THEN RAISE EXCEPTION 'Invoice % is already cancelled', i.invoice_number; END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason for cancelling the invoice'; END IF;
    IF EXISTS (SELECT 1 FROM platform_payments WHERE invoice_id = i.id AND reversed_at IS NULL) THEN
        RAISE EXCEPTION 'Invoice % has payments recorded; reverse them before cancelling it', i.invoice_number;
    END IF;
    UPDATE platform_invoices
       SET status = 'cancelled', cancelled_at = now(), cancelled_by = current_app_user_id(), cancelled_reason = btrim(p_reason)
     WHERE id = i.id;
END $$;


-- =============================================================================
-- 5. PAYMENTS, AND WHAT A PAID INVOICE DOES
-- =============================================================================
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
            UPDATE platform_invoice_lines SET applied_at = now(), subscription_id = s.id WHERE id = l.id;
        ELSIF l.kind = 'sms_units' THEN
            INSERT INTO sms_credit_ledger (church_id, entry_type, units, reference)
            VALUES (i.church_id, 'top_up', l.units, i.invoice_number);
            UPDATE platform_invoice_lines SET applied_at = now() WHERE id = l.id;
        ELSE
            UPDATE platform_invoice_lines SET applied_at = now() WHERE id = l.id;
        END IF;
    END LOOP;
END $$;

CREATE OR REPLACE FUNCTION billing_record_payment(p_invoice_id uuid, p_amount numeric, p_received_on date, p_method text,
                                                  p_reference text, p_note text, p_provider text, p_provider_reference text)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    i       platform_invoices;
    v_paid  numeric(14,2);
    v_id    uuid;
    v_today date;
BEGIN
    SELECT * INTO i FROM platform_invoices WHERE id = p_invoice_id FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Invoice not found'; END IF;
    IF i.status = 'paid' THEN RAISE EXCEPTION 'Invoice % is already paid in full', i.invoice_number; END IF;
    IF i.status = 'cancelled' THEN RAISE EXCEPTION 'Invoice % is cancelled; it takes no payment', i.invoice_number; END IF;
    IF p_amount IS NULL OR p_amount <= 0 THEN RAISE EXCEPTION 'Give the amount that was paid'; END IF;
    v_today := church_today(i.church_id);
    p_received_on := coalesce(p_received_on, v_today);
    IF p_received_on > v_today THEN RAISE EXCEPTION 'A payment cannot be dated in the future'; END IF;
    SELECT coalesce(sum(amount), 0) INTO v_paid FROM platform_payments WHERE invoice_id = i.id AND reversed_at IS NULL;
    IF p_amount > i.total - v_paid THEN
        RAISE EXCEPTION 'That is more than what is left to pay on invoice % (%)', i.invoice_number,
            trim(to_char(i.total - v_paid, 'FM999G999G999G990D00'));
    END IF;

    INSERT INTO platform_payments (church_id, invoice_id, received_on, amount, currency_code, method, reference, note,
                                   provider, provider_reference, recorded_by)
    VALUES (i.church_id, i.id, p_received_on, p_amount, i.currency_code, coalesce(p_method, 'bank'),
            nullif(btrim(p_reference), ''), nullif(btrim(p_note), ''), p_provider, p_provider_reference, current_app_user_id())
    RETURNING id INTO v_id;

    IF v_paid + p_amount = i.total THEN
        UPDATE platform_invoices SET status = 'paid', paid_at = now() WHERE id = i.id;
        PERFORM billing_apply_invoice(i.id);
    END IF;
    RETURN v_id;
END $$;

-- What a church paid, recorded by a platform admin. Returns the payment's id.
CREATE OR REPLACE FUNCTION record_invoice_payment(p_invoice_id uuid, p_amount numeric, p_received_on date DEFAULT NULL,
                                                  p_method text DEFAULT 'bank', p_reference text DEFAULT NULL,
                                                  p_note text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    PERFORM require_platform_admin();
    IF p_method NOT IN ('bank', 'mobile_money', 'cash', 'cheque', 'other') THEN
        RAISE EXCEPTION 'A payment recorded by hand came by bank, mobile money, cash, cheque or another way';
    END IF;
    RETURN billing_record_payment(p_invoice_id, p_amount, p_received_on, p_method, p_reference, p_note, NULL, NULL);
END $$;

CREATE OR REPLACE FUNCTION reverse_invoice_payment(p_payment_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE p platform_payments;
BEGIN
    PERFORM require_platform_admin();
    SELECT * INTO p FROM platform_payments WHERE id = p_payment_id FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Payment not found'; END IF;
    IF p.reversed_at IS NOT NULL THEN RAISE EXCEPTION 'This payment is already reversed'; END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason for reversing the payment'; END IF;
    UPDATE platform_payments
       SET reversed_at = now(), reversed_by = current_app_user_id(), reversal_reason = btrim(p_reason)
     WHERE id = p.id;
    -- the invoice is owed again; what it already gave the church is taken back by hand if wanted
    UPDATE platform_invoices SET status = 'issued', paid_at = NULL WHERE id = p.invoice_id AND status = 'paid';
END $$;


-- =============================================================================
-- 6. AUTOMATIC RENEWAL
-- =============================================================================
CREATE OR REPLACE FUNCTION set_subscription_auto_renew(p_subscription_id uuid, p_on boolean) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    PERFORM require_platform_admin();
    UPDATE church_subscriptions SET auto_renew = coalesce(p_on, true) WHERE id = p_subscription_id;
    IF NOT FOUND THEN RAISE EXCEPTION 'Subscription not found'; END IF;
END $$;

-- The daily job (run as the platform operator). Returns how many invoices it issued.
CREATE OR REPLACE FUNCTION billing_issue_renewals() RETURNS integer
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    s        record;
    v_days   int  := coalesce(billing_setting('invoice_days_before')::int, 14);
    v_after  text := billing_setting('plan_after_trial');
    v_line   jsonb;
    v_count  int := 0;
BEGIN
    IF coalesce(billing_setting('auto_renew'), 'true') <> 'true' THEN RETURN 0; END IF;

    FOR s IN
        SELECT cs.*, church_today(cs.church_id) AS today, coalesce(sp.is_default, false) AS on_default_plan
          FROM church_subscriptions cs
          JOIN churches c ON c.id = cs.church_id AND c.is_active
          LEFT JOIN service_plans sp ON sp.id = cs.plan_id
         WHERE cs.status IN ('trial', 'active', 'past_due') AND cs.auto_renew AND cs.ends_on IS NOT NULL
         ORDER BY cs.ends_on, cs.church_id
    LOOP
        -- only a subscription still running: one that has ended is renewed by hand
        CONTINUE WHEN s.ends_on < s.today OR s.ends_on - s.today > v_days;
        -- invoiced already (a cancelled invoice counts: it is not issued again)
        CONTINUE WHEN EXISTS (SELECT 1 FROM platform_invoice_lines x
                               WHERE x.church_id = s.church_id AND x.kind = 'subscription'
                                 AND x.service_code = s.service_code AND x.period_from = s.ends_on + 1);

        IF coalesce(s.price, 0) > 0 AND s.billing_period IN ('month', 'quarter', 'year') THEN
            v_line := jsonb_build_object('kind', 'subscription', 'service_code', s.service_code,
                                         'period_from', s.ends_on + 1);
        ELSIF s.service_code = 'platform' AND v_after IS NOT NULL AND coalesce(s.price, 0) = 0
              AND (s.on_default_plan OR s.status = 'trial') THEN
            v_line := jsonb_build_object('kind', 'subscription', 'service_code', 'platform',
                                         'plan_code', v_after, 'period_from', s.ends_on + 1);
        ELSE
            CONTINUE;
        END IF;

        BEGIN
            PERFORM billing_issue_invoice(s.church_id, jsonb_build_array(v_line), s.ends_on, NULL, NULL, 'renewal');
            v_count := v_count + 1;
        EXCEPTION WHEN raise_exception THEN
            RAISE WARNING 'No renewal invoice for church % (%): %', s.church_id, s.service_code, SQLERRM;
        END;
    END LOOP;
    RETURN v_count;
END $$;

-- The same, asked for by a platform admin from the screen
CREATE OR REPLACE FUNCTION issue_renewal_invoices() RETURNS integer
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    PERFORM require_platform_admin();
    RETURN billing_issue_renewals();
END $$;


-- =============================================================================
-- 7. WHAT THE SCREENS READ
-- =============================================================================
-- effective_status: cancelled, paid, part_paid (something paid, not all) or issued.
CREATE VIEW v_platform_invoices WITH (security_invoker = true) AS
SELECT i.id, i.church_id, c.name AS church_name, c.code AS church_code, i.invoice_number, i.status, i.source,
       i.issued_on, i.due_on, i.currency_code, i.total,
       coalesce(p.paid, 0)::numeric(14,2)             AS paid,
       CASE WHEN i.status = 'issued' THEN i.total - coalesce(p.paid, 0) ELSE 0 END::numeric(14,2) AS balance,
       CASE WHEN i.status = 'issued' AND coalesce(p.paid, 0) > 0 THEN 'part_paid' ELSE i.status END AS effective_status,
       (i.status = 'issued' AND i.due_on < church_today(i.church_id)) AS is_overdue,
       p.last_paid_on, i.paid_at, i.notes, i.cancelled_at, i.cancelled_reason, i.created_at
FROM platform_invoices i
JOIN churches c ON c.id = i.church_id
LEFT JOIN LATERAL (SELECT sum(amount) AS paid, max(received_on) AS last_paid_on
                     FROM platform_payments WHERE invoice_id = i.id AND reversed_at IS NULL) p ON true;

CREATE VIEW v_platform_invoice_lines WITH (security_invoker = true) AS
SELECT l.id, l.church_id, l.invoice_id, l.line_no, l.kind, l.description, l.service_code, ps.name AS service_name,
       sp.code AS plan_code, sp.name AS plan_name, l.period_from, l.period_to, l.billing_period,
       l.included_units, l.units, l.amount, l.applied_at, l.subscription_id
FROM platform_invoice_lines l
LEFT JOIN platform_services ps ON ps.code = l.service_code
LEFT JOIN service_plans sp ON sp.id = l.plan_id;

CREATE VIEW v_platform_payments WITH (security_invoker = true) AS
SELECT p.id, p.church_id, p.invoice_id, i.invoice_number, p.received_on, p.amount, p.currency_code, p.method,
       p.reference, p.provider, p.note, p.created_at, p.reversed_at, p.reversal_reason
FROM platform_payments p
JOIN platform_invoices i ON i.id = p.invoice_id;

-- v_church_subscriptions, with whether the subscription renews by itself (the new last column)
CREATE OR REPLACE VIEW v_church_subscriptions WITH (security_invoker = true) AS
SELECT cs.id, cs.church_id, c.name AS church_name, cs.service_code, ps.name AS service_name,
       sp.code AS plan_code, sp.name AS plan_name,
       cs.status,
       CASE WHEN cs.status IN ('trial', 'active', 'past_due', 'suspended')
                 AND cs.ends_on < church_today(cs.church_id)   THEN 'lapsed'
            WHEN cs.status IN ('trial', 'active', 'past_due')
                 AND cs.starts_on > church_today(cs.church_id) THEN 'scheduled'
            ELSE cs.status::text END AS effective_status,
       (cs.status IN ('trial', 'active', 'past_due') AND cs.starts_on <= church_today(cs.church_id)
            AND (cs.ends_on IS NULL OR cs.ends_on >= church_today(cs.church_id))) AS in_service_today,
       cs.starts_on, cs.ends_on,
       CASE WHEN cs.ends_on >= church_today(cs.church_id) THEN cs.ends_on - church_today(cs.church_id) END AS days_left,
       cs.billing_period, cs.price, cs.currency_code, cs.included_units,
       cs.status_reason, cs.status_changed_at, cs.notes, cs.auto_renew
FROM church_subscriptions cs
JOIN churches c          ON c.id = cs.church_id
JOIN platform_services ps ON ps.code = cs.service_code
LEFT JOIN service_plans sp ON sp.id = cs.plan_id;

-- For the frame's banner: what the current church owes the platform. No row
-- for a user who may not see the church's billing.
CREATE OR REPLACE FUNCTION billing_status(p_church_id uuid DEFAULT current_church_id())
RETURNS TABLE (open_invoices integer, amount_due numeric, currency_code text, next_due_on date, overdue boolean)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT count(*)::int, sum(v.balance), min(v.currency_code)::text, min(v.due_on), coalesce(bool_or(v.is_overdue), false)
      FROM v_platform_invoices v
     WHERE v.church_id = p_church_id AND v.status = 'issued'
       AND (is_platform_admin() OR (p_church_id = current_church_id() AND has_permission('billing.view')))
    HAVING count(*) > 0
$$;


-- =============================================================================
-- 8. RLS, audit, grants
-- =============================================================================
ALTER TABLE platform_invoices      ENABLE ROW LEVEL SECURITY;
ALTER TABLE platform_invoice_lines ENABLE ROW LEVEL SECURITY;
ALTER TABLE platform_payments      ENABLE ROW LEVEL SECURITY;
CREATE POLICY billing_read ON platform_invoices FOR SELECT
    USING (is_platform_admin() OR (church_id = current_church_id() AND has_permission('billing.view')));
CREATE POLICY billing_read ON platform_invoice_lines FOR SELECT
    USING (is_platform_admin() OR (church_id = current_church_id() AND has_permission('billing.view')));
CREATE POLICY billing_read ON platform_payments FOR SELECT
    USING (is_platform_admin() OR (church_id = current_church_id() AND has_permission('billing.view')));

SELECT enable_audit('platform_invoices', 'platform_invoice_lines', 'platform_payments');

GRANT SELECT ON platform_invoices, platform_invoice_lines, platform_payments,
                v_platform_invoices, v_platform_invoice_lines, v_platform_payments TO app_user;
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON platform_invoices, platform_invoice_lines, platform_payments FROM app_user;

REVOKE EXECUTE ON FUNCTION platform_billing_guard(), billing_setting(text),
    billing_issue_invoice(uuid, jsonb, date, text, text, text), billing_apply_invoice(uuid),
    billing_record_payment(uuid, numeric, date, text, text, text, text, text), billing_issue_renewals(),
    set_billing_settings(jsonb), billing_details(), billing_period_end(date, text, integer),
    issue_invoice(uuid, jsonb, date, text, text), cancel_invoice(uuid, text),
    record_invoice_payment(uuid, numeric, date, text, text, text), reverse_invoice_payment(uuid, text),
    set_subscription_auto_renew(uuid, boolean), issue_renewal_invoices(), billing_status(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION set_billing_settings(jsonb), billing_details(), billing_period_end(date, text, integer),
    issue_invoice(uuid, jsonb, date, text, text), cancel_invoice(uuid, text),
    record_invoice_payment(uuid, numeric, date, text, text, text), reverse_invoice_payment(uuid, text),
    set_subscription_auto_renew(uuid, boolean), issue_renewal_invoices(), billing_status(uuid) TO app_user;
