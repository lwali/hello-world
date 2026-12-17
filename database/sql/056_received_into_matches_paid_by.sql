-- =============================================================================
-- SDA Church Treasury App — Part 56: mobile money goes into a mobile money
-- account, and a bank payment into a bank account.
-- Target: PostgreSQL 14+ (tested on 16). Run after 055.
--
-- Since part 54 a receipt that is not cash went into a bank or a mobile money
-- account, whichever the teller chose. So a gift paid by mobile money could be
-- recorded into the bank account, and one paid at the bank into the mobile
-- money account: the ledger then showed the money where it never was, and the
-- statement of neither account could be matched.
--
--   * Paid by mobile money: only a mobile money account.
--   * Paid by bank transfer or deposit, or by cheque: only a bank account.
--   * Paid by card or another way (no longer offered on the receipt screens):
--     a bank or mobile money account, as before.
--   * Cash: unchanged (part 54).
--
-- The same holds for a member's gift checked by the office, because the check
-- is in the receipts guard. Receipts already issued are not touched.
-- =============================================================================

-- Replaces part 54's function. New: the kind of account for each way of paying.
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
        IF p_method = 'mobile_money' AND m.kind <> 'mobile_money' THEN
            RETURN format('A gift paid by mobile money is received into a mobile money account, not into %s', m.name);
        END IF;
        IF p_method IN ('bank_transfer', 'cheque') AND m.kind <> 'bank' THEN
            RETURN format('A gift paid through the bank is received into a bank account, not into %s', m.name);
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
