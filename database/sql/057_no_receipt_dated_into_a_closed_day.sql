-- =============================================================================
-- SDA Church Treasury App — Part 57: no receipt dated into a closed day or a
-- closed Sabbath.
-- Target: PostgreSQL 14+ (tested on 16). Run after 056.
--
-- The receipt screens let the teller change "Date received". Until now a
-- receipt could be dated on any earlier day:
--   * on a day the teller had already closed. The cash was counted and handed
--     over for that day, and the day's figures then changed behind the close;
--   * on or before a Sabbath whose report is closed. The receipt was reported
--     on the next open Sabbath (part 3), so the closed report itself did not
--     change, but every report by the day received (the daily collection, a
--     member's statement) showed new money in a week already closed.
--
-- From this part a receipt is refused when its date received is
--   * on or before the last closed Sabbath, or
--   * an earlier day that the person recording it has already closed.
-- Today stays open after a close: the teller receives again and closes again
-- (part 6). A late gift is dated the day it is recorded; for a payment that is
-- not cash the day it was paid stays on the receipt as the date of its
-- reference. The Treasurer can still reopen the latest Sabbath (part 4), which
-- lets its week be dated again.
--
-- The check is in the receipts guard, so it holds on the Issue a receipt and
-- Quick receipt screens, for a member's gift checked by the office, and for
-- anything that goes around the screens. Receipts already issued are not
-- touched, and a void is dated the day it is approved, as before.
-- =============================================================================

-- Why a receipt may not be dated p_date by p_user_id, or NULL when it may.
-- Reads the closes whatever the caller may see, so it runs as its owner.
CREATE OR REPLACE FUNCTION receipt_date_refusal(p_date date, p_user_id uuid DEFAULT current_app_user_id())
RETURNS text LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_church uuid := current_church_id();
    v_closed date := last_closed_sabbath(v_church);
BEGIN
    IF p_date IS NULL THEN
        RETURN NULL;
    END IF;
    IF v_closed IS NOT NULL AND p_date <= v_closed THEN
        RETURN format('A receipt cannot be dated %s: the report for Sabbath %s is closed. Date it after that Sabbath',
                      p_date, v_closed);
    END IF;
    IF p_date < church_today(v_church)
       AND EXISTS (SELECT 1 FROM teller_day_closures c
                   WHERE c.church_id = v_church AND c.teller_user_id = p_user_id AND c.business_date = p_date) THEN
        RETURN format('A receipt cannot be dated %s: you have already closed that day. Date it today', p_date);
    END IF;
    RETURN NULL;
END $$;

-- The first day a receipt may be dated: the day after the last closed Sabbath
-- (NULL when no Sabbath is closed). The screens use it as the earliest date.
CREATE OR REPLACE FUNCTION earliest_receipt_date() RETURNS date
LANGUAGE sql STABLE AS $$
    SELECT last_closed_sabbath(current_church_id()) + 1
$$;

REVOKE EXECUTE ON FUNCTION receipt_date_refusal(date, uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION receipt_date_refusal(date, uuid), earliest_receipt_date() TO app_user;


-- Replaces part 27's function: the same checks, and the date received. The
-- date is checked when the draft is entered, when its date is changed, and
-- again when it is issued, because a close can come in between.
CREATE OR REPLACE FUNCTION receipts_entry_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE b collection_batches; v_why text;
BEGIN
    IF TG_OP = 'INSERT' THEN
        PERFORM require_permission('receipts.create', 'record a receipt');
        IF NEW.status <> 'draft' THEN
            RAISE EXCEPTION 'A receipt is entered as a draft and issued with post_receipt';
        END IF;
    END IF;
    IF NEW.status IN ('draft', 'issued') AND (TG_OP = 'INSERT' OR OLD.status = 'draft') THEN
        IF NEW.batch_id IS NOT NULL THEN
            SELECT * INTO b FROM collection_batches WHERE id = NEW.batch_id;
            IF b.status <> 'open' THEN
                RAISE EXCEPTION 'The collection batch is already closed';
            END IF;
            IF NEW.payment_method = 'cash' AND NEW.money_account_id <> b.money_account_id THEN
                RAISE EXCEPTION 'A cash receipt in batch % must go into the batch''s own drawer (%)',
                    coalesce(b.batch_number, b.label, b.id::text),
                    (SELECT name FROM money_accounts WHERE id = b.money_account_id);
            END IF;
        END IF;
        IF app_is_acting() THEN
            v_why := may_receive_into(NEW.money_account_id, NEW.payment_method);
            IF v_why IS NOT NULL THEN
                RAISE EXCEPTION '%', v_why USING ERRCODE = 'insufficient_privilege';
            END IF;
        END IF;
        IF TG_OP = 'INSERT' OR NEW.status = 'issued' OR NEW.receipt_date IS DISTINCT FROM OLD.receipt_date THEN
            v_why := receipt_date_refusal(NEW.receipt_date);
            IF v_why IS NOT NULL THEN
                RAISE EXCEPTION '%', v_why;
            END IF;
        END IF;
    END IF;
    RETURN NEW;
END $$;
