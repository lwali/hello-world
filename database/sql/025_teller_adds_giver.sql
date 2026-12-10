-- =============================================================================
-- SDA Church Treasury App — Part 25: a teller adds a new giver at the desk.
-- Target: PostgreSQL 14+ (tested on 16). Run after 024.
--
-- Decided 10 December 2026. Since part 24 adding a person needs
-- 'members.manage', which tellers do not hold, so a teller could not issue a
-- receipt to someone who is not on record yet. Now:
--   * add_giver(first name, last name [, mobile phone, gender, note]) lets a
--     user with 'receipts.create' add that person and returns their id, ready
--     for the receipt. Nothing else about people is opened to tellers.
--   * A person added this way is a visitor until the Clerk says otherwise:
--     status non_member, and people.is_provisional is true, with who added
--     them and when. They are active, so the people search finds them and
--     receipts and messages work as for anyone.
--   * The Clerk ('members.manage') checks the details, completes them, and
--     confirms the person with confirm_person(), which clears the mark. If the
--     visitor turns out to be on record already, the Clerk sorts that out;
--     a receipt already issued stays as it is.
--   * To keep the same person from being added twice at the desk, add_giver
--     refuses a mobile phone number that an active person already has and
--     says whose it is, so the teller picks that person instead.
-- =============================================================================

ALTER TABLE people
    ADD COLUMN is_provisional   boolean NOT NULL DEFAULT false,
    ADD COLUMN provisional_by   uuid REFERENCES users(id),
    ADD COLUMN provisional_at   timestamptz;
COMMENT ON COLUMN people.is_provisional IS
    'Added at the teller''s desk as a visitor (add_giver); the Clerk checks the details and confirms with confirm_person()';
CREATE INDEX people_church_provisional_idx ON people (church_id) WHERE is_provisional;

-- The mark is set by add_giver and cleared by the Clerk; nobody sets it by hand.
CREATE OR REPLACE FUNCTION people_provisional_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NOT app_is_acting() THEN RETURN NEW; END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.is_provisional THEN
            RAISE EXCEPTION 'A person is marked as added at the desk only by add_giver';
        END IF;
    ELSIF NEW.is_provisional AND NOT OLD.is_provisional THEN
        RAISE EXCEPTION 'A person is marked as added at the desk only by add_giver';
    ELSIF (NEW.provisional_by, NEW.provisional_at) IS DISTINCT FROM (OLD.provisional_by, OLD.provisional_at) THEN
        RAISE EXCEPTION 'Who added a person at the desk, and when, is kept by the database';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_people_provisional_guard BEFORE INSERT OR UPDATE ON people
    FOR EACH ROW EXECUTE FUNCTION people_provisional_guard();

-- A teller adds a giver who is not on record. Returns the new person's id.
CREATE OR REPLACE FUNCTION add_giver(p_first_name text, p_last_name text,
                                     p_phone_mobile text DEFAULT NULL,
                                     p_gender gender_type DEFAULT NULL,
                                     p_note text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE v_id uuid; v_phone text := nullif(btrim(p_phone_mobile), ''); v_there people;
BEGIN
    IF current_church_id() IS NULL THEN RAISE EXCEPTION 'app.current_church_id is not set'; END IF;
    PERFORM require_church_access();
    IF NOT (has_permission('receipts.create') OR has_permission('members.manage')) THEN
        RAISE EXCEPTION 'You do not have permission to add a new giver (receipts.create)'
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    IF nullif(btrim(p_first_name), '') IS NULL OR nullif(btrim(p_last_name), '') IS NULL THEN
        RAISE EXCEPTION 'Give the first name and the last name of the giver';
    END IF;
    IF v_phone IS NOT NULL THEN
        IF length(coalesce(phone_key(v_phone), '')) < 9 THEN
            RAISE EXCEPTION 'The mobile phone number % is too short', v_phone;
        END IF;
        SELECT * INTO v_there FROM people p
         WHERE p.church_id = current_church_id() AND p.is_active
           AND p.phone_digits LIKE '%' || phone_key(v_phone) || '%'
           AND phone_key(v_phone) IN (phone_key(p.phone_mobile), phone_key(p.phone_alt))
         ORDER BY p.created_at LIMIT 1;
        IF v_there.id IS NOT NULL THEN
            RAISE EXCEPTION '% % is already on record with that phone number; choose them instead',
                v_there.first_name, v_there.last_name;
        END IF;
    END IF;

    INSERT INTO people (church_id, first_name, last_name, phone_mobile, gender, notes, membership_status,
                        is_provisional, provisional_by, provisional_at)
    VALUES (current_church_id(), btrim(p_first_name), btrim(p_last_name), v_phone, p_gender,
            nullif(btrim(p_note), ''), 'non_member', true, current_app_user_id(), now())
    RETURNING id INTO v_id;
    RETURN v_id;
END $$;

-- The Clerk has checked the person: they are an ordinary record from now on.
-- (Their standing changes as for anyone, by a membership event.)
CREATE OR REPLACE FUNCTION confirm_person(p_person_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM require_permission('members.manage', 'confirm a person added at the desk');
    UPDATE people SET is_provisional = false
     WHERE id = p_person_id AND church_id = current_church_id() AND is_provisional;
    IF NOT FOUND THEN RAISE EXCEPTION 'That person is not waiting to be confirmed'; END IF;
END $$;

-- The Clerk's list: who was added at the desk, by whom, and what they have given since.
CREATE VIEW v_people_to_confirm WITH (security_invoker = true) AS
SELECT p.church_id, p.id AS person_id, p.first_name, p.last_name, p.phone_mobile, p.gender, p.notes,
       p.provisional_at, p.provisional_by, u.full_name AS added_by_name,
       (SELECT count(*) FROM receipts r WHERE r.church_id = p.church_id AND r.person_id = p.id
           AND r.status IN ('issued', 'void_requested')) AS receipts
FROM people p
LEFT JOIN users u ON u.id = p.provisional_by
WHERE p.is_provisional;

REVOKE EXECUTE ON FUNCTION people_provisional_guard() FROM PUBLIC;
REVOKE EXECUTE ON FUNCTION add_giver(text, text, text, gender_type, text), confirm_person(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION add_giver(text, text, text, gender_type, text), confirm_person(uuid) TO app_user;
GRANT SELECT ON v_people_to_confirm TO app_user;
