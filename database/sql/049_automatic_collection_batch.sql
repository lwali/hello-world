-- =============================================================================
-- SDA Church Treasury App — Part 49: the collection batch chosen by itself.
-- Target: PostgreSQL 14+ (tested on 16). Run after 048.
--
-- Until now a teller opened a batch, gave it a name and chose it on every
-- receipt. Now the batch follows from the receipt: one open batch for each
-- reporting Sabbath and cash drawer, opened by the first receipt that needs it.
--
--   * The name is made here and always has the same form:
--       SAB-2026-12-19 Cash drawer 1
--     Once that batch is counted, the next receipt for the same Sabbath and
--     drawer opens "SAB-2026-12-19 Cash drawer 1 (2)", and so on.
--   * The Sabbath is the one the receipt is reported on: the coming open
--     Sabbath, or the one the Treasurer chose.
--   * Cash goes to the batch of the drawer it is put in. Money that is not
--     cash goes to the batch of the user's own drawer; a user with no drawer
--     in their name has no batch for it.
--   * A batch opened by hand (collection_batches.report_date is empty) stays
--     possible, is chosen by hand, and is never picked by these steps.
--   * Counting is as before: two people, cash against cash receipts. A
--     Sabbath closes only once its batches are counted (part 16), and since
--     every receipt of the desk now has a batch, that count is always asked
--     for. A receipt moved to another Sabbath stays in the batch it was
--     received in.
-- =============================================================================

ALTER TABLE collection_batches ADD COLUMN report_date date;
COMMENT ON COLUMN collection_batches.report_date IS
    'The reporting Sabbath of a batch opened by open_automatic_batch; empty for one opened by hand';

CREATE UNIQUE INDEX collection_batches_one_open_idx ON collection_batches (church_id, money_account_id, report_date)
    WHERE status = 'open' AND report_date IS NOT NULL;

-- The batch a receipt would go into: its name, and its id when it is open
-- already. No row when there is no drawer to keep it under.
CREATE OR REPLACE FUNCTION automatic_batch(p_money_account_id uuid, p_method payment_method_type,
                                           p_receipt_date date DEFAULT church_today(), p_report_date date DEFAULT NULL)
RETURNS TABLE (batch_id uuid, label text, money_account_id uuid, report_date date)
LANGUAGE plpgsql STABLE AS $$
DECLARE d money_accounts; v_sabbath date; v_n int;
BEGIN
    IF p_method = 'cash' THEN
        SELECT * INTO d FROM money_accounts m WHERE m.id = p_money_account_id AND m.church_id = current_church_id();
    ELSE
        SELECT * INTO d FROM money_accounts m
         WHERE m.church_id = current_church_id() AND m.kind = 'cash_drawer' AND m.is_active
           AND m.custodian_user_id = current_app_user_id()
         ORDER BY m.name, m.id LIMIT 1;
    END IF;
    IF d.id IS NULL THEN RETURN; END IF;

    v_sabbath := coalesce(p_report_date, default_report_date(current_church_id(), p_receipt_date));

    RETURN QUERY SELECT b.id, b.label, b.money_account_id, b.report_date FROM collection_batches b
                  WHERE b.church_id = current_church_id() AND b.money_account_id = d.id
                    AND b.report_date = v_sabbath AND b.status = 'open';
    IF FOUND THEN RETURN; END IF;

    SELECT count(*) INTO v_n FROM collection_batches b
     WHERE b.church_id = current_church_id() AND b.money_account_id = d.id AND b.report_date = v_sabbath;
    RETURN QUERY SELECT NULL::uuid,
                        'SAB-' || to_char(v_sabbath, 'YYYY-MM-DD') || ' ' || d.name
                               || CASE WHEN v_n > 0 THEN format(' (%s)', v_n + 1) ELSE '' END,
                        d.id, v_sabbath;
END $$;

-- The same batch, opened if it is not open yet. Returns its id, or null when
-- there is none. Called in the same transaction as the receipt, so a receipt
-- that is refused leaves no empty batch behind.
CREATE OR REPLACE FUNCTION open_automatic_batch(p_money_account_id uuid, p_method payment_method_type,
                                                p_receipt_date date DEFAULT church_today(), p_report_date date DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE a record;
BEGIN
    SELECT * INTO a FROM automatic_batch(p_money_account_id, p_method, p_receipt_date, p_report_date);
    IF NOT FOUND THEN RETURN NULL; END IF;
    IF a.batch_id IS NOT NULL THEN RETURN a.batch_id; END IF;

    INSERT INTO collection_batches (church_id, batch_date, label, money_account_id, report_date)
    VALUES (current_church_id(), p_receipt_date, a.label, a.money_account_id, a.report_date)
    ON CONFLICT DO NOTHING;                       -- another receipt opened it at the same moment

    SELECT * INTO a FROM automatic_batch(p_money_account_id, p_method, p_receipt_date, p_report_date);
    RETURN a.batch_id;
END $$;

REVOKE EXECUTE ON FUNCTION automatic_batch(uuid, payment_method_type, date, date),
    open_automatic_batch(uuid, payment_method_type, date, date) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION automatic_batch(uuid, payment_method_type, date, date),
    open_automatic_batch(uuid, payment_method_type, date, date) TO app_user;
