-- =============================================================================
-- SDA Church Treasury App — Part 39: the audit log for the screen.
-- Target: PostgreSQL 14+ (tested on 16). Run after 038.
--
-- Every insert, change and delete of an audited table has been in audit_log
-- since part 2, with the row before and after, who did it, when and from which
-- address. Until now any staff login of the church could read the table.
--
-- 1. READING IT NEEDS 'audit.view'. The row-level policy of audit_log now
--    asks for the permission as well as the church, so the table and
--    everything built on it are closed to everyone else. The roles that hold
--    it are unchanged: Administrator, Treasurer and Auditor.
--
-- 2. audit_trail(from, to [, table, user, action, row, search, before, limit])
--    is what the screen lists: newest first, each line with who did it by
--    name, the record's table and key, and for a change only the fields that
--    changed, each with its value before and after. Internal fields that say
--    nothing to a reader (ids of the church, time stamps the database sets,
--    search columns) are left out of "changed", and a password hash or a
--    secret is never shown: its value is replaced by a mark that it changed.
--    A period is 370 days at most; "before" pages back from a line's id.
--
-- 3. audit_trail_tables(from, to) and audit_trail_users(from, to): what there
--    is to choose from in the screen's two lists.
-- =============================================================================

DROP POLICY IF EXISTS audit_read ON audit_log;
CREATE POLICY audit_read ON audit_log FOR SELECT
    USING (church_id = current_church_id() AND has_permission('audit.view'));

-- Fields whose value is never shown, whatever the table
CREATE OR REPLACE FUNCTION audit_secret_field(p_field text) RETURNS boolean
LANGUAGE sql IMMUTABLE AS $$
    SELECT p_field ~* '(password|secret|token|hash|otp|pin_code|api_key)'
$$;

-- Fields that change with every write and tell a reader nothing
CREATE OR REPLACE FUNCTION audit_quiet_field(p_field text) RETURNS boolean
LANGUAGE sql IMMUTABLE AS $$
    SELECT p_field IN ('church_id', 'updated_at', 'created_at', 'search_text', 'phone_digits', 'payment_reference_key')
$$;

-- A row as the screen may show it: secrets masked
CREATE OR REPLACE FUNCTION audit_shown(p_row jsonb) RETURNS jsonb
LANGUAGE sql IMMUTABLE AS $$
    SELECT CASE WHEN p_row IS NULL THEN NULL ELSE
        (SELECT coalesce(jsonb_object_agg(k, CASE WHEN audit_secret_field(k) AND jsonb_typeof(v) <> 'null' THEN '"***"'::jsonb ELSE v END), '{}'::jsonb)
           FROM jsonb_each(p_row) AS e(k, v)) END
$$;

-- What a change changed: {"field": {"old": ..., "new": ...}, ...}
CREATE OR REPLACE FUNCTION audit_changed(p_old jsonb, p_new jsonb) RETURNS jsonb
LANGUAGE sql IMMUTABLE AS $$
    SELECT coalesce(jsonb_object_agg(n.k, jsonb_build_object(
               'old', CASE WHEN audit_secret_field(n.k) THEN '"***"'::jsonb ELSE p_old -> n.k END,
               'new', CASE WHEN audit_secret_field(n.k) THEN '"***"'::jsonb ELSE n.v END)), '{}'::jsonb)
    FROM jsonb_each(p_new) AS n(k, v)
    WHERE NOT audit_quiet_field(n.k) AND (p_old -> n.k) IS DISTINCT FROM n.v
$$;

CREATE OR REPLACE FUNCTION audit_trail(p_from date, p_to date,
                                       p_table text DEFAULT NULL, p_user_id uuid DEFAULT NULL, p_action text DEFAULT NULL,
                                       p_row_id text DEFAULT NULL, p_search text DEFAULT NULL,
                                       p_before bigint DEFAULT NULL, p_limit integer DEFAULT 100)
RETURNS TABLE (id bigint, occurred_at timestamptz, user_id uuid, user_name text, table_name text, row_id text,
               action text, changed jsonb, old_data jsonb, new_data jsonb, client_ip inet, txid bigint)
LANGUAGE plpgsql STABLE AS $$
DECLARE c uuid := current_church_id(); v_zone text; v_search text := nullif(btrim(p_search), '');
BEGIN
    PERFORM require_permission('audit.view', 'see the audit log');
    IF p_from IS NULL OR p_to IS NULL OR p_to < p_from THEN
        RAISE EXCEPTION 'Give the period of the audit log, from its first day to its last';
    END IF;
    IF p_to - p_from > 370 THEN RAISE EXCEPTION 'The audit log is shown for a year at most'; END IF;
    IF p_action IS NOT NULL AND p_action NOT IN ('INSERT', 'UPDATE', 'DELETE') THEN
        RAISE EXCEPTION 'An action of the audit log is INSERT, UPDATE or DELETE';
    END IF;
    SELECT timezone INTO v_zone FROM churches WHERE churches.id = c;

    RETURN QUERY
    SELECT a.id, a.occurred_at, a.user_id, u.full_name, a.table_name, a.row_id, a.action,
           CASE WHEN a.action = 'UPDATE' THEN audit_changed(a.old_data, a.new_data) END,
           audit_shown(a.old_data), audit_shown(a.new_data), a.client_ip, a.txid
    FROM audit_log a
    LEFT JOIN users u ON u.id = a.user_id
    WHERE a.church_id = c
      AND a.occurred_at >= (p_from::timestamp AT TIME ZONE v_zone)
      AND a.occurred_at <  ((p_to + 1)::timestamp AT TIME ZONE v_zone)
      AND (p_table IS NULL OR a.table_name = p_table)
      AND (p_user_id IS NULL OR a.user_id = p_user_id)
      AND (p_action IS NULL OR a.action = p_action)
      AND (p_row_id IS NULL OR a.row_id = p_row_id)
      AND (p_before IS NULL OR a.id < p_before)
      AND (v_search IS NULL OR audit_shown(a.new_data)::text ILIKE '%' || v_search || '%'
                            OR audit_shown(a.old_data)::text ILIKE '%' || v_search || '%')
    ORDER BY a.id DESC
    LIMIT least(greatest(coalesce(p_limit, 100), 1), 5000);
END $$;

-- The tables with something in the log in a period, with how many lines each
CREATE OR REPLACE FUNCTION audit_trail_tables(p_from date, p_to date)
RETURNS TABLE (table_name text, lines bigint)
LANGUAGE plpgsql STABLE AS $$
DECLARE c uuid := current_church_id(); v_zone text;
BEGIN
    PERFORM require_permission('audit.view', 'see the audit log');
    SELECT timezone INTO v_zone FROM churches WHERE churches.id = c;
    RETURN QUERY
    SELECT a.table_name, count(*) FROM audit_log a
     WHERE a.church_id = c AND a.occurred_at >= (p_from::timestamp AT TIME ZONE v_zone)
       AND a.occurred_at < ((p_to + 1)::timestamp AT TIME ZONE v_zone)
     GROUP BY a.table_name ORDER BY a.table_name;
END $$;

-- The people who did something in a period
CREATE OR REPLACE FUNCTION audit_trail_users(p_from date, p_to date)
RETURNS TABLE (user_id uuid, user_name text, lines bigint)
LANGUAGE plpgsql STABLE AS $$
DECLARE c uuid := current_church_id(); v_zone text;
BEGIN
    PERFORM require_permission('audit.view', 'see the audit log');
    SELECT timezone INTO v_zone FROM churches WHERE churches.id = c;
    RETURN QUERY
    SELECT a.user_id, u.full_name, count(*) FROM audit_log a JOIN users u ON u.id = a.user_id
     WHERE a.church_id = c AND a.occurred_at >= (p_from::timestamp AT TIME ZONE v_zone)
       AND a.occurred_at < ((p_to + 1)::timestamp AT TIME ZONE v_zone)
     GROUP BY a.user_id, u.full_name ORDER BY u.full_name;
END $$;

REVOKE EXECUTE ON FUNCTION audit_secret_field(text), audit_quiet_field(text), audit_shown(jsonb), audit_changed(jsonb, jsonb),
    audit_trail(date, date, text, uuid, text, text, text, bigint, integer),
    audit_trail_tables(date, date), audit_trail_users(date, date) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION audit_secret_field(text), audit_quiet_field(text), audit_shown(jsonb), audit_changed(jsonb, jsonb),
    audit_trail(date, date, text, uuid, text, text, text, bigint, integer),
    audit_trail_tables(date, date), audit_trail_users(date, date) TO app_user;
