-- =============================================================================
-- SDA Church Treasury App — Part 9: Member access (member app / PWA) and
-- collections that members start themselves.
-- Target: PostgreSQL 14+ (tested on 16). Run after 008.
--
-- Today only staff users (tellers, treasurers, admins) use the platform,
-- through the web screens. This part gets the database ready for ordinary
-- church members ("people") to use a PWA or mobile app later, without a
-- redesign then:
--
-- 1. Member logins
--    A member signs in with the same kind of login as staff (users, part 2),
--    so one login can be a member in one church and staff in another, and
--    password rules, lockout and reset tokens are shared. member_logins ties
--    a login to that person's own record in one church. It is not a staff
--    grant: it gives no role and no permission.
--    Only staff with 'members.portal' (Clerk, Treasurer, Administrator) give,
--    suspend or revoke one, through grant_member_login / set_member_login_status.
--
-- 2. A separate database role for the member app: member_app
--    The member app connects as a role in member_app, never as app_user.
--    member_app has no table privileges at all. It can read only the v_my_*
--    views, which show the signed-in member's own records in the current
--    church, and call only the member functions below. Every other
--    SECURITY DEFINER function is closed to it (section 6), so a member who
--    is also a treasurer cannot use treasurer powers from the member app.
--
-- 3. What a member sees ("own data")
--    Their profile, their groups, their receipts and receipt lines, their
--    yearly giving statement, their pledges and their own collections.
--    Never another person's records: not a spouse's, not household or group
--    giving, and not a child's. A child gives through their own member login,
--    so the habit is theirs (parents are still told of a child's giving by
--    the notifications in part 6).
--
-- 4. Collections a member starts (member_collections)
--    The member says what they are giving: amounts per giving category, the
--    payment mode, and for anything but cash the bank slip / mobile money
--    reference that receipts require (part 4). It stays 'pending' and touches
--    nothing else: no receipt, no ledger, no notification.
--    A teller then either
--      verify_member_collection(id, money_account) : creates and posts the
--          real receipt through post_receipt as that teller, so the ledger,
--          fund splits, notifications, teller day close, printing and
--          reconciliation by reference all work as for any receipt. If the
--          money received differs, the teller passes the corrected lines and
--          a reason: the receipt is for what was received, the member's own
--          entry is kept unchanged beside it, and the member sees both; or
--      reject_member_collection(id, reason)        : with a reason the
--          member sees.
--    The member can cancel it while it is pending.
-- =============================================================================


-- =============================================================================
-- 1. MEMBER LOGINS
-- =============================================================================
CREATE TYPE member_login_status_type AS ENUM ('active', 'suspended', 'revoked');

CREATE TABLE member_logins (
    id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id          uuid NOT NULL REFERENCES churches(id),
    user_id            uuid NOT NULL REFERENCES users(id),
    person_id          uuid NOT NULL,
    status             member_login_status_type NOT NULL DEFAULT 'active',
    granted_by         uuid REFERENCES users(id),
    granted_at         timestamptz NOT NULL DEFAULT now(),
    status_reason      text,                 -- why it was suspended or revoked
    status_changed_by  uuid REFERENCES users(id),
    status_changed_at  timestamptz,
    UNIQUE (church_id, id),
    CHECK (status = 'active' OR nullif(btrim(status_reason), '') IS NOT NULL),
    FOREIGN KEY (church_id, person_id) REFERENCES people (church_id, id)
);
-- one login per person per church, and one person per login per church
-- (a revoked row is history and does not count)
CREATE UNIQUE INDEX member_logins_person_uq ON member_logins (church_id, person_id) WHERE status <> 'revoked';
CREATE UNIQUE INDEX member_logins_user_uq   ON member_logins (church_id, user_id)   WHERE status <> 'revoked';
CREATE INDEX member_logins_user_idx ON member_logins (user_id);

-- A revoked login stays revoked; who and what it points at never change.
CREATE OR REPLACE FUNCTION member_logins_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'A member login cannot be deleted; revoke it instead';
    END IF;
    IF (NEW.church_id, NEW.user_id, NEW.person_id, NEW.granted_by, NEW.granted_at)
       IS DISTINCT FROM (OLD.church_id, OLD.user_id, OLD.person_id, OLD.granted_by, OLD.granted_at) THEN
        RAISE EXCEPTION 'A member login cannot be moved to another person or user; revoke it and grant a new one';
    END IF;
    IF OLD.status = 'revoked' AND NEW.status <> 'revoked' THEN
        RAISE EXCEPTION 'A revoked member login cannot be reinstated; grant a new one';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_member_logins_guard BEFORE UPDATE OR DELETE ON member_logins
    FOR EACH ROW EXECUTE FUNCTION member_logins_guard();

-- Staff: give a login access to a person's own records in the current church.
-- The users row (username, phone or email, password hash) is created by the
-- staff app or the sign-in service as for any login.
-- Replaced in part 20 (020_...sql): reads people.is_active
CREATE OR REPLACE FUNCTION grant_member_login(p_person_id uuid, p_user_id uuid) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE v_id uuid; p people;
BEGIN
    IF NOT has_permission('members.portal') THEN
        RAISE EXCEPTION 'You do not have permission to give members a login';
    END IF;
    SELECT * INTO p FROM people WHERE id = p_person_id AND church_id = current_church_id();
    IF p.id IS NULL THEN RAISE EXCEPTION 'Person % is not in this church', p_person_id; END IF;
    IF p.is_archived OR p.date_of_death IS NOT NULL
       OR p.membership_status NOT IN ('member', 'non_member') THEN
        RAISE EXCEPTION 'This person is archived, deceased, transferred out or removed';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM users WHERE id = p_user_id AND is_active) THEN
        RAISE EXCEPTION 'Login % does not exist or is not active', p_user_id;
    END IF;
    IF EXISTS (SELECT 1 FROM member_logins WHERE church_id = current_church_id()
               AND person_id = p_person_id AND status <> 'revoked') THEN
        RAISE EXCEPTION 'This person already has a member login; revoke it first';
    END IF;
    IF EXISTS (SELECT 1 FROM member_logins WHERE church_id = current_church_id()
               AND user_id = p_user_id AND status <> 'revoked') THEN
        RAISE EXCEPTION 'This login is already linked to another person in this church';
    END IF;
    INSERT INTO member_logins (church_id, user_id, person_id, granted_by)
    VALUES (current_church_id(), p_user_id, p_person_id, current_app_user_id())
    RETURNING id INTO v_id;
    RETURN v_id;
END $$;

-- Staff: suspend (with a reason), reactivate, or revoke for good (with a reason).
CREATE OR REPLACE FUNCTION set_member_login_status(p_member_login_id uuid,
                                                   p_status member_login_status_type,
                                                   p_reason text DEFAULT NULL) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NOT has_permission('members.portal') THEN
        RAISE EXCEPTION 'You do not have permission to change member logins';
    END IF;
    IF p_status <> 'active' AND nullif(btrim(p_reason), '') IS NULL THEN
        RAISE EXCEPTION 'Give a reason to suspend or revoke a member login';
    END IF;
    UPDATE member_logins
       SET status = p_status, status_reason = p_reason,
           status_changed_by = current_app_user_id(), status_changed_at = now()
     WHERE id = p_member_login_id AND church_id = current_church_id();
    IF NOT FOUND THEN RAISE EXCEPTION 'Member login % not found in this church', p_member_login_id; END IF;
END $$;


-- =============================================================================
-- 2. WHO THE SIGNED-IN MEMBER IS
-- The member app sets app.current_church_id and app.current_user_id, as the
-- staff app does. A member sees only the person their login is tied to
-- (active login, active user, active church, person not archived or deceased).
-- =============================================================================
-- Replaced in part 15 (015_...sql): only for a person who is still a member or attender
CREATE OR REPLACE FUNCTION my_person_id() RETURNS uuid
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT ml.person_id
    FROM member_logins ml
    JOIN users    u ON u.id = ml.user_id
    JOIN churches c ON c.id = ml.church_id
    JOIN people   p ON p.id = ml.person_id
    WHERE ml.church_id = current_church_id()
      AND ml.user_id   = current_app_user_id()
      AND ml.status = 'active' AND u.is_active AND c.is_active
      AND NOT p.is_archived AND p.date_of_death IS NULL
$$;

-- Churches where the signed-in login is a member (for the app's church
-- picker, before app.current_church_id is set; like user_churches in part 2)
-- Replaced in part 15 (015_...sql): only for a person who is still a member or attender
CREATE OR REPLACE FUNCTION member_churches()
RETURNS TABLE (church_id uuid, church_name text, person_id uuid, person_name text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT c.id, c.name, p.id, trim(coalesce(p.preferred_name, p.first_name) || ' ' || p.last_name)
    FROM member_logins ml
    JOIN users    u ON u.id = ml.user_id
    JOIN churches c ON c.id = ml.church_id
    JOIN people   p ON p.id = ml.person_id
    WHERE ml.user_id = current_app_user_id() AND ml.status = 'active'
      AND u.is_active AND c.is_active AND NOT p.is_archived AND p.date_of_death IS NULL
    ORDER BY c.name
$$;


-- =============================================================================
-- 3. COLLECTIONS A MEMBER STARTS (pending until a teller verifies them)
-- =============================================================================
CREATE TYPE member_collection_status_type AS ENUM ('pending', 'verified', 'rejected', 'cancelled');

-- A church may keep some categories for the teller's desk only
ALTER TABLE giving_categories
    ADD COLUMN member_can_select boolean NOT NULL DEFAULT true;

CREATE TABLE member_collections (
    id                      uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id               uuid NOT NULL REFERENCES churches(id),
    person_id               uuid NOT NULL,                 -- the member giving (always their own collection)
    submitted_by            uuid NOT NULL REFERENCES users(id),   -- the member's login
    payment_method          payment_method_type NOT NULL,
    payment_reference       text,                          -- required for anything but cash
    payment_reference_date  date,
    payment_reference_key   text GENERATED ALWAYS AS
                            (nullif(upper(regexp_replace(payment_reference, '[^A-Za-z0-9]', '', 'g')), '')) STORED,
    total_amount            numeric(14,2) NOT NULL CHECK (total_amount > 0),
    member_note             text,
    status                  member_collection_status_type NOT NULL DEFAULT 'pending',
    submitted_at            timestamptz NOT NULL DEFAULT now(),
    reviewed_by             uuid REFERENCES users(id),     -- the teller (or the member, for a cancel)
    reviewed_at             timestamptz,
    rejection_reason        text,
    -- set when the teller verified it for a different amount or split than
    -- the member entered; the member's own lines stay as they were, the
    -- receipt holds what was received
    correction_reason       text,
    receipt_id              uuid UNIQUE,                   -- the real receipt, once verified
    UNIQUE (church_id, id),
    CONSTRAINT member_collections_reference_required
        CHECK (payment_method = 'cash' OR payment_reference_key IS NOT NULL),
    CHECK (status <> 'rejected' OR nullif(btrim(rejection_reason), '') IS NOT NULL),
    CHECK ((status = 'verified') = (receipt_id IS NOT NULL)),
    CHECK (correction_reason IS NULL OR (status = 'verified' AND btrim(correction_reason) <> '')),
    FOREIGN KEY (church_id, person_id)              REFERENCES people (church_id, id),
    FOREIGN KEY (church_id, receipt_id)             REFERENCES receipts (church_id, id)
);
CREATE INDEX member_collections_status_idx ON member_collections (church_id, status, submitted_at);
CREATE INDEX member_collections_person_idx ON member_collections (church_id, person_id, submitted_at);
-- the same reference cannot be waiting twice (compared like receipts: no spaces, dashes or case)
CREATE UNIQUE INDEX member_collections_reference_uq
    ON member_collections (church_id, payment_method, payment_reference_key)
    WHERE payment_reference_key IS NOT NULL AND status = 'pending';

CREATE TABLE member_collection_lines (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id       uuid NOT NULL,
    collection_id   uuid NOT NULL,
    line_no         smallint NOT NULL,
    category_id     uuid NOT NULL,
    amount          numeric(14,2) NOT NULL CHECK (amount > 0),
    pledge_id       uuid,
    memo            text,
    UNIQUE (church_id, id),
    UNIQUE (collection_id, line_no),
    FOREIGN KEY (church_id, collection_id) REFERENCES member_collections (church_id, id),
    FOREIGN KEY (church_id, category_id)   REFERENCES giving_categories (church_id, id),
    FOREIGN KEY (church_id, pledge_id)     REFERENCES pledges (church_id, id)
);

-- What the member stated never changes. The only change is the decision,
-- once: pending -> verified (by a teller, with the matching issued receipt),
-- rejected (by a teller, with a reason) or cancelled (by the member who
-- submitted it). The reviewer and time are filled in here.
CREATE OR REPLACE FUNCTION member_collections_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    v_decision text[] := ARRAY['status', 'reviewed_by', 'reviewed_at', 'rejection_reason', 'receipt_id',
                               'correction_reason', 'payment_reference_key'];   -- generated; NULL in NEW here
    r receipts;
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'A member collection cannot be deleted; cancel or reject it';
    END IF;
    IF (to_jsonb(NEW) - v_decision) <> (to_jsonb(OLD) - v_decision) THEN
        RAISE EXCEPTION 'What the member submitted cannot be changed';
    END IF;
    IF NEW.status = OLD.status THEN
        IF (NEW.reviewed_by, NEW.reviewed_at, NEW.rejection_reason, NEW.receipt_id, NEW.correction_reason)
           IS DISTINCT FROM (OLD.reviewed_by, OLD.reviewed_at, OLD.rejection_reason, OLD.receipt_id, OLD.correction_reason) THEN
            RAISE EXCEPTION 'This collection is already %', OLD.status;
        END IF;
        RETURN NEW;
    END IF;
    IF OLD.status <> 'pending' THEN
        RAISE EXCEPTION 'This collection is already %', OLD.status;
    END IF;

    NEW.reviewed_by := current_app_user_id();
    NEW.reviewed_at := now();

    IF NEW.status = 'cancelled' THEN
        IF NEW.reviewed_by IS DISTINCT FROM OLD.submitted_by THEN
            RAISE EXCEPTION 'Only the member who submitted it can cancel it; a teller rejects it instead';
        END IF;
        NEW.receipt_id := NULL; NEW.rejection_reason := NULL; NEW.correction_reason := NULL;
        RETURN NEW;
    END IF;

    -- verified or rejected: a teller's decision, never the submitter's own
    IF NOT has_permission('receipts.create') THEN
        RAISE EXCEPTION 'You do not have permission to verify or reject member collections';
    END IF;
    IF NEW.reviewed_by IS NOT DISTINCT FROM OLD.submitted_by THEN
        RAISE EXCEPTION 'Someone other than the member who submitted it must verify or reject it';
    END IF;

    IF NEW.status = 'rejected' THEN
        NEW.receipt_id := NULL; NEW.correction_reason := NULL;
        RETURN NEW;
    END IF;

    -- verified: the receipt must be issued, for the same giver, payment mode
    -- and reference, and say exactly what the member stated unless the
    -- teller gave a reason for correcting the amounts
    NEW.rejection_reason := NULL;
    SELECT * INTO r FROM receipts WHERE id = NEW.receipt_id AND church_id = NEW.church_id;
    IF r.id IS NULL OR r.status <> 'issued' THEN
        RAISE EXCEPTION 'A verified collection needs an issued receipt';
    END IF;
    IF r.payer_type <> 'person' OR r.person_id IS DISTINCT FROM OLD.person_id
       OR r.payment_method <> OLD.payment_method
       OR r.payment_reference_key IS DISTINCT FROM OLD.payment_reference_key THEN
        RAISE EXCEPTION 'Receipt % is not for this member, payment mode and reference', r.receipt_number;
    END IF;
    IF r.created_at < OLD.submitted_at THEN
        RAISE EXCEPTION 'Receipt % was recorded before the member submitted this; it cannot be used for it', r.receipt_number;
    END IF;
    IF NEW.correction_reason IS NULL AND (r.total_amount <> OLD.total_amount OR EXISTS (
            (SELECT category_id, pledge_id, sum(amount) FROM receipt_lines
              WHERE receipt_id = r.id GROUP BY 1, 2
             EXCEPT
             SELECT category_id, pledge_id, sum(amount) FROM member_collection_lines
              WHERE collection_id = OLD.id GROUP BY 1, 2)
            UNION ALL
            (SELECT category_id, pledge_id, sum(amount) FROM member_collection_lines
              WHERE collection_id = OLD.id GROUP BY 1, 2
             EXCEPT
             SELECT category_id, pledge_id, sum(amount) FROM receipt_lines
              WHERE receipt_id = r.id GROUP BY 1, 2)))
    THEN
        RAISE EXCEPTION 'Receipt % does not match what the member submitted; give a reason to correct it', r.receipt_number;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_member_collections_guard BEFORE UPDATE OR DELETE ON member_collections
    FOR EACH ROW EXECUTE FUNCTION member_collections_guard();

CREATE OR REPLACE FUNCTION member_collection_lines_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Lines of a member collection cannot be changed or deleted';
END $$;
CREATE TRIGGER trg_member_collection_lines_guard BEFORE UPDATE OR DELETE ON member_collection_lines
    FOR EACH ROW EXECUTE FUNCTION member_collection_lines_guard();


-- -----------------------------------------------------------------------------
-- Member: submit a collection. p_lines is a JSON array such as
--   [{"category_id": "...", "amount": 5000},
--    {"category_id": "...", "amount": 2000, "pledge_id": "...", "memo": "..."}]
-- Returns the new collection's id. Nothing reaches the ledger.
-- -----------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION submit_my_collection(p_lines                  jsonb,
                                                p_payment_method         payment_method_type,
                                                p_payment_reference      text DEFAULT NULL,
                                                p_payment_reference_date date DEFAULT NULL,
                                                p_note                   text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_me     uuid := my_person_id();
    v_id     uuid;
    v_key    text := nullif(upper(regexp_replace(p_payment_reference, '[^A-Za-z0-9]', '', 'g')), '');
    v_total  numeric(14,2) := 0;
    v_n      int := 0;
    l        jsonb;
    v_cat    uuid;
    v_amt    numeric(14,2);
    v_pledge uuid;
BEGIN
    IF v_me IS NULL THEN
        RAISE EXCEPTION 'You do not have member access in this church';
    END IF;
    IF p_payment_method <> 'cash' AND v_key IS NULL THEN
        RAISE EXCEPTION 'Enter the bank or mobile money reference for a % payment', p_payment_method;
    END IF;
    IF v_key IS NOT NULL AND EXISTS (
        SELECT 1 FROM receipts WHERE church_id = current_church_id() AND payment_method = p_payment_method
           AND payment_reference_key = v_key AND status <> 'voided') THEN
        RAISE EXCEPTION 'Reference % has already been receipted', p_payment_reference;
    END IF;
    IF v_key IS NOT NULL AND EXISTS (
        SELECT 1 FROM member_collections WHERE church_id = current_church_id() AND payment_method = p_payment_method
           AND payment_reference_key = v_key AND status = 'pending') THEN
        RAISE EXCEPTION 'Reference % is already waiting to be verified', p_payment_reference;
    END IF;
    IF jsonb_typeof(p_lines) IS DISTINCT FROM 'array' OR jsonb_array_length(p_lines) = 0 THEN
        RAISE EXCEPTION 'Give at least one category and amount';
    END IF;

    FOR l IN SELECT * FROM jsonb_array_elements(p_lines) LOOP
        v_cat := (l ->> 'category_id')::uuid;
        v_amt := (l ->> 'amount')::numeric;
        IF v_amt IS NULL OR v_amt <= 0 OR v_amt <> round(v_amt, 2) THEN
            RAISE EXCEPTION 'Each amount must be more than 0 with at most 2 decimals';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM giving_categories WHERE id = v_cat AND church_id = current_church_id()
                       AND is_active AND member_can_select) THEN
            RAISE EXCEPTION 'Giving category % cannot be chosen in the member app', v_cat;
        END IF;
        v_pledge := (l ->> 'pledge_id')::uuid;
        IF v_pledge IS NOT NULL AND NOT EXISTS (
            SELECT 1 FROM pledges WHERE id = v_pledge AND church_id = current_church_id()
               AND person_id = v_me AND status = 'active') THEN
            RAISE EXCEPTION 'Pledge % is not an active pledge of yours', v_pledge;
        END IF;
        v_total := v_total + v_amt;
    END LOOP;

    INSERT INTO member_collections (church_id, person_id, submitted_by,
                                    payment_method, payment_reference, payment_reference_date,
                                    total_amount, member_note)
    VALUES (current_church_id(), v_me, current_app_user_id(),
            p_payment_method, nullif(btrim(p_payment_reference), ''), p_payment_reference_date,
            v_total, p_note)
    RETURNING id INTO v_id;

    FOR l IN SELECT * FROM jsonb_array_elements(p_lines) LOOP
        v_n := v_n + 1;
        INSERT INTO member_collection_lines (church_id, collection_id, line_no, category_id, amount, pledge_id, memo)
        VALUES (current_church_id(), v_id, v_n, (l ->> 'category_id')::uuid, (l ->> 'amount')::numeric,
                (l ->> 'pledge_id')::uuid, l ->> 'memo');
    END LOOP;
    RETURN v_id;
END $$;

-- Member: cancel their own pending collection
CREATE OR REPLACE FUNCTION cancel_my_collection(p_collection_id uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF my_person_id() IS NULL THEN
        RAISE EXCEPTION 'You do not have member access in this church';
    END IF;
    UPDATE member_collections SET status = 'cancelled'
     WHERE id = p_collection_id AND church_id = current_church_id()
       AND submitted_by = current_app_user_id() AND status = 'pending';
    IF NOT FOUND THEN RAISE EXCEPTION 'No pending collection of yours with that id'; END IF;
END $$;

-- -----------------------------------------------------------------------------
-- Teller: verify. Runs as the teller (row-level security, the subscription
-- lock and permissions apply as usual): creates the receipt, posts it with
-- post_receipt, and marks the collection verified. Returns the receipt number.
-- p_money_account_id: where the money is (the teller's drawer for cash, the
-- M-Pesa till or bank account for the others). p_batch_id: optional open
-- collection batch. p_receipt_date: the business day it is counted in.
-- p_report_date / p_report_date_reason: only to report it on a Sabbath other
-- than the default (the coming open Sabbath after p_receipt_date); needs
-- 'receipts.report_date' (Treasurer only), as for any receipt (post_receipt).
-- Correcting: when the money received differs from what the member entered,
-- pass p_lines with what was actually received (same JSON shape as
-- submit_my_collection) and p_correction_reason. The receipt is made from
-- p_lines; the member's own lines are kept unchanged, and the member sees
-- both and the reason. The giver, payment mode and reference cannot be
-- corrected: if those are wrong, reject it.
-- -----------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION verify_member_collection(p_collection_id     uuid,
                                                    p_money_account_id  uuid,
                                                    p_batch_id          uuid  DEFAULT NULL,
                                                    p_receipt_date      date  DEFAULT church_today(),
                                                    p_lines             jsonb DEFAULT NULL,
                                                    p_correction_reason text  DEFAULT NULL,
                                                    p_report_date       date  DEFAULT NULL,
                                                    p_report_date_reason text DEFAULT NULL)
RETURNS text LANGUAGE plpgsql AS $$
DECLARE
    c        member_collections;
    v_rid    uuid;
    v_number text;
    v_total  numeric(14,2);
BEGIN
    IF NOT has_permission('receipts.create') THEN
        RAISE EXCEPTION 'You do not have permission to verify member collections';
    END IF;
    SELECT * INTO c FROM member_collections WHERE id = p_collection_id FOR UPDATE;
    IF c.id IS NULL THEN RAISE EXCEPTION 'Member collection % not found', p_collection_id; END IF;
    IF c.status <> 'pending' THEN RAISE EXCEPTION 'This collection is already %', c.status; END IF;
    IF c.submitted_by IS NOT DISTINCT FROM current_app_user_id() THEN
        RAISE EXCEPTION 'Someone other than the member who submitted it must verify it';
    END IF;
    IF p_lines IS NOT NULL THEN
        IF nullif(btrim(p_correction_reason), '') IS NULL THEN
            RAISE EXCEPTION 'Give the member a reason for correcting what they entered';
        END IF;
        IF jsonb_typeof(p_lines) <> 'array' OR jsonb_array_length(p_lines) = 0 THEN
            RAISE EXCEPTION 'Give at least one category and amount';
        END IF;
        SELECT sum(amount) INTO v_total FROM jsonb_to_recordset(p_lines) AS x(amount numeric);
    ELSIF p_correction_reason IS NOT NULL THEN
        RAISE EXCEPTION 'A correction needs the corrected lines';
    END IF;

    INSERT INTO receipts (church_id, receipt_date, report_date, report_date_reason, batch_id, money_account_id,
                          payer_type, person_id,
                          payment_method, payment_reference, payment_reference_date, total_amount, notes)
    VALUES (c.church_id, p_receipt_date, p_report_date, p_report_date_reason, p_batch_id, p_money_account_id,
            'person', c.person_id,
            c.payment_method, c.payment_reference, c.payment_reference_date, coalesce(v_total, c.total_amount),
            'Submitted in the member app' || coalesce(': ' || nullif(btrim(c.member_note), ''), '')
            || coalesce('. Corrected from ' || to_char(c.total_amount, 'FM999,999,999,990.00') || ': '
                        || btrim(p_correction_reason), ''))
    RETURNING id INTO v_rid;

    IF p_lines IS NULL THEN
        INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount, pledge_id, memo)
        SELECT church_id, v_rid, line_no, category_id, amount, pledge_id, memo
        FROM member_collection_lines WHERE collection_id = c.id ORDER BY line_no;
    ELSE
        INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount, pledge_id, memo)
        SELECT c.church_id, v_rid, x.n, x.category_id, x.amount, x.pledge_id, x.memo
        FROM ROWS FROM (jsonb_to_recordset(p_lines) AS (category_id uuid, amount numeric, pledge_id uuid, memo text))
             WITH ORDINALITY AS x(category_id, amount, pledge_id, memo, n);
        IF EXISTS (SELECT 1 FROM receipt_lines rl JOIN pledges pl ON pl.id = rl.pledge_id
                   WHERE rl.receipt_id = v_rid AND pl.person_id IS DISTINCT FROM c.person_id) THEN
            RAISE EXCEPTION 'A pledge on a corrected line must be the member''s own';
        END IF;
    END IF;

    v_number := post_receipt(v_rid);

    UPDATE member_collections
       SET status = 'verified', receipt_id = v_rid, correction_reason = nullif(btrim(p_correction_reason), '')
     WHERE id = c.id;
    RETURN v_number;
END $$;

-- Teller: reject, with a reason the member sees
CREATE OR REPLACE FUNCTION reject_member_collection(p_collection_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    IF nullif(btrim(p_reason), '') IS NULL THEN
        RAISE EXCEPTION 'Give the member a reason for the rejection';
    END IF;
    UPDATE member_collections SET status = 'rejected', rejection_reason = p_reason
     WHERE id = p_collection_id AND status = 'pending';
    IF NOT FOUND THEN RAISE EXCEPTION 'No pending member collection with that id'; END IF;
END $$;

-- The teller's queue. on_statement: a loaded, unmatched bank / mobile money
-- statement line already shows the same reference and amount, with its
-- money account (a strong sign the money arrived; see part 8).
-- already_receipted: the reference is on a receipt that is not voided.
CREATE VIEW v_member_collections WITH (security_invoker = true) AS
SELECT mc.church_id, mc.id AS collection_id, mc.status, mc.submitted_at,
       mc.person_id, giver.member_number,
       trim(giver.first_name || ' ' || giver.last_name) AS giver_name,
       mc.payment_method, mc.payment_reference, mc.payment_reference_date, mc.total_amount,
       (SELECT string_agg(gc.name || ' ' || to_char(l.amount, 'FM999,999,999,990.00'), ', ' ORDER BY l.line_no)
          FROM member_collection_lines l JOIN giving_categories gc ON gc.id = l.category_id
         WHERE l.collection_id = mc.id) AS lines,
       mc.member_note,
       sl.id AS statement_line_id, sl.money_account_id AS statement_money_account_id,
       (sl.id IS NOT NULL) AS on_statement,
       EXISTS (SELECT 1 FROM receipts r
               WHERE r.church_id = mc.church_id AND r.payment_method = mc.payment_method
                 AND r.payment_reference_key = mc.payment_reference_key AND r.status <> 'voided'
                 AND r.id IS DISTINCT FROM mc.receipt_id) AS already_receipted,
       mc.reviewed_by, mc.reviewed_at, mc.rejection_reason, mc.receipt_id, rc.receipt_number,
       mc.correction_reason, rc.total_amount AS received_amount,
       now() - mc.submitted_at AS waiting
FROM member_collections mc
JOIN people giver ON giver.id = mc.person_id
LEFT JOIN receipts rc ON rc.id = mc.receipt_id
LEFT JOIN LATERAL (
    SELECT s.id, s.money_account_id FROM statement_lines s
    WHERE s.church_id = mc.church_id AND s.reference_key = mc.payment_reference_key
      AND s.amount = mc.total_amount AND s.matched_entry_id IS NULL
    ORDER BY abs(s.statement_date - coalesce(mc.payment_reference_date, mc.submitted_at::date))
    LIMIT 1) sl ON mc.payment_reference_key IS NOT NULL;


-- =============================================================================
-- 4. WHAT THE MEMBER APP READS: v_my_* views
-- Owned by the schema owner, so they read past row-level security, and each
-- one is limited to the current church and my_person_id(). The
-- member_app role reads only these.
-- =============================================================================
CREATE VIEW v_my_profile AS
SELECT p.id AS person_id, p.member_number, p.title, p.first_name, p.middle_name, p.last_name,
       p.preferred_name, p.gender, p.date_of_birth, p.membership_status,
       p.email, p.phone_mobile, p.phone_alt, p.address_line1, p.address_line2, p.city, p.region,
       p.postal_code, p.country_code, p.photo_url, p.wants_paper_receipt
FROM (SELECT my_person_id() AS person_id) v
JOIN people p ON p.id = v.person_id AND p.church_id = current_church_id();

CREATE VIEW v_my_groups AS
SELECT gm.person_id, g.id AS group_id, g.name AS group_name, gt.name AS group_type, gr.name AS role_name,
       g.meeting_day, g.meeting_time, g.meeting_place, gm.start_date, gm.end_date
FROM (SELECT my_person_id() AS person_id) v
JOIN group_memberships gm ON gm.church_id = current_church_id() AND gm.person_id = v.person_id
JOIN groups g       ON g.id = gm.group_id
JOIN group_types gt ON gt.id = g.group_type_id
JOIN group_roles gr ON gr.id = gm.role_id
WHERE gm.end_date IS NULL OR gm.end_date >= church_today();

-- A receipt with a void request still open shows as issued until the void is approved
CREATE VIEW v_my_receipts AS
SELECT r.id AS receipt_id, r.person_id, r.receipt_number, r.receipt_date, r.report_date,
       r.payment_method, r.payment_reference, r.total_amount,
       CASE WHEN r.status = 'voided' THEN 'voided' ELSE 'issued' END AS status,
       r.issued_at, r.voided_at
FROM (SELECT my_person_id() AS person_id) v
JOIN receipts r ON r.church_id = current_church_id() AND r.person_id = v.person_id
WHERE r.status <> 'draft';

CREATE VIEW v_my_receipt_lines AS
SELECT rl.receipt_id, rl.line_no, gc.code AS category_code, gc.name AS category_name,
       gc.name_local AS category_name_local, rl.amount, pc.name AS pledge_campaign, rl.memo
FROM (SELECT my_person_id() AS person_id) v
JOIN receipts r          ON r.church_id = current_church_id() AND r.person_id = v.person_id AND r.status <> 'draft'
JOIN receipt_lines rl    ON rl.receipt_id = r.id
JOIN giving_categories gc ON gc.id = rl.category_id
LEFT JOIN pledges pl          ON pl.id = rl.pledge_id
LEFT JOIN pledge_campaigns pc ON pc.id = pl.campaign_id;

-- Yearly giving statement (voided receipts left out)
CREATE VIEW v_my_giving_statement AS
SELECT r.person_id, extract(year FROM r.receipt_date)::int AS year,
       gc.code AS category_code, gc.name AS category_name, sum(rl.amount) AS total,
       count(DISTINCT r.id) AS receipts
FROM (SELECT my_person_id() AS person_id) v
JOIN receipts r          ON r.church_id = current_church_id() AND r.person_id = v.person_id
                        AND r.status IN ('issued', 'void_requested')
JOIN receipt_lines rl    ON rl.receipt_id = r.id
JOIN giving_categories gc ON gc.id = rl.category_id
GROUP BY r.person_id, extract(year FROM r.receipt_date), gc.code, gc.name;

CREATE VIEW v_my_pledges AS
SELECT pl.id AS pledge_id, pl.person_id, pc.name AS campaign, pl.amount AS pledged,
       coalesce(paid.amount, 0) AS paid, pl.amount - coalesce(paid.amount, 0) AS outstanding,
       pl.frequency, pl.pledge_date, pl.due_date, pl.status
FROM (SELECT my_person_id() AS person_id) v
JOIN pledges pl          ON pl.church_id = current_church_id() AND pl.person_id = v.person_id
JOIN pledge_campaigns pc ON pc.id = pl.campaign_id
LEFT JOIN LATERAL (
    SELECT sum(rl.amount) AS amount FROM receipt_lines rl
    JOIN receipts r ON r.id = rl.receipt_id AND r.status IN ('issued', 'void_requested')
    WHERE rl.pledge_id = pl.id) paid ON true;

CREATE VIEW v_my_collections AS
SELECT mc.id AS collection_id, mc.person_id,
       (mc.submitted_by = current_app_user_id()) AS submitted_by_me,
       mc.payment_method, mc.payment_reference, mc.payment_reference_date, mc.total_amount,
       mc.member_note, mc.status, mc.submitted_at, mc.reviewed_at, mc.rejection_reason,
       r.receipt_number,
       -- what was received, when the treasury office corrected what the member entered
       (mc.correction_reason IS NOT NULL) AS corrected, mc.correction_reason,
       r.total_amount AS received_amount,
       (SELECT jsonb_agg(jsonb_build_object('category_code', gc.code, 'category_name', gc.name, 'amount', rl.amount)
                         ORDER BY rl.line_no)
          FROM receipt_lines rl JOIN giving_categories gc ON gc.id = rl.category_id
         WHERE rl.receipt_id = mc.receipt_id AND mc.correction_reason IS NOT NULL) AS received_lines,
       (SELECT jsonb_agg(jsonb_build_object('category_code', gc.code, 'category_name', gc.name,
                                            'amount', l.amount, 'pledge_id', l.pledge_id, 'memo', l.memo)
                         ORDER BY l.line_no)
          FROM member_collection_lines l JOIN giving_categories gc ON gc.id = l.category_id
         WHERE l.collection_id = mc.id) AS lines
FROM (SELECT my_person_id() AS person_id) v
JOIN member_collections mc ON mc.church_id = current_church_id() AND mc.person_id = v.person_id
LEFT JOIN receipts r ON r.id = mc.receipt_id;

-- Categories the member can choose when submitting
CREATE VIEW v_my_giving_categories AS
SELECT gc.id AS category_id, gc.code, gc.name, gc.name_local, gc.kind, gc.sort_order
FROM giving_categories gc
WHERE gc.church_id = current_church_id() AND gc.is_active AND gc.member_can_select
  AND my_person_id() IS NOT NULL;


-- =============================================================================
-- 5. RLS, subscription lock, audit
-- =============================================================================
DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY['member_logins', 'member_collections', 'member_collection_lines'] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON %I
                 USING (church_id = current_church_id())
                 WITH CHECK (church_id = current_church_id())', t);
    END LOOP;
END $$;
SELECT enable_subscription_lock('member_logins', 'member_collections', 'member_collection_lines');
-- the member and member-login functions write as the table owner and skip row-level security
CREATE TRIGGER trg_subscription_guard BEFORE INSERT OR UPDATE ON member_logins
    FOR EACH ROW EXECUTE FUNCTION subscription_write_guard();
CREATE TRIGGER trg_subscription_guard BEFORE INSERT OR UPDATE ON member_collections
    FOR EACH ROW EXECUTE FUNCTION subscription_write_guard();
CREATE TRIGGER trg_subscription_guard BEFORE INSERT ON member_collection_lines
    FOR EACH ROW EXECUTE FUNCTION subscription_write_guard();

SELECT enable_audit('member_logins', 'member_collections', 'member_collection_lines');


-- =============================================================================
-- 6. ROLES AND GRANTS
-- =============================================================================
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'member_app') THEN
        CREATE ROLE member_app NOLOGIN;   -- the member app's login role is made a member of this
    END IF;
END $$;

-- Close every SECURITY DEFINER function to PUBLIC. PostgreSQL lets PUBLIC run
-- any new function, and a definer function runs with the owner's rights, so
-- without this the member app could call staff functions such as
-- close_teller_day. Whoever can run one today (app_user, notification_worker)
-- keeps that right through an explicit grant. Functions installed by
-- extensions are left alone.
DO $$
DECLARE f record; r text;
BEGIN
    FOR f IN
        SELECT p.oid::regprocedure AS sig
        FROM pg_proc p
        JOIN pg_namespace n ON n.oid = p.pronamespace AND n.nspname = 'public'
        WHERE p.prosecdef
          AND NOT EXISTS (SELECT 1 FROM pg_depend d
                          WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
    LOOP
        FOREACH r IN ARRAY ARRAY['app_user', 'notification_worker'] LOOP
            IF has_function_privilege(r, f.sig, 'EXECUTE') THEN
                EXECUTE format('GRANT EXECUTE ON FUNCTION %s TO %I', f.sig, r);
            END IF;
        END LOOP;
        EXECUTE format('REVOKE EXECUTE ON FUNCTION %s FROM PUBLIC', f.sig);
    END LOOP;
END $$;

-- Staff app: reads everything here; writes only through the functions.
-- The decision columns of member_collections are updatable so that
-- verify_member_collection / reject_member_collection can run as the teller;
-- trg_member_collections_guard checks every change.
GRANT SELECT ON member_logins, member_collections, member_collection_lines, v_member_collections TO app_user;
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON member_logins, member_collections, member_collection_lines FROM app_user;
GRANT UPDATE (status, reviewed_by, reviewed_at, rejection_reason, receipt_id, correction_reason)
    ON member_collections TO app_user;
GRANT EXECUTE ON FUNCTION grant_member_login(uuid, uuid),
    set_member_login_status(uuid, member_login_status_type, text),
    verify_member_collection(uuid, uuid, uuid, date, jsonb, text, date, text),
    reject_member_collection(uuid, text),
    member_churches() TO app_user;
-- the v_my_* views are for the member app only
REVOKE ALL ON v_my_profile, v_my_groups, v_my_receipts, v_my_receipt_lines, v_my_giving_statement,
              v_my_pledges, v_my_collections, v_my_giving_categories FROM app_user;
REVOKE EXECUTE ON FUNCTION submit_my_collection(jsonb, payment_method_type, text, date, text),
    cancel_my_collection(uuid) FROM app_user;

-- Member app: the v_my_* views and the member functions, nothing else
GRANT USAGE ON SCHEMA public TO member_app;
GRANT SELECT ON v_my_profile, v_my_groups, v_my_receipts, v_my_receipt_lines, v_my_giving_statement,
                v_my_pledges, v_my_collections, v_my_giving_categories TO member_app;
GRANT EXECUTE ON FUNCTION member_churches(), my_person_id(),
    submit_my_collection(jsonb, payment_method_type, text, date, text),
    cancel_my_collection(uuid), church_access(uuid) TO member_app;

REVOKE EXECUTE ON FUNCTION member_logins_guard(), member_collections_guard(),
    member_collection_lines_guard() FROM PUBLIC;
