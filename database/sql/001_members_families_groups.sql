-- =============================================================================
-- SDA Church Treasury App — Part 1: Churches (tenants), Members, Families, Groups
-- Target: PostgreSQL 14+ (tested on 16)
--
-- Tenancy approach
--   * Shared database, shared schema. Every tenant-owned table carries church_id.
--   * Child tables reference people/groups through COMPOSITE foreign keys
--     (church_id, id), so a row can never link records of two different churches.
--   * Row-Level Security (RLS) restricts every query to the church set for the
--     current connection/transaction:
--         SET app.current_church_id = '<church uuid>';      -- or SET LOCAL
--     The application should connect as the non-owner role "app_user"
--     (created at the bottom). Table owners / superusers bypass RLS, so use
--     them only for migrations and platform admin work.
--
-- Run order: this file is self-contained and idempotent-safe only on an empty DB.
-- =============================================================================

CREATE EXTENSION IF NOT EXISTS pgcrypto;   -- gen_random_uuid() (built-in on PG13+, harmless)
CREATE EXTENSION IF NOT EXISTS citext;     -- case-insensitive email
CREATE EXTENSION IF NOT EXISTS pg_trgm;    -- trigram matching for type-ahead people search
CREATE EXTENSION IF NOT EXISTS btree_gin;  -- lets one GIN index hold church_id + trigrams

-- -----------------------------------------------------------------------------
-- Helper: the church the current session is acting for (NULL if not set)
-- -----------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION current_church_id() RETURNS uuid
LANGUAGE sql STABLE AS $$
    SELECT NULLIF(current_setting('app.current_church_id', true), '')::uuid
$$;

-- Helper: keep updated_at current
CREATE OR REPLACE FUNCTION set_updated_at() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    NEW.updated_at := now();
    RETURN NEW;
END $$;

-- -----------------------------------------------------------------------------
-- Enumerations
-- -----------------------------------------------------------------------------
CREATE TYPE gender_type AS ENUM ('male', 'female');

CREATE TYPE marital_status_type AS ENUM
    ('single', 'married', 'widowed', 'divorced', 'separated');

-- Where the person stands on THIS church's books right now.
-- History lives in membership_events.
CREATE TYPE membership_status_type AS ENUM (
    'member',            -- baptized / profession of faith, on this church's roll
    'non_member',        -- child, interest, visitor, regular attender, non-SDA spouse
    'transferred_out',   -- letter granted, accepted by another church
    'removed',           -- removed by church vote (missing, apostasy, at own request)
    'deceased'
);

CREATE TYPE membership_event_type AS ENUM (
    'baptism',
    'profession_of_faith',
    'transfer_in',
    'transfer_out',
    'removal',
    'reinstatement',     -- rebaptism / re-admission
    'death'
);

CREATE TYPE transfer_status_type AS ENUM
    ('requested', 'letter_sent', 'accepted', 'rejected', 'cancelled');

CREATE TYPE parent_child_type AS ENUM
    ('biological', 'adoptive', 'step', 'foster', 'guardian');

CREATE TYPE marriage_end_reason_type AS ENUM
    ('death', 'divorce', 'annulment', 'separation');

CREATE TYPE household_role_type AS ENUM
    ('head', 'spouse', 'child', 'relative', 'other');


-- =============================================================================
-- 1. CHURCHES (the tenant)
-- =============================================================================
-- Conference / Union / Division hierarchy will be added later as an
-- "organizations" table; conference_id is reserved for that FK.
CREATE TABLE churches (
    id                uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    name              text        NOT NULL,
    code              text        NOT NULL UNIQUE,        -- short slug, e.g. 'nairobi-central'
    church_type       text        NOT NULL DEFAULT 'church'
                      CHECK (church_type IN ('church', 'company', 'group')),
    conference_id     uuid,                               -- FK added when hierarchy exists
    parent_church_id  uuid REFERENCES churches(id),       -- a company/branch under a mother church
    email             citext,
    phone             text,
    address_line1     text,
    address_line2     text,
    city              text,
    region            text,
    country_code      char(2),
    currency_code     char(3)     NOT NULL DEFAULT 'USD', -- for treasury later
    timezone          text        NOT NULL DEFAULT 'UTC',
    is_active         boolean     NOT NULL DEFAULT true,
    created_at        timestamptz NOT NULL DEFAULT now(),
    updated_at        timestamptz NOT NULL DEFAULT now()
);
CREATE TRIGGER trg_churches_updated BEFORE UPDATE ON churches
    FOR EACH ROW EXECUTE FUNCTION set_updated_at();


-- =============================================================================
-- 2. PEOPLE
-- Everyone the church tracks: baptized members AND non-members (children,
-- non-SDA spouses, interests). Family trees need all of them, and treasury
-- will later record tithes/offerings against any person.
-- =============================================================================
CREATE TABLE people (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id           uuid NOT NULL REFERENCES churches(id),
    member_number       text,                 -- church-assigned roll / envelope number
    title               text,                 -- Mr, Mrs, Dr, Pastor, Elder ...
    first_name          text NOT NULL,
    middle_name         text,
    last_name           text NOT NULL,
    maiden_name         text,
    preferred_name      text,
    gender              gender_type,
    date_of_birth       date,
    date_of_death       date,
    marital_status      marital_status_type,
    membership_status   membership_status_type NOT NULL DEFAULT 'non_member',
    email               citext,
    phone_mobile        text,
    phone_alt           text,
    address_line1       text,
    address_line2       text,
    city                text,
    region              text,
    postal_code         text,
    country_code        char(2),
    occupation          text,
    photo_url           text,
    notes               text,
    is_archived         boolean     NOT NULL DEFAULT false,   -- soft delete
    created_at          timestamptz NOT NULL DEFAULT now(),
    updated_at          timestamptz NOT NULL DEFAULT now(),

    -- Type-ahead search (see search_people below). Kept by the database, never written.
    -- All names plus the member number, lower-cased, in one string.
    search_text         text GENERATED ALWAYS AS (lower(
                            coalesce(first_name, '')     || ' ' || coalesce(middle_name, '')    || ' ' ||
                            coalesce(last_name, '')      || ' ' || coalesce(preferred_name, '') || ' ' ||
                            coalesce(maiden_name, '')    || ' ' || coalesce(member_number, '')
                        )) STORED,
    -- Digits only of both phones, so '+255 712 000 001' and '0712000001' both match.
    phone_digits        text GENERATED ALWAYS AS (
                            regexp_replace(coalesce(phone_mobile, ''), '[^0-9]', '', 'g') || ' ' ||
                            regexp_replace(coalesce(phone_alt, ''),    '[^0-9]', '', 'g')
                        ) STORED,

    CONSTRAINT people_church_id_id_uq UNIQUE (church_id, id),  -- target of composite FKs
    CONSTRAINT people_member_number_uq UNIQUE (church_id, member_number),
    CONSTRAINT people_death_after_birth_ck
        CHECK (date_of_death IS NULL OR date_of_birth IS NULL OR date_of_death >= date_of_birth)
);
CREATE INDEX people_church_name_idx ON people (church_id, last_name, first_name);
CREATE INDEX people_church_status_idx ON people (church_id, membership_status);
-- Trigram indexes: match any part of any name, phone or member number, and
-- tolerate small spelling slips. church_id is the leading key so a search
-- only touches the current church's people.
CREATE INDEX people_search_trgm_idx ON people USING gin (church_id, search_text gin_trgm_ops);
CREATE INDEX people_phone_trgm_idx  ON people USING gin (church_id, phone_digits gin_trgm_ops);
CREATE TRIGGER trg_people_updated BEFORE UPDATE ON people
    FOR EACH ROW EXECUTE FUNCTION set_updated_at();


-- -----------------------------------------------------------------------------
-- 2a. Membership history (baptism, profession of faith, transfers, removals...)
-- The "current" status is denormalised on people.membership_status.
-- -----------------------------------------------------------------------------
CREATE TABLE membership_events (
    id                   uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id            uuid NOT NULL,
    person_id            uuid NOT NULL,
    event_type           membership_event_type NOT NULL,
    event_date           date NOT NULL,
    board_vote_date      date,          -- church board recommendation
    business_vote_date   date,          -- church (business meeting) vote
    officiated_by        text,          -- e.g. baptizing pastor
    place                text,          -- e.g. place of baptism
    other_church_name    text,          -- for transfers to/from a church not on the system
    other_church_id      uuid REFERENCES churches(id),  -- when the other church IS on the system
    transfer_id          uuid,          -- FK added below
    reason               text,
    notes                text,
    recorded_by          uuid,          -- future users table
    created_at           timestamptz NOT NULL DEFAULT now(),

    FOREIGN KEY (church_id, person_id) REFERENCES people (church_id, id) ON DELETE CASCADE
);
CREATE INDEX membership_events_person_idx ON membership_events (church_id, person_id, event_date);


-- -----------------------------------------------------------------------------
-- 2b. Membership transfers between churches (cross-tenant workflow)
-- Visible to BOTH the sending and the receiving church.
-- On acceptance the receiving church gets its own people row
-- (to_person_id); the sending row moves to 'transferred_out'.
-- -----------------------------------------------------------------------------
CREATE TABLE membership_transfers (
    id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    from_church_id     uuid REFERENCES churches(id),      -- NULL = church not on the system
    from_church_name   text,
    from_person_id     uuid,
    to_church_id       uuid REFERENCES churches(id),      -- NULL = church not on the system
    to_church_name     text,
    to_person_id       uuid,
    status             transfer_status_type NOT NULL DEFAULT 'requested',
    requested_date     date NOT NULL DEFAULT current_date,
    letter_sent_date   date,
    accepted_date      date,
    notes              text,
    created_at         timestamptz NOT NULL DEFAULT now(),
    updated_at         timestamptz NOT NULL DEFAULT now(),

    CHECK (from_church_id IS NOT NULL OR to_church_id IS NOT NULL),
    CHECK (from_church_id IS NOT NULL OR from_church_name IS NOT NULL),
    CHECK (to_church_id   IS NOT NULL OR to_church_name   IS NOT NULL),
    CHECK (from_church_id IS DISTINCT FROM to_church_id),
    FOREIGN KEY (from_church_id, from_person_id) REFERENCES people (church_id, id),
    FOREIGN KEY (to_church_id,   to_person_id)   REFERENCES people (church_id, id)
);
CREATE INDEX membership_transfers_from_idx ON membership_transfers (from_church_id, status);
CREATE INDEX membership_transfers_to_idx   ON membership_transfers (to_church_id, status);
CREATE TRIGGER trg_transfers_updated BEFORE UPDATE ON membership_transfers
    FOR EACH ROW EXECUTE FUNCTION set_updated_at();

ALTER TABLE membership_events
    ADD CONSTRAINT membership_events_transfer_fk
    FOREIGN KEY (transfer_id) REFERENCES membership_transfers(id);


-- =============================================================================
-- 3. FAMILY TREE
-- Two edge tables make a full genealogical graph:
--   parent_child : directed edges (parent -> child)  => ancestors / descendants
--   marriages    : undirected edges between spouses   => in-laws, remarriages
-- Siblings, grandparents, cousins are DERIVED by query (see views below),
-- never stored, so they can't go out of sync.
-- =============================================================================
CREATE TABLE parent_child (
    church_id          uuid NOT NULL,
    parent_id          uuid NOT NULL,
    child_id           uuid NOT NULL,
    relationship_type  parent_child_type NOT NULL DEFAULT 'biological',
    start_date         date,              -- adoption / guardianship date
    end_date           date,              -- guardianship ended
    notes              text,
    created_at         timestamptz NOT NULL DEFAULT now(),

    PRIMARY KEY (church_id, parent_id, child_id),
    CHECK (parent_id <> child_id),
    FOREIGN KEY (church_id, parent_id) REFERENCES people (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, child_id)  REFERENCES people (church_id, id) ON DELETE CASCADE
);
CREATE INDEX parent_child_child_idx ON parent_child (church_id, child_id);

-- Prevent cycles (a person cannot be their own ancestor)
CREATE OR REPLACE FUNCTION parent_child_no_cycle() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF EXISTS (
        WITH RECURSIVE descendants(id) AS (
            SELECT NEW.child_id
            UNION
            SELECT pc.child_id
            FROM parent_child pc
            JOIN descendants d ON pc.parent_id = d.id
            WHERE pc.church_id = NEW.church_id
        )
        SELECT 1 FROM descendants WHERE id = NEW.parent_id
    ) THEN
        RAISE EXCEPTION 'Family tree cycle: % cannot be a parent of % (would be own ancestor)',
            NEW.parent_id, NEW.child_id;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_parent_child_no_cycle
    BEFORE INSERT OR UPDATE ON parent_child
    FOR EACH ROW EXECUTE FUNCTION parent_child_no_cycle();


CREATE TABLE marriages (
    id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id      uuid NOT NULL,
    spouse_a_id    uuid NOT NULL,
    spouse_b_id    uuid NOT NULL,
    marriage_date  date,
    place          text,
    officiated_by  text,
    end_date       date,
    end_reason     marriage_end_reason_type,
    notes          text,
    created_at     timestamptz NOT NULL DEFAULT now(),

    -- store each couple once, in a canonical order
    CHECK (spouse_a_id < spouse_b_id),
    CHECK ((end_date IS NULL) = (end_reason IS NULL) OR end_reason = 'separation'),
    UNIQUE (church_id, spouse_a_id, spouse_b_id, marriage_date),
    FOREIGN KEY (church_id, spouse_a_id) REFERENCES people (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, spouse_b_id) REFERENCES people (church_id, id) ON DELETE CASCADE
);
CREATE INDEX marriages_b_idx ON marriages (church_id, spouse_b_id);
-- A person can have only one current (not ended) marriage
CREATE UNIQUE INDEX marriages_one_current_a ON marriages (church_id, spouse_a_id) WHERE end_date IS NULL;
CREATE UNIQUE INDEX marriages_one_current_b ON marriages (church_id, spouse_b_id) WHERE end_date IS NULL;

-- Allow callers to pass spouses in any order
CREATE OR REPLACE FUNCTION marriages_order_spouses() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE tmp uuid;
BEGIN
    IF NEW.spouse_a_id > NEW.spouse_b_id THEN
        tmp := NEW.spouse_a_id; NEW.spouse_a_id := NEW.spouse_b_id; NEW.spouse_b_id := tmp;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_marriages_order BEFORE INSERT OR UPDATE ON marriages
    FOR EACH ROW EXECUTE FUNCTION marriages_order_spouses();


-- -----------------------------------------------------------------------------
-- 3b. HOUSEHOLDS (who lives together / gives as a family / gets mail)
-- Separate from the tree on purpose: a household can hold a grandparent,
-- a nephew, a lodger; a married child may have left. A person has at most one
-- current primary household.
-- -----------------------------------------------------------------------------
CREATE TABLE households (
    id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id          uuid NOT NULL REFERENCES churches(id),
    name               text NOT NULL,            -- e.g. 'The Otieno Family'
    head_person_id     uuid,
    address_line1      text,
    address_line2      text,
    city               text,
    region             text,
    postal_code        text,
    country_code       char(2),
    phone              text,
    is_active          boolean     NOT NULL DEFAULT true,
    created_at         timestamptz NOT NULL DEFAULT now(),
    updated_at         timestamptz NOT NULL DEFAULT now(),

    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, head_person_id) REFERENCES people (church_id, id)
);
CREATE TRIGGER trg_households_updated BEFORE UPDATE ON households
    FOR EACH ROW EXECUTE FUNCTION set_updated_at();

CREATE TABLE household_members (
    church_id      uuid NOT NULL,
    household_id   uuid NOT NULL,
    person_id      uuid NOT NULL,
    role           household_role_type NOT NULL DEFAULT 'other',
    is_primary     boolean NOT NULL DEFAULT true,  -- person's main household
    start_date     date,
    end_date       date,
    created_at     timestamptz NOT NULL DEFAULT now(),

    PRIMARY KEY (church_id, household_id, person_id),
    CHECK (end_date IS NULL OR start_date IS NULL OR end_date >= start_date),
    FOREIGN KEY (church_id, household_id) REFERENCES households (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, person_id)    REFERENCES people (church_id, id)     ON DELETE CASCADE
);
CREATE INDEX household_members_person_idx ON household_members (church_id, person_id);
CREATE UNIQUE INDEX household_members_one_primary
    ON household_members (church_id, person_id) WHERE is_primary AND end_date IS NULL;


-- =============================================================================
-- 4. GROUPS
-- group_types : kinds of group (Department, Sabbath School Class, Choir,
--               Committee, Small Group, AY/Pathfinder unit ...)
-- groups      : actual groups; parent_group_id builds a hierarchy
--               (e.g. Sabbath School dept -> Adult class A)
-- group_roles : Leader, Assistant, Secretary, Teacher, Member ...
-- group_memberships : person x group x role over a period (term)
-- All lists are per church so each church can name things its own way.
-- =============================================================================
CREATE TABLE group_types (
    id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id   uuid NOT NULL REFERENCES churches(id),
    name        text NOT NULL,
    description text,
    sort_order  int  NOT NULL DEFAULT 0,
    is_active   boolean NOT NULL DEFAULT true,
    UNIQUE (church_id, name),
    UNIQUE (church_id, id)
);

CREATE TABLE groups (
    id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id        uuid NOT NULL REFERENCES churches(id),
    group_type_id    uuid NOT NULL,
    parent_group_id  uuid,
    name             text NOT NULL,
    description      text,
    meeting_day      smallint CHECK (meeting_day BETWEEN 0 AND 6),  -- 0 = Sunday, 6 = Sabbath
    meeting_time     time,
    meeting_place    text,
    min_age          smallint,
    max_age          smallint,
    is_active        boolean     NOT NULL DEFAULT true,
    created_at       timestamptz NOT NULL DEFAULT now(),
    updated_at       timestamptz NOT NULL DEFAULT now(),

    UNIQUE (church_id, id),
    UNIQUE (church_id, parent_group_id, name),
    CHECK (parent_group_id IS NULL OR parent_group_id <> id),
    FOREIGN KEY (church_id, group_type_id)   REFERENCES group_types (church_id, id),
    FOREIGN KEY (church_id, parent_group_id) REFERENCES groups (church_id, id)
);
CREATE INDEX groups_type_idx ON groups (church_id, group_type_id);
CREATE TRIGGER trg_groups_updated BEFORE UPDATE ON groups
    FOR EACH ROW EXECUTE FUNCTION set_updated_at();

CREATE TABLE group_roles (
    id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id   uuid NOT NULL REFERENCES churches(id),
    name        text NOT NULL,
    is_leader   boolean NOT NULL DEFAULT false,
    sort_order  int     NOT NULL DEFAULT 0,
    UNIQUE (church_id, name),
    UNIQUE (church_id, id)
);

CREATE TABLE group_memberships (
    id           uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id    uuid NOT NULL,
    group_id     uuid NOT NULL,
    person_id    uuid NOT NULL,
    role_id      uuid NOT NULL,
    term_label   text,          -- e.g. '2026' or '2026-2027' (nominating committee term)
    start_date   date NOT NULL DEFAULT current_date,
    end_date     date,
    notes        text,
    created_at   timestamptz NOT NULL DEFAULT now(),

    CHECK (end_date IS NULL OR end_date >= start_date),
    FOREIGN KEY (church_id, group_id)  REFERENCES groups (church_id, id)      ON DELETE CASCADE,
    FOREIGN KEY (church_id, person_id) REFERENCES people (church_id, id)      ON DELETE CASCADE,
    FOREIGN KEY (church_id, role_id)   REFERENCES group_roles (church_id, id)
);
-- One active row per person/group/role (a person may hold 2 roles in a group)
CREATE UNIQUE INDEX group_memberships_active_uq
    ON group_memberships (church_id, group_id, person_id, role_id) WHERE end_date IS NULL;
CREATE INDEX group_memberships_person_idx ON group_memberships (church_id, person_id);


-- =============================================================================
-- 5. DEFAULT LOOKUP DATA for a new church
-- Call:  SELECT seed_church_defaults('<church uuid>');
-- =============================================================================
CREATE OR REPLACE FUNCTION seed_church_defaults(p_church_id uuid) RETURNS void
LANGUAGE sql AS $$
    INSERT INTO group_types (church_id, name, sort_order) VALUES
        (p_church_id, 'Department', 1),
        (p_church_id, 'Sabbath School Class', 2),
        (p_church_id, 'Choir / Music Group', 3),
        (p_church_id, 'Committee / Board', 4),
        (p_church_id, 'Small Group / Cell', 5),
        (p_church_id, 'Pathfinder / Adventurer Unit', 6),
        (p_church_id, 'Ministry', 7)
    ON CONFLICT DO NOTHING;
    INSERT INTO group_roles (church_id, name, is_leader, sort_order) VALUES
        (p_church_id, 'Leader', true, 1),
        (p_church_id, 'Assistant Leader', true, 2),
        (p_church_id, 'Secretary', false, 3),
        (p_church_id, 'Treasurer', false, 4),
        (p_church_id, 'Teacher', true, 5),
        (p_church_id, 'Member', false, 9)
    ON CONFLICT DO NOTHING;
$$;


-- =============================================================================
-- 6. CONVENIENCE VIEWS (security_invoker so RLS applies to the caller)
-- =============================================================================
-- Siblings: share at least one parent (full and half siblings)
CREATE VIEW v_siblings WITH (security_invoker = true) AS
SELECT DISTINCT a.church_id, a.child_id AS person_id, b.child_id AS sibling_id
FROM parent_child a
JOIN parent_child b
  ON b.church_id = a.church_id AND b.parent_id = a.parent_id AND b.child_id <> a.child_id;

-- Spouses in both directions
CREATE VIEW v_spouses WITH (security_invoker = true) AS
SELECT church_id, spouse_a_id AS person_id, spouse_b_id AS spouse_id, marriage_date, end_date, end_reason
FROM marriages
UNION ALL
SELECT church_id, spouse_b_id, spouse_a_id, marriage_date, end_date, end_reason
FROM marriages;

-- Member summary incl. baptism date
CREATE VIEW v_member_summary WITH (security_invoker = true) AS
SELECT p.*,
       (SELECT min(e.event_date) FROM membership_events e
         WHERE e.church_id = p.church_id AND e.person_id = p.id
           AND e.event_type IN ('baptism')) AS baptism_date,
       (SELECT max(e.event_date) FROM membership_events e
         WHERE e.church_id = p.church_id AND e.person_id = p.id
           AND e.event_type IN ('baptism','profession_of_faith','transfer_in','reinstatement'))
           AS joined_this_church_date
FROM people p;


-- =============================================================================
-- 6b. TYPE-AHEAD PEOPLE SEARCH (for tellers and member lookup)
--   SELECT * FROM search_people('jum mwa');      -- any part of any name, any order
--   SELECT * FROM search_people('0712 000');     -- phone, with or without +255
--   SELECT * FROM search_people('T-012');        -- member / envelope number
-- Call it from the search box after 2 or 3 letters. Returns up to p_limit rows,
-- best first:
--   1. exact member number
--   2. phone number match (when the query is a number)
--   3. every typed word starts a name      ('jum mwa'  -> Juma Mwakalinga)
--   4. every typed word appears inside a name ('akali' -> Mwakalinga)
--   5. close spelling only                 ('mwakalnga' -> Mwakalinga)
-- then active people before others, then people whose own names (not maiden
-- name or member number) start with the typed words in the order typed, then
-- closeness, then surname.
-- By default only current members and non-members (children, visitors) who are
-- not archived are returned; pass p_include_inactive => true to also find people
-- who transferred out, were removed, died or were archived.
-- Runs as the caller, so row-level security applies; it also filters on
-- current_church_id() itself and returns nothing when no church is set.
-- =============================================================================
-- Replaced in part 20 (020_...sql): reads people.is_active, the one rule for an active person
CREATE OR REPLACE FUNCTION search_people(
    p_query            text,
    p_limit            int     DEFAULT 10,
    p_include_inactive boolean DEFAULT false
) RETURNS TABLE (
    person_id          uuid,
    member_number      text,
    full_name          text,
    preferred_name     text,
    membership_status  membership_status_type,
    phone_mobile       text,
    birth_year         int,
    household_name     text,
    match_kind         text,      -- member_number | phone | name_start | name_part | similar
    score              real       -- 0..1 closeness of the name to the query
)
LANGUAGE plpgsql STABLE AS $$
DECLARE
    v_church  uuid   := current_church_id();
    v_q       text   := lower(btrim(regexp_replace(coalesce(p_query, ''), '\s+', ' ', 'g')));
    v_tokens  text[];
    v_main    text;           -- longest word, used to hit the trigram index
    v_digits  text;
    v_is_num  boolean;
BEGIN
    IF v_church IS NULL OR length(v_q) < 2 THEN
        RETURN;
    END IF;

    -- escape LIKE wildcards the user may type
    SELECT array_agg(replace(replace(replace(t, '\', '\\'), '%', '\%'), '_', '\_'))
      INTO v_tokens
      FROM unnest(string_to_array(v_q, ' ')) AS t;
    SELECT t INTO v_main FROM unnest(v_tokens) AS t ORDER BY length(t) DESC LIMIT 1;

    -- A query made of digits, spaces, + and - is treated as a phone number too.
    -- A leading 0 is dropped so '0712...' matches '+255712...'.
    v_is_num := v_q ~ '^[0-9 +\-]+$';
    v_digits := regexp_replace(regexp_replace(v_q, '[^0-9]', '', 'g'), '^0', '');

    RETURN QUERY
    SELECT p.id,
           p.member_number,
           concat_ws(' ', p.first_name, nullif(btrim(p.middle_name), ''), p.last_name),
           p.preferred_name,
           p.membership_status,
           p.phone_mobile,
           extract(year FROM p.date_of_birth)::int,
           hh.name,
           m.kind,
           m.sim
    FROM people p
    CROSS JOIN LATERAL (
        SELECT NOT EXISTS (SELECT 1 FROM unnest(v_tokens) t
                            WHERE p.search_text NOT LIKE '%' || t || '%')        AS all_parts,
               NOT EXISTS (SELECT 1 FROM unnest(v_tokens) t
                            WHERE ' ' || p.search_text NOT LIKE '% ' || t || '%') AS all_starts,
               (v_is_num AND length(v_digits) >= 3
                         AND p.phone_digits LIKE '%' || v_digits || '%')         AS phone_hit,
               word_similarity(v_q, p.search_text)                              AS sim,
               -- the words typed start the person's own names, in the order typed
               -- (so 'jum mwa' puts Juma Mwakalinga ahead of Rehema Juma Kileo,
               -- whose maiden name is Mwakyusa)
               ' ' || n.main LIKE '% ' || array_to_string(v_tokens, '% ') || '%'  AS in_order,
               NOT EXISTS (SELECT 1 FROM unnest(v_tokens) t
                            WHERE ' ' || n.main NOT LIKE '% ' || t || '%')        AS main_starts,
               word_similarity(v_q, n.main)                                     AS name_sim
        FROM (SELECT lower(concat_ws(' ', p.preferred_name, p.first_name,
                                     p.middle_name, p.last_name)) AS main) n
    ) x
    CROSS JOIN LATERAL (
        SELECT CASE
                 WHEN lower(p.member_number) = v_q THEN 'member_number'
                 WHEN x.phone_hit                  THEN 'phone'
                 WHEN x.all_starts                 THEN 'name_start'
                 WHEN x.all_parts                  THEN 'name_part'
                 ELSE 'similar'
               END AS kind,
               x.sim
    ) m
    LEFT JOIN LATERAL (
        SELECT h.name
        FROM household_members hm
        JOIN households h ON h.church_id = hm.church_id AND h.id = hm.household_id
        WHERE hm.church_id = p.church_id AND hm.person_id = p.id
          AND hm.is_primary AND hm.end_date IS NULL
        LIMIT 1
    ) hh ON true
    WHERE p.church_id = v_church
      AND (p_include_inactive
           OR (NOT p.is_archived AND p.membership_status IN ('member', 'non_member')))
      AND (    p.search_text LIKE '%' || v_main || '%'                         -- trigram index
           OR  v_q <% p.search_text                                            -- trigram index (fuzzy)
           OR (v_is_num AND length(v_digits) >= 3
                        AND p.phone_digits LIKE '%' || v_digits || '%'))       -- trigram index
      AND (x.all_parts OR x.phone_hit OR x.sim >= 0.6)
    ORDER BY CASE m.kind WHEN 'member_number' THEN 0 WHEN 'phone' THEN 1
                         WHEN 'name_start' THEN 2 WHEN 'name_part' THEN 3 ELSE 4 END,
             (NOT p.is_archived AND p.membership_status IN ('member', 'non_member')) DESC,
             x.in_order DESC,
             x.main_starts DESC,
             x.name_sim DESC,
             m.sim DESC,
             p.last_name, p.first_name
    LIMIT greatest(coalesce(p_limit, 10), 1);
END $$;


-- =============================================================================
-- 7. ROW-LEVEL SECURITY
-- =============================================================================
DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY[
        'people', 'membership_events', 'parent_child', 'marriages',
        'households', 'household_members',
        'group_types', 'groups', 'group_roles', 'group_memberships'
    ] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON %I
                 USING (church_id = current_church_id())
                 WITH CHECK (church_id = current_church_id())', t);
    END LOOP;
END $$;

-- A church sees only itself
ALTER TABLE churches ENABLE ROW LEVEL SECURITY;
CREATE POLICY church_self ON churches
    USING (id = current_church_id())
    WITH CHECK (id = current_church_id());

-- Transfers: visible to sending AND receiving church
ALTER TABLE membership_transfers ENABLE ROW LEVEL SECURITY;
CREATE POLICY transfer_parties ON membership_transfers
    USING (current_church_id() IN (from_church_id, to_church_id))
    WITH CHECK (current_church_id() IN (from_church_id, to_church_id));


-- =============================================================================
-- 8. APPLICATION ROLE (non-owner, so RLS is enforced)
-- =============================================================================
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
        CREATE ROLE app_user NOLOGIN;   -- grant LOGIN / password in your deployment
    END IF;
END $$;
GRANT USAGE ON SCHEMA public TO app_user;
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO app_user;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO app_user;
