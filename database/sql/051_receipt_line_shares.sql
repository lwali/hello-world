-- =============================================================================
-- SDA Church Treasury App — Part 51: the shares of each receipt line, for the
-- paper receipt.
-- Target: PostgreSQL 14+ (tested on 16). Run after 050.
--
-- A giving may be shared out between funds (the combined offering: 58% to the
-- conference, 42% to the church). post_receipt (part 4) posts each share to
-- the ledger, but the paper receipt showed the offering as one line. The giver
-- is now shown each share.
--
--   v_receipt_line_shares  one row per share of each line of an issued
--                          receipt: the giving, the share's percentage, its
--                          fund and its amount. shares_count is 1 for a giving
--                          that goes to one fund whole.
--
-- The amounts are worked out as post_receipt does: the shares in force on the
-- receipt's date, in the same order, the last one taking the rounding
-- remainder, a share of nothing left out. They stay true to what was posted
-- because shares never change for a day that has receipts (part 47).
-- =============================================================================

CREATE VIEW v_receipt_line_shares WITH (security_invoker = true) AS
WITH shares AS (
    SELECT rl.church_id, rl.receipt_id, rl.line_no, rl.category_id, rl.amount AS line_amount,
           a.fund_id, a.percentage,
           round(rl.amount * a.percentage / 100, 2) AS part,
           row_number() OVER w                      AS share_no,
           count(*)     OVER (PARTITION BY rl.id)   AS shares_count
      FROM receipt_lines rl
      JOIN receipts r ON r.id = rl.receipt_id AND r.status <> 'draft'
      JOIN giving_category_allocations a
        ON a.category_id = rl.category_id AND r.receipt_date >= a.effective_from
       AND (a.effective_to IS NULL OR r.receipt_date <= a.effective_to)
    WINDOW w AS (PARTITION BY rl.id ORDER BY a.sort_order, a.percentage DESC, a.id)
), amounts AS (
    SELECT s.*,
           CASE WHEN s.share_no < s.shares_count THEN s.part
                ELSE s.line_amount - (sum(s.part) OVER (PARTITION BY s.receipt_id, s.line_no) - s.part)
           END AS amount
      FROM shares s
)
SELECT x.church_id, x.receipt_id, x.line_no, x.share_no, x.shares_count,
       x.category_id, c.code AS category_code, c.name AS category_name, c.name_local AS category_name_local,
       x.fund_id, f.code AS fund_code, f.name AS fund_name, f.name_local AS fund_name_local,
       x.percentage, x.amount, x.line_amount
  FROM amounts x
  JOIN giving_categories c ON c.id = x.category_id
  JOIN funds f             ON f.id = x.fund_id
 WHERE x.amount <> 0;

GRANT SELECT ON v_receipt_line_shares TO app_user;
