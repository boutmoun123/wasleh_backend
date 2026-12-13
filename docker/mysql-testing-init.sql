-- Dedicated ephemeral test container only; needed to observe lock contention.
GRANT SELECT ON performance_schema.* TO 'wasla_test'@'%';
