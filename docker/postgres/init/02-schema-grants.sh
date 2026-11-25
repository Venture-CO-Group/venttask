#!/bin/bash
set -e
for db in venttask venttask_test; do
  psql -v ON_ERROR_STOP=1 -U postgres -d "$db" <<SQL
ALTER SCHEMA public OWNER TO venttask_owner;
GRANT USAGE ON SCHEMA public TO venttask_app;
ALTER DEFAULT PRIVILEGES FOR ROLE venttask_owner IN SCHEMA public
  GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO venttask_app;
ALTER DEFAULT PRIVILEGES FOR ROLE venttask_owner IN SCHEMA public
  GRANT USAGE, SELECT ON SEQUENCES TO venttask_app;
SQL
done
