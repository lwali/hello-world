-- =============================================================================
-- SDA Church Treasury App — Part 7: Service subscriptions
-- Target: PostgreSQL 14+ (tested on 16). Run after 006.
--
-- Churches subscribe to the platform's services: the treasury platform itself,
-- SMS, WhatsApp, and services added later. This is the platform's
-- relationship with the church, not the church's own money, so nothing here
-- touches the church's ledger.
--
--   platform_services    : what can be subscribed to (global catalogue)
--   service_plans        : optional price list per service (global)
--   church_subscriptions : which church has which service, for what period,
--                          in what status, on what agreed terms
--
-- What is enforced (each rule has a switch in platform_settings, section 5/6):
--   * Every new church is subscribed automatically to the default platform
--     package (30 days, free). After that it needs another platform
--     subscription, which a platform admin assigns.
--   * A church without a current platform subscription is read-only: it can
--     sign in and read its records but cannot record anything new.
--     Platform admins are never locked out.
--   * A church needs a current SMS (or WhatsApp) subscription to send SMS (or
--     WhatsApp). Free trials come from the 'free' package, assigned by hand.
--
-- Who can do what:
--   * A church sees its own subscriptions (row-level security) but cannot
--     change them.
--   * Platform admins (users.is_platform_admin) see every church's
--     subscriptions and make every change, through the functions below.
--   * Every change is in the audit log.
--
--   * SMS credit: units used per SMS, top-ups by a platform admin, and a
--     low-balance alert for the church (section 8).
--
-- Left for later on purpose: invoices, payments from churches, payment
-- gateways, automatic renewal, crediting a plan's included units
-- automatically, stopping SMS when the credit runs out.
-- =============================================================================

-- Is the current user a platform admin? (only the platform operator can make one, see 002)
CREATE OR REPLACE FUNCTION is_platform_admin() RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT EXISTS (SELECT 1 FROM users
                   WHERE id = current_app_user_id() AND is_platform_admin AND is_active)
$$;


-- =============================================================================
-- 1. SERVICES (global catalogue)
-- channel links a messaging service to the notification channel it pays for,
-- so the outbox knows which subscription an SMS or WhatsApp message needs.
-- A channel with no service (email, today) needs no subscription.
-- =============================================================================
CREATE TABLE platform_services (
    code          text PRIMARY KEY CHECK (code ~ '^[a-z][a-z0-9_]*$'),   -- 'platform', 'sms'
    name          text NOT NULL,
    description   text,
    channel       contact_channel_type UNIQUE,      -- messaging services only
    is_active     boolean NOT NULL DEFAULT true,    -- false: no new subscriptions
    sort_order    smallint NOT NULL DEFAULT 0,
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_at    timestamptz NOT NULL DEFAULT now()
);
CREATE TRIGGER trg_platform_services_updated BEFORE UPDATE ON platform_services
    FOR EACH ROW EXECUTE FUNCTION set_updated_at();

INSERT INTO platform_services (code, name, description, channel, sort_order) VALUES
    ('platform', 'Treasury platform', 'Use of the church treasury application',       NULL,       1),
    ('sms',      'SMS messages',      'Receipt and other notifications sent by SMS',  'sms',      2),
    ('whatsapp', 'WhatsApp messages', 'Receipt and other notifications on WhatsApp',  'whatsapp', 3);


-- =============================================================================
-- 2. PLANS / PACKAGES (price list)
-- A subscription copies the plan's terms when it is created, so changing a
-- plan's price later does not change what existing churches agreed to.
-- duration_days sets the end date when none is given (30 for the default).
-- The default plan of the 'platform' service is what every new church gets.
-- Seeded: a 'free' package for each service (price 0, for trials a platform
-- admin assigns by hand, with the end date they choose) and the 'default'
-- 30-day platform package.
-- =============================================================================
CREATE TABLE service_plans (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    service_code    text NOT NULL REFERENCES platform_services(code),
    code            text NOT NULL,                   -- 'monthly', 'yearly', 'sms-1000'
    name            text NOT NULL,
    billing_period  text NOT NULL CHECK (billing_period IN ('month', 'quarter', 'year', 'one_off')),
    price           numeric(14,2) NOT NULL CHECK (price >= 0),
    currency_code   char(3),                               -- may be empty only for a free plan
    included_units  integer CHECK (included_units > 0),   -- e.g. SMS per period; NULL = not metered
    duration_days   integer CHECK (duration_days > 0),    -- length when no end date is given; NULL = open
    is_default      boolean NOT NULL DEFAULT false,        -- 'platform' default: given to every new church
    is_active       boolean NOT NULL DEFAULT true,         -- false: not offered to new subscriptions
    created_at      timestamptz NOT NULL DEFAULT now(),
    updated_at      timestamptz NOT NULL DEFAULT now(),
    UNIQUE (service_code, code),
    CHECK (price = 0 OR currency_code IS NOT NULL)
);
CREATE UNIQUE INDEX service_plans_one_default ON service_plans (service_code) WHERE is_default;
CREATE TRIGGER trg_service_plans_updated BEFORE UPDATE ON service_plans
    FOR EACH ROW EXECUTE FUNCTION set_updated_at();

INSERT INTO service_plans (service_code, code, name, billing_period, price, duration_days, is_default) VALUES
    ('platform', 'default', 'Default package (30 days)', 'one_off', 0, 30,   true),
    ('platform', 'free',    'Free package',              'one_off', 0, NULL, false),
    ('sms',      'free',    'Free package',              'one_off', 0, NULL, false),
    ('whatsapp', 'free',    'Free package',              'one_off', 0, NULL, false);


-- =============================================================================
-- 3. CHURCH SUBSCRIPTIONS
-- One row per subscription. A renewal moves ends_on forward on the same row;
-- subscribing again after a cancellation or expiry is a new row. A church has
-- at most one open (trial / active / past_due / suspended) subscription per
-- service.
--
-- A church HAS the service on a date when the status is trial, active or
-- past_due (past_due is the grace period while payment is chased) and the
-- date is between starts_on and ends_on. Suspended, cancelled and expired
-- subscriptions do not count.
-- =============================================================================
CREATE TYPE subscription_status_type AS ENUM
    ('trial', 'active', 'past_due', 'suspended', 'cancelled', 'expired');

CREATE TABLE church_subscriptions (
    id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id          uuid NOT NULL REFERENCES churches(id),
    service_code       text NOT NULL REFERENCES platform_services(code),
    plan_id            uuid REFERENCES service_plans(id),
    status             subscription_status_type NOT NULL DEFAULT 'active',
    starts_on          date NOT NULL DEFAULT current_date,
    ends_on            date,                           -- last day covered; NULL = open-ended
    -- terms agreed with this church (copied from the plan, can be a special price)
    billing_period     text CHECK (billing_period IN ('month', 'quarter', 'year', 'one_off')),
    price              numeric(14,2) CHECK (price >= 0),
    currency_code      char(3),
    included_units     integer CHECK (included_units > 0),
    status_reason      text,                           -- why it was suspended, cancelled ...
    status_changed_by  uuid REFERENCES users(id),
    status_changed_at  timestamptz NOT NULL DEFAULT now(),
    notes              text,
    created_by         uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    created_at         timestamptz NOT NULL DEFAULT now(),
    updated_at         timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    CHECK (ends_on IS NULL OR ends_on >= starts_on),
    CHECK (coalesce(price, 0) = 0 OR currency_code IS NOT NULL)
);
CREATE UNIQUE INDEX church_subscriptions_one_open
    ON church_subscriptions (church_id, service_code)
    WHERE status IN ('trial', 'active', 'past_due', 'suspended');
CREATE INDEX church_subscriptions_ends_idx ON church_subscriptions (ends_on)
    WHERE status IN ('trial', 'active', 'past_due');
CREATE TRIGGER trg_church_subscriptions_updated BEFORE UPDATE ON church_subscriptions
    FOR EACH ROW EXECUTE FUNCTION set_updated_at();

-- Does a church have a service on a date? Used by the app (for example to
-- check 'platform' at login) and by the messaging rule below.
CREATE OR REPLACE FUNCTION church_has_service(p_church_id uuid, p_service_code text,
                                              p_on date DEFAULT NULL)   -- NULL: today in the church's time zone
RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT EXISTS (
        SELECT 1 FROM church_subscriptions
        WHERE church_id = p_church_id AND service_code = p_service_code
          AND status IN ('trial', 'active', 'past_due')
          AND starts_on <= coalesce(p_on, church_today(p_church_id))
          AND (ends_on IS NULL OR ends_on >= coalesce(p_on, church_today(p_church_id))))
$$;


-- =============================================================================
-- 4. MANAGING SUBSCRIPTIONS (platform admins only)
-- =============================================================================
CREATE OR REPLACE FUNCTION require_platform_admin() RETURNS void
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF NOT is_platform_admin() THEN
        RAISE EXCEPTION 'Only a platform admin can manage services and subscriptions';
    END IF;
END $$;

-- Add or change a service in the catalogue.
CREATE OR REPLACE FUNCTION save_platform_service(p_code text, p_name text, p_description text DEFAULT NULL,
                                                 p_channel contact_channel_type DEFAULT NULL,
                                                 p_is_active boolean DEFAULT true)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    PERFORM require_platform_admin();
    INSERT INTO platform_services (code, name, description, channel, is_active)
    VALUES (p_code, p_name, p_description, p_channel, p_is_active)
    ON CONFLICT (code) DO UPDATE
       SET name = EXCLUDED.name, description = EXCLUDED.description,
           channel = EXCLUDED.channel, is_active = EXCLUDED.is_active;
END $$;

-- Add or change a plan. Existing subscriptions keep the terms they were given.
-- p_is_default = true makes this the plan every new church gets ('platform'
-- only); the previous default stops being the default.
CREATE OR REPLACE FUNCTION save_service_plan(p_service_code text, p_code text, p_name text,
                                             p_billing_period text, p_price numeric, p_currency_code char(3),
                                             p_included_units integer DEFAULT NULL,
                                             p_duration_days integer DEFAULT NULL,
                                             p_is_default boolean DEFAULT false,
                                             p_is_active boolean DEFAULT true)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE v_id uuid;
BEGIN
    PERFORM require_platform_admin();
    IF p_is_default AND p_service_code <> 'platform' THEN
        RAISE EXCEPTION 'Only a platform plan can be the default for new churches';
    END IF;
    IF p_is_default THEN
        UPDATE service_plans SET is_default = false
         WHERE service_code = p_service_code AND is_default AND code <> p_code;
    END IF;
    INSERT INTO service_plans (service_code, code, name, billing_period, price, currency_code,
                               included_units, duration_days, is_default, is_active)
    VALUES (p_service_code, p_code, p_name, p_billing_period, p_price, upper(p_currency_code),
            p_included_units, p_duration_days, p_is_default, p_is_active)
    ON CONFLICT (service_code, code) DO UPDATE
       SET name = EXCLUDED.name, billing_period = EXCLUDED.billing_period, price = EXCLUDED.price,
           currency_code = EXCLUDED.currency_code, included_units = EXCLUDED.included_units,
           duration_days = EXCLUDED.duration_days, is_default = EXCLUDED.is_default,
           is_active = EXCLUDED.is_active
    RETURNING id INTO v_id;
    RETURN v_id;
END $$;

-- Subscribe a church to a service. With a plan, its terms are copied; p_price
-- (and p_currency_code) override the plan's price for this church. With no
-- end date, the plan's duration_days sets it (30 days = starts_on + 29).
CREATE OR REPLACE FUNCTION subscribe_church(p_church_id uuid, p_service_code text,
                                            p_plan_code text DEFAULT NULL,
                                            p_starts_on date DEFAULT NULL,   -- NULL: today in the church's time zone
                                            p_ends_on date DEFAULT NULL,
                                            p_status subscription_status_type DEFAULT 'active',
                                            p_price numeric DEFAULT NULL,
                                            p_currency_code char(3) DEFAULT NULL,
                                            p_notes text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_plan  service_plans;
    v_id    uuid;
BEGIN
    PERFORM require_platform_admin();
    p_starts_on := coalesce(p_starts_on, church_today(p_church_id));
    IF p_status NOT IN ('trial', 'active') THEN
        RAISE EXCEPTION 'A new subscription starts as trial or active';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM platform_services WHERE code = p_service_code AND is_active) THEN
        RAISE EXCEPTION 'Service % does not exist or is no longer offered', p_service_code;
    END IF;
    IF p_plan_code IS NOT NULL THEN
        SELECT * INTO v_plan FROM service_plans
        WHERE service_code = p_service_code AND code = p_plan_code AND is_active;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'Plan % is not offered for service %', p_plan_code, p_service_code;
        END IF;
    END IF;
    INSERT INTO church_subscriptions (church_id, service_code, plan_id, status, starts_on, ends_on,
        billing_period, price, currency_code, included_units, status_changed_by, notes, created_by)
    VALUES (p_church_id, p_service_code, v_plan.id, p_status, p_starts_on,
        coalesce(p_ends_on, p_starts_on + v_plan.duration_days - 1),
        v_plan.billing_period, coalesce(p_price, v_plan.price),
        CASE WHEN coalesce(p_price, v_plan.price, 0) = 0 THEN upper(coalesce(p_currency_code, v_plan.currency_code))
             ELSE upper(coalesce(p_currency_code, v_plan.currency_code,
                                 (SELECT currency_code FROM churches WHERE id = p_church_id))) END,
        v_plan.included_units, current_app_user_id(), p_notes, current_app_user_id())
    RETURNING id INTO v_id;
    RETURN v_id;
EXCEPTION WHEN unique_violation THEN
    RAISE EXCEPTION 'This church already has an open % subscription; renew or change that one', p_service_code;
END $$;

-- Extend a subscription to a new end date (NULL = open-ended). A trial,
-- past_due, suspended or expired subscription becomes active again. A
-- cancelled one cannot be renewed: subscribe again.
CREATE OR REPLACE FUNCTION renew_church_subscription(p_subscription_id uuid, p_ends_on date,
                                                     p_note text DEFAULT NULL)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE s church_subscriptions;
BEGIN
    PERFORM require_platform_admin();
    SELECT * INTO s FROM church_subscriptions WHERE id = p_subscription_id FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Subscription not found'; END IF;
    IF s.status = 'cancelled' THEN
        RAISE EXCEPTION 'A cancelled subscription cannot be renewed; subscribe the church again';
    END IF;
    IF p_ends_on IS NOT NULL AND s.ends_on IS NOT NULL AND p_ends_on <= s.ends_on THEN
        RAISE EXCEPTION 'The new end date must be after the current one (%)', s.ends_on;
    END IF;
    UPDATE church_subscriptions
       SET ends_on = p_ends_on, status = 'active',
           status_reason = coalesce(p_note, 'renewed'),
           status_changed_by = current_app_user_id(), status_changed_at = now()
     WHERE id = p_subscription_id;
EXCEPTION WHEN unique_violation THEN
    RAISE EXCEPTION 'This church already has another open % subscription', s.service_code;
END $$;

-- Move a subscription to past_due, suspended, active (resume), cancelled or
-- expired, with a reason. Cancelled is final.
CREATE OR REPLACE FUNCTION set_church_subscription_status(p_subscription_id uuid,
                                                          p_status subscription_status_type,
                                                          p_reason text DEFAULT NULL)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE s church_subscriptions;
BEGIN
    PERFORM require_platform_admin();
    SELECT * INTO s FROM church_subscriptions WHERE id = p_subscription_id FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Subscription not found'; END IF;
    IF s.status = 'cancelled' THEN
        RAISE EXCEPTION 'This subscription is cancelled; subscribe the church again instead';
    END IF;
    IF p_status = 'trial' AND s.status <> 'trial' THEN
        RAISE EXCEPTION 'A subscription cannot go back to trial';
    END IF;
    IF p_status IN ('suspended', 'cancelled') AND nullif(trim(p_reason), '') IS NULL THEN
        RAISE EXCEPTION 'Give a reason when suspending or cancelling';
    END IF;
    UPDATE church_subscriptions
       SET status = p_status, status_reason = p_reason,
           status_changed_by = current_app_user_id(), status_changed_at = now()
     WHERE id = p_subscription_id;
EXCEPTION WHEN unique_violation THEN
    RAISE EXCEPTION 'This church already has another open % subscription', s.service_code;
END $$;

-- What each subscription means today. effective_status is the stored status,
-- except that an open subscription whose ends_on has passed shows as
-- 'lapsed' and one that has not started yet shows as 'scheduled'.
CREATE VIEW v_church_subscriptions WITH (security_invoker = true) AS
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
       cs.status_reason, cs.status_changed_at, cs.notes
FROM church_subscriptions cs
JOIN churches c          ON c.id = cs.church_id
JOIN platform_services ps ON ps.code = cs.service_code
LEFT JOIN service_plans sp ON sp.id = cs.plan_id;


-- =============================================================================
-- 5. MESSAGING AND SUBSCRIPTIONS (switchable rule)
-- platform_settings 'subscriptions.messaging_rule' decides what happens to an
-- SMS or WhatsApp message from a church that does not have that service on
-- the day the message is created:
--   'block' (default) : it is created as 'cancelled' with the reason
--                       'no active sms subscription', so it is never sent and
--                       the church can see why.
--   'send'            : it is sent anyway. v_messaging_usage counts these, so
--                       they can be billed or followed up.
-- Change it with set_messaging_subscription_rule('send').
-- The rule is checked when a message is created. A message created while
-- the church was subscribed is still sent if the subscription ends before the
-- teller closes the day.
-- =============================================================================
CREATE OR REPLACE FUNCTION set_messaging_subscription_rule(p_rule text) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    PERFORM require_platform_admin();
    IF p_rule NOT IN ('send', 'block') THEN
        RAISE EXCEPTION 'The messaging rule is ''send'' or ''block''';
    END IF;
    INSERT INTO platform_settings (key, value, updated_by)
    VALUES ('subscriptions.messaging_rule', to_jsonb(p_rule), current_app_user_id())
    ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now();
END $$;

-- Fires after trg_outbox_render (triggers on one event run in name order).
CREATE OR REPLACE FUNCTION outbox_subscription_check() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE v_service text;
BEGIN
    IF NEW.status NOT IN ('held', 'queued') THEN RETURN NEW; END IF;
    SELECT code INTO v_service FROM platform_services WHERE channel = NEW.channel;
    IF v_service IS NULL THEN RETURN NEW; END IF;                 -- channel needs no subscription
    IF coalesce((SELECT value #>> '{}' FROM platform_settings WHERE key = 'subscriptions.messaging_rule'),
                'block') = 'block'
       AND NOT church_has_service(NEW.church_id, v_service, church_today(NEW.church_id)) THEN
        NEW.status := 'cancelled';
        NEW.cancelled_reason := format('no active %s subscription', v_service);
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_outbox_subscription BEFORE INSERT ON notification_outbox
    FOR EACH ROW EXECUTE FUNCTION outbox_subscription_check();

INSERT INTO platform_settings (key, value) VALUES ('subscriptions.messaging_rule', '"block"');

-- Messages per church, month and channel, with what went out while the
-- church had no subscription for that channel. Groundwork for billing SMS.
CREATE VIEW v_messaging_usage WITH (security_invoker = true) AS
SELECT o.church_id, date_trunc('month', o.created_at)::date AS month, o.channel,
       ps.code AS service_code,
       count(*)                                                    AS messages,
       count(*) FILTER (WHERE o.status IN ('sent', 'delivered'))   AS sent,
       count(*) FILTER (WHERE o.status IN ('sent', 'delivered')
                          AND ps.code IS NOT NULL
                          AND NOT church_has_service(o.church_id, ps.code, o.created_at::date))
                                                                   AS sent_without_subscription,
       count(*) FILTER (WHERE o.cancelled_reason LIKE 'no active % subscription')
                                                                   AS blocked_no_subscription,
       sum(o.cost)                                                 AS provider_cost
FROM notification_outbox o
LEFT JOIN platform_services ps ON ps.channel = o.channel
GROUP BY 1, 2, 3, 4;


-- =============================================================================
-- 6. NO PLATFORM SUBSCRIPTION, NO NEW WORK (switchable)
-- platform_settings 'subscriptions.lapsed_access' says what a church without
-- a current 'platform' subscription can still do:
--   'read_only' (default) : sign in and read everything (members, receipts,
--                           reports), but nothing can be added, changed or
--                           deleted, so no receipts, payments, closures ...
--   'full'                : no lock (subscriptions are only recorded).
-- There is deliberately no full lockout: a church can always read its own
-- records.
-- Platform admins are never locked out. The platform operator (no
-- app.current_user_id, e.g. migrations and setup_church) is not either.
-- Change it with set_lapsed_access('full').
--
-- How: a RESTRICTIVE row-level policy on every church table (all tables with
-- a tenant_isolation policy), so the rule holds for every query the app
-- runs. A few 006 functions write as the table owner and so skip row-level
-- security; triggers on the tables they write (teller_day_closures,
-- church_sms_sender_ids, notification_outbox inserts) apply the same rule.
-- A table added in a later part gets the lock with enable_subscription_lock().
-- =============================================================================
-- Replaced in part 18 (018_...sql): adds 'finish_only' for the 14 days after a lapse
CREATE OR REPLACE FUNCTION church_access(p_church_id uuid DEFAULT current_church_id()) RETURNS text
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT CASE
        WHEN current_app_user_id() IS NULL OR is_platform_admin()       THEN 'full'
        WHEN church_has_service(p_church_id, 'platform')                THEN 'full'
        ELSE coalesce((SELECT value #>> '{}' FROM platform_settings
                       WHERE key = 'subscriptions.lapsed_access'), 'read_only')
    END
$$;

CREATE OR REPLACE FUNCTION set_lapsed_access(p_mode text) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    PERFORM require_platform_admin();
    IF p_mode NOT IN ('read_only', 'full') THEN
        RAISE EXCEPTION 'Lapsed access is ''read_only'' or ''full'' (there is no full lockout)';
    END IF;
    INSERT INTO platform_settings (key, value, updated_by)
    VALUES ('subscriptions.lapsed_access', to_jsonb(p_mode), current_app_user_id())
    ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now();
END $$;

INSERT INTO platform_settings (key, value) VALUES ('subscriptions.lapsed_access', '"read_only"');

-- For tables written by SECURITY DEFINER functions (they skip row-level security)
CREATE OR REPLACE FUNCTION subscription_write_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF church_access(CASE WHEN TG_OP = 'DELETE' THEN OLD.church_id ELSE NEW.church_id END) <> 'full' THEN
        RAISE EXCEPTION 'This church has no active platform subscription; it can only read its records';
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;
CREATE TRIGGER trg_subscription_guard BEFORE INSERT OR UPDATE OR DELETE ON teller_day_closures
    FOR EACH ROW EXECUTE FUNCTION subscription_write_guard();
CREATE TRIGGER trg_subscription_guard BEFORE INSERT OR UPDATE OR DELETE ON church_sms_sender_ids
    FOR EACH ROW EXECUTE FUNCTION subscription_write_guard();
CREATE TRIGGER trg_subscription_guard BEFORE INSERT ON notification_outbox
    FOR EACH ROW EXECUTE FUNCTION subscription_write_guard();

-- Attach the lock to church tables (call it for tables added in later parts)
CREATE OR REPLACE FUNCTION enable_subscription_lock(VARIADIC p_tables text[]) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY p_tables LOOP
        CONTINUE WHEN EXISTS (SELECT 1 FROM pg_policies WHERE schemaname = 'public'
                              AND tablename = t AND policyname = 'subscription_insert');
        EXECUTE format('CREATE POLICY subscription_insert ON %I AS RESTRICTIVE FOR INSERT
                        WITH CHECK ((SELECT church_access()) = ''full'')', t);
        EXECUTE format('CREATE POLICY subscription_update ON %I AS RESTRICTIVE FOR UPDATE
                        USING ((SELECT church_access()) = ''full'')', t);
        EXECUTE format('CREATE POLICY subscription_delete ON %I AS RESTRICTIVE FOR DELETE
                        USING ((SELECT church_access()) = ''full'')', t);
    END LOOP;
END $$;

SELECT enable_subscription_lock(VARIADIC array_agg(tablename::text ORDER BY tablename))
FROM pg_policies WHERE schemaname = 'public' AND policyname = 'tenant_isolation';


-- =============================================================================
-- 7. EVERY NEW CHURCH GETS THE DEFAULT PACKAGE
-- When a church row is created it is subscribed to the default platform plan
-- (30 days from that day). Change which plan that is with
-- save_service_plan(..., p_is_default => true).
-- =============================================================================
CREATE OR REPLACE FUNCTION subscribe_default_package(p_church_id uuid, p_starts_on date DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_plan service_plans;
    v_id   uuid;
BEGIN
    p_starts_on := coalesce(p_starts_on, church_today(p_church_id));   -- the church's own date
    SELECT * INTO v_plan FROM service_plans
    WHERE service_code = 'platform' AND is_default AND is_active;
    IF NOT FOUND THEN RETURN NULL; END IF;      -- no default package: a platform admin subscribes by hand
    INSERT INTO church_subscriptions (church_id, service_code, plan_id, status, starts_on, ends_on,
        billing_period, price, currency_code, included_units, status_reason, status_changed_by, created_by)
    VALUES (p_church_id, 'platform', v_plan.id, 'active', p_starts_on,
        p_starts_on + v_plan.duration_days - 1, v_plan.billing_period, v_plan.price,
        coalesce(v_plan.currency_code, CASE WHEN v_plan.price > 0 THEN
                     (SELECT currency_code FROM churches WHERE id = p_church_id) END),
        v_plan.included_units, 'default package for a new church',
        current_app_user_id(), current_app_user_id())
    ON CONFLICT DO NOTHING                       -- it already has an open platform subscription
    RETURNING id INTO v_id;
    RETURN v_id;
END $$;

CREATE OR REPLACE FUNCTION churches_default_subscription() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    PERFORM subscribe_default_package(NEW.id);
    RETURN NULL;
END $$;
CREATE TRIGGER trg_churches_default_subscription AFTER INSERT ON churches
    FOR EACH ROW EXECUTE FUNCTION churches_default_subscription();

-- churches that already exist when this part is installed get it too
SELECT subscribe_default_package(c.id) FROM churches c
WHERE NOT EXISTS (SELECT 1 FROM church_subscriptions s WHERE s.church_id = c.id AND s.service_code = 'platform');


-- =============================================================================
-- 8. SMS CREDIT (units a church has left, top-ups, low-balance alert)
-- Every SMS that goes out uses units: one per 160-character part (70 when
-- the text has characters outside the GSM alphabet; 153 / 67 per part once a
-- message needs more than one). A platform admin adds units when a church
-- buys them. The balance is the sum of the ledger, never a stored number.
--
-- The church is alerted only once its balance is at or below its threshold:
-- v_sms_credit.is_low / sms_credit_status() tell the app to show the
-- "SMS credit is low, please top up" banner. The threshold is the church
-- setting 'sms.low_credit_threshold' if set, else the platform setting of the
-- same name (100 units).
--
-- Running out does not stop messages; the balance goes below zero and the
-- banner stays until the church tops up.
-- =============================================================================
CREATE TABLE sms_credit_ledger (
    id            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id     uuid NOT NULL REFERENCES churches(id),
    entry_type    text NOT NULL CHECK (entry_type IN ('top_up', 'usage', 'refund', 'adjustment')),
    units         integer NOT NULL CHECK (units <> 0),     -- + added, - used
    outbox_id     uuid,                                     -- usage: the message that used them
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
CREATE UNIQUE INDEX sms_credit_ledger_one_usage ON sms_credit_ledger (outbox_id) WHERE entry_type = 'usage';
CREATE INDEX sms_credit_ledger_church_idx ON sms_credit_ledger (church_id, created_at);

CREATE OR REPLACE FUNCTION sms_credit_ledger_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'SMS credit entries are a permanent record; correct them with an adjustment';
END $$;
CREATE TRIGGER trg_sms_credit_ledger_guard BEFORE UPDATE OR DELETE ON sms_credit_ledger
    FOR EACH ROW EXECUTE FUNCTION sms_credit_ledger_guard();

INSERT INTO platform_settings (key, value) VALUES ('sms.low_credit_threshold', '100');

-- How many SMS parts a text needs.
CREATE OR REPLACE FUNCTION sms_parts(p_body text) RETURNS integer
LANGUAGE plpgsql IMMUTABLE AS $$
DECLARE
    v_len  int;
    v_gsm  boolean := p_body ~ ('^[A-Za-z0-9 \n\r@£$¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ!"#¤%&''()*+,./:;<=>?¡ÄÖÑÜ§¿äöñüà'
                                || '\-\^{}\\\[\]~|€]*$');
BEGIN
    IF p_body IS NULL OR p_body = '' THEN RETURN 0; END IF;
    IF v_gsm THEN
        -- ^ { } \ [ ] ~ | € take two places in the GSM alphabet
        v_len := char_length(p_body) + char_length(regexp_replace(p_body, '[^\^{}\\\[\]~|€]', '', 'g'));
        RETURN CASE WHEN v_len <= 160 THEN 1 ELSE ceil(v_len / 153.0)::int END;
    END IF;
    v_len := char_length(p_body);
    RETURN CASE WHEN v_len <= 70 THEN 1 ELSE ceil(v_len / 67.0)::int END;
END $$;

-- Charge a message when the sender reports it sent.
CREATE OR REPLACE FUNCTION outbox_charge_sms_credit() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NEW.channel = 'sms' AND NEW.status IN ('sent', 'delivered')
       AND OLD.status NOT IN ('sent', 'delivered') THEN
        INSERT INTO sms_credit_ledger (church_id, entry_type, units, outbox_id, created_by)
        VALUES (NEW.church_id, 'usage', -greatest(sms_parts(NEW.rendered_body), 1), NEW.id, NULL)
        ON CONFLICT DO NOTHING;
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER trg_outbox_charge_sms_credit AFTER UPDATE OF status ON notification_outbox
    FOR EACH ROW EXECUTE FUNCTION outbox_charge_sms_credit();

-- Platform admin adds units (top_up, refund) or corrects the balance
-- (adjustment, + or -, with a note). Returns the new balance.
CREATE OR REPLACE FUNCTION add_sms_credit(p_church_id uuid, p_units integer,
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
    INSERT INTO sms_credit_ledger (church_id, entry_type, units, reference, note)
    VALUES (p_church_id, p_entry_type, p_units, p_reference, p_note);
    SELECT coalesce(sum(units), 0) INTO v_balance FROM sms_credit_ledger WHERE church_id = p_church_id;
    RETURN v_balance;
END $$;

-- Balance, threshold and the alert flag per church. is_low is only true for a
-- church that has the SMS service today, so a church without SMS sees no banner.
CREATE VIEW v_sms_credit WITH (security_invoker = true) AS
SELECT c.id AS church_id, c.name AS church_name,
       coalesce(l.balance, 0)                  AS balance,
       t.threshold,
       church_has_service(c.id, 'sms')         AS has_sms_service,
       (church_has_service(c.id, 'sms') AND coalesce(l.balance, 0) <= t.threshold) AS is_low,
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

-- For the app's banner: one row for the current church.
CREATE OR REPLACE FUNCTION sms_credit_status(p_church_id uuid DEFAULT current_church_id())
RETURNS TABLE (balance integer, threshold integer, is_low boolean, used_this_month integer)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT v.balance, v.threshold, v.is_low, v.used_this_month
    FROM v_sms_credit v
    WHERE v.church_id = p_church_id
      AND (p_church_id = current_church_id() OR is_platform_admin())
$$;


-- =============================================================================
-- 9. RLS, audit, grants
-- These grants are explicit on purpose: a blanket GRANT ... ON ALL TABLES
-- here would undo the read-only rules set in 006.
-- =============================================================================
ALTER TABLE church_subscriptions ENABLE ROW LEVEL SECURITY;
ALTER TABLE sms_credit_ledger ENABLE ROW LEVEL SECURITY;
CREATE POLICY sms_credit_read ON sms_credit_ledger FOR SELECT
    USING (church_id = current_church_id() OR is_platform_admin());
-- a church reads its own; platform admins read every church's (for the admin console)
CREATE POLICY subscriptions_read ON church_subscriptions FOR SELECT
    USING (church_id = current_church_id() OR is_platform_admin());

-- platform admins can list every church (name, code ...) in the admin console;
-- read only, and it does not open any other church table to them
CREATE POLICY platform_admin_read ON churches FOR SELECT USING (is_platform_admin());

SELECT enable_audit('platform_services', 'service_plans', 'church_subscriptions', 'sms_credit_ledger');

-- catalogue, plans and subscriptions are read-only to the app;
-- every change goes through the platform-admin functions above
GRANT SELECT ON platform_services, service_plans, church_subscriptions,
                v_church_subscriptions, v_messaging_usage, sms_credit_ledger, v_sms_credit TO app_user;
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON platform_services, service_plans, church_subscriptions,
                                          sms_credit_ledger FROM app_user;
REVOKE EXECUTE ON FUNCTION outbox_subscription_check(), outbox_charge_sms_credit(),
    sms_credit_ledger_guard() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION is_platform_admin(), church_has_service(uuid, text, date),
    require_platform_admin(), save_platform_service(text, text, text, contact_channel_type, boolean),
    save_service_plan(text, text, text, text, numeric, char, integer, integer, boolean, boolean),
    subscribe_church(uuid, text, text, date, date, subscription_status_type, numeric, char, text),
    renew_church_subscription(uuid, date, text),
    set_church_subscription_status(uuid, subscription_status_type, text),
    set_messaging_subscription_rule(text), church_access(uuid), set_lapsed_access(text),
    sms_parts(text), add_sms_credit(uuid, integer, text, text, text), sms_credit_status(uuid) TO app_user;
REVOKE EXECUTE ON FUNCTION subscribe_default_package(uuid, date), churches_default_subscription(),
    subscription_write_guard(), enable_subscription_lock(text[]) FROM PUBLIC;
