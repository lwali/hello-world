-- =============================================================================
-- SDA Church Treasury App — Part 42: a member transfers to another church on
-- the platform (decision 8, finding 14 of the process flow review).
-- Target: PostgreSQL 14+ (tested on 16). Run after 041.
--
-- Part 1 made the table (membership_transfers, readable by the sending and the
-- receiving church) and part 20 the 'transfer in' and 'transfer out' membership
-- events, but no step used the table: a Clerk typed "transfer out" with the
-- other church's name, and the other church typed the person in again. That
-- stays the way for a church that is NOT on the platform. For two churches on
-- the platform this part adds the transfer itself.
--
-- 1. THE STEPS, AS THE CHURCH MANUAL HAS THEM. A transfer is between two
--    churches and each does its own part; nobody acts for the other church.
--      request_transfer_in(from church, name, phone, date of birth, notes)
--          the RECEIVING church asks for the letter. It cannot see the other
--          church's people, so it names the person in words.
--      request_transfer_out(person, to church, notes)
--          or the SENDING church starts it for one of its own people.
--      grant_transfer_letter(transfer, person, board vote, church vote, notes)
--          the sending church grants the letter. For a request that came from
--          the other church it first says which of its people this is.
--      accept_transfer(transfer, church vote, existing person, member number)
--          the receiving church accepts. Only now does the member move.
--      decline_transfer(transfer, reason)
--          the church whose turn it is says no: the sending church to a
--          request, the receiving church to a letter.
--      cancel_transfer(transfer, reason)
--          the church that asked takes its request back, or the sending church
--          takes its letter back before it is accepted.
--    Every step needs 'members.manage' in the church that takes it. Until the
--    receiving church accepts, the person is a full member of the sending
--    church and nothing about them has changed anywhere.
--
-- 2. WHAT MOVES WHEN THE TRANSFER IS ACCEPTED. In one step:
--      * the receiving church gets its own record of the person (names, date
--        of birth, gender, marital status, phones, email, address, occupation,
--        the paper-receipt choice, their other phones and emails, how they
--        chose to get receipt messages) and, for a baptised member, the dates
--        of baptism or profession of faith. Or the Clerk points at a record
--        the receiving church already has (a visitor who gave, a member coming
--        back) and only its empty fields are filled;
--      * the receiving church records 'transfer in' and the sending church
--        'transfer out', each naming the other church and the transfer, so the
--        person is a member here and 'transferred out' there. A person who was
--        not a baptised member (a child moving with the family) stays a
--        non-member in the new church;
--      * family: parents, children and spouses who already moved between the
--        same two churches are linked again in the receiving church, and the
--        person joins the household those relatives are in there, or a new
--        household with the old one's name and address;
--      * the member app: the person's login now opens the receiving church;
--      * in the sending church the person's places in groups end that day.
--    What does NOT move: the member number (the receiving church gives its
--    own), the sending church's notes, and every money record. Receipts,
--    statements and pledges are the sending church's books; they stay there
--    under the person's old record, which is kept as 'transferred out'. The
--    sending church still prints the statement. An open pledge is not
--    cancelled; v_membership_transfers shows it to the sending church before
--    the letter is granted.
--
-- 3. NO DIRECT WRITES. membership_transfers is written by these steps only.
--    v_membership_transfers is each church's list: 'in' and 'out', whose turn
--    it is, and for the sending church the open pledges.
--    transfer_churches() lists the other active churches on the platform:
--    name, place and conference, nothing else.
--
-- Not here: telling the member by SMS, and a member asking for a transfer in
-- the member app.
-- =============================================================================

-- =============================================================================
-- 1. THE TABLE
-- =============================================================================
ALTER TABLE membership_transfers
    ADD COLUMN started_by_church_id    uuid REFERENCES churches(id),
    ADD COLUMN person_name             text,
    ADD COLUMN person_phone            text,
    ADD COLUMN person_date_of_birth    date,
    ADD COLUMN requested_by            uuid REFERENCES users(id),
    ADD COLUMN letter_board_vote_date  date,
    ADD COLUMN letter_church_vote_date date,
    ADD COLUMN letter_by               uuid REFERENCES users(id),
    ADD COLUMN accepted_vote_date      date,
    ADD COLUMN accepted_by             uuid REFERENCES users(id),
    ADD COLUMN closed_reason           text,          -- why it was declined or cancelled
    ADD COLUMN closed_by               uuid REFERENCES users(id),
    ADD COLUMN closed_by_church_id     uuid REFERENCES churches(id),
    ADD COLUMN closed_at               timestamptz,
    ADD COLUMN moved                   jsonb;         -- what the acceptance carried over, for the screen

UPDATE membership_transfers t
   SET person_name = coalesce((SELECT trim(p.first_name || ' ' || p.last_name) FROM people p
                               WHERE p.id = coalesce(t.from_person_id, t.to_person_id)), 'Not named'),
       started_by_church_id = coalesce(t.from_church_id, t.to_church_id)
 WHERE person_name IS NULL;
ALTER TABLE membership_transfers ALTER COLUMN person_name SET NOT NULL;

-- one transfer under way per person
CREATE UNIQUE INDEX membership_transfers_one_open
    ON membership_transfers (from_church_id, from_person_id)
    WHERE status IN ('requested', 'letter_sent') AND from_person_id IS NOT NULL;

REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON membership_transfers FROM app_user;


-- =============================================================================
-- 2. THE OTHER CHURCHES ON THE PLATFORM
-- =============================================================================
CREATE OR REPLACE FUNCTION transfer_churches()
RETURNS TABLE (church_id uuid, church_name text, place text, conference_name text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT c.id, c.name, nullif(concat_ws(', ', c.city, c.region), ''), o.name
    FROM churches c
    LEFT JOIN organizations o ON o.id = c.conference_id
    WHERE c.is_active AND c.id <> current_church_id()
      AND (has_permission('members.manage') OR has_permission('members.view'))
    ORDER BY c.name
$$;

-- shared checks
CREATE OR REPLACE FUNCTION transfer_other_church(p_church_id uuid) RETURNS text
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public AS $$
DECLARE v_name text;
BEGIN
    IF p_church_id IS NULL OR p_church_id = current_church_id() THEN
        RAISE EXCEPTION 'Choose the other church';
    END IF;
    SELECT name INTO v_name FROM churches WHERE id = p_church_id AND is_active;
    IF v_name IS NULL THEN
        RAISE EXCEPTION 'That church is not on the platform; record the transfer as a membership event with the church''s name instead';
    END IF;
    RETURN v_name;
END $$;

CREATE OR REPLACE FUNCTION transfer_person_check(p_person_id uuid, p_transfer_id uuid DEFAULT NULL) RETURNS people
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public AS $$
DECLARE p people;
BEGIN
    SELECT * INTO p FROM people WHERE id = p_person_id AND church_id = current_church_id();
    IF p.id IS NULL THEN RAISE EXCEPTION 'Person % is not in this church', p_person_id; END IF;
    IF NOT p.is_active THEN
        RAISE EXCEPTION 'This person is archived, deceased, transferred out or removed';
    END IF;
    IF EXISTS (SELECT 1 FROM membership_transfers t
               WHERE t.from_church_id = current_church_id() AND t.from_person_id = p_person_id
                 AND t.status IN ('requested', 'letter_sent')
                 AND t.id IS DISTINCT FROM p_transfer_id) THEN
        RAISE EXCEPTION '% % already has a transfer under way', p.first_name, p.last_name;
    END IF;
    RETURN p;
END $$;


-- =============================================================================
-- 3. ASKING
-- =============================================================================
CREATE OR REPLACE FUNCTION request_transfer_out(p_person_id uuid, p_to_church_id uuid, p_notes text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE v_id uuid; p people; v_to text; v_me text;
BEGIN
    PERFORM require_permission('members.manage', 'start a membership transfer');
    PERFORM require_church_access();
    v_to := transfer_other_church(p_to_church_id);
    p := transfer_person_check(p_person_id);
    SELECT name INTO v_me FROM churches WHERE id = current_church_id();
    INSERT INTO membership_transfers (from_church_id, from_church_name, from_person_id, to_church_id, to_church_name,
                                      status, requested_date, notes, started_by_church_id, requested_by,
                                      person_name, person_phone, person_date_of_birth)
    VALUES (current_church_id(), v_me, p.id, p_to_church_id, v_to,
            'requested', church_today(), nullif(btrim(p_notes), ''), current_church_id(), current_app_user_id(),
            trim(concat_ws(' ', p.first_name, p.middle_name, p.last_name)), p.phone_mobile, p.date_of_birth)
    RETURNING id INTO v_id;
    RETURN v_id;
END $$;

CREATE OR REPLACE FUNCTION request_transfer_in(p_from_church_id uuid, p_person_name text, p_person_phone text DEFAULT NULL,
                                               p_date_of_birth date DEFAULT NULL, p_notes text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE v_id uuid; v_from text; v_me text;
BEGIN
    PERFORM require_permission('members.manage', 'start a membership transfer');
    PERFORM require_church_access();
    v_from := transfer_other_church(p_from_church_id);
    IF nullif(btrim(p_person_name), '') IS NULL THEN
        RAISE EXCEPTION 'Give the name of the member, as the other church knows them';
    END IF;
    IF p_date_of_birth > church_today() THEN
        RAISE EXCEPTION 'The date of birth cannot be in the future';
    END IF;
    SELECT name INTO v_me FROM churches WHERE id = current_church_id();
    INSERT INTO membership_transfers (from_church_id, from_church_name, to_church_id, to_church_name,
                                      status, requested_date, notes, started_by_church_id, requested_by,
                                      person_name, person_phone, person_date_of_birth)
    VALUES (p_from_church_id, v_from, current_church_id(), v_me,
            'requested', church_today(), nullif(btrim(p_notes), ''), current_church_id(), current_app_user_id(),
            btrim(p_person_name), nullif(btrim(p_person_phone), ''), p_date_of_birth)
    RETURNING id INTO v_id;
    RETURN v_id;
END $$;


-- =============================================================================
-- 4. THE LETTER (the sending church)
-- =============================================================================
CREATE OR REPLACE FUNCTION grant_transfer_letter(p_transfer_id uuid, p_person_id uuid DEFAULT NULL,
                                                 p_board_vote_date date DEFAULT NULL,
                                                 p_church_vote_date date DEFAULT NULL, p_notes text DEFAULT NULL)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE t membership_transfers; p people;
BEGIN
    PERFORM require_permission('members.manage', 'grant a transfer letter');
    PERFORM require_church_access();
    SELECT * INTO t FROM membership_transfers WHERE id = p_transfer_id AND from_church_id = current_church_id() FOR UPDATE;
    IF t.id IS NULL THEN RAISE EXCEPTION 'That is not a transfer out of this church'; END IF;
    IF t.status <> 'requested' THEN
        RAISE EXCEPTION 'A letter is granted only for a transfer that is still asked for; this one is %', replace(t.status::text, '_', ' ');
    END IF;
    IF coalesce(t.from_person_id, p_person_id) IS NULL THEN
        RAISE EXCEPTION 'Say which person on your records this is before granting the letter';
    END IF;
    p := transfer_person_check(coalesce(t.from_person_id, p_person_id), t.id);
    IF p_board_vote_date > church_today() OR p_church_vote_date > church_today() THEN
        RAISE EXCEPTION 'A vote date cannot be in the future';
    END IF;
    UPDATE membership_transfers
       SET from_person_id = p.id, status = 'letter_sent', letter_sent_date = church_today(),
           letter_board_vote_date = p_board_vote_date, letter_church_vote_date = p_church_vote_date,
           letter_by = current_app_user_id(),
           person_name = trim(concat_ws(' ', p.first_name, p.middle_name, p.last_name)),
           person_phone = coalesce(p.phone_mobile, person_phone),
           person_date_of_birth = coalesce(p.date_of_birth, person_date_of_birth),
           notes = nullif(concat_ws(E'\n', notes, nullif(btrim(p_notes), '')), '')
     WHERE id = t.id;
END $$;


-- =============================================================================
-- 5. NO, AND TAKING IT BACK
-- =============================================================================
CREATE OR REPLACE FUNCTION close_transfer(p_transfer_id uuid, p_reason text, p_decline boolean) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE t membership_transfers; v_me uuid := current_church_id();
BEGIN
    PERFORM require_permission('members.manage', CASE WHEN p_decline THEN 'decline a membership transfer'
                                                      ELSE 'cancel a membership transfer' END);
    PERFORM require_church_access();
    SELECT * INTO t FROM membership_transfers
     WHERE id = p_transfer_id AND v_me IN (from_church_id, to_church_id) FOR UPDATE;
    IF t.id IS NULL THEN RAISE EXCEPTION 'That transfer is not this church''s'; END IF;
    IF t.status NOT IN ('requested', 'letter_sent') THEN
        RAISE EXCEPTION 'This transfer is already closed (%)', replace(t.status::text, '_', ' ');
    END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN
        RAISE EXCEPTION 'Give the reason, so the other church knows';
    END IF;
    IF p_decline THEN
        IF NOT ((t.status = 'requested' AND v_me = t.from_church_id) OR (t.status = 'letter_sent' AND v_me = t.to_church_id)) THEN
            RAISE EXCEPTION 'It is the other church''s turn on this transfer; you can only wait or take your own part back';
        END IF;
    ELSIF NOT ((t.status = 'requested' AND v_me = t.started_by_church_id) OR (t.status = 'letter_sent' AND v_me = t.from_church_id)) THEN
        RAISE EXCEPTION 'A request is taken back by the church that made it, and a letter by the church that granted it';
    END IF;
    UPDATE membership_transfers
       SET status = CASE WHEN p_decline THEN 'rejected' ELSE 'cancelled' END::transfer_status_type,
           closed_reason = btrim(p_reason), closed_by = current_app_user_id(), closed_by_church_id = v_me, closed_at = now()
     WHERE id = t.id;
END $$;

CREATE OR REPLACE FUNCTION decline_transfer(p_transfer_id uuid, p_reason text) RETURNS void
LANGUAGE sql SECURITY DEFINER SET search_path = public AS $$ SELECT close_transfer(p_transfer_id, p_reason, true) $$;

CREATE OR REPLACE FUNCTION cancel_transfer(p_transfer_id uuid, p_reason text) RETURNS void
LANGUAGE sql SECURITY DEFINER SET search_path = public AS $$ SELECT close_transfer(p_transfer_id, p_reason, false) $$;


-- =============================================================================
-- 6. ACCEPTING (the receiving church): the member moves
-- =============================================================================
-- People who already moved from one church to the other, and are still active
-- there: their old record and their new one.
CREATE OR REPLACE FUNCTION transfer_moved(p_from_church_id uuid, p_to_church_id uuid, p_except uuid)
RETURNS TABLE (old_id uuid, new_id uuid)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT DISTINCT ON (m.from_person_id) m.from_person_id, m.to_person_id
    FROM membership_transfers m
    JOIN people np ON np.church_id = p_to_church_id AND np.id = m.to_person_id AND np.is_active
    WHERE m.from_church_id = p_from_church_id AND m.to_church_id = p_to_church_id AND m.status = 'accepted'
      AND m.from_person_id IS NOT NULL AND m.to_person_id IS NOT NULL AND m.to_person_id <> p_except
    ORDER BY m.from_person_id, m.accepted_date DESC, m.updated_at DESC
$$;

CREATE OR REPLACE FUNCTION accept_transfer(p_transfer_id uuid, p_church_vote_date date DEFAULT NULL,
                                           p_existing_person_id uuid DEFAULT NULL, p_member_number text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    t membership_transfers; src people; dst people;
    v_me uuid := current_church_id(); v_today date := church_today();
    v_new uuid; v_number text := nullif(btrim(p_member_number), '');
    v_links int := 0; v_n int; v_groups int; v_login boolean := false; v_household text := 'none';
    hm household_members; h households; v_hh uuid;
BEGIN
    PERFORM require_permission('members.manage', 'accept a membership transfer');
    PERFORM require_church_access();
    SELECT * INTO t FROM membership_transfers WHERE id = p_transfer_id AND to_church_id = v_me FOR UPDATE;
    IF t.id IS NULL THEN RAISE EXCEPTION 'That is not a transfer into this church'; END IF;
    IF t.status <> 'letter_sent' THEN
        RAISE EXCEPTION 'A transfer is accepted once the other church has granted the letter; this one is %', replace(t.status::text, '_', ' ');
    END IF;
    IF p_church_vote_date > v_today THEN RAISE EXCEPTION 'A vote date cannot be in the future'; END IF;

    SELECT * INTO src FROM people WHERE church_id = t.from_church_id AND id = t.from_person_id FOR UPDATE;
    IF src.id IS NULL OR NOT src.is_active THEN
        RAISE EXCEPTION 'The other church no longer has this person as an active member; ask them to check their records';
    END IF;
    IF v_number IS NOT NULL AND EXISTS (SELECT 1 FROM people WHERE church_id = v_me AND member_number = v_number
                                          AND id IS DISTINCT FROM p_existing_person_id) THEN
        RAISE EXCEPTION 'Member number % is already used in this church', v_number;
    END IF;

    -- ---- the person's record in this church ------------------------------------
    IF p_existing_person_id IS NOT NULL THEN
        SELECT * INTO dst FROM people WHERE church_id = v_me AND id = p_existing_person_id FOR UPDATE;
        IF dst.id IS NULL THEN RAISE EXCEPTION 'Person % is not in this church', p_existing_person_id; END IF;
        IF dst.is_archived OR dst.date_of_death IS NOT NULL OR dst.membership_status = 'deceased' THEN
            RAISE EXCEPTION 'The record you chose is archived or of someone who died; choose another or let a new record be made';
        END IF;
        IF dst.membership_status = 'member' THEN
            RAISE EXCEPTION '% % is already a member of this church', dst.first_name, dst.last_name;
        END IF;
        v_new := dst.id;
        UPDATE people SET
            member_number  = coalesce(v_number, member_number),
            title          = coalesce(title, src.title),
            middle_name    = coalesce(middle_name, src.middle_name),
            maiden_name    = coalesce(maiden_name, src.maiden_name),
            preferred_name = coalesce(preferred_name, src.preferred_name),
            gender         = coalesce(gender, src.gender),
            date_of_birth  = coalesce(date_of_birth, src.date_of_birth),
            marital_status = coalesce(marital_status, src.marital_status),
            email          = coalesce(email, src.email),
            phone_mobile   = coalesce(phone_mobile, src.phone_mobile),
            phone_alt      = coalesce(phone_alt, src.phone_alt),
            address_line1  = coalesce(address_line1, src.address_line1),
            address_line2  = coalesce(address_line2, src.address_line2),
            city           = coalesce(city, src.city),
            region         = coalesce(region, src.region),
            postal_code    = coalesce(postal_code, src.postal_code),
            country_code   = coalesce(country_code, src.country_code),
            occupation     = coalesce(occupation, src.occupation)
         WHERE id = v_new;
        IF dst.membership_status <> 'non_member' AND src.membership_status <> 'member' THEN
            -- somebody coming back who is not a baptised member: no event makes that status
            PERFORM set_config('app.membership_event', 'on', true);
            UPDATE people SET membership_status = 'non_member' WHERE id = v_new;
            PERFORM set_config('app.membership_event', 'off', true);
        END IF;
    ELSE
        INSERT INTO people (church_id, member_number, title, first_name, middle_name, last_name, maiden_name,
                            preferred_name, gender, date_of_birth, marital_status, membership_status, email,
                            phone_mobile, phone_alt, address_line1, address_line2, city, region, postal_code,
                            country_code, occupation, wants_paper_receipt)
        VALUES (v_me, v_number, src.title, src.first_name, src.middle_name, src.last_name, src.maiden_name,
                src.preferred_name, src.gender, src.date_of_birth, src.marital_status, 'non_member', src.email,
                src.phone_mobile, src.phone_alt, src.address_line1, src.address_line2, src.city, src.region,
                src.postal_code, src.country_code, src.occupation, src.wants_paper_receipt)
        RETURNING id INTO v_new;
    END IF;

    -- ---- membership: when they were baptised, then the transfer itself ---------
    IF src.membership_status = 'member' THEN
        INSERT INTO membership_events (church_id, person_id, event_type, event_date, officiated_by, place,
                                       other_church_name, other_church_id, notes)
        SELECT v_me, v_new, e.event_type, e.event_date, e.officiated_by, e.place, t.from_church_name, t.from_church_id,
               'Carried over with the transfer'
        FROM membership_events e
        WHERE e.church_id = src.church_id AND e.person_id = src.id
          AND e.event_type IN ('baptism', 'profession_of_faith') AND e.event_date <= v_today
          AND NOT EXISTS (SELECT 1 FROM membership_events x WHERE x.church_id = v_me AND x.person_id = v_new
                            AND x.event_type = e.event_type AND x.event_date = e.event_date)
        ORDER BY e.event_date;

        INSERT INTO membership_events (church_id, person_id, event_type, event_date, business_vote_date,
                                       other_church_name, other_church_id, transfer_id)
        VALUES (v_me, v_new, 'transfer_in', v_today, p_church_vote_date, t.from_church_name, t.from_church_id, t.id);
        IF (SELECT membership_status FROM people WHERE id = v_new) <> 'member' THEN
            PERFORM set_config('app.membership_event', 'on', true);     -- a later-dated event was on the record
            UPDATE people SET membership_status = 'member' WHERE id = v_new;
            PERFORM set_config('app.membership_event', 'off', true);
        END IF;
    END IF;

    INSERT INTO membership_events (church_id, person_id, event_type, event_date, board_vote_date, business_vote_date,
                                   other_church_name, other_church_id, transfer_id, recorded_by)
    VALUES (src.church_id, src.id, 'transfer_out', v_today, t.letter_board_vote_date, t.letter_church_vote_date,
            t.to_church_name, t.to_church_id, t.id, coalesce(t.letter_by, current_app_user_id()));
    IF (SELECT membership_status FROM people WHERE id = src.id) <> 'transferred_out' THEN
        PERFORM set_config('app.membership_event', 'on', true);
        UPDATE people SET membership_status = 'transferred_out' WHERE id = src.id;
        PERFORM set_config('app.membership_event', 'off', true);
    END IF;

    -- ---- phones and emails, and how receipt messages come -----------------------
    INSERT INTO contact_points (church_id, person_id, channel, address, label, is_primary, verified_at, opted_out_at)
    SELECT v_me, v_new, c.channel, c.address, c.label,
           c.is_primary AND NOT EXISTS (SELECT 1 FROM contact_points x WHERE x.church_id = v_me AND x.person_id = v_new
                                          AND x.channel = c.channel AND x.is_primary),
           c.verified_at, c.opted_out_at
    FROM contact_points c
    WHERE c.church_id = src.church_id AND c.person_id = src.id
    ON CONFLICT (church_id, person_id, channel, address) DO NOTHING;

    INSERT INTO notification_preferences (church_id, person_id, event_type, channel, enabled, language)
    SELECT v_me, v_new, n.event_type, n.channel, n.enabled, n.language
    FROM notification_preferences n
    WHERE n.church_id = src.church_id AND n.person_id = src.id
    ON CONFLICT (church_id, person_id, event_type, channel) DO NOTHING;

    -- ---- family who already moved between the same two churches -----------------
    INSERT INTO parent_child (church_id, parent_id, child_id, relationship_type, start_date, end_date, notes)
    SELECT v_me, v_new, mv.new_id, pc.relationship_type, pc.start_date, pc.end_date, pc.notes
    FROM parent_child pc JOIN transfer_moved(t.from_church_id, v_me, v_new) mv ON mv.old_id = pc.child_id
    WHERE pc.church_id = src.church_id AND pc.parent_id = src.id
    UNION ALL
    SELECT v_me, mv.new_id, v_new, pc.relationship_type, pc.start_date, pc.end_date, pc.notes
    FROM parent_child pc JOIN transfer_moved(t.from_church_id, v_me, v_new) mv ON mv.old_id = pc.parent_id
    WHERE pc.church_id = src.church_id AND pc.child_id = src.id
    ON CONFLICT (church_id, parent_id, child_id) DO NOTHING;
    GET DIAGNOSTICS v_n = ROW_COUNT; v_links := v_links + v_n;

    INSERT INTO marriages (church_id, spouse_a_id, spouse_b_id, marriage_date, place, officiated_by, end_date, end_reason, notes)
    SELECT v_me, least(v_new, mv.new_id), greatest(v_new, mv.new_id), m.marriage_date, m.place, m.officiated_by,
           m.end_date, m.end_reason, m.notes
    FROM marriages m
    JOIN transfer_moved(t.from_church_id, v_me, v_new) mv ON mv.old_id = CASE WHEN m.spouse_a_id = src.id THEN m.spouse_b_id ELSE m.spouse_a_id END
    WHERE m.church_id = src.church_id AND src.id IN (m.spouse_a_id, m.spouse_b_id)
      AND NOT EXISTS (SELECT 1 FROM marriages x WHERE x.church_id = v_me
                        AND x.spouse_a_id = least(v_new, mv.new_id) AND x.spouse_b_id = greatest(v_new, mv.new_id)
                        AND x.marriage_date IS NOT DISTINCT FROM m.marriage_date)
      -- a current marriage is not added beside another current one
      AND (m.end_date IS NOT NULL OR NOT EXISTS (SELECT 1 FROM marriages x WHERE x.church_id = v_me AND x.end_date IS NULL
                        AND (v_new IN (x.spouse_a_id, x.spouse_b_id) OR mv.new_id IN (x.spouse_a_id, x.spouse_b_id))));
    GET DIAGNOSTICS v_n = ROW_COUNT; v_links := v_links + v_n;

    -- ---- household --------------------------------------------------------------
    SELECT * INTO hm FROM household_members
     WHERE church_id = src.church_id AND person_id = src.id AND is_primary AND end_date IS NULL;
    IF hm.household_id IS NOT NULL
       AND NOT EXISTS (SELECT 1 FROM household_members WHERE church_id = v_me AND person_id = v_new
                         AND is_primary AND end_date IS NULL) THEN
        SELECT * INTO h FROM households WHERE id = hm.household_id;
        -- the household the relatives from the same old household are in here
        SELECT nh.household_id INTO v_hh
        FROM household_members oh
        JOIN transfer_moved(t.from_church_id, v_me, v_new) mv ON mv.old_id = oh.person_id
        JOIN household_members nh ON nh.church_id = v_me AND nh.person_id = mv.new_id AND nh.is_primary AND nh.end_date IS NULL
        WHERE oh.church_id = src.church_id AND oh.household_id = hm.household_id AND oh.end_date IS NULL
        GROUP BY nh.household_id ORDER BY count(*) DESC LIMIT 1;
        IF v_hh IS NULL THEN
            INSERT INTO households (church_id, name, address_line1, address_line2, city, region, postal_code, country_code, phone)
            VALUES (v_me, h.name, h.address_line1, h.address_line2, h.city, h.region, h.postal_code, h.country_code, h.phone)
            RETURNING id INTO v_hh;
            v_household := 'new';
        ELSE
            v_household := 'joined';
        END IF;
        INSERT INTO household_members (church_id, household_id, person_id, role, is_primary, start_date)
        VALUES (v_me, v_hh, v_new, hm.role, true, v_today)
        ON CONFLICT (church_id, household_id, person_id) DO NOTHING;
        IF h.head_person_id = src.id THEN
            UPDATE households SET head_person_id = v_new WHERE id = v_hh AND head_person_id IS NULL;
        END IF;
    END IF;

    -- ---- groups in the sending church end ---------------------------------------
    UPDATE group_memberships SET end_date = greatest(v_today, start_date)
     WHERE church_id = src.church_id AND person_id = src.id AND end_date IS NULL;
    GET DIAGNOSTICS v_groups = ROW_COUNT;

    -- ---- the member app: the same login opens this church -----------------------
    INSERT INTO member_logins (church_id, user_id, person_id, granted_by, source)
    SELECT v_me, ml.user_id, v_new, current_app_user_id(), ml.source
    FROM member_logins ml
    JOIN users u ON u.id = ml.user_id AND u.is_active
    WHERE ml.church_id = src.church_id AND ml.person_id = src.id AND ml.status = 'active'
      AND NOT EXISTS (SELECT 1 FROM member_logins x WHERE x.church_id = v_me AND x.status <> 'revoked'
                        AND (x.user_id = ml.user_id OR x.person_id = v_new))
    LIMIT 1;
    v_login := FOUND;

    UPDATE membership_transfers
       SET status = 'accepted', to_person_id = v_new, accepted_date = v_today,
           accepted_vote_date = p_church_vote_date, accepted_by = current_app_user_id(),
           moved = jsonb_build_object('family_links', v_links, 'household', v_household, 'member_login', v_login,
                                      'groups_ended', v_groups, 'was_member', src.membership_status = 'member',
                                      'existing_record', p_existing_person_id IS NOT NULL)
     WHERE id = t.id;
    RETURN v_new;
END $$;


-- =============================================================================
-- 7. EACH CHURCH'S LIST
-- Owned by the schema owner (it reads the other church's name and, for the
-- sending church, its own pledges), so it filters on the current church itself.
-- =============================================================================
CREATE VIEW v_membership_transfers AS
SELECT t.id AS transfer_id,
       CASE WHEN t.from_church_id = current_church_id() THEN 'out' ELSE 'in' END AS direction,
       t.status,
       (t.status = 'requested'   AND t.from_church_id = current_church_id())
    OR (t.status = 'letter_sent' AND t.to_church_id   = current_church_id()) AS our_turn,
       t.started_by_church_id = current_church_id() AS started_by_us,
       t.person_name, t.person_phone, t.person_date_of_birth,
       CASE WHEN t.from_church_id = current_church_id() THEN t.from_person_id ELSE t.to_person_id END AS person_id,
       CASE WHEN t.from_church_id = current_church_id() THEN t.to_church_id   ELSE t.from_church_id END AS other_church_id,
       CASE WHEN t.from_church_id = current_church_id() THEN coalesce(oc.name, t.to_church_name)
            ELSE coalesce(oc.name, t.from_church_name) END AS other_church_name,
       t.requested_date, rb.full_name AS requested_by_name,
       t.letter_sent_date, t.letter_board_vote_date, t.letter_church_vote_date,
       t.accepted_date, t.accepted_vote_date,
       t.closed_reason, t.closed_at, t.closed_by_church_id = current_church_id() AS closed_by_us,
       t.notes, t.moved, t.created_at,
       -- for the sending church, before the letter: what stays behind
       CASE WHEN t.from_church_id = current_church_id() THEN
            (SELECT count(*) FROM pledges pl WHERE pl.church_id = t.from_church_id AND pl.person_id = t.from_person_id
                AND pl.status = 'active') END AS open_pledges,
       CASE WHEN t.from_church_id = current_church_id() THEN
            (SELECT coalesce(sum(pl.amount), 0) FROM pledges pl WHERE pl.church_id = t.from_church_id
                AND pl.person_id = t.from_person_id AND pl.status = 'active') END AS open_pledge_amount,
       sp.membership_status = 'member' AS is_baptised_member
FROM membership_transfers t
LEFT JOIN churches oc ON oc.id = CASE WHEN t.from_church_id = current_church_id() THEN t.to_church_id ELSE t.from_church_id END
LEFT JOIN users rb    ON rb.id = t.requested_by
LEFT JOIN people sp   ON sp.church_id = t.from_church_id AND sp.id = t.from_person_id
WHERE current_church_id() IN (t.from_church_id, t.to_church_id)
  AND (has_permission('members.view') OR has_permission('members.manage'));

-- how many transfers wait for this church (for the menu and the home page)
CREATE OR REPLACE FUNCTION transfers_waiting() RETURNS integer
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT count(*)::int FROM membership_transfers t
    WHERE has_permission('members.manage')
      AND ((t.status = 'requested'   AND t.from_church_id = current_church_id())
        OR (t.status = 'letter_sent' AND t.to_church_id   = current_church_id()))
$$;


-- =============================================================================
-- 8. GRANTS
-- =============================================================================
GRANT SELECT ON v_membership_transfers TO app_user;

REVOKE EXECUTE ON FUNCTION transfer_churches(), transfer_other_church(uuid), transfer_person_check(uuid, uuid), transfer_moved(uuid, uuid, uuid),
    request_transfer_out(uuid, uuid, text), request_transfer_in(uuid, text, text, date, text),
    grant_transfer_letter(uuid, uuid, date, date, text), close_transfer(uuid, text, boolean),
    decline_transfer(uuid, text), cancel_transfer(uuid, text),
    accept_transfer(uuid, date, uuid, text), transfers_waiting() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION transfer_churches(),
    request_transfer_out(uuid, uuid, text), request_transfer_in(uuid, text, text, date, text),
    grant_transfer_letter(uuid, uuid, date, date, text),
    decline_transfer(uuid, text), cancel_transfer(uuid, text),
    accept_transfer(uuid, date, uuid, text), transfers_waiting() TO app_user;
