-- Creates the database and the four logins the app uses. Run once per database
-- server with psql, as a PostgreSQL superuser:
--
--   psql -U postgres -v pw=secret -v db=ghala -f database/setup/logins.sql
--
-- Run it again with another db=... for a second database (ghala_test for the
-- automated tests). It is safe to repeat. Use a strong pw on any shared server.
--
-- The three group roles (app_user, member_app, notification_worker) are the ones
-- the numbered SQL parts create; they are made here first only so the logins can
-- join them.
\set ON_ERROR_STOP 1

SELECT format('CREATE ROLE %I NOLOGIN', r)
FROM unnest(ARRAY['app_user', 'member_app', 'notification_worker']) r
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = r) \gexec

SELECT format('CREATE ROLE %I LOGIN', r)
FROM unnest(ARRAY['ghala_owner', 'ghala_staff', 'ghala_member', 'ghala_worker']) r
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = r) \gexec

ALTER ROLE ghala_owner  PASSWORD :'pw';
ALTER ROLE ghala_staff  PASSWORD :'pw';
ALTER ROLE ghala_member PASSWORD :'pw';
ALTER ROLE ghala_worker PASSWORD :'pw';

GRANT app_user            TO ghala_staff;
GRANT member_app          TO ghala_member;
GRANT notification_worker TO ghala_worker;

-- ghala_owner installs the SQL parts. It is deliberately not made a member of
-- the three group roles: the schema treats "not a superuser and a member of
-- app_user" as the app, and only the operator may make a platform admin.

SELECT format('CREATE DATABASE %I OWNER ghala_owner', :'db')
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'db') \gexec
