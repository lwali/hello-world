-- =============================================================================
-- SDA Church Treasury App — Part 62: everyone starts on the receipt SMS rule.
-- Target: PostgreSQL 14+ (tested on 16). Run after 061.
--
-- Part 61 made the receipt SMS the rule for every giver and kept a "no" that
-- was on record. The church asked for those to be overridden too: where a
-- receipt SMS had been switched off for a person before this part, that "no"
-- is taken away once, here, and the person is on the rule like everyone else.
--
-- A "no" said afterwards, by the person in the member app or by the office, is
-- kept. A number marked as wanting no SMS stays so. WhatsApp and email are not
-- touched. Nothing is sent by this part.
-- =============================================================================

DELETE FROM notification_preferences
 WHERE channel = 'sms' AND event_type IN ('receipt_issued', 'receipt_voided') AND NOT enabled;
