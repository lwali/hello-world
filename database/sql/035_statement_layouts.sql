-- =============================================================================
-- SDA Church Treasury App — Part 35: a statement from any bank. The user says
-- which column of the file is which, and the church keeps that for the account.
-- Target: PostgreSQL 14+ (tested on 16). Run after 034.
--
-- Part 34 loads a statement from lines the screen has read, and the screen
-- knows two layouts by itself (a bank's and M-Pesa's). A church with another
-- bank is not held up by that: on the Reconciliation screen the Treasurer
-- chooses, once, which column holds the date, the description, the
-- reference, the money in and the money out (or one amount column, with or
-- without a Dr/Cr column) and the balance. The lines then go through the same
-- load_statement step, with the format 'mapped'.
--
-- What is kept here is that choice, one for each bank or mobile money
-- account, so the next statement of the same account is read without asking:
--
--   statement_layouts            the columns chosen for an account, by their
--                                headings in the file
--   save_statement_layout(account, columns)
--                                keeps the choice; needs 'bank.reconcile'.
--                                columns is {"date": "Txn Date", "money_in":
--                                "Deposits", ...}: the date and the amounts
--                                (money_in and money_out, or amount) must be
--                                there; value_date, description, reference,
--                                dr_cr and balance may be.
--   forget_statement_layout(account)
--                                the next statement asks again
-- =============================================================================

CREATE TABLE statement_layouts (
    id                uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id         uuid NOT NULL REFERENCES churches(id),
    money_account_id  uuid NOT NULL,
    columns           jsonb NOT NULL,             -- what Ghala calls the column => its heading in the file
    saved_by          uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    saved_at          timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, money_account_id),
    FOREIGN KEY (church_id, money_account_id) REFERENCES money_accounts (church_id, id),
    CONSTRAINT statement_layouts_columns_object CHECK (jsonb_typeof(columns) = 'object')
);

CREATE TRIGGER trg_permission_guard BEFORE INSERT OR UPDATE OR DELETE ON statement_layouts
    FOR EACH ROW EXECUTE FUNCTION permission_guard('bank.reconcile', 'load or reconcile a statement');

CREATE OR REPLACE FUNCTION save_statement_layout(p_money_account_id uuid, p_columns jsonb) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE ma money_accounts; v_columns jsonb; v_unknown text;
BEGIN
    PERFORM require_permission('bank.reconcile', 'load a statement');
    PERFORM require_church_access();
    SELECT * INTO ma FROM money_accounts WHERE id = p_money_account_id AND church_id = current_church_id();
    IF ma.id IS NULL THEN RAISE EXCEPTION 'Money account not found'; END IF;
    IF ma.kind NOT IN ('bank', 'mobile_money') THEN
        RAISE EXCEPTION 'A statement is loaded for a bank or mobile money account; % is neither', ma.name;
    END IF;
    IF p_columns IS NULL OR jsonb_typeof(p_columns) <> 'object' THEN
        RAISE EXCEPTION 'Say which column of the statement is which';
    END IF;
    -- only columns that are chosen are kept
    SELECT coalesce(jsonb_object_agg(k, btrim(v)), '{}'::jsonb) INTO v_columns
      FROM jsonb_each_text(p_columns) AS c(k, v) WHERE nullif(btrim(v), '') IS NOT NULL;
    SELECT k INTO v_unknown FROM jsonb_object_keys(v_columns) AS k
     WHERE k NOT IN ('date', 'value_date', 'description', 'reference', 'money_in', 'money_out', 'amount', 'dr_cr', 'balance')
     LIMIT 1;
    IF v_unknown IS NOT NULL THEN RAISE EXCEPTION 'A statement has no column called %', v_unknown; END IF;
    IF NOT v_columns ? 'date' THEN RAISE EXCEPTION 'Say which column holds the date'; END IF;
    IF NOT (v_columns ? 'amount' OR (v_columns ? 'money_in' AND v_columns ? 'money_out')) THEN
        RAISE EXCEPTION 'Say which columns hold the money in and the money out, or the one column that holds the amount';
    END IF;

    INSERT INTO statement_layouts (church_id, money_account_id, columns)
    VALUES (ma.church_id, ma.id, v_columns)
    ON CONFLICT (church_id, money_account_id)
    DO UPDATE SET columns = EXCLUDED.columns, saved_by = current_app_user_id(), saved_at = now();
END $$;

CREATE OR REPLACE FUNCTION forget_statement_layout(p_money_account_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM require_permission('bank.reconcile', 'load a statement');
    DELETE FROM statement_layouts WHERE church_id = current_church_id() AND money_account_id = p_money_account_id;
END $$;

ALTER TABLE statement_layouts ENABLE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON statement_layouts
    USING (church_id = current_church_id())
    WITH CHECK (church_id = current_church_id());
SELECT enable_audit('statement_layouts');

GRANT SELECT, INSERT, UPDATE, DELETE ON statement_layouts TO app_user;
REVOKE EXECUTE ON FUNCTION save_statement_layout(uuid, jsonb), forget_statement_layout(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION save_statement_layout(uuid, jsonb), forget_statement_layout(uuid) TO app_user;
