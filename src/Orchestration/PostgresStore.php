<?php

declare(strict_types=1);

namespace Ronu\PaymentGateways\Orchestration;

use PDO;
use Ronu\PaymentGateways\Exceptions\InvalidWebhookSignature;
use Ronu\PaymentGateways\WebhookEvent;
use Ronu\PaymentGateways\Orchestration\Contracts\PaymentStore;

/** Tables are provisioned by the consumer's versioned schema, never by boot. */
final class PostgresStore implements PaymentStore
{
    /** @var array<string, string> */
    private array $tables;

    /**
     * 0.12.0 — how long a payment the provider still reports as pending keeps being reconciled.
     * Long enough for offline methods (a cash ticket can be paid days later); past it the payment is
     * PARKED: no more polling, not pending, not an alert. A late payment still arrives by webhook (the
     * inbox does not depend on reconciliation), and requestReconciliation() observes it once more.
     */
    public const PENDING_HORIZON_SECONDS = 604800;

    /** reconcile_due of a parked payment. Not 'infinity': the gauges subtract it from now(). */
    public const PARKED_DUE = '9999-12-31 00:00:00+00';

    /** @param array<string, array{schema: string, table: string}> $tables */
    public function __construct(private PDO $db, array $tables, private int $pendingHorizonSeconds = self::PENDING_HORIZON_SECONDS)
    {
        if ($pendingHorizonSeconds < 3600 || $pendingHorizonSeconds > 31536000) {
            throw new PaymentError('invalid_pending_horizon', 422);
        }
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            throw new PaymentError('unsupported_storage', 503);
        }
        // The manual-replay audit table is an additive upgrade: without it, replay fails closed.
        $keys = ['intents', 'operations', 'transactions', 'outbox', 'refunds', 'inbox', 'reconciliation'];
        if (array_key_exists('replays', $tables)) {
            $keys[] = 'replays';
        }
        foreach ($keys as $key) {
            $parts = $tables[$key] ?? [];
            foreach (['schema', 'table'] as $part) {
                if (!isset($parts[$part]) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/D', $parts[$part])) {
                    throw new PaymentError('invalid_storage_mapping', 503);
                }
            }
            $this->tables[$key] = '"'.$parts['schema'].'"."'.$parts['table'].'"';
        }
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    }

    public function transaction(callable $work): mixed
    {
        if ($this->db->inTransaction()) {
            throw new PaymentError('nested_payment_transaction', 503);
        }
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    public function assertProviderIoAllowed(): void
    {
        if ($this->db->inTransaction()) {
            throw new PaymentError('provider_io_inside_transaction', 503);
        }
    }

    public function lock(string $scope, string $subject): void
    {
        if (!$this->db->inTransaction()) {
            throw new PaymentError('transaction_required', 503);
        }
        $this->query('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$scope.'/'.$subject]);
    }

    /** @return array<string, mixed>|null */
    public function operationByKey(string $scope, string $key, ?string $alias): ?array
    {
        $sql = "SELECT data FROM {$this->tables['operations']} WHERE scope=? AND request_key=? AND kind='create'";
        $args = [$scope, $key];
        if ($alias !== null) {
            $sql .= ' AND account_alias=?';
            $args[] = $alias;
        }
        $rows = $this->query($sql, $args)->fetchAll(PDO::FETCH_COLUMN);
        if (count($rows) > 1) {
            throw new PaymentError('account_required_for_replay', 409);
        }
        return isset($rows[0]) ? json_decode($rows[0], true, 32, JSON_THROW_ON_ERROR) : null;
    }

    /** @return array<string, mixed>|null */
    public function intentBySubject(string $scope, string $subject): ?array
    {
        return $this->one("SELECT data FROM {$this->tables['intents']} WHERE scope=? AND subject=?", [$scope, $subject]);
    }

    /** @return list<array<string, mixed>> */
    public function intentsForSubject(string $subject): array
    {
        // left() rather than LIKE: a subject may legitimately contain % or _.
        $rows = $this->query(
            "SELECT data FROM {$this->tables['intents']} WHERE subject=? OR left(subject, ?)=? ORDER BY id",
            [$subject, strlen($subject) + 1, $subject.'#'],
        )->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_filter(
            array_map(fn (string $json): array => $this->decode($json), $rows),
            static fn (array $intent): bool => SubjectAttempt::base((string) $intent['subject']) === $subject,
        ));
    }

    /** @return array<string, mixed>|null */
    public function intentByProvider(string $accountIdentity, string $providerId): ?array
    {
        return $this->one("SELECT data FROM {$this->tables['intents']} WHERE data->>'account_identity'=? AND data->>'provider_id'=?", [$accountIdentity,$providerId]);
    }

    /** @return array<string, mixed>|null */
    public function intent(string $reference, bool $lock = false): ?array
    {
        if ($lock && !$this->db->inTransaction()) {
            throw new PaymentError('transaction_required', 503);
        }
        return $this->one("SELECT data FROM {$this->tables['intents']} WHERE reference=?".($lock ? ' FOR UPDATE' : ''), [$reference]);
    }

    /** @return array<string, mixed>|null */
    public function operation(string $reference): ?array
    {
        return $this->one("SELECT data FROM {$this->tables['operations']} WHERE reference=?", [$reference]);
    }

    /** @return array<string, mixed>|null */
    public function createOperationFor(string $intentReference): ?array
    {
        return $this->one("SELECT data FROM {$this->tables['operations']} WHERE intent_reference=? AND kind='create'", [$intentReference]);
    }

    /**
     * Operator listing (0.10.0). Visibility is decided HERE, in SQL, so a page and its total never
     * disagree with Operator::sees(): same project/tenant (or a pre-0.10 intent with the explicit
     * legacy grant) and an account the operator may access. Filters are exact matches on stored
     * identifiers; the caller validates their shape.
     *
     * @param list<string> $accounts
     * @param array{state?:string,fulfillment?:string,account?:string,reference?:string,subject?:string} $filters
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function operatorIntents(string $project, string $tenant, bool $legacy, array $accounts, array $filters, int $limit, int $offset): array
    {
        if ($accounts === [] || $limit < 1 || $limit > 100 || $offset < 0) {
            return ['items' => [], 'total' => 0];
        }
        [$condition, $args] = $this->operatorCondition($project, $tenant, $legacy, $accounts, $filters);
        $total = (int) $this->query("SELECT count(*) FROM {$this->tables['intents']} i WHERE {$condition}", $args)->fetchColumn();
        return ['items' => $this->operatorRows($condition, $args, $limit, $offset), 'total' => $total];
    }

    /**
     * The rows of operatorIntents for a CSV export (0.11): at most $max, newest first. One row more is
     * read only to tell the caller the export was cut.
     *
     * @param list<string> $accounts
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, truncated: bool}
     */
    public function operatorIntentsForExport(string $project, string $tenant, bool $legacy, array $accounts, array $filters, int $max): array
    {
        if ($accounts === [] || $max < 1 || $max > 10000) {
            return ['items' => [], 'truncated' => false];
        }
        [$condition, $args] = $this->operatorCondition($project, $tenant, $legacy, $accounts, $filters);
        $rows = $this->operatorRows($condition, $args, $max + 1, 0);
        return ['items' => array_slice($rows, 0, $max), 'truncated' => count($rows) > $max];
    }

    /**
     * Visibility (project + tenant + accounts; pre-0.10 intents only with the legacy grant) plus the
     * operator filters. Exact matches on stored identifiers; the caller validates their shape.
     *
     * @param list<string> $accounts
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function operatorCondition(string $project, string $tenant, bool $legacy, array $accounts, array $filters): array
    {
        [$visible, $args] = $this->visibility('i', $project, $tenant, $legacy, $accounts);
        $where = [$visible];
        foreach (['state' => "i.data->>'state'", 'fulfillment' => "i.data->>'fulfillment'", 'account' => "i.data->>'account_alias'", 'reference' => 'i.reference::text'] as $key => $column) {
            if (isset($filters[$key])) {
                $where[] = "{$column}=?";
                $args[] = $filters[$key];
            }
        }
        if (isset($filters['subject'])) {
            // A retry attempt is stored as `<subject>#<n>`; operators search by the subject they know.
            $where[] = "(i.subject=? OR i.subject LIKE ? ESCAPE '\\')";
            $args[] = $filters['subject'];
            $args[] = addcslashes($filters['subject'], '%_\\').'#%';
        }
        // When the payment was created: the instant the list shows (its create operation).
        foreach (['createdFrom' => '>=', 'createdTo' => '<='] as $key => $comparison) {
            if (isset($filters[$key])) {
                $where[] = "EXISTS (SELECT 1 FROM {$this->tables['operations']} c WHERE c.intent_reference=i.reference AND c.kind='create' AND (c.data->>'created_at')::bigint {$comparison} ?)";
                $args[] = (int) $filters[$key];
            }
        }
        if (!empty($filters['attention'])) {
            $where[] = $this->attentionPredicate();
        }
        return [implode(' AND ', $where), $args];
    }

    /**
     * @param list<mixed> $args
     * @return list<array<string, mixed>>
     */
    private function operatorRows(string $condition, array $args, int $limit, int $offset): array
    {
        $rows = $this->query("SELECT i.data, (o.data->>'created_at')::bigint AS created_at FROM {$this->tables['intents']} i
            LEFT JOIN {$this->tables['operations']} o ON o.intent_reference=i.reference AND o.kind='create'
            WHERE {$condition} ORDER BY i.id DESC LIMIT {$limit} OFFSET {$offset}", $args)->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_map(fn (array $row): array => $this->decode($row['data']) + ['created_at' => $row['created_at'] === null ? null : (int) $row['created_at']], $rows));
    }

    /**
     * Operator visibility over an intents alias: ONE predicate for the list, the export and the health.
     *
     * @param list<string> $accounts
     * @return array{0: string, 1: list<mixed>}
     */
    private function visibility(string $alias, string $project, string $tenant, bool $legacy, array $accounts): array
    {
        return [
            "{$alias}.data->>'account_alias' = ANY(?::text[]) AND (({$alias}.data->>'project'=? AND {$alias}.data->>'tenant'=?)".($legacy ? " OR {$alias}.data->>'project' IS NULL" : '').')',
            ['{'.implode(',', $accounts).'}', $project, $tenant],
        ];
    }

    /**
     * «Needs attention» in SQL: one clause per condition OperatorConsole::incidents() reports. The two
     * must agree; the PostgreSQL suite builds a payment per condition and checks both.
     */
    public function attentionPredicate(): string
    {
        $t = $this->tables;
        return '('.implode(' OR ', [
            "EXISTS (SELECT 1 FROM {$t['operations']} a WHERE a.intent_reference=i.reference AND a.data->>'state' IN ('UNKNOWN','SENDING'))",
            "EXISTS (SELECT 1 FROM {$t['refunds']} a WHERE a.intent_reference=i.reference AND a.state IN ('SENDING','UNKNOWN','PENDING','FAILED'))",
            "EXISTS (SELECT 1 FROM {$t['outbox']} a WHERE a.intent_reference=i.reference AND a.delivered_at IS NULL AND a.attempts>0)",
            "EXISTS (SELECT 1 FROM {$t['reconciliation']} r WHERE r.reference=i.reference AND r.reconcile_attempts>=8 AND {$this->reconciliationPendingPredicate()})",
            "i.data->>'fulfillment' IN ('rejected','compensation_required','compensation_requested','compensation_failed')",
            "COALESCE(i.data->>'disputed_minor','0')<>'0'",
            "COALESCE(i.data->>'charged_back_minor','0')<>'0'",
        ]).')';
    }

    /**
     * Queue health limited to what ONE operator may see (0.11). metrics() counts the whole database;
     * shown in a back office it would disclose other tenants' work.
     * - intents (reconciliation) and outbox (product delivery): joined to their intent, with the same
     *   visibility as the list;
     * - inbox (provider webhooks): no intent yet, hence no tenant: counted by the operator's accounts.
     *
     * @param list<string> $accounts
     * @return array{queues: array<string, array<string, int>>, alerts: list<array<string, mixed>>}
     */
    public function operatorHealth(string $project, string $tenant, bool $legacy, array $accounts, int $staleSeconds = 900): array
    {
        if ($staleSeconds < 60 || $staleSeconds > 86400) {
            throw new PaymentError('invalid_stale_threshold', 422);
        }
        $empty = ['pending' => 0, 'exhausted' => 0, 'stalled' => 0, 'oldestDueSeconds' => 0];
        if ($accounts === []) {
            return ['queues' => ['inbox' => $empty, 'outbox' => $empty, 'intents' => $empty], 'alerts' => []];
        }
        [$visible, $visibleArgs] = $this->visibility('i', $project, $tenant, $legacy, $accounts);
        $t = $this->tables;
        $queues = [
            'inbox' => ['source' => "{$t['inbox']} q", 'pending' => "q.state<>'PROCESSED' AND q.account_alias = ANY(?::text[])", 'args' => ['{'.implode(',', $accounts).'}'], 'attempts' => 'q.attempts', 'due' => 'q.next_due', 'lease' => 'q.leased_until'],
            'outbox' => ['source' => "{$t['outbox']} q JOIN {$t['intents']} i ON i.reference=q.intent_reference", 'pending' => "q.delivered_at IS NULL AND {$visible}", 'args' => $visibleArgs, 'attempts' => 'q.attempts', 'due' => 'q.next_due', 'lease' => 'q.leased_until'],
            'intents' => ['source' => "{$t['reconciliation']} r JOIN {$t['intents']} i USING(reference)", 'pending' => "{$this->reconciliationPendingPredicate()} AND {$this->notParked()} AND {$visible}", 'args' => $visibleArgs, 'attempts' => 'r.reconcile_attempts', 'due' => 'r.reconcile_due', 'lease' => 'r.reconcile_until'],
        ];
        $result = [];
        $alerts = [];
        foreach ($queues as $queue => $q) {
            $row = $this->row("SELECT count(*) AS pending,count(*) FILTER(WHERE {$q['attempts']}>=8) AS exhausted,
                count(*) FILTER(WHERE {$q['attempts']}<8 AND {$q['due']}<clock_timestamp()-(? * interval '1 second') AND ({$q['lease']} IS NULL OR {$q['lease']}<=clock_timestamp())) AS stalled,
                COALESCE(floor(extract(epoch FROM clock_timestamp()-min({$q['due']}) FILTER(WHERE {$q['attempts']}<8)))::bigint,0) AS oldest_due_seconds
                FROM {$q['source']} WHERE {$q['pending']}", [$staleSeconds, ...$q['args']]);
            $result[$queue] = ['pending' => (int) $row['pending'], 'exhausted' => (int) $row['exhausted'], 'stalled' => (int) $row['stalled'], 'oldestDueSeconds' => max(0, (int) $row['oldest_due_seconds'])];
            foreach (['exhausted', 'stalled'] as $condition) {
                if ($result[$queue][$condition] > 0) {
                    $alerts[] = ['queue' => $queue, 'condition' => $condition, 'count' => $result[$queue][$condition]];
                }
            }
        }
        return ['queues' => $result, 'alerts' => $alerts];
    }

    /**
     * Disputes recorded for one payment (0.11): the local operation reference, its state and amount,
     * never the provider's case identifier.
     *
     * @return list<array{operationReference: string, state: string, minor: int, currency: string}>
     */
    public function operatorDisputes(string $reference): array
    {
        $t = $this->tables;
        $rows = $this->query("SELECT o.reference::text AS reference, o.data->>'dispute_state' AS state, x.minor, x.currency
            FROM {$t['operations']} o
            JOIN {$t['intents']} i ON i.reference=o.intent_reference
            JOIN {$t['transactions']} x ON x.intent_reference=o.intent_reference AND x.account_identity=i.data->>'account_identity' AND x.remote_id=o.data->>'provider_id' AND x.kind='dispute_opened'
            WHERE o.intent_reference=? AND o.kind='dispute' ORDER BY o.id", [$reference])->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_map(static fn (array $row): array => ['operationReference' => (string) $row['reference'], 'state' => (string) $row['state'], 'minor' => (int) $row['minor'], 'currency' => (string) $row['currency']], $rows));
    }

    /**
     * Everything an operator detail shows about one intent, as identifiers and states only: no request
     * keys, remote keys, provider bodies or personal data.
     *
     * @param array<string, mixed> $intent
     * @return array{operations: list<array<string, mixed>>, refunds: list<array<string, mixed>>, outbox: list<array<string, mixed>>, reconciliation: array<string, mixed>|null, inbox: list<array<string, mixed>>}
     */
    public function operatorTimeline(array $intent): array
    {
        $reference = $intent['reference'];
        $operations = array_map(
            fn (array $row): array => ['reference' => $row['reference'], 'kind' => $row['kind'], 'state' => $row['state'], 'createdAt' => $row['created_at'] === null ? null : (int) $row['created_at']],
            $this->query("SELECT reference, kind, data->>'state' AS state, (data->>'created_at')::bigint AS created_at FROM {$this->tables['operations']} WHERE intent_reference=? ORDER BY id", [$reference])->fetchAll(PDO::FETCH_ASSOC)
        );
        $refunds = array_map(
            fn (array $row): array => ['reference' => $row['reference'], 'state' => $row['state'], 'minor' => (int) $row['minor'], 'currency' => $row['currency'], 'byOperator' => str_starts_with($row['request_key'], 'operator:'), 'compensation' => str_starts_with($row['request_key'], 'compensation:')],
            $this->query("SELECT reference, state, minor, currency, request_key FROM {$this->tables['refunds']} WHERE intent_reference=? ORDER BY reference", [$reference])->fetchAll(PDO::FETCH_ASSOC)
        );
        $outbox = array_map(
            fn (array $row): array => ['type' => $row['type'], 'delivered' => $row['delivered_at'] !== null, 'attempts' => (int) $row['attempts'], 'createdAt' => $row['created_at']],
            $this->query("SELECT type, delivered_at, attempts, created_at FROM {$this->tables['outbox']} WHERE intent_reference=? ORDER BY created_at", [$reference])->fetchAll(PDO::FETCH_ASSOC)
        );
        $reconciliation = $this->query("SELECT reconcile_attempts AS attempts, reconcile_due AS due, (reconcile_until IS NOT NULL AND reconcile_until>clock_timestamp()) AS leased FROM {$this->tables['reconciliation']} WHERE reference=?", [$reference])->fetch(PDO::FETCH_ASSOC) ?: null;
        $inbox = $intent['provider_id'] === null ? [] : array_map(
            fn (array $row): array => ['state' => $row['state'], 'attempts' => (int) $row['attempts']],
            $this->query("SELECT state, attempts FROM {$this->tables['inbox']} WHERE account_identity=? AND resource_id=? ORDER BY id", [$intent['account_identity'], $intent['provider_id']])->fetchAll(PDO::FETCH_ASSOC)
        );
        if ($reconciliation !== null) {
            $reconciliation = ['attempts' => (int) $reconciliation['attempts'], 'due' => $reconciliation['due'], 'leased' => (bool) $reconciliation['leased']];
        }
        return ['operations' => array_values($operations), 'refunds' => array_values($refunds), 'outbox' => array_values($outbox), 'reconciliation' => $reconciliation, 'inbox' => array_values($inbox)];
    }

    /** Money reserved by refunds that are not final yet; it is not refundable again. */
    public function reservedRefundMinor(string $intentReference): int
    {
        return (int) $this->query("SELECT COALESCE(sum(minor),0) FROM {$this->tables['refunds']} WHERE intent_reference=? AND state IN ('PREPARED','SENDING','UNKNOWN','PENDING','CONFIRMED')", [$intentReference])->fetchColumn();
    }

    /** Whether the background reconciliation still has something to observe for this intent. */
    public function reconciliationPending(string $reference): bool
    {
        return (bool) $this->query("SELECT 1 FROM {$this->tables['intents']} i JOIN {$this->tables['reconciliation']} r USING(reference) WHERE i.reference=? AND {$this->reconciliationPendingPredicate()}", [$reference])->fetchColumn();
    }

    /**
     * Brings a PENDING reconciliation forward (0.10.0). It never resets attempts: an exhausted item
     * stays exhausted and needs the reviewed replay (actor + evidence), not a button.
     *
     * @return 'scheduled'|'exhausted'|'not_pending'|'leased'
     */
    public function requestReconciliation(string $reference): string
    {
        return $this->transaction(function () use ($reference): string {
            $row = $this->query("SELECT r.reconcile_attempts, (r.reconcile_until IS NOT NULL AND r.reconcile_until>clock_timestamp()) AS leased
                FROM {$this->tables['reconciliation']} r JOIN {$this->tables['intents']} i ON i.reference=r.reference
                WHERE r.reference=? AND {$this->reconciliationPendingPredicate()} FOR UPDATE OF r", [$reference])->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return 'not_pending';
            }
            if ((int) $row['reconcile_attempts'] >= 8) {
                return 'exhausted';
            }
            if ($row['leased']) {
                return 'leased';
            }
            $this->query("UPDATE {$this->tables['reconciliation']} SET reconcile_due=clock_timestamp() WHERE reference=?", [$reference]);
            return 'scheduled';
        });
    }

    /**
     * Known case IDs only. Never discover a dispute by matching aggregate money.
     *
     * @return list<string>
     */
    public function pendingDisputeIds(string $intentReference): array
    {
        return $this->strings("SELECT data->>'provider_id' FROM {$this->tables['operations']} WHERE intent_reference=? AND kind='dispute' AND data->>'dispute_state'='opened' AND data->>'provider_id' IS NOT NULL ORDER BY reference", [$intentReference]);
    }

    /** @param array<string, mixed> $intent */
    public function insertIntent(array $intent): void
    {
        $this->query("INSERT INTO {$this->tables['intents']} (reference,scope,subject,version,data) VALUES (?,?,?,?,?::jsonb)", [$intent['reference'], $intent['scope'], $intent['subject'], $intent['version'], CanonicalJson::encode($intent)]);
        $this->query("INSERT INTO {$this->tables['reconciliation']} (reference) VALUES (?)", [$intent['reference']]);
    }

    /** @param array<string, mixed> $operation */
    public function insertOperation(array $operation): void
    {
        $this->query("INSERT INTO {$this->tables['operations']} (reference,intent_reference,scope,account_alias,kind,request_key,data) VALUES (?,?,?,?,?,?,?::jsonb)", [$operation['reference'], $operation['intent_reference'], $operation['scope'], $operation['account_alias'], $operation['kind'], $operation['key'], CanonicalJson::encode($operation)]);
    }

    /** @param array<string, mixed> $intent */
    public function saveIntent(array $intent, int $expectedVersion): bool
    {
        return $this->query("UPDATE {$this->tables['intents']} SET version=?,data=?::jsonb WHERE reference=? AND version=?", [$intent['version'], CanonicalJson::encode($intent), $intent['reference'], $expectedVersion])->rowCount() === 1;
    }

    /** @param array<string, mixed> $operation */
    public function saveOperation(array $operation): void
    {
        if ($this->query("UPDATE {$this->tables['operations']} SET data=?::jsonb WHERE reference=?", [CanonicalJson::encode($operation), $operation['reference']])->rowCount() !== 1) {
            throw new PaymentError('missing_operation', 503);
        }
    }

    /** @param array<string, mixed> $intent */
    public function recordCapture(array $intent, string $remoteTransaction): void
    {
        $this->query("INSERT INTO {$this->tables['transactions']} (intent_reference,account_identity,remote_id,kind,minor,currency) VALUES (?,?,?,'capture',?,?) ON CONFLICT (account_identity,remote_id,kind) DO NOTHING", [$intent['reference'], $intent['account_identity'], $remoteTransaction, $intent['captured_minor'], $intent['currency']]);
        $row = $this->row("SELECT intent_reference,minor,currency FROM {$this->tables['transactions']} WHERE account_identity=? AND remote_id=? AND kind='capture'", [$intent['account_identity'], $remoteTransaction]);
        if ($row['intent_reference'] !== $intent['reference'] || (string) $row['minor'] !== $intent['captured_minor'] || $row['currency'] !== $intent['currency']) {
            throw new PaymentError('ledger_conflict', 409);
        }
    }

    /** @param array<string, mixed> $payload */
    public function recordEvent(string $eventId, string $type, array $payload): void
    {
        if (!in_array($type, ['payment.captured','payment.failed','payment.refunded','payment.dispute_updated'], true) || ($payload['version'] ?? null) !== 1) {
            throw new PaymentError('unsupported_event', 503);
        }
        $keys = ['version','reference','subject','minor','currency'];
        // payment.captured and payment.failed (0.12.0) are payment transitions; the others name an operation.
        $transition = in_array($type, ['payment.captured', 'payment.failed'], true);
        if (!$transition) {
            $keys = array_merge($keys, ['observationVersion','operationReference']);
        }
        if ($type === 'payment.dispute_updated' || $type === 'payment.failed') {
            $keys[] = 'state';
        }
        $actual = array_keys($payload);
        sort($actual);
        sort($keys);
        if ($actual !== $keys || !is_string($payload['subject']) || $payload['subject'] === '' || strlen($payload['subject']) > 128 || !is_string($payload['minor']) || !preg_match('/^[1-9][0-9]{0,18}$/D', $payload['minor']) || (strlen($payload['minor']) === 19 && strcmp($payload['minor'], '9223372036854775807') > 0) || !is_string($payload['currency']) || !preg_match('/^[A-Z]{3}$/D', $payload['currency'])) {
            throw new PaymentError('invalid_event', 503);
        }
        foreach ([$eventId,$payload['reference'],...($transition ? [] : [$payload['operationReference']])] as $id) {
            if (!is_string($id) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id)) {
                throw new PaymentError('invalid_event', 503);
            }
        }
        if (!$transition && (!is_int($payload['observationVersion']) || $payload['observationVersion'] < 1)) {
            throw new PaymentError('invalid_event', 503);
        }
        if ($type === 'payment.dispute_updated' && !in_array($payload['state'], ['opened','won','lost'], true)) {
            throw new PaymentError('invalid_event', 503);
        }
        if ($type === 'payment.failed' && !in_array($payload['state'], ['failed','canceled'], true)) {
            throw new PaymentError('invalid_event', 503);
        }
        $this->query("INSERT INTO {$this->tables['outbox']} (event_id,intent_reference,type,version,payload) VALUES (?,?,?,1,?::jsonb)", [$eventId, $payload['reference'], $type, CanonicalJson::encode($payload)]);
    }

    /**
     * Claim is committed before a consumer is called; no I/O under a row lock.
     *
     * @return array<string, mixed>|null
     */
    public function claimEvent(int $leaseSeconds = 60): ?array
    {
        if ($leaseSeconds < 1 || $leaseSeconds > 3600) {
            throw new PaymentError('invalid_lease', 422);
        }
        return $this->transaction(function () use ($leaseSeconds): ?array {
            $row = $this->query("SELECT * FROM {$this->tables['outbox']} WHERE delivered_at IS NULL AND attempts<8 AND next_due<=clock_timestamp() AND (leased_until IS NULL OR leased_until<=clock_timestamp()) ORDER BY next_due,event_id FOR UPDATE SKIP LOCKED LIMIT 1", [])->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $token = CanonicalJson::uuid();
            $this->query("UPDATE {$this->tables['outbox']} SET lease_token=?,leased_until=clock_timestamp()+(? * interval '1 second'),attempts=attempts+1 WHERE event_id=?", [$token, $leaseSeconds, $row['event_id']]);
            return ['eventId' => $row['event_id'], 'type' => $row['type'], 'version' => (int) $row['version'], 'payload' => json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR), 'leaseToken' => $token];
        });
    }

    public function acknowledgeEvent(string $eventId, string $token): bool
    {
        return $this->query("UPDATE {$this->tables['outbox']} SET delivered_at=clock_timestamp(),lease_token=NULL,leased_until=NULL WHERE event_id=? AND lease_token=? AND leased_until>clock_timestamp() AND delivered_at IS NULL", [$eventId, $token])->rowCount() === 1;
    }

    public function failEvent(string $eventId, string $token): bool
    {
        return $this->query("UPDATE {$this->tables['outbox']} SET lease_token=NULL,leased_until=NULL,next_due=clock_timestamp()+(LEAST(300,5*power(2,attempts-1))*interval '1 second') WHERE event_id=? AND lease_token=? AND leased_until>clock_timestamp() AND delivered_at IS NULL", [$eventId, $token])->rowCount() === 1;
    }

    public function finishFulfillment(string $reference, string $state): void
    {
        if (!in_array($state, ['delivered', 'compensation_required', 'compensation_requested'], true)) {
            throw new PaymentError('invalid_fulfillment', 422);
        }
        $this->transaction(function () use ($reference, $state): void {
            $intent = $this->intent($reference, true) ?? throw new PaymentError('not_found', 404);
            if (in_array($intent['fulfillment'], ['delivered', 'compensation_requested'], true)) {
                if ($intent['fulfillment'] !== $state) {
                    throw new PaymentError('fulfillment_conflict', 409);
                }
                return;
            }
            if ($intent['captured_minor'] === '0') {
                throw new PaymentError('capture_required', 409);
            }
            if ($intent['fulfillment'] === 'compensation_required' && $state === 'delivered') {
                throw new PaymentError('fulfillment_conflict', 409);
            }
            if ($state === 'compensation_requested' && $intent['fulfillment'] !== 'compensation_required') {
                throw new PaymentError('compensation_not_required', 409);
            }
            $version = $intent['version'];
            $intent['version']++;
            $intent['fulfillment'] = $state;
            if ($state === 'compensation_required' && ($intent['compensation'] ?? null) !== 'completed') {
                $intent['compensation'] = $intent['refunded_minor'] === $intent['captured_minor'] ? 'completed' : 'pending';
            }
            if (!$this->saveIntent($intent, $version)) {
                throw new PaymentError('concurrent_fulfillment', 409);
            }
        });
    }

    /**
     * The product has durably acknowledged a business resolution, not a financial reversal.
     *
     * @param array<string, mixed> $ack
     */
    public function completeManualCompensation(string $reference, array $ack): void
    {
        $this->transaction(function () use ($reference, $ack): void {
            $intent = $this->intent($reference, true) ?? throw new PaymentError('not_found', 404);
            if ($intent['fulfillment'] !== 'compensation_requested') {
                throw new PaymentError('compensation_not_requested', 409);
            }
            if (isset($intent['compensation_ack'])) {
                if (CanonicalJson::encode($intent['compensation_ack']) !== CanonicalJson::encode($ack)) {
                    throw new PaymentError('compensation_acknowledgement_conflict', 409);
                }
                return;
            }
            if (($ack['reference'] ?? null) !== $reference || ($ack['kind'] ?? null) !== 'manual_business_resolution' || ($ack['version'] ?? null) !== 1) {
                throw new PaymentError('invalid_compensation_acknowledgement', 422);
            }
            $version = $intent['version'];
            $intent['version']++;
            $intent['compensation'] = 'completed';
            $intent['compensation_ack'] = $ack;
            $intent['compensation_acknowledged_at'] = gmdate('c');
            if (!$this->saveIntent($intent, $version)) {
                throw new PaymentError('concurrent_compensation', 409);
            }
        });
    }

    /**
     * Reserve before I/O. UNKNOWN/PENDING/CONFIRMED never release this reservation.
     *
     * @return array<string, mixed>
     */
    public function reserveRefund(string $intentReference, string $key, int $minor): array
    {
        if ($minor <= 0 || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $key)) {
            throw new PaymentError('invalid_refund', 422);
        }
        return $this->transaction(function () use ($intentReference, $key, $minor): array {
            $intent = $this->intent($intentReference, true) ?? throw new PaymentError('not_found', 404);
            $existing = $this->query("SELECT * FROM {$this->tables['refunds']} WHERE intent_reference=? AND request_key=?", [$intentReference, $key])->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                if ((int) $existing['minor'] !== $minor) {
                    throw new PaymentError('idempotency_conflict', 409);
                }
                return $existing;
            }
            if (($intent['disputed_minor'] ?? '0') !== '0' || ($intent['charged_back_minor'] ?? '0') !== '0') {
                throw new PaymentError('dispute_requires_review', 409);
            }
            $reserved = $this->query("SELECT COALESCE(SUM(minor),0) FROM {$this->tables['refunds']} WHERE intent_reference=? AND state IN ('PREPARED','SENDING','UNKNOWN','PENDING','CONFIRMED')", [$intentReference])->fetchColumn();
            $returned = $this->query("SELECT COALESCE(SUM(minor),0) FROM {$this->tables['transactions']} WHERE intent_reference=? AND kind='refund'", [$intentReference])->fetchColumn();
            // Subtract before comparing; never sum potentially overflowing signed integers in PHP.
            $available = (int) $intent['captured_minor'] - (int) $returned;
            if ($available < 0 || (int) $reserved > $available || $minor > $available - (int) $reserved) {
                throw new PaymentError('insufficient_refundable_balance', 409);
            }
            $reference = CanonicalJson::uuid();
            $this->query("INSERT INTO {$this->tables['refunds']} (reference,intent_reference,request_key,remote_key,minor,currency,state) VALUES (?,?,?,?,?,?,'PREPARED')", [$reference, $intentReference, $key, CanonicalJson::uuid(), $minor, $intent['currency']]);
            $this->rearmReconciliation($intentReference);
            return $this->row("SELECT * FROM {$this->tables['refunds']} WHERE reference=?", [$reference]);
        });
    }

    public function markRefundUncertain(string $reference): void
    {
        $this->query("UPDATE {$this->tables['refunds']} SET state='UNKNOWN' WHERE reference=? AND state IN ('PREPARED','SENDING','PENDING')", [$reference]);
    }

    /** @return array<string, mixed>|null */
    public function refundOperation(string $reference): ?array
    {
        $row = $this->query("SELECT * FROM {$this->tables['refunds']} WHERE reference=?", [$reference])->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Reviewed individual correlation only: keep the reservation and let read-only recovery finish.
     *
     * @param array<string, mixed> $audit
     */
    public function bindReviewedRefund(string $reference, string $providerId, array $audit): void
    {
        $this->transaction(function () use ($reference, $providerId, $audit): void {
            $observed = $this->refundOperation($reference) ?? throw new PaymentError('not_found', 404);
            $intent = $this->intent($observed['intent_reference'], true) ?? throw new PaymentError('not_found', 404);
            $refund = $this->refundOperation($reference) ?? throw new PaymentError('not_found', 404);
            $existing = $intent['refund_resolution_audits'][$reference] ?? null;
            if ($existing !== null) {
                if (CanonicalJson::encode($existing['decision']) !== CanonicalJson::encode($audit)) {
                    throw new PaymentError('refund_resolution_conflict', 409);
                }
                return;
            }
            if (!in_array($refund['state'], ['SENDING', 'UNKNOWN', 'PENDING'], true)
                || ($refund['provider_id'] !== null && $refund['provider_id'] !== $providerId)) {
                throw new PaymentError('refund_resolution_conflict', 409);
            }
            $version = $intent['version'];
            $intent['version']++;
            $intent['refund_resolution_audits'][$reference] = ['decision' => $audit, 'recordedAt' => gmdate('c')];
            if (!$this->saveIntent($intent, $version)) {
                throw new PaymentError('concurrent_refund_resolution', 409);
            }
            $this->query("UPDATE {$this->tables['refunds']} SET state='PENDING',provider_id=? WHERE reference=?", [$providerId, $reference]);
            $this->rearmReconciliation($refund['intent_reference']);
        });
    }

    /**
     * Only sent operations: PREPARED requires a separately authorized command, never worker POST.
     *
     * @return list<string>
     */
    public function pendingRefundReferences(string $intentReference): array
    {
        return $this->strings("SELECT reference FROM {$this->tables['refunds']} WHERE intent_reference=? AND state IN ('SENDING','UNKNOWN','PENDING') ORDER BY reference", [$intentReference]);
    }

    /** @return array<string, mixed>|null */
    public function refundByKey(string $intentReference, string $key): ?array
    {
        $row = $this->query("SELECT * FROM {$this->tables['refunds']} WHERE intent_reference=? AND request_key=?", [$intentReference,$key])->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function claimRefund(string $reference): bool
    {
        return $this->transaction(function () use ($reference): bool {
            $refund = $this->refundOperation($reference) ?? throw new PaymentError('not_found', 404);
            $intent = $this->intent($refund['intent_reference'], true) ?? throw new PaymentError('not_found', 404);
            if ($refund['state'] === 'PREPARED' && (($intent['disputed_minor'] ?? '0') !== '0' || ($intent['charged_back_minor'] ?? '0') !== '0')) {
                throw new PaymentError('dispute_requires_review', 409);
            }
            return $this->query("UPDATE {$this->tables['refunds']} SET state='SENDING' WHERE reference=? AND state='PREPARED'", [$reference])->rowCount() === 1;
        });
    }

    public function observePendingRefund(string $reference, string $providerId): void
    {
        $this->transaction(function () use ($reference, $providerId): void {
            $refund = $this->refundOperation($reference) ?? throw new PaymentError('not_found', 404);
            $this->intent($refund['intent_reference'], true);
            $refund = $this->refundOperation($reference) ?? throw new PaymentError('not_found', 404);
            if ($refund['provider_id'] !== null && $refund['provider_id'] !== $providerId) {
                throw new PaymentError('refund_evidence_invalid', 409);
            }
            // A delayed pending response cannot downgrade a completed refund.
            if (in_array($refund['state'], ['SENDING','UNKNOWN','PENDING'], true)) {
                $this->query("UPDATE {$this->tables['refunds']} SET state='PENDING',provider_id=? WHERE reference=?", [$providerId,$reference]);
                if ($refund['provider_id'] === null) {
                    // New correlation evidence may unblock an exhausted queue. Re-observing the
                    // same pending ID must not reset the bounded retry budget on every poll.
                    $this->rearmReconciliation($refund['intent_reference']);
                }
            }
        });
    }

    /** Trusted individual provider evidence, never an inference from aggregate refunded totals. */
    public function confirmRefund(string $reference, string $providerRefundId, \Ronu\PaymentGateways\Money $amount): void
    {
        if ($providerRefundId === '' || strlen($providerRefundId) > 128) {
            throw new PaymentError('refund_evidence_invalid', 422);
        }
        $this->transaction(function () use ($reference, $providerRefundId, $amount): void {
            $initial = $this->query("SELECT * FROM {$this->tables['refunds']} WHERE reference=?", [$reference])->fetch(PDO::FETCH_ASSOC);
            if (!$initial) {
                throw new PaymentError('not_found', 404);
            }
            $intent = $this->intent($initial['intent_reference'], true) ?? throw new PaymentError('not_found', 404);
            $refund = $this->row("SELECT * FROM {$this->tables['refunds']} WHERE reference=? FOR UPDATE", [$reference]);
            // A repeated confirmation (webhook and worker read racing) is a no-op: one ledger row,
            // one balance change and one product event per refund operation.
            if ($refund['state'] === 'COMPLETED' && $refund['provider_id'] === $providerRefundId) {
                return;
            }
            if ((int) $refund['minor'] !== $amount->minor || $refund['currency'] !== $amount->currency || ($refund['provider_id'] !== null && $refund['provider_id'] !== $providerRefundId)) {
                throw new PaymentError('refund_evidence_invalid', 409);
            }
            $this->query("INSERT INTO {$this->tables['transactions']} (intent_reference,account_identity,remote_id,kind,minor,currency) VALUES (?,?,?,'refund',?,?) ON CONFLICT(account_identity,remote_id,kind) DO NOTHING", [$intent['reference'], $intent['account_identity'], $providerRefundId, $amount->minor, $amount->currency]);
            $ledger = $this->row("SELECT intent_reference,minor,currency FROM {$this->tables['transactions']} WHERE account_identity=? AND remote_id=? AND kind='refund'", [$intent['account_identity'], $providerRefundId]);
            if ($ledger['intent_reference'] !== $intent['reference'] || (int) $ledger['minor'] !== $amount->minor || $ledger['currency'] !== $amount->currency) {
                throw new PaymentError('refund_evidence_invalid', 409);
            }
            // One remote refund cannot settle two reservations, even if amounts happen to match.
            $other = $this->query("SELECT reference FROM {$this->tables['refunds']} WHERE intent_reference=? AND provider_id=? AND reference<>?", [$intent['reference'], $providerRefundId, $reference])->fetchColumn();
            if ($other !== false) {
                throw new PaymentError('refund_identity_already_used', 409);
            }
            $this->query("UPDATE {$this->tables['refunds']} SET state='COMPLETED',provider_id=? WHERE reference=?", [$providerRefundId, $reference]);
            $this->updateRefundBalance($intent);
            // An operational refund is a commercial fact the product must apply once. A compensation
            // refund is the product's own request and is acknowledged through its compensation flow.
            if (!str_starts_with((string) $refund['request_key'], 'compensation:')) {
                $this->recordEvent(CanonicalJson::uuid(), 'payment.refunded', ['version' => 1,'observationVersion' => $intent['version'] + 1,'reference' => $intent['reference'],'subject' => $intent['subject'],'operationReference' => $reference,'minor' => (string) $amount->minor,'currency' => $amount->currency]);
            }
        });
    }

    /**
     * Individual evidence only. Uncorrelated UNKNOWN commands stay reserved, even for equal amounts.
     *
     * @param array<string, mixed> $observed
     */
    public function recordExternalRefund(array $observed, \Ronu\PaymentGateways\Refund $refund): bool
    {
        if ($refund->id === '' || strlen($refund->id) > 128 || !$refund->succeeded() || $refund->amount->minor < 1 || $refund->paymentId !== $observed['provider_id'] || $refund->amount->currency !== $observed['currency']) {
            throw new PaymentError('refund_evidence_invalid', 503);
        }
        return $this->transaction(function () use ($observed, $refund): bool {
            $intent = $this->intent($observed['reference'], true) ?? throw new PaymentError('not_found', 404);
            if ($intent['version'] !== $observed['version']) {
                return false;
            }
            if ($intent['account_identity'] !== $observed['account_identity'] || $intent['provider_id'] !== $refund->paymentId || $intent['currency'] !== $refund->amount->currency) {
                throw new PaymentError('refund_evidence_invalid', 409);
            }
            if ($intent['captured_minor'] === '0') {
                throw new PaymentError('capture_required', 409);
            }
            $key = 'external-refund:'.hash('sha256', $intent['account_identity'].'/'.$refund->id);
            $journal = $this->query("SELECT data FROM {$this->tables['operations']} WHERE scope=? AND account_alias=? AND kind='observation' AND request_key=?", [$intent['scope'],$intent['account_alias'],$key])->fetchColumn();
            $fingerprint = hash('sha256', CanonicalJson::encode(['intent' => $intent['reference'],'account' => $intent['account_identity'],'payment' => $refund->paymentId,'refund' => $refund->id,'minor' => (string)$refund->amount->minor,'currency' => $refund->amount->currency]));
            if ($journal !== false) {
                $operation = $this->decode($journal);
                if ($operation['fingerprint'] !== $fingerprint) {
                    throw new PaymentError('refund_evidence_invalid', 409);
                }
                return true;
            }
            $this->query("INSERT INTO {$this->tables['transactions']} (intent_reference,account_identity,remote_id,kind,minor,currency) VALUES (?,?,?,'refund',?,?) ON CONFLICT(account_identity,remote_id,kind) DO NOTHING", [$intent['reference'],$intent['account_identity'],$refund->id,$refund->amount->minor,$refund->amount->currency]);
            $movement = $this->row("SELECT intent_reference,minor,currency FROM {$this->tables['transactions']} WHERE account_identity=? AND remote_id=? AND kind='refund'", [$intent['account_identity'],$refund->id]);
            if ($movement['intent_reference'] !== $intent['reference'] || (string)$movement['minor'] !== (string)$refund->amount->minor || $movement['currency'] !== $refund->amount->currency) {
                throw new PaymentError('refund_evidence_invalid', 409);
            }
            // Link only an already known provider ID. Never correlate by amount or by refunded totals.
            $local = $this->query("SELECT * FROM {$this->tables['refunds']} WHERE intent_reference=? AND provider_id=?", [$intent['reference'],$refund->id])->fetch(PDO::FETCH_ASSOC);
            if ($local) {
                if ((string)$local['minor'] !== (string)$refund->amount->minor || $local['currency'] !== $refund->amount->currency) {
                    throw new PaymentError('refund_evidence_invalid', 409);
                }
                $this->query("UPDATE {$this->tables['refunds']} SET state='COMPLETED' WHERE reference=?", [$local['reference']]);
            }
            $operation = ['reference' => CanonicalJson::uuid(),'intent_reference' => $intent['reference'],'scope' => $intent['scope'],'account_alias' => $intent['account_alias'],'kind' => 'observation','key' => $key,'fingerprint' => $fingerprint,'fingerprint_version' => 1,'state' => 'CONFIRMED'];
            $this->insertOperation($operation);
            $this->updateRefundBalance($intent);
            $this->recordEvent(CanonicalJson::uuid(), 'payment.refunded', ['version' => 1,'observationVersion' => $intent['version'] + 1,'reference' => $intent['reference'],'subject' => $intent['subject'],'operationReference' => $operation['reference'],'minor' => (string)$refund->amount->minor,'currency' => $refund->amount->currency]);
            return true;
        });
    }

    /** @param array<string, mixed> $intent */
    private function updateRefundBalance(array $intent): void
    {
        // SUM(bigint) is numeric in PostgreSQL. Compare before converting: PHP casts would saturate overflow.
        $row = $this->row("SELECT SUM(minor) AS total,SUM(minor)>?::bigint AS exceeds FROM {$this->tables['transactions']} WHERE intent_reference=? AND kind='refund'", [$intent['captured_minor'],$intent['reference']]);
        if ($row['exceeds']) {
            throw new PaymentError('refund_balance_mismatch', 409);
        }
        $intent['refunded_minor'] = (string)$row['total'];
        $intent['state'] = $intent['refunded_minor'] === $intent['captured_minor'] ? 'refunded' : 'partially_refunded';
        if ($intent['state'] === 'refunded' && in_array($intent['fulfillment'], ['compensation_required','compensation_requested'], true)) {
            $intent['compensation'] = 'completed';
        }
        if (($intent['disputed_minor'] ?? '0') !== '0' || ($intent['charged_back_minor'] ?? '0') !== '0') {
            $intent['state'] = 'disputed';
        }
        $version = $intent['version'];
        $intent['version']++;
        if (!$this->saveIntent($intent, $version)) {
            throw new PaymentError('concurrent_observation', 409);
        }
    }

    /**
     * Journal, lifecycle ledger and notification commit together. Terminal outcomes cannot regress.
     *
     * @param array<string, mixed> $observed
     */
    public function recordDispute(array $observed, DisputeEvidence $evidence): bool
    {
        return $this->transaction(function () use ($observed, $evidence): bool {
            $intent = $this->intent($observed['reference'], true) ?? throw new PaymentError('not_found', 404);
            if ($intent['version'] !== $observed['version']) {
                return false;
            }
            if ($intent['account_identity'] !== $observed['account_identity'] || $evidence->paymentId !== $intent['provider_id'] || $evidence->amount->currency !== $intent['currency'] || $intent['captured_minor'] === '0' || $evidence->amount->minor > (int)$intent['captured_minor']) {
                throw new PaymentError('dispute_evidence_invalid', 409);
            }
            $key = 'dispute:'.hash('sha256', $intent['account_identity'].'/'.$evidence->id);
            $fingerprint = hash('sha256', CanonicalJson::encode(['intent' => $intent['reference'],'account' => $intent['account_identity'],'payment' => $evidence->paymentId,'dispute' => $evidence->id,'minor' => (string)$evidence->amount->minor,'currency' => $evidence->amount->currency]));
            $operation = $this->one("SELECT data FROM {$this->tables['operations']} WHERE scope=? AND account_alias=? AND kind='dispute' AND request_key=?", [$intent['scope'],$intent['account_alias'],$key]);
            if ($operation !== null) {
                if ($operation['fingerprint'] !== $fingerprint) {
                    throw new PaymentError('dispute_evidence_invalid', 409);
                }
                if ($operation['dispute_state'] === $evidence->state) {
                    return true;
                }
                if ($operation['dispute_state'] !== 'opened') {
                    throw new PaymentError('stale_dispute_observation', 409);
                }
            }
            $kinds = $evidence->state === 'opened' ? ['dispute_opened'] : ['dispute_opened','dispute_'.$evidence->state];
            foreach ($kinds as $kind) {
                $this->query("INSERT INTO {$this->tables['transactions']} (intent_reference,account_identity,remote_id,kind,minor,currency) VALUES (?,?,?,?,?,?) ON CONFLICT(account_identity,remote_id,kind) DO NOTHING", [$intent['reference'],$intent['account_identity'],$evidence->id,$kind,$evidence->amount->minor,$evidence->amount->currency]);
                $row = $this->row("SELECT intent_reference,minor,currency FROM {$this->tables['transactions']} WHERE account_identity=? AND remote_id=? AND kind=?", [$intent['account_identity'],$evidence->id,$kind]);
                if ($row['intent_reference'] !== $intent['reference'] || (string)$row['minor'] !== (string)$evidence->amount->minor || $row['currency'] !== $evidence->amount->currency) {
                    throw new PaymentError('dispute_evidence_invalid', 409);
                }
            }
            if ($operation === null) {
                $operation = ['reference' => CanonicalJson::uuid(),'intent_reference' => $intent['reference'],'scope' => $intent['scope'],'account_alias' => $intent['account_alias'],'kind' => 'dispute','key' => $key,'fingerprint' => $fingerprint,'fingerprint_version' => 1,'state' => 'CONFIRMED','dispute_state' => $evidence->state,'provider_id' => $evidence->id];
                $this->insertOperation($operation);
            } else {
                $operation['dispute_state'] = $evidence->state;
                $operation['provider_id'] = $evidence->id;
                $this->saveOperation($operation);
            }
            $totals = $this->row("SELECT pending::text,lost::text,(pending<0 OR pending+lost>?::bigint) AS invalid FROM (
                SELECT COALESCE(SUM(CASE WHEN kind='dispute_opened' THEN minor WHEN kind IN ('dispute_won','dispute_lost') THEN -minor ELSE 0 END),0) AS pending,
                COALESCE(SUM(minor) FILTER(WHERE kind='dispute_lost'),0) AS lost
                FROM {$this->tables['transactions']} WHERE intent_reference=?
            ) balances", [$intent['captured_minor'],$intent['reference']]);
            if ($totals['invalid']) {
                throw new PaymentError('dispute_balance_mismatch', 409);
            }
            $intent['disputed_minor'] = $totals['pending'];
            $intent['charged_back_minor'] = $totals['lost'];
            $intent['state'] = $totals['pending'] !== '0' || $totals['lost'] !== '0' ? 'disputed' : ($intent['refunded_minor'] === '0' ? 'captured' : ($intent['refunded_minor'] === $intent['captured_minor'] ? 'refunded' : 'partially_refunded'));
            $version = $intent['version'];
            $intent['version']++;
            if (!$this->saveIntent($intent, $version)) {
                throw new PaymentError('concurrent_observation', 409);
            }
            $this->recordEvent(CanonicalJson::uuid(), 'payment.dispute_updated', ['version' => 1,'observationVersion' => $intent['version'],'reference' => $intent['reference'],'subject' => $intent['subject'],'operationReference' => $operation['reference'],'state' => $evidence->state,'minor' => (string)$evidence->amount->minor,'currency' => $evidence->amount->currency]);
            $this->rearmReconciliation($intent['reference']);
            return true;
        });
    }

    /** @param array<string, string|list<string>> $headers */
    public function receiveWebhook(Account $account, array $headers, string $rawBody): string
    {
        if ($this->db->inTransaction()) {
            throw new PaymentError('webhook_io_inside_transaction', 503);
        }
        if (strlen($rawBody) > 262144) {
            throw new PaymentError('webhook_too_large', 413);
        }
        // Verification sees untouched bytes. Persist only the signed identity and resource correlation.
        $event = $this->verifyWebhook($account, $headers, $rawBody);
        if ($event->gateway !== $account->gateway->name()) {
            throw new PaymentError('webhook_account_mismatch', 401);
        }
        $resource = $account->gateway->paymentIdForEvent($event);
        if ($event->id === '' || strlen($event->id) > 256 || ($resource !== null && strlen($resource) > 128)) {
            throw new PaymentError('invalid_webhook', 422);
        }
        $this->query("INSERT INTO {$this->tables['inbox']} (account_identity,account_alias,event_id,resource_id) VALUES (?,?,?,?) ON CONFLICT(account_identity,event_id) DO NOTHING", [$account->identity(), $account->alias, $event->id, $resource]);
        $stored = $this->row("SELECT resource_id FROM {$this->tables['inbox']} WHERE account_identity=? AND event_id=?", [$account->identity(), $event->id]);
        if ($stored['resource_id'] !== $resource) {
            throw new PaymentError('webhook_identity_conflict', 409);
        }
        return $event->id;
    }

    /**
     * During a secret rotation the previous secret is tried only after a MISMATCH on the current one
     * and only while its window is open; malformed or stale signatures are never retried.
     *
     * @param array<string, string|list<string>> $headers
     */
    private function verifyWebhook(Account $account, array $headers, string $rawBody): WebhookEvent
    {
        $verifiers = $account->webhookVerifiers(time());
        $last = array_key_last($verifiers);
        foreach ($verifiers as $position => $verifier) {
            try {
                return $verifier->parseWebhook($headers, $rawBody);
            } catch (InvalidWebhookSignature $error) {
                if ($error->reason !== InvalidWebhookSignature::MISMATCH || $position === $last) {
                    throw $error;
                }
            }
        }
        throw new InvalidWebhookSignature(InvalidWebhookSignature::NOT_CONFIGURED);
    }

    /** @return array<string, mixed>|null */
    public function claimInbox(int $leaseSeconds = 60): ?array
    {
        if ($leaseSeconds < 1 || $leaseSeconds > 3600) {
            throw new PaymentError('invalid_lease', 422);
        }
        return $this->transaction(function () use ($leaseSeconds): ?array {
            $row = $this->query("SELECT * FROM {$this->tables['inbox']} WHERE state<>'PROCESSED' AND attempts<8 AND next_due<=clock_timestamp() AND (leased_until IS NULL OR leased_until<=clock_timestamp()) ORDER BY next_due,id FOR UPDATE SKIP LOCKED LIMIT 1", [])->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $row['lease_token'] = CanonicalJson::uuid();
            $this->query("UPDATE {$this->tables['inbox']} SET lease_token=?,leased_until=clock_timestamp()+(? * interval '1 second'),attempts=attempts+1 WHERE id=?", [$row['lease_token'], $leaseSeconds, $row['id']]);
            return $row;
        });
    }

    public function finishInbox(int|string $id, string $token, bool $success): bool
    {
        return $this->query("UPDATE {$this->tables['inbox']} SET state=?,lease_token=NULL,leased_until=NULL,next_due=clock_timestamp()+(LEAST(300,5*power(2,attempts-1))*interval '1 second') WHERE id=? AND lease_token=? AND leased_until>clock_timestamp() AND state<>'PROCESSED'", [$success ? 'PROCESSED' : 'FAILED', $id, $token])->rowCount() === 1;
    }

    /**
     * @param list<mixed> $args
     * @return array<string, mixed>|null
     */
    private function one(string $sql, array $args): ?array
    {
        $value = $this->query($sql, $args)->fetchColumn();
        return $value === false ? null : $this->decode($value);
    }

    /**
     * Bounded durable queue; failed resources leave the head of the queue immediately.
     *
     * @return array<string, mixed>|null
     */
    public function claimReconciliation(int $leaseSeconds = 60): ?array
    {
        if ($leaseSeconds < 1 || $leaseSeconds > 3600) {
            throw new PaymentError('invalid_lease', 422);
        }
        return $this->transaction(function () use ($leaseSeconds): ?array {
            $row = $this->query("SELECT r.reference,i.data FROM {$this->tables['reconciliation']} r JOIN {$this->tables['intents']} i ON i.reference=r.reference
                WHERE reconcile_attempts<8 AND reconcile_due<=clock_timestamp()
                AND (reconcile_until IS NULL OR reconcile_until<=clock_timestamp())
                AND {$this->reconciliationPendingPredicate()}
                ORDER BY reconcile_due,r.reference FOR UPDATE OF r SKIP LOCKED LIMIT 1", [])->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $token = CanonicalJson::uuid();
            $this->query("UPDATE {$this->tables['reconciliation']} SET reconcile_token=?,reconcile_until=clock_timestamp()+(? * interval '1 second'),reconcile_attempts=reconcile_attempts+1 WHERE reference=?", [$token, $leaseSeconds, $row['reference']]);
            return ['reference' => $row['reference'], 'token' => $token, 'intent' => json_decode($row['data'], true, 32, JSON_THROW_ON_ERROR)];
        });
    }

    public function finishReconciliation(string $reference, string $token, bool $success): bool
    {
        // Failure: exponential backoff, 8 attempts, then exhausted (an alert).
        // Success: the provider answered. A terminal payment leaves the queue by the pending predicate; one
        // still pending (abandoned checkout, unpaid ticket) is observed again after a tenth of its age,
        // between 30 s and 1 h, and PARKED past the horizon (0.12.0). Before, every pending payment was
        // polled every 30 s forever.
        $pending = "(SELECT CASE WHEN a.age >= ? THEN '".self::PARKED_DUE."'::timestamptz
                ELSE clock_timestamp()+(LEAST(3600,GREATEST(30,a.age/10)) * interval '1 second') END
            FROM (SELECT COALESCE(floor(extract(epoch FROM clock_timestamp()))::bigint-min((o.data->>'created_at')::bigint),0) AS age
                FROM {$this->tables['operations']} o WHERE o.intent_reference=r.reference AND o.kind='create') a)";
        return $this->query("UPDATE {$this->tables['reconciliation']} r
            SET reconcile_token=NULL,reconcile_until=NULL,
                reconcile_due=CASE WHEN ?::boolean THEN {$pending} ELSE clock_timestamp()+(LEAST(300,5*power(2,reconcile_attempts-1)) * interval '1 second') END,
                reconcile_attempts=CASE WHEN ?::boolean THEN 0 ELSE reconcile_attempts END
            WHERE r.reference=? AND reconcile_token=? AND reconcile_until>clock_timestamp()", [$success ? 'true' : 'false', $this->pendingHorizonSeconds, $success ? 'true' : 'false', $reference, $token])->rowCount() === 1;
    }

    /** A terminal legacy intent may never have owned a queue row. Preserve an active lease. */
    private function rearmReconciliation(string $reference): void
    {
        $this->query("INSERT INTO {$this->tables['reconciliation']} (reference) VALUES (?) ON CONFLICT(reference) DO UPDATE SET reconcile_due=clock_timestamp(),reconcile_attempts=0", [$reference]);
    }

    /** A parked payment (see PENDING_HORIZON_SECONDS) is neither pending work nor an alert. */
    private function notParked(): string
    {
        return "r.reconcile_due < '".self::PARKED_DUE."'::timestamptz";
    }

    private function reconciliationPendingPredicate(): string
    {
        return "(i.data->>'state' NOT IN ('captured','refunded','partially_refunded','canceled','failed') OR EXISTS (SELECT 1 FROM {$this->tables['refunds']} f WHERE f.intent_reference=r.reference AND f.state IN ('SENDING','UNKNOWN','PENDING')))";
    }

    /**
     * Queue anatomy for operator surfaces; identifiers only, never payloads or provider bodies.
     *
     * @return array<string, string>
     */
    private function queueShape(string $queue): array
    {
        return match ($queue) {
            'inbox' => ['source' => $this->tables['inbox'], 'table' => $this->tables['inbox'], 'id' => 'id', 'attempts' => 'attempts', 'lease' => 'leased_until', 'due' => 'next_due', 'pending' => "state<>'PROCESSED'", 'detail' => 'account_alias', 'lock' => 'FOR UPDATE'],
            'outbox' => ['source' => $this->tables['outbox'], 'table' => $this->tables['outbox'], 'id' => 'event_id', 'attempts' => 'attempts', 'lease' => 'leased_until', 'due' => 'next_due', 'pending' => 'delivered_at IS NULL', 'detail' => 'type', 'lock' => 'FOR UPDATE'],
            'intents' => ['source' => "{$this->tables['reconciliation']} r JOIN {$this->tables['intents']} i USING(reference)", 'table' => $this->tables['reconciliation'], 'id' => 'reference', 'attempts' => 'reconcile_attempts', 'lease' => 'reconcile_until', 'due' => 'reconcile_due', 'pending' => $this->reconciliationPendingPredicate().' AND '.$this->notParked(), 'detail' => "i.data->>'state'", 'lock' => 'FOR UPDATE OF r'],
            default => throw new PaymentError('invalid_queue', 422),
        };
    }

    /**
     * Dead-letter view: exhausted items stay in place; nothing is moved or deleted. A backlog can
     * exceed one page, so an operator can also look up the single item a ticket names.
     *
     * @return list<array<string, mixed>>
     */
    public function exhaustedItems(string $queue, int $limit = 200, ?string $item = null): array
    {
        if ($limit < 1 || $limit > 200) {
            throw new PaymentError('invalid_batch_limit', 422);
        }
        $q = $this->queueShape($queue);
        if ($item !== null && !$this->validItem($queue, $item)) {
            throw new PaymentError('invalid_replay_request', 422);
        }
        $only = $item === null ? '' : "AND {$q['id']}::text=?";
        $rows = $this->query("SELECT {$q['id']}::text AS item,{$q['attempts']} AS attempts,{$q['detail']} AS detail,floor(extract(epoch FROM clock_timestamp()-{$q['due']}))::bigint AS overdue_seconds FROM {$q['source']} WHERE {$q['pending']} AND {$q['attempts']}>=8 {$only} ORDER BY {$q['due']},{$q['id']} LIMIT ?", $item === null ? [$limit] : [$item, $limit])->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_map(fn (array $row): array => ['queue' => $queue, 'item' => $row['item'], 'attempts' => (int) $row['attempts'], 'detail' => $row['detail'], 'overdueSeconds' => (int) $row['overdue_seconds']], $rows));
    }

    /**
     * Audited manual replay of one exhausted item. It only returns the item to its own retry
     * budget: every queue is read-only towards the provider and product delivery deduplicates by
     * event ID, so a replay can never send money. The audit row and the reset commit together.
     *
     * @return array<string, mixed>
     */
    public function replayExhausted(string $queue, string $item, string $actor, string $evidence, string $key): array
    {
        if (!isset($this->tables['replays'])) {
            throw new PaymentError('replay_audit_unavailable', 503);
        }
        foreach ([$actor, $evidence, $key] as $value) {
            if (!preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $value)) {
                throw new PaymentError('invalid_replay_request', 422);
            }
        }
        $q = $this->queueShape($queue);
        if (!$this->validItem($queue, $item)) {
            throw new PaymentError('invalid_replay_request', 422);
        }
        $decision = ['queue' => $queue, 'item' => $item, 'actor' => $actor, 'evidence' => $evidence];
        return $this->transaction(function () use ($q, $decision, $key): array {
            $existing = $this->replayByKey($key);
            if ($existing !== null) {
                return $this->sameReplay($existing, $decision);
            }
            $row = $this->query("SELECT {$q['attempts']} AS attempts,({$q['lease']} IS NOT NULL AND {$q['lease']}>clock_timestamp()) AS leased,({$q['pending']}) AS pending FROM {$q['source']} WHERE {$q['id']}=? {$q['lock']}", [$decision['item']])->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new PaymentError('not_found', 404);
            }
            if (!$row['pending']) {
                throw new PaymentError('replay_not_pending', 409);
            }
            if ((int) $row['attempts'] < 8) {
                throw new PaymentError('replay_not_exhausted', 409);
            }
            if ($row['leased']) {
                throw new PaymentError('replay_lease_active', 409);
            }
            $inserted = $this->query("INSERT INTO {$this->tables['replays']} (request_key,queue,item,actor,evidence,attempts_before) VALUES (?,?,?,?,?,?) ON CONFLICT (request_key) DO NOTHING RETURNING replayed_at", [$key, $decision['queue'], $decision['item'], $decision['actor'], $decision['evidence'], (int) $row['attempts']])->fetchColumn();
            if ($inserted === false) {
                // A concurrent request with the same key committed first.
                return $this->sameReplay($this->replayByKey($key) ?? throw new PaymentError('replay_conflict', 409), $decision);
            }
            $this->query("UPDATE {$q['table']} SET {$q['attempts']}=0,{$q['due']}=clock_timestamp() WHERE {$q['id']}=?", [$decision['item']]);
            return ['replayed' => true] + $decision + ['attemptsBefore' => (int) $row['attempts'], 'recordedAt' => $inserted];
        });
    }

    private function validItem(string $queue, string $item): bool
    {
        return $queue === 'inbox'
            ? preg_match('/^[1-9][0-9]{0,17}$/D', $item) === 1
            : preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $item) === 1;
    }

    /** @return array<string, mixed>|null */
    private function replayByKey(string $key): ?array
    {
        $row = $this->query("SELECT queue,item,actor,evidence,attempts_before,replayed_at FROM {$this->tables['replays']} WHERE request_key=?", [$key])->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, string> $decision
     * @return array<string, mixed>
     */
    private function sameReplay(array $existing, array $decision): array
    {
        foreach ($decision as $field => $value) {
            if ($existing[$field] !== $value) {
                throw new PaymentError('replay_key_conflict', 409);
            }
        }
        return ['replayed' => false] + $decision + ['attemptsBefore' => (int) $existing['attempts_before'], 'recordedAt' => $existing['replayed_at']];
    }

    /**
     * Aggregate gauges only. A stalled item is due, retryable and unclaimed past the threshold.
     *
     * @return array<string, array<string, int>|int|null>
     */
    public function metrics(int $staleSeconds = 900): array
    {
        if ($staleSeconds < 60 || $staleSeconds > 86400) {
            throw new PaymentError('invalid_stale_threshold', 422);
        }
        $metrics = [];
        foreach (['inbox', 'outbox', 'intents'] as $queue) {
            $q = $this->queueShape($queue);
            $row = $this->row("SELECT count(*) AS pending,count(*) FILTER(WHERE {$q['attempts']}>=8) AS exhausted,
                count(*) FILTER(WHERE {$q['attempts']}<8 AND {$q['due']}<clock_timestamp()-(? * interval '1 second') AND ({$q['lease']} IS NULL OR {$q['lease']}<=clock_timestamp())) AS stalled,
                COALESCE(floor(extract(epoch FROM clock_timestamp()-min({$q['due']}) FILTER(WHERE {$q['attempts']}<8)))::bigint,0) AS oldest_due_seconds
                FROM {$q['source']} WHERE {$q['pending']}", [$staleSeconds]);
            $metrics[$queue] = ['pending' => (int) $row['pending'], 'exhausted' => (int) $row['exhausted'], 'stalled' => (int) $row['stalled'], 'oldestDueSeconds' => max(0, (int) $row['oldest_due_seconds'])];
        }
        $metrics['replays'] = isset($this->tables['replays']) ? (int) $this->query("SELECT count(*) FROM {$this->tables['replays']}", [])->fetchColumn() : null;
        return $metrics;
    }

    /**
     * Actionable conditions; each names the operator step, never a customer or provider body.
     *
     * @return list<array<string, mixed>>
     */
    public function alerts(int $staleSeconds = 900): array
    {
        $alerts = [];
        foreach ($this->metrics($staleSeconds) as $queue => $gauge) {
            if (!is_array($gauge)) {
                continue;
            }
            if ($gauge['exhausted'] > 0) {
                $alerts[] = ['queue' => $queue, 'condition' => 'exhausted', 'count' => $gauge['exhausted'], 'action' => "Review with payments:run exhausted --queue={$queue}; after fixing the cause, payments:run replay-exhausted --queue={$queue} --reference=<item> --actor= --evidence= --key="];
            }
            if ($gauge['stalled'] > 0) {
                $alerts[] = ['queue' => $queue, 'condition' => 'stalled', 'count' => $gauge['stalled'], 'action' => 'Due items are not being claimed: check that the scheduler runs payments:run work and that recovery is enabled'];
            }
        }
        return $alerts;
    }

    /**
     * Aggregate counters only; no provider bodies, credentials or personal data.
     *
     * @return array<string, array<string, int>>
     */
    public function queueStatus(): array
    {
        $status = [];
        foreach (['outbox','inbox','intents'] as $queue) {
            $pending = match ($queue) {
                'outbox' => 'delivered_at IS NULL', 'inbox' => "state<>'PROCESSED'", default => $this->reconciliationPendingPredicate().' AND '.$this->notParked()
            };
            $attempts = $queue === 'intents' ? 'reconcile_attempts' : 'attempts';
            $source = $queue === 'intents' ? "{$this->tables['reconciliation']} r JOIN {$this->tables['intents']} i USING(reference)" : $this->tables[$queue];
            $row = $this->row("SELECT count(*) AS pending,count(*) FILTER(WHERE {$attempts}>=8) AS exhausted FROM {$source} WHERE {$pending}", []);
            $status[$queue] = ['pending' => (int)$row['pending'], 'exhausted' => (int)$row['exhausted']];
        }
        return $status;
    }

    /**
     * A row the statement must produce: the select after an upsert, an aggregate, a row just written.
     *
     * @param list<mixed> $args
     * @return array<string, mixed>
     */
    private function row(string $sql, array $args): array
    {
        return $this->query($sql, $args)->fetch(PDO::FETCH_ASSOC) ?: throw new PaymentError('missing_row', 503);
    }

    /**
     * @param list<mixed> $args
     * @return list<string>
     */
    private function strings(string $sql, array $args): array
    {
        return array_map(static fn (mixed $value): string => is_string($value) ? $value : throw new PaymentError('invalid_row', 503), array_values($this->query($sql, $args)->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return array<string, mixed> */
    private function decode(mixed $json): array
    {
        $data = is_string($json) ? json_decode($json, true, 32, JSON_THROW_ON_ERROR) : null;
        return is_array($data) ? $data : throw new PaymentError('invalid_row', 503);
    }

    /** @param list<mixed> $args */
    private function query(string $sql, array $args): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($args);
        return $statement;
    }
}
