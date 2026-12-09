-- =============================================================================
-- SDA Church Treasury App — Part 18: what a church may still finish after its
-- platform subscription lapses.
-- Target: PostgreSQL 14+ (tested on 16). Run after 017.
--
-- Decision 7 of the process flow review, answered 9 December 2026.
-- Until now a lapse made the whole church read-only at once, which left work
-- half done: held messages never went out, open voids stayed undecided and
-- the Sabbath could not be closed. Now, for 14 days after the end date, a
-- lapsed church can read everything and also FINISH what is already open:
--   * count an open collection batch          close_collection_batch
--   * close a teller's day, with its cash count, which sends the held messages
--                                              close_teller_day
--   * send or resend a receipt's messages     release_held_notifications, resend_notification
--   * decide open voids and reversals         approve_receipt_void, reject_receipt_void,
--                                              approve_void_request, reject_void_request,
--                                              cancel_void_request
--   * close a Sabbath's report                close_sabbath
-- Nothing new can be started: no receipts, payments, transfers, void
-- requests, member changes, Sabbath reopening or month close.
--
-- church_access() now answers 'full', 'finish_only' or 'read_only'.
--   finish_only: no platform service today, and the church's platform
--                subscription ran out (its end date passed; it was not
--                suspended or cancelled) no more than
--                'subscriptions.lapse_grace_days' ago. 14 by default; a
--                platform admin changes it with set_lapse_grace_days(n), and
--                0 switches the grace off.
-- After the grace the church is read-only as before ('subscriptions.lapsed_access').
-- =============================================================================

INSERT INTO platform_settings (key, value) VALUES ('subscriptions.lapse_grace_days', '14')
ON CONFLICT (key) DO NOTHING;

CREATE OR REPLACE FUNCTION set_lapse_grace_days(p_days int) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    PERFORM require_platform_admin();
    IF p_days IS NULL OR p_days < 0 OR p_days > 90 THEN
        RAISE EXCEPTION 'The grace after a lapse is between 0 and 90 days';
    END IF;
    INSERT INTO platform_settings (key, value, updated_by)
    VALUES ('subscriptions.lapse_grace_days', to_jsonb(p_days), current_app_user_id())
    ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now();
END $$;

-- Replaces part 7's function
CREATE OR REPLACE FUNCTION church_access(p_church_id uuid DEFAULT current_church_id()) RETURNS text
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT CASE
        WHEN current_app_user_id() IS NULL OR is_platform_admin()       THEN 'full'
        WHEN church_has_service(p_church_id, 'platform')                THEN 'full'
        WHEN coalesce((SELECT value #>> '{}' FROM platform_settings
                       WHERE key = 'subscriptions.lapsed_access'), 'read_only') = 'full' THEN 'full'
        WHEN EXISTS (SELECT 1 FROM church_subscriptions cs
                     WHERE cs.church_id = p_church_id AND cs.service_code = 'platform'
                       AND cs.status IN ('trial', 'active', 'past_due', 'expired')
                       AND cs.ends_on < church_today(p_church_id)
                       AND cs.ends_on >= church_today(p_church_id)
                           - coalesce((SELECT (value #>> '{}')::int FROM platform_settings
                                       WHERE key = 'subscriptions.lapse_grace_days'), 14))
                                                                         THEN 'finish_only'
        ELSE 'read_only'
    END
$$;

-- Replaces part 15's function: a finishing step also runs during the grace
CREATE OR REPLACE FUNCTION require_church_access(p_finishing boolean DEFAULT false) RETURNS void
LANGUAGE plpgsql STABLE AS $$
DECLARE v_access text := church_access();
BEGIN
    IF v_access = 'full' OR (p_finishing AND v_access = 'finish_only') THEN RETURN; END IF;
    IF v_access = 'finish_only' THEN
        RAISE EXCEPTION 'This church''s platform subscription has ended; it can read its records and finish what is already open, but not start anything new';
    END IF;
    RAISE EXCEPTION 'This church has no active platform subscription; it can only read its records';
END $$;

-- For tables the finishing steps write as the table owner (they skip
-- row-level security): the day closure, the outbox, voided payment lines.
CREATE OR REPLACE FUNCTION subscription_finish_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF church_access(CASE WHEN TG_OP = 'DELETE' THEN OLD.church_id ELSE NEW.church_id END)
       NOT IN ('full', 'finish_only') THEN
        RAISE EXCEPTION 'This church has no active platform subscription; it can only read its records';
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;
DROP TRIGGER trg_subscription_guard ON teller_day_closures;
CREATE TRIGGER trg_subscription_guard BEFORE INSERT OR UPDATE OR DELETE ON teller_day_closures
    FOR EACH ROW EXECUTE FUNCTION subscription_finish_guard();
DROP TRIGGER trg_subscription_guard ON notification_outbox;
CREATE TRIGGER trg_subscription_guard BEFORE INSERT ON notification_outbox
    FOR EACH ROW EXECUTE FUNCTION subscription_finish_guard();
DROP TRIGGER trg_subscription_guard ON payment_line_voids;
CREATE TRIGGER trg_subscription_guard BEFORE INSERT ON payment_line_voids
    FOR EACH ROW EXECUTE FUNCTION subscription_finish_guard();

-- Tables the finishing steps write as the app user: the Sabbath closure, the
-- batch count and the document numbers they draw. Their lock policies let the
-- grace through, and a trigger keeps it to the finishing step itself.
DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY['sabbath_closures', 'collection_batches', 'document_sequences'] LOOP
        EXECUTE format('DROP POLICY subscription_insert ON %I', t);
        EXECUTE format('DROP POLICY subscription_update ON %I', t);
        EXECUTE format('CREATE POLICY subscription_insert ON %I AS RESTRICTIVE FOR INSERT
                        WITH CHECK ((SELECT church_access()) IN (''full'', ''finish_only''))', t);
        EXECUTE format('CREATE POLICY subscription_update ON %I AS RESTRICTIVE FOR UPDATE
                        USING ((SELECT church_access()) IN (''full'', ''finish_only''))', t);
    END LOOP;
END $$;

CREATE OR REPLACE FUNCTION finish_only_steps_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_old text; v_new text;
BEGIN
    IF church_access(NEW.church_id) <> 'finish_only' THEN RETURN NEW; END IF;
    v_new := to_jsonb(NEW) ->> 'status';              -- the two tables have different status types
    IF TG_OP = 'UPDATE' THEN v_old := to_jsonb(OLD) ->> 'status'; END IF;
    IF TG_TABLE_NAME = 'sabbath_closures' AND v_new = 'closed'
       AND (TG_OP = 'INSERT' OR v_old = 'reopened') THEN
        RETURN NEW;                                   -- closing a Sabbath
    ELSIF TG_TABLE_NAME = 'collection_batches' AND v_old = 'open' AND v_new = 'counted' THEN
        RETURN NEW;                                   -- counting an open batch
    END IF;
    RAISE EXCEPTION 'This church''s platform subscription has ended; it can read its records and finish what is already open, but not start anything new';
END $$;
CREATE TRIGGER trg_finish_only_steps BEFORE INSERT OR UPDATE ON sabbath_closures
    FOR EACH ROW EXECUTE FUNCTION finish_only_steps_guard();
CREATE TRIGGER trg_finish_only_steps BEFORE INSERT OR UPDATE ON collection_batches
    FOR EACH ROW EXECUTE FUNCTION finish_only_steps_guard();

REVOKE EXECUTE ON FUNCTION set_lapse_grace_days(int) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION set_lapse_grace_days(int) TO app_user;
