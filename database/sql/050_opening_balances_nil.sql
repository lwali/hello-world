-- =============================================================================
-- SDA Church Treasury App — Part 50: a church that starts with no balances.
-- Target: PostgreSQL 14+ (tested on 16). Run after 049.
--
-- The opening balances (part 31) could be signed off only when at least one
-- figure was typed, so a church that starts with nothing had no way to say so
-- and stayed "To do" on the Ready to start list. Now the Treasurer says it:
--
--   * sign_off_nil_opening_balances(date, notes) needs
--     'opening_balances.sign_off'. It signs the statement off with
--     nil_balances set and posts nothing: there is no money to post.
--   * It refuses while figures are typed, so it never throws a figure away.
--   * It is undone like any sign-off, by reopen_opening_balances(reason); the
--     church can then type figures. There is no entry to take back.
--
-- sign_off_opening_balances() still asks for figures: nothing typed by
-- mistake is not the same as a church that starts with nothing.
-- =============================================================================

ALTER TABLE opening_balances ADD COLUMN nil_balances boolean NOT NULL DEFAULT false;
COMMENT ON COLUMN opening_balances.nil_balances IS
    'Signed off as starting with no balances: nothing was posted';

-- signed off means an entry in the ledger, or a church that starts with nothing; never both
ALTER TABLE opening_balances DROP CONSTRAINT opening_balances_check;
ALTER TABLE opening_balances ADD CONSTRAINT opening_balances_signed_off_ck CHECK (
    CASE WHEN status = 'signed_off' THEN (journal_entry_id IS NOT NULL) <> nil_balances
         ELSE journal_entry_id IS NULL AND NOT nil_balances END);

CREATE OR REPLACE FUNCTION sign_off_nil_opening_balances(p_as_of_date date, p_notes text DEFAULT NULL) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE c uuid := current_church_id(); ob opening_balances;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('opening_balances.sign_off', 'sign off the opening balances');
    SELECT * INTO ob FROM opening_balances WHERE church_id = c FOR UPDATE;
    IF ob.status = 'signed_off' THEN RAISE EXCEPTION 'The opening balances are already signed off'; END IF;
    IF EXISTS (SELECT 1 FROM opening_balance_lines WHERE opening_balance_id = ob.id) THEN
        RAISE EXCEPTION 'Figures are typed in the opening balances; clear them first if the church starts with nothing';
    END IF;
    PERFORM save_opening_balances(p_as_of_date, '[]'::jsonb, p_notes);      -- the date and the note, with their checks
    UPDATE opening_balances
       SET status = 'signed_off', nil_balances = true, signed_off_by = current_app_user_id(), signed_off_at = now(),
           times_signed_off = times_signed_off + 1, reopened_by = NULL, reopened_at = NULL, reopen_reason = NULL
     WHERE church_id = c;
END $$;

-- Replaces part 31's function. The only change: with no balances there is no entry to reverse.
CREATE OR REPLACE FUNCTION reopen_opening_balances(p_reason text) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE c uuid := current_church_id(); ob opening_balances;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('opening_balances.sign_off', 'reopen the opening balances');
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason for reopening the opening balances'; END IF;
    SELECT * INTO ob FROM opening_balances WHERE church_id = c FOR UPDATE;
    IF ob.id IS NULL OR ob.status <> 'signed_off' THEN RAISE EXCEPTION 'The opening balances are not signed off'; END IF;

    IF NOT ob.nil_balances THEN
        PERFORM set_config('app.opening_balances_step', 'on', true);
        PERFORM reverse_journal_entry(ob.journal_entry_id, btrim(p_reason), ob.as_of_date, 'reversal');
        PERFORM set_config('app.opening_balances_step', 'off', true);
    END IF;
    UPDATE opening_balances
       SET status = 'draft', journal_entry_id = NULL, nil_balances = false,
           reopened_by = current_app_user_id(), reopened_at = now(), reopen_reason = btrim(p_reason)
     WHERE id = ob.id;
END $$;

-- Replaces part 31's view: the same, with nil_balances at the end.
CREATE OR REPLACE VIEW v_opening_balances WITH (security_invoker = true) AS
SELECT b.church_id, b.id, b.as_of_date, b.status, b.notes, b.times_signed_off,
       b.entered_by, eu.full_name AS entered_by_name, b.entered_at,
       b.signed_off_by, su.full_name AS signed_off_by_name, b.signed_off_at,
       b.journal_entry_id, e.entry_number,
       b.reopened_by, ru.full_name AS reopened_by_name, b.reopened_at, b.reopen_reason,
       (SELECT coalesce(sum(l.amount), 0) FROM opening_balance_lines l WHERE l.opening_balance_id = b.id) AS total_amount,
       (SELECT count(*) FROM opening_balance_lines l WHERE l.opening_balance_id = b.id) AS lines_count,
       b.nil_balances
FROM opening_balances b
LEFT JOIN users eu ON eu.id = b.entered_by
LEFT JOIN users su ON su.id = b.signed_off_by
LEFT JOIN users ru ON ru.id = b.reopened_by
LEFT JOIN journal_entries e ON e.id = b.journal_entry_id;

REVOKE EXECUTE ON FUNCTION sign_off_nil_opening_balances(date, text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION sign_off_nil_opening_balances(date, text) TO app_user;
