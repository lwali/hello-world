-- =============================================================================
-- SDA Church Treasury App — Part 10: Chat between members and the treasury
-- office (member app). Target: PostgreSQL 14+ (tested on 16). Run after 009.
--
-- Some members will not enter a collection themselves (part 9). They will
-- just forward the M-Pesa / bank SMS or send a photo of a paper slip. This
-- part gives each member one running conversation with the treasury office:
--
--   member_conversations         : one per member per church; a shared inbox
--                                  for the office, not one named person
--                                  (it can be assigned to one)
--   member_messages              : text, from the member, from staff, or from
--                                  the system; never changed or deleted
--   member_message_attachments   : photos / PDFs. The file itself lives in
--                                  object storage (S3, Azure Blob, GCS ...);
--                                  the database keeps its key and details.
--
-- How it ties into giving:
--   * A teller who records a receipt from what a member sent puts that
--     message on the receipt (receipts.member_message_id). When the receipt
--     is issued, a system message with the receipt number goes into the chat.
--   * When a member's own collection (part 9) is verified (as entered, or
--     corrected by the teller) or rejected, a system message with the outcome
--     and the reason goes into the chat,
--     so a mismatch can be sorted out by replying there.
--
-- Who:
--   * A member reads and writes only their own conversation (member_app
--     role: v_my_messages, v_my_conversation, send_my_message ...).
--   * Staff need the new 'members.chat' permission (Teller, Assistant
--     Treasurer, Treasurer, Administrator) to read or answer. Chat holds
--     personal and financial details, so a Clerk or Elder with members.view
--     does not see it.
--   * Nobody writes the tables directly; everything goes through the
--     functions below. Tenancy, audit and the subscription lock apply.
-- =============================================================================


-- =============================================================================
-- 1. TABLES
-- =============================================================================
CREATE TABLE member_conversations (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id           uuid NOT NULL REFERENCES churches(id),
    person_id           uuid NOT NULL,                       -- the member
    status              text NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'resolved')),
    assigned_to         uuid REFERENCES users(id),           -- optional: who in the office follows it up
    last_message_at     timestamptz,
    last_message_from   text CHECK (last_message_from IN ('member', 'staff', 'system')),
    member_last_read_at timestamptz,
    staff_last_read_at  timestamptz,
    created_at          timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    UNIQUE (church_id, person_id),
    FOREIGN KEY (church_id, person_id) REFERENCES people (church_id, id)
);
CREATE INDEX member_conversations_inbox_idx ON member_conversations (church_id, status, last_message_at DESC);

CREATE TABLE member_messages (
    id                uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id         uuid NOT NULL,
    conversation_id   uuid NOT NULL,
    sender_kind       text NOT NULL CHECK (sender_kind IN ('member', 'staff', 'system')),
    sender_user_id    uuid REFERENCES users(id),             -- the member's login, the staff user, or who triggered a system message
    body              text CHECK (char_length(body) <= 4000),
    collection_id     uuid,                                  -- a member collection it is about (part 9)
    receipt_id        uuid,                                  -- a receipt it is about
    created_at        timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    CHECK (sender_kind = 'system' OR sender_user_id IS NOT NULL),
    FOREIGN KEY (church_id, conversation_id) REFERENCES member_conversations (church_id, id),
    FOREIGN KEY (church_id, collection_id)   REFERENCES member_collections (church_id, id),
    FOREIGN KEY (church_id, receipt_id)      REFERENCES receipts (church_id, id)
);
CREATE INDEX member_messages_conversation_idx ON member_messages (church_id, conversation_id, created_at);

CREATE TABLE member_message_attachments (
    id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id      uuid NOT NULL,
    message_id     uuid NOT NULL,
    -- the object's key in storage; must sit under the church's own prefix,
    -- '<church_id>/...', so one church's files are never filed under another's
    storage_key    text NOT NULL UNIQUE,
    file_name      text NOT NULL,
    content_type   text NOT NULL CHECK (content_type IN ('image/jpeg', 'image/png', 'image/webp',
                                                         'image/heic', 'application/pdf')),
    size_bytes     integer NOT NULL CHECK (size_bytes BETWEEN 1 AND 10485760),   -- 10 MB
    sha256         text CHECK (sha256 ~ '^[0-9a-f]{64}$'),
    created_at     timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    CHECK (left(storage_key, 37) = church_id::text || '/'),
    FOREIGN KEY (church_id, message_id) REFERENCES member_messages (church_id, id)
);
CREATE INDEX member_message_attachments_msg_idx ON member_message_attachments (church_id, message_id);

-- Messages and attachments are a record: never changed or deleted.
CREATE OR REPLACE FUNCTION member_chat_append_only() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Chat messages and attachments cannot be changed or deleted';
END $$;
CREATE TRIGGER trg_member_messages_append_only BEFORE UPDATE OR DELETE ON member_messages
    FOR EACH ROW EXECUTE FUNCTION member_chat_append_only();
CREATE TRIGGER trg_member_message_attachments_append_only BEFORE UPDATE OR DELETE ON member_message_attachments
    FOR EACH ROW EXECUTE FUNCTION member_chat_append_only();
CREATE TRIGGER trg_member_conversations_no_delete BEFORE DELETE ON member_conversations
    FOR EACH ROW EXECUTE FUNCTION member_chat_append_only();

-- A receipt recorded from something the member sent in the chat
ALTER TABLE receipts ADD COLUMN member_message_id uuid,
    ADD CONSTRAINT receipts_member_message_fk FOREIGN KEY (church_id, member_message_id)
        REFERENCES member_messages (church_id, id);


-- =============================================================================
-- 2. INTERNAL HELPERS (not callable by any app role)
-- =============================================================================
-- The member's conversation in a church, created on first use
CREATE OR REPLACE FUNCTION member_conversation_for(p_church_id uuid, p_person_id uuid) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE v_id uuid;
BEGIN
    SELECT id INTO v_id FROM member_conversations WHERE church_id = p_church_id AND person_id = p_person_id;
    IF v_id IS NULL THEN
        INSERT INTO member_conversations (church_id, person_id) VALUES (p_church_id, p_person_id)
        ON CONFLICT (church_id, person_id) DO NOTHING
        RETURNING id INTO v_id;
        IF v_id IS NULL THEN
            SELECT id INTO v_id FROM member_conversations WHERE church_id = p_church_id AND person_id = p_person_id;
        END IF;
    END IF;
    RETURN v_id;
END $$;

-- Add one message (and its attachments) to a conversation.
-- p_attachments: [{"storage_key": "<church_id>/chat/....jpg", "file_name": "mpesa.jpg",
--                  "content_type": "image/jpeg", "size_bytes": 245000, "sha256": "..."}]
CREATE OR REPLACE FUNCTION add_member_message(p_conversation_id uuid, p_sender_kind text, p_body text,
                                              p_attachments jsonb DEFAULT '[]',
                                              p_collection_id uuid DEFAULT NULL, p_receipt_id uuid DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    c     member_conversations;
    v_id  uuid;
    a     jsonb;
    v_att jsonb := coalesce(p_attachments, '[]');
BEGIN
    SELECT * INTO c FROM member_conversations WHERE id = p_conversation_id FOR UPDATE;
    IF c.id IS NULL THEN RAISE EXCEPTION 'Conversation % not found', p_conversation_id; END IF;
    IF jsonb_typeof(v_att) <> 'array' OR jsonb_array_length(v_att) > 5 THEN
        RAISE EXCEPTION 'Attach at most 5 files to one message';
    END IF;
    IF nullif(btrim(p_body), '') IS NULL AND jsonb_array_length(v_att) = 0 THEN
        RAISE EXCEPTION 'A message needs text or an attachment';
    END IF;

    INSERT INTO member_messages (church_id, conversation_id, sender_kind, sender_user_id, body,
                                 collection_id, receipt_id)
    VALUES (c.church_id, c.id, p_sender_kind, current_app_user_id(), nullif(btrim(p_body), ''),
            p_collection_id, p_receipt_id)
    RETURNING id INTO v_id;

    FOR a IN SELECT * FROM jsonb_array_elements(v_att) LOOP
        INSERT INTO member_message_attachments (church_id, message_id, storage_key, file_name,
                                                content_type, size_bytes, sha256)
        VALUES (c.church_id, v_id, a ->> 'storage_key', coalesce(a ->> 'file_name', 'attachment'),
                lower(a ->> 'content_type'), (a ->> 'size_bytes')::int, lower(a ->> 'sha256'));
    END LOOP;

    UPDATE member_conversations
       SET last_message_at = now(), last_message_from = p_sender_kind,
           -- a new message from the member reopens a resolved conversation
           status = CASE WHEN p_sender_kind = 'staff' THEN status ELSE 'open' END,
           member_last_read_at = CASE WHEN p_sender_kind = 'member' THEN now() ELSE member_last_read_at END,
           staff_last_read_at  = CASE WHEN p_sender_kind = 'staff'  THEN now() ELSE staff_last_read_at END
     WHERE id = c.id;
    RETURN v_id;
END $$;


-- =============================================================================
-- 3. MEMBER SIDE (member_app)
-- =============================================================================
-- Send a message to the treasury office. p_collection_id: optionally about
-- one of the member's own collections (part 9).
CREATE OR REPLACE FUNCTION send_my_message(p_body text, p_attachments jsonb DEFAULT '[]',
                                           p_collection_id uuid DEFAULT NULL) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE v_me uuid := my_person_id();
BEGIN
    IF v_me IS NULL THEN RAISE EXCEPTION 'You do not have member access in this church'; END IF;
    IF p_collection_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM member_collections mc
        WHERE mc.id = p_collection_id AND mc.church_id = current_church_id() AND mc.person_id = v_me) THEN
        RAISE EXCEPTION 'That collection is not yours';
    END IF;
    RETURN add_member_message(member_conversation_for(current_church_id(), v_me), 'member',
                              p_body, p_attachments, p_collection_id);
END $$;

CREATE OR REPLACE FUNCTION mark_my_conversation_read() RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    UPDATE member_conversations SET member_last_read_at = now()
     WHERE church_id = current_church_id() AND person_id = my_person_id();
END $$;

-- The member's conversation. Staff replies show as from the treasury office,
-- not a named person.
CREATE VIEW v_my_messages AS
SELECT m.id AS message_id, m.created_at, m.sender_kind,
       (m.sender_kind = 'member' AND m.sender_user_id = current_app_user_id()) AS from_me,
       CASE m.sender_kind WHEN 'member' THEN trim(coalesce(p.preferred_name, p.first_name) || ' ' || p.last_name)
                          WHEN 'staff'  THEN 'Treasury office'
                          ELSE 'System' END AS sender_name,
       m.body, m.collection_id, r.receipt_number,
       (SELECT jsonb_agg(jsonb_build_object('attachment_id', a.id, 'storage_key', a.storage_key,
                                            'file_name', a.file_name, 'content_type', a.content_type,
                                            'size_bytes', a.size_bytes) ORDER BY a.created_at)
          FROM member_message_attachments a WHERE a.message_id = m.id) AS attachments
FROM member_conversations c
JOIN member_messages m ON m.conversation_id = c.id
LEFT JOIN receipts r   ON r.id = m.receipt_id
LEFT JOIN people p     ON p.id = c.person_id
WHERE c.church_id = current_church_id() AND c.person_id = my_person_id();

CREATE VIEW v_my_conversation AS
SELECT c.status, c.last_message_at, c.last_message_from,
       (SELECT count(*) FROM member_messages m
         WHERE m.conversation_id = c.id AND m.sender_kind <> 'member'
           AND m.created_at > coalesce(c.member_last_read_at, '-infinity')) AS unread
FROM member_conversations c
WHERE c.church_id = current_church_id() AND c.person_id = my_person_id();


-- =============================================================================
-- 4. STAFF SIDE (app_user, needs 'members.chat')
-- =============================================================================
-- Start (or find) the conversation with a member who has a member login
CREATE OR REPLACE FUNCTION open_member_conversation(p_person_id uuid) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NOT has_permission('members.chat') THEN
        RAISE EXCEPTION 'You do not have permission to use the members'' chat';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM member_logins WHERE church_id = current_church_id()
                   AND person_id = p_person_id AND status = 'active') THEN
        RAISE EXCEPTION 'This person has no active member login, so they cannot read the chat';
    END IF;
    RETURN member_conversation_for(current_church_id(), p_person_id);
END $$;

-- Reply as the treasury office; optionally point at a receipt or collection
CREATE OR REPLACE FUNCTION reply_to_member(p_conversation_id uuid, p_body text,
                                           p_attachments jsonb DEFAULT '[]',
                                           p_receipt_id uuid DEFAULT NULL,
                                           p_collection_id uuid DEFAULT NULL) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NOT has_permission('members.chat') THEN
        RAISE EXCEPTION 'You do not have permission to use the members'' chat';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM member_conversations WHERE id = p_conversation_id
                   AND church_id = current_church_id()) THEN
        RAISE EXCEPTION 'Conversation % not found in this church', p_conversation_id;
    END IF;
    IF p_receipt_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM receipts WHERE id = p_receipt_id
                   AND church_id = current_church_id() AND status <> 'draft') THEN
        RAISE EXCEPTION 'Receipt % is not an issued receipt of this church', p_receipt_id;
    END IF;
    RETURN add_member_message(p_conversation_id, 'staff', p_body, p_attachments, p_collection_id, p_receipt_id);
END $$;

-- Resolve / reopen, assign to someone in the office (NULL = the whole office)
CREATE OR REPLACE FUNCTION set_member_conversation(p_conversation_id uuid, p_status text,
                                                   p_assigned_to uuid DEFAULT NULL) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NOT has_permission('members.chat') THEN
        RAISE EXCEPTION 'You do not have permission to use the members'' chat';
    END IF;
    IF p_assigned_to IS NOT NULL AND NOT EXISTS (SELECT 1 FROM church_users WHERE church_id = current_church_id()
                   AND user_id = p_assigned_to AND is_active) THEN
        RAISE EXCEPTION 'User % is not active staff of this church', p_assigned_to;
    END IF;
    UPDATE member_conversations SET status = p_status, assigned_to = p_assigned_to
     WHERE id = p_conversation_id AND church_id = current_church_id();
    IF NOT FOUND THEN RAISE EXCEPTION 'Conversation % not found in this church', p_conversation_id; END IF;
END $$;

-- The office has read it (shared: one read marker for the whole office)
CREATE OR REPLACE FUNCTION mark_member_conversation_read(p_conversation_id uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NOT has_permission('members.chat') THEN
        RAISE EXCEPTION 'You do not have permission to use the members'' chat';
    END IF;
    UPDATE member_conversations SET staff_last_read_at = now()
     WHERE id = p_conversation_id AND church_id = current_church_id();
END $$;

-- The office inbox, newest first in the app
CREATE VIEW v_member_inbox WITH (security_invoker = true) AS
SELECT c.church_id, c.id AS conversation_id, c.person_id, p.member_number,
       trim(p.first_name || ' ' || p.last_name) AS member_name, p.phone_mobile,
       c.status, c.assigned_to, u.full_name AS assigned_to_name,
       c.last_message_at, c.last_message_from,
       (SELECT count(*) FROM member_messages m
         WHERE m.conversation_id = c.id AND m.sender_kind = 'member'
           AND m.created_at > coalesce(c.staff_last_read_at, '-infinity')) AS unread,
       (SELECT left(coalesce(m.body, '[attachment]'), 120) FROM member_messages m
         WHERE m.conversation_id = c.id ORDER BY m.created_at DESC LIMIT 1) AS last_message_preview,
       (SELECT count(*) FROM member_collections mc
         WHERE mc.church_id = c.church_id AND mc.person_id = c.person_id
           AND mc.status = 'pending') AS pending_collections
FROM member_conversations c
JOIN people p     ON p.id = c.person_id
LEFT JOIN users u ON u.id = c.assigned_to;

CREATE VIEW v_member_messages WITH (security_invoker = true) AS
SELECT m.church_id, m.conversation_id, m.id AS message_id, m.created_at, m.sender_kind,
       m.sender_user_id, u.full_name AS sender_user_name, m.body,
       m.collection_id, m.receipt_id, r.receipt_number,
       (SELECT jsonb_agg(jsonb_build_object('attachment_id', a.id, 'storage_key', a.storage_key,
                                            'file_name', a.file_name, 'content_type', a.content_type,
                                            'size_bytes', a.size_bytes, 'sha256', a.sha256) ORDER BY a.created_at)
          FROM member_message_attachments a WHERE a.message_id = m.id) AS attachments,
       (SELECT array_agg(rr.receipt_number ORDER BY rr.receipt_number) FROM receipts rr
         WHERE rr.member_message_id = m.id AND rr.status <> 'draft') AS receipts_recorded_from_it
FROM member_messages m
LEFT JOIN users u    ON u.id = m.sender_user_id
LEFT JOIN receipts r ON r.id = m.receipt_id;


-- =============================================================================
-- 5. GIVING EVENTS POSTED INTO THE CHAT
-- =============================================================================
-- A receipt may point only at a message the member sent, and only one of the
-- same church (the foreign key covers that part).
CREATE OR REPLACE FUNCTION receipts_member_message_check() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NEW.member_message_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM member_messages WHERE id = NEW.member_message_id AND church_id = NEW.church_id
           AND sender_kind = 'member') THEN
        RAISE EXCEPTION 'A receipt can only be recorded from a message the member sent';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_receipts_member_message BEFORE INSERT OR UPDATE OF member_message_id ON receipts
    FOR EACH ROW EXECUTE FUNCTION receipts_member_message_check();

CREATE OR REPLACE FUNCTION money_text(p_church_id uuid, p_amount numeric) RETURNS text
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT (SELECT currency_code FROM churches WHERE id = p_church_id) || ' '
           || to_char(p_amount, 'FM999,999,999,990.00')
$$;

-- Receipt recorded from a chat message is issued: tell the member in the chat
CREATE OR REPLACE FUNCTION receipts_issued_to_chat() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    PERFORM add_member_message(m.conversation_id, 'system',
        'Receipt ' || NEW.receipt_number || ' issued for ' || money_text(NEW.church_id, NEW.total_amount)
        || coalesce(' (ref ' || NEW.payment_reference || ')', '') || '.',
        '[]', NULL, NEW.id)
    FROM member_messages m WHERE m.id = NEW.member_message_id;
    RETURN NULL;
END $$;
CREATE TRIGGER trg_receipts_issued_to_chat AFTER UPDATE OF status ON receipts
    FOR EACH ROW WHEN (NEW.member_message_id IS NOT NULL AND OLD.status = 'draft' AND NEW.status = 'issued')
    EXECUTE FUNCTION receipts_issued_to_chat();

-- A member's own collection (part 9) is verified or rejected: tell them in the
-- chat, so a rejection can be answered there
CREATE OR REPLACE FUNCTION member_collections_to_chat() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE v_what text;
BEGIN
    v_what := 'Your collection of ' || money_text(NEW.church_id, NEW.total_amount)
              || coalesce(' (ref ' || NEW.payment_reference || ')', '');
    PERFORM add_member_message(member_conversation_for(NEW.church_id, NEW.person_id), 'system',
        CASE NEW.status
            WHEN 'verified' THEN v_what
                                 || CASE WHEN NEW.correction_reason IS NULL THEN ' was received.'
                                         ELSE ' was received as '
                                              || money_text(NEW.church_id, (SELECT total_amount FROM receipts WHERE id = NEW.receipt_id))
                                              || '. The treasury office corrected it: '
                                              || rtrim(btrim(NEW.correction_reason), '.') || '.' END
                                 || ' Receipt ' || (SELECT receipt_number FROM receipts WHERE id = NEW.receipt_id) || '.'
            ELSE v_what || ' was not accepted: ' || rtrim(btrim(NEW.rejection_reason), '.') || '. Reply here if you need help.'
        END,
        '[]', NEW.id, NEW.receipt_id);
    RETURN NULL;
END $$;
CREATE TRIGGER trg_member_collections_to_chat AFTER UPDATE OF status ON member_collections
    FOR EACH ROW WHEN (OLD.status = 'pending' AND NEW.status IN ('verified', 'rejected'))
    EXECUTE FUNCTION member_collections_to_chat();


-- =============================================================================
-- 6. RLS, subscription lock, audit, grants
-- =============================================================================
DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY['member_conversations', 'member_messages', 'member_message_attachments'] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON %I
                 USING (church_id = current_church_id())
                 WITH CHECK (church_id = current_church_id())', t);
        -- only staff with members.chat read the chat
        EXECUTE format(
            'CREATE POLICY chat_permission ON %I AS RESTRICTIVE FOR SELECT
                 USING (has_permission(''members.chat''))', t);
    END LOOP;
END $$;
SELECT enable_subscription_lock('member_conversations', 'member_messages', 'member_message_attachments');
-- the chat functions write as the table owner and skip row-level security.
-- Sending needs a current platform subscription; reading and read markers do not.
CREATE TRIGGER trg_subscription_guard BEFORE INSERT ON member_conversations
    FOR EACH ROW EXECUTE FUNCTION subscription_write_guard();
CREATE TRIGGER trg_subscription_guard BEFORE INSERT ON member_messages
    FOR EACH ROW EXECUTE FUNCTION subscription_write_guard();
CREATE TRIGGER trg_subscription_guard BEFORE INSERT ON member_message_attachments
    FOR EACH ROW EXECUTE FUNCTION subscription_write_guard();

SELECT enable_audit('member_conversations');   -- messages are append-only records themselves

-- every definer function here is closed to PUBLIC (see part 9)
REVOKE EXECUTE ON FUNCTION member_conversation_for(uuid, uuid),
    add_member_message(uuid, text, text, jsonb, uuid, uuid),
    send_my_message(text, jsonb, uuid), mark_my_conversation_read(),
    open_member_conversation(uuid), reply_to_member(uuid, text, jsonb, uuid, uuid),
    set_member_conversation(uuid, text, uuid), mark_member_conversation_read(uuid),
    receipts_member_message_check(), money_text(uuid, numeric),
    receipts_issued_to_chat(), member_collections_to_chat(), member_chat_append_only() FROM PUBLIC;

-- staff app
GRANT SELECT ON member_conversations, member_messages, member_message_attachments,
                v_member_inbox, v_member_messages TO app_user;
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON member_conversations, member_messages,
                                          member_message_attachments FROM app_user;
GRANT EXECUTE ON FUNCTION open_member_conversation(uuid), reply_to_member(uuid, text, jsonb, uuid, uuid),
    set_member_conversation(uuid, text, uuid), mark_member_conversation_read(uuid) TO app_user;

-- member app
GRANT SELECT ON v_my_messages, v_my_conversation TO member_app;
GRANT EXECUTE ON FUNCTION send_my_message(text, jsonb, uuid), mark_my_conversation_read() TO member_app;
