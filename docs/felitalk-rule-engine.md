# Rule engine

The rule engine comprises `ConditionEvaluator`, `ActionRegistry` and `RuleExecutor`. Conditions are allowlisted by field and operator. Supported operators: equals, not equals, contains, not contains, in, not in, exists, greater than and less than.

Actions are assign department/agent, set priority, add tag, change status, send message, create opportunity and trigger webhook. Every action is tenant-checked and generic. Dry-run returns matched conditions and planned actions without writes.

Loop protection uses execution depth, correlation ID, deduplication key and `max_chained_actions`. Execution results are persisted in `rule_executions`; webhook delivery uses a deterministic deduplication key. Rules never accept arbitrary class names, SQL fields or executable code.

