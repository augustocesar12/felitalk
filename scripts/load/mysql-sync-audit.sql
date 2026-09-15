-- Read-only. Run in an explicitly authorized MySQL environment and replace IDs
-- with synthetic tenant/cursor values representative of the fixture volume.
SET @organization_id = 1;
SET @cursor = 0;
SHOW INDEX FROM conversation_changes;
EXPLAIN FORMAT=JSON
SELECT * FROM conversation_changes
WHERE organization_id = @organization_id AND id > @cursor
ORDER BY id LIMIT 101;
EXPLAIN FORMAT=JSON
SELECT MIN(id) FROM conversation_changes WHERE organization_id = @organization_id;
SELECT TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH, DATA_FREE
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'conversation_changes';
SELECT COUNT(*) AS rows_last_day FROM conversation_changes
WHERE organization_id = @organization_id AND created_at >= NOW() - INTERVAL 1 DAY;
SHOW GLOBAL STATUS WHERE Variable_name IN
('Threads_connected', 'Threads_running', 'Connections', 'Slow_queries', 'Questions');
