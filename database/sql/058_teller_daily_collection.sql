-- =============================================================================
-- SDA Church Treasury App — Part 58: the teller's own daily collection.
-- Target: PostgreSQL 14+ (tested on 16). Run after 057.
--
-- The collection reports of part 36 are for those who read the books
-- ('ledger.view'), and a teller does not. Yet the teller is the one who has to
-- answer, at the end of the day, for what they received: how much in cash, how
-- much by mobile money and through the bank, how much for each giving, and
-- which receipts make it up.
--
--   teller_collection_lines(from, to)   one line per receipt line of the receipts
--                                   the person asking issued themselves, by
--                                   the DATE RECEIVED (the church's reports go
--                                   by Sabbath; the teller's day is the day).
--
-- It asks for 'receipts.create' and gives nothing of another teller's work,
-- no fund, no account balance. A receipt voided later stays in the list,
-- marked. The giver's name is the one on the teller's own receipt, so the
-- function reads it whether or not the role may open the members (part 53),
-- and for that it runs as its owner.
-- =============================================================================

CREATE OR REPLACE FUNCTION teller_collection_lines(p_from date, p_to date)
RETURNS TABLE (receipt_id uuid, receipt_number text, receipt_date date, report_date date, issued_at timestamptz,
               line_no integer, payer_type payer_type, member_number text, giver text,
               category_code text, category text, category_local text, amount numeric,
               pledge text, receipt_total numeric,
               payment_method payment_method_type, payment_reference text,
               money_account text, money_account_kind money_account_kind_type,
               status receipt_status_type, void_report_date date)
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public AS $$
BEGIN
    PERFORM require_permission('receipts.create', 'see your own daily collection');
    PERFORM report_period_check(p_from, p_to);

    RETURN QUERY
    SELECT r.id, r.receipt_number, r.receipt_date, r.report_date, r.issued_at,
           rl.line_no::integer, r.payer_type, p.member_number,
           coalesce(nullif(trim(concat_ws(' ', p.first_name, p.middle_name, p.last_name)), ''),
                    r.payer_name, h.name, g.name),
           gc.code, gc.name, gc.name_local, rl.amount, pc.name, r.total_amount,
           r.payment_method, r.payment_reference, ma.name, ma.kind, r.status, e.report_date
    FROM receipts r
    JOIN receipt_lines rl ON rl.receipt_id = r.id
    JOIN giving_categories gc ON gc.id = rl.category_id
    JOIN money_accounts ma ON ma.id = r.money_account_id
    LEFT JOIN pledges pl ON pl.id = rl.pledge_id
    LEFT JOIN pledge_campaigns pc ON pc.id = pl.campaign_id
    LEFT JOIN people p ON p.id = r.person_id
    LEFT JOIN households h ON h.id = r.household_id
    LEFT JOIN groups g ON g.id = r.group_id
    LEFT JOIN journal_entries e ON e.id = r.void_entry_id
    WHERE r.church_id = current_church_id()
      AND r.issued_by = current_app_user_id()
      AND r.status <> 'draft'
      AND r.receipt_date BETWEEN p_from AND p_to
    ORDER BY r.receipt_date, r.issued_at, r.receipt_number, rl.line_no;
END $$;

REVOKE EXECUTE ON FUNCTION teller_collection_lines(date, date) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION teller_collection_lines(date, date) TO app_user;
