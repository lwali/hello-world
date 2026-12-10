-- =============================================================================
-- Part 29: the language each user works in
-- Run after 028_bank_transfers_statement.sql
-- =============================================================================
-- The screens are in English and Swahili. What the database already carries:
--   churches.default_language               the church's language (part 2), used for
--                                           SMS and email wording (part 6) and the
--                                           member sign-up code (part 11)
--   notification_preferences.language       a giver's own choice for messages (part 6)
--   notification_templates.language         message wording per language (part 6)
--   ledger_accounts.name_local, funds.name_local, giving_categories.name_local ...
--                                           the church's own names in its language
-- What this part adds:
--   1. users.language: the language a user chose for the screens. NULL means
--      "follow the church I am working in".
--   2. set_my_language() and my_language(): a user sets and reads their own.
--   3. The languages a church or a user can have are 'en' and 'sw'. A further
--      language is added by a later part (both CHECKs and the screens' wording).
--   4. The built-in email wording in Swahili (part 6 had Swahili for SMS only).
--   5. Swahili names (name_local) for the standard giving categories and funds of
--      a church whose language is Swahili. Receipt messages and paper receipts
--      already print name_local where it is filled (parts 6 and 8), so a Swahili
--      church's givers read "Zaka" and "Sadaka", not "Tithe" and "Offering".
-- =============================================================================


-- =============================================================================
-- 1. THE USER'S OWN LANGUAGE
-- =============================================================================
ALTER TABLE users
    ADD COLUMN language text CONSTRAINT users_language_ck CHECK (language IN ('en', 'sw'));
COMMENT ON COLUMN users.language IS
    'The language this user chose for the screens; NULL follows the church''s default_language';

-- a church that was given no language, or one the screens do not have, works in English
UPDATE churches SET default_language = 'en' WHERE default_language NOT IN ('en', 'sw');
ALTER TABLE churches
    ADD CONSTRAINT churches_default_language_ck CHECK (default_language IN ('en', 'sw'));

-- A user chooses the language of their own screens. NULL goes back to
-- following the church. Nobody sets it for someone else: users_guard (part 24)
-- lets an Administrator change only another login's name, contact details and lock.
CREATE OR REPLACE FUNCTION set_my_language(p_language text) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE v_language text := nullif(lower(btrim(p_language)), '');
BEGIN
    IF current_app_user_id() IS NULL THEN RAISE EXCEPTION 'app.current_user_id is not set'; END IF;
    IF v_language IS NOT NULL AND v_language NOT IN ('en', 'sw') THEN
        RAISE EXCEPTION 'The screens are in English (en) and Swahili (sw) only';
    END IF;
    UPDATE users SET language = v_language WHERE id = current_app_user_id();
END $$;

-- The language to show this user's screens in: their own choice, else the
-- language of the church they are working in, else English.
CREATE OR REPLACE FUNCTION my_language() RETURNS text
LANGUAGE sql STABLE AS $$
    SELECT coalesce(
        (SELECT language FROM users WHERE id = current_app_user_id()),
        (SELECT default_language FROM churches WHERE id = current_church_id()),
        'en')
$$;


-- =============================================================================
-- 2. EMAIL WORDING IN SWAHILI
-- (render_notification falls back to English where a language has no wording,
-- so until now a Swahili church's emails went out in English.)
-- =============================================================================
INSERT INTO notification_templates (church_id, event_type, channel, language, audience, subject, body) VALUES
 (NULL, 'receipt_issued', 'email', 'sw', 'giver',   'Risiti yako {{receipt_number}} kutoka {{church_name}}',
  'Mpendwa {{giver_name}},\n\nAsante kwa uaminifu wako. Risiti {{receipt_number}} ya tarehe {{date}}:\n{{lines}}\nJumla: {{currency}} {{total}}\n\nOfisi ya Mhazini, {{church_name}}'),
 (NULL, 'receipt_issued', 'email', 'sw', 'contact', '{{giver_name}} ametoa {{church_name}}',
  'Mpendwa {{recipient_name}},\n\n{{giver_name}} ametoa {{currency}} {{total}} tarehe {{date}}:\n{{lines}}\nRisiti {{receipt_number}}.\n\nOfisi ya Mhazini, {{church_name}}'),
 (NULL, 'receipt_voided', 'email', 'sw', 'giver',   'Risiti {{receipt_number}} kutoka {{church_name}} imefutwa',
  'Mpendwa {{giver_name}},\n\nRisiti {{receipt_number}} ya tarehe {{date}} ya {{currency}} {{total}} imefutwa. Tafadhali wasiliana na mhazini kama hukutarajia.\n\nOfisi ya Mhazini, {{church_name}}'),
 (NULL, 'receipt_voided', 'email', 'sw', 'contact', 'Risiti ya {{giver_name}} kutoka {{church_name}} imefutwa',
  'Mpendwa {{recipient_name}},\n\nRisiti {{receipt_number}} ya {{giver_name}} ({{currency}} {{total}}) imefutwa.\n\nOfisi ya Mhazini, {{church_name}}');


-- =============================================================================
-- 3. SWAHILI NAMES FOR THE STANDARD GIVING AND FUNDS
-- setup_church (part 21) gives every church the same giving categories and
-- funds, named in English, with name_local empty. Messages and paper receipts
-- print coalesce(name_local, name). For a church whose language is Swahili the
-- standard ones now get their Swahili name, when the church is set up and when
-- its language is changed to Swahili. A name the church wrote itself is never
-- replaced, and a church can change any of these afterwards.
-- =============================================================================
CREATE OR REPLACE FUNCTION standard_local_name(p_language text, p_what text, p_code text) RETURNS text
LANGUAGE sql IMMUTABLE AS $$
    SELECT CASE WHEN p_language = 'sw' THEN
        CASE p_what || ':' || p_code
            WHEN 'giving:TITHE'    THEN 'Zaka'
            WHEN 'giving:COMBINED' THEN 'Sadaka ya pamoja'
            WHEN 'giving:BUDGET'   THEN 'Sadaka ya bajeti ya kanisa'
            WHEN 'giving:SS'       THEN 'Sadaka ya Shule ya Sabato'
            WHEN 'giving:CAMP'     THEN 'Sadaka ya makambi'
            WHEN 'giving:BUILDING' THEN 'Mfuko wa ujenzi'
            WHEN 'giving:WELFARE'  THEN 'Huduma za jamii / Dorkasi'
            WHEN 'fund:TITHE'      THEN 'Zaka'
            WHEN 'fund:CONF_OFF'   THEN 'Sadaka za Konferensi'
            WHEN 'fund:CAMP'       THEN 'Sadaka ya makambi'
            WHEN 'fund:LOCAL'      THEN 'Bajeti ya kanisa mahalia'
            WHEN 'fund:SS_LOCAL'   THEN 'Shule ya Sabato (kanisa mahalia)'
            WHEN 'fund:BUILDING'   THEN 'Mfuko wa ujenzi'
            WHEN 'fund:WELFARE'    THEN 'Huduma za jamii / Dorkasi'
        END
    END
$$;

-- a new giving category or fund of a Swahili church
CREATE OR REPLACE FUNCTION local_name_default() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.name_local IS NULL THEN
        NEW.name_local := standard_local_name(
            (SELECT default_language FROM churches WHERE id = NEW.church_id), TG_ARGV[0], NEW.code);
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_giving_categories_local_name BEFORE INSERT ON giving_categories
    FOR EACH ROW EXECUTE FUNCTION local_name_default('giving');
CREATE TRIGGER trg_funds_local_name BEFORE INSERT ON funds
    FOR EACH ROW EXECUTE FUNCTION local_name_default('fund');

-- a church whose language becomes Swahili: fill the names that are still empty
CREATE OR REPLACE FUNCTION fill_local_names(p_church_id uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE v_language text := (SELECT default_language FROM churches WHERE id = p_church_id);
BEGIN
    UPDATE giving_categories SET name_local = standard_local_name(v_language, 'giving', code)
     WHERE church_id = p_church_id AND name_local IS NULL AND standard_local_name(v_language, 'giving', code) IS NOT NULL;
    UPDATE funds SET name_local = standard_local_name(v_language, 'fund', code)
     WHERE church_id = p_church_id AND name_local IS NULL AND standard_local_name(v_language, 'fund', code) IS NOT NULL;
END $$;

-- (the names are filled by the database itself, whoever changed the language: the
-- Administrator under Church settings, or the platform admin)
CREATE OR REPLACE FUNCTION churches_language_changed() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
BEGIN
    PERFORM fill_local_names(NEW.id);
    RETURN NULL;
END $$;
CREATE TRIGGER trg_churches_language_changed AFTER UPDATE OF default_language ON churches
    FOR EACH ROW WHEN (NEW.default_language IS DISTINCT FROM OLD.default_language)
    EXECUTE FUNCTION churches_language_changed();

-- the churches that are Swahili today
SELECT fill_local_names(id) FROM churches WHERE default_language = 'sw';


-- =============================================================================
-- 4. GRANTS
-- =============================================================================
REVOKE EXECUTE ON FUNCTION set_my_language(text), my_language(), standard_local_name(text, text, text),
    local_name_default(), fill_local_names(uuid), churches_language_changed() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION set_my_language(text), my_language(), standard_local_name(text, text, text) TO app_user;
