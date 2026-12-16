-- =============================================================================
-- SDA Church Treasury App — Part 54: only cash goes into a cash drawer.
-- Target: PostgreSQL 14+ (tested on 16). Run after 053.
--
-- Until now a teller could record a mobile money or bank receipt into their
-- own drawer, because the check of part 27 looked at whose drawer it was and
-- not at how the gift was paid. The drawer then showed cash that was never in
-- it, and the mobile money or bank account missed the gift.
--
--   * A receipt that is not cash goes only into a bank or mobile money
--     account. Cash still goes only into a drawer, safe or petty cash box its
--     teller may receive into.
--   * A receipt that is not cash no longer joins the batch of the teller's
--     drawer by itself (part 49): there is nothing of it to count. One may
--     still be put by hand in a batch opened by hand.
--
-- Receipts already issued are not touched. One that is in the wrong account is
-- voided, which a second person approves, and issued again.
-- =============================================================================

-- Replaces part 27's function. New: the check of cash boxes for other methods.
CREATE OR REPLACE FUNCTION may_receive_into(p_money_account_id uuid,
                                            p_method payment_method_type DEFAULT 'cash')
RETURNS text LANGUAGE plpgsql STABLE AS $$
DECLARE m money_accounts;
BEGIN
    SELECT * INTO m FROM money_accounts
     WHERE id = p_money_account_id AND church_id = current_church_id();
    IF m.id IS NULL THEN
        RETURN 'That money account is not in this church';
    END IF;
    IF NOT m.is_active THEN
        RETURN format('%s is not in use', m.name);
    END IF;
    IF m.kind IN ('bank', 'mobile_money') THEN
        IF p_method = 'cash' THEN
            RETURN format('Cash is received into a cash drawer, not into %s', m.name);
        END IF;
        RETURN NULL;
    END IF;
    IF p_method <> 'cash' THEN
        RETURN format('Only cash is received into %s; choose the bank or mobile money account the gift was paid into', m.name);
    END IF;
    IF m.custodian_user_id IS NOT DISTINCT FROM current_app_user_id()
       OR EXISTS (SELECT 1 FROM money_account_users u
                  WHERE u.money_account_id = m.id AND u.user_id = current_app_user_id() AND u.can_receive) THEN
        RETURN NULL;
    END IF;
    RETURN format('You may not receive money into %s: it is not in your name. The Administrator can allow it under Money accounts',
                  m.name);
END $$;

-- Replaces part 49's function. New: no row for a receipt that is not cash.
CREATE OR REPLACE FUNCTION automatic_batch(p_money_account_id uuid, p_method payment_method_type,
                                           p_receipt_date date DEFAULT church_today(), p_report_date date DEFAULT NULL)
RETURNS TABLE (batch_id uuid, label text, money_account_id uuid, report_date date)
LANGUAGE plpgsql STABLE AS $$
DECLARE d money_accounts; v_sabbath date; v_n int;
BEGIN
    IF p_method <> 'cash' THEN RETURN; END IF;
    SELECT * INTO d FROM money_accounts m WHERE m.id = p_money_account_id AND m.church_id = current_church_id();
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
