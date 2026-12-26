<?php

declare(strict_types=1);

namespace A2aForge\Storage\Sqlite;

use DateTimeImmutable;
use A2aForge\Core\A2aError;
use A2aForge\Core\TaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\TaskEventCursorReaderInterface;
use A2aForge\Core\TaskEventPage;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\TaskSnapshot;
use A2aForge\Core\TaskStoreInterface;
use InvalidArgumentException;
use Override;
use PDO;
use PDOException;
use Throwable;

use function array_merge;
use function chmod;
use function dirname;
use function is_array;
use function is_dir;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function mkdir;
use function sprintf;
use function str_contains;

/**
 * Durable, multi-process task store.
 *
 * This is the store that makes asynchronous execution real: the process that
 * serves HTTP and the process that runs the work are separate, and the only
 * thing they share is this file.
 *
 * Concurrency notes:
 *  - WAL is enabled so a reader (GetTask while a worker writes) never blocks
 *    the worker.
 *  - claimNext() runs inside BEGIN IMMEDIATE, which takes the database write
 *    lock before it reads. The subsequent UPDATE is a compare-and-swap on the
 *    state and lease it observed, so of two workers racing, exactly one can
 *    observe a zero-row update and retry. Without the CAS both workers would
 *    read the same row and both would believe they own the task.
 *
 * This public package implements the CORE {@see TaskStoreInterface}
 * contract plus the optional {@see TaskEventCursorReaderInterface}
 * database-sequence cursor capability (S0/G3); the latter stays
 * opt-in so hosts feature-detect it instead of assuming it. Hosts that
 * also need a host-specific run-state port compose or decorate this
 * store on their side; that port deliberately does not belong to
 * the public package.
 */
final class SqliteTaskStore implements TaskStoreInterface, TaskEventCursorReaderInterface
{
    private const BUSY_TIMEOUT_MS = 5_000;

    private const COLUMNS = 'task_id, context_id, state, agent_id, input, text, error, model,
        created_at, updated_at, worker_id, lease_expires_at, attempts, cancel_requested_at,
        message_id, completed_at, metadata, artifacts';

    private ?PDO $pdo = null;

    public function __construct(
        private readonly string $path,
        private readonly int $leaseSeconds = 60,
    ) {
    }

    /**
     * @param array<string, mixed> $metadata
     */
    #[Override]
    public function create(
        string $taskId,
        string $contextId,
        string $agentId,
        string $input,
        ?string $messageId = null,
        array $metadata = [],
    ): void {
        $this->insert(new TaskRecord(
            taskId: $taskId,
            contextId: $contextId,
            state: TaskState::Submitted,
            agentId: $agentId,
            input: $input,
            messageId: $messageId,
            metadata: $metadata,
        ));
    }

    /**
     * Insert a fully-formed record (saveResult path). State is written with
     * protocol values (E2 §4 writer flip); readers accept both vocabularies.
     */
    private function insert(TaskRecord $record): void
    {
        try {
            $this->pdo()->prepare(
                 'INSERT INTO a2a_tasks
                     (task_id, context_id, state, agent_id, input, text, error, model,
                      created_at, updated_at, worker_id, lease_expires_at, attempts,
                      cancel_requested_at, message_id, completed_at, metadata, artifacts)
                  VALUES
                     (:task_id, :context_id, :state, :agent_id, :input, :text, :error, :model,
                      :created_at, :updated_at, :worker_id, :lease_expires_at, :attempts,
                      :cancel_requested_at, :message_id, :completed_at, :metadata, :artifacts)',
            )->execute($record->toRow());
        } catch (PDOException $e) {
            if ($this->isUniqueViolation($e)) {
                // The two unique indexes mean two different collisions, and the
                // caller has to act differently on each: a duplicate task id is
                // a client bug, a duplicate message id is a retry.
                if ($record->messageId !== null && str_contains($e->getMessage(), 'message_id')) {
                    throw A2aError::invalidRequest(sprintf(
                        'Message "%s" has already been submitted.',
                        $record->messageId,
                    ));
                }

                throw A2aError::invalidRequest(sprintf('Task "%s" already exists.', $record->taskId));
            }

            throw $e;
        }
    }

    /**
     * @throws A2aError
     */
    #[Override]
    public function get(string $taskId): TaskRecord
    {
        $stmt = $this->pdo()->prepare(sprintf(
            'SELECT %s FROM a2a_tasks WHERE task_id = :task_id',
            self::COLUMNS,
        ));
        $stmt->execute(['task_id' => $taskId]);

        /** @var mixed $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $record = $this->toRecord($row);

        if ($record === null) {
            throw A2aError::taskNotFound($taskId);
        }

        return $record;
    }

    #[Override]
    public function has(string $taskId): bool
    {
        $stmt = $this->pdo()->prepare('SELECT 1 FROM a2a_tasks WHERE task_id = :task_id');
        $stmt->execute(['task_id' => $taskId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return list<TaskRecord>
     */
    #[Override]
    public function all(int $limit = 50, string $after = ''): array
    {
        $sql    = sprintf('SELECT %s FROM a2a_tasks', self::COLUMNS);
        $params = [];

        if ($after !== '') {
            $sql            .= ' WHERE created_at > :after';
            $params['after'] = $after;
        }

        $sql .= ' ORDER BY created_at ASC';

        if ($limit > 0) {
            $sql            .= ' LIMIT :limit';
            $params['limit'] = $limit;
        }

        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);

        $records = [];

        /** @var mixed $row */
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            try {
                $record = $this->toRecord($row);
            } catch (InvalidArgumentException) {
                // F-01 isolation: a row with an unrecognizable persisted
                // state is skipped in bulk listings so one corrupt record
                // cannot block unrelated tasks. Direct get() of that task
                // still fails explicitly. claimNext() never selects such
                // rows (its SQL filters to known runnable states).
                continue;
            }

            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    }

    #[Override]
    public function saveResult(ExecutionResult $result, string $agentId): TaskRecord
    {
        return $this->transaction(function () use ($result, $agentId): TaskRecord {
            if (! $this->has($result->taskId)) {
                $created = new TaskRecord(
                    taskId: $result->taskId,
                    contextId: $result->contextId,
                    state: $result->state,
                    agentId: $agentId,
                    input: '',
                    text: $result->text(),
                    error: $result->error?->getMessage(),
                    metadata: $result->metadata,
                    completedAt: $result->state->isTerminal() ? TaskRecord::now() : null,
                    artifacts: $result->artifacts ?? [],
                );
                $this->insert($created);

                return $this->get($created->taskId);
            }

            $current = $this->get($result->taskId);

            if ($current->isTerminal()) {
                return $current;
            }

            // E2 §1: the service merges the result metadata delta into the
            // record on save (delegation correlation keys must survive).
            $mergedMetadata = $current->metadata;
            if ($mergedMetadata instanceof \stdClass && $result->metadata instanceof \stdClass) {
                foreach (get_object_vars($result->metadata) as $k => $v) {
                    $mergedMetadata->{$k} = $v;
                }
            } elseif (is_array($mergedMetadata) && is_array($result->metadata)) {
                $mergedMetadata = array_merge($mergedMetadata, $result->metadata);
            } else {
                $mergedMetadata = $result->metadata;
            }
            $advanced = $current
                ->advanceTo($result->state, $result->text(), $result->error?->getMessage())
                ->with(metadata: $mergedMetadata, artifacts: $result->artifacts !== [] ? $result->artifacts : $current->artifacts);

            $this->update($result->taskId, static fn (): TaskRecord => $advanced);

            return $this->get($result->taskId);
        });
    }

    #[Override]
    public function findByMessageId(string $messageId): ?TaskRecord
    {
        $stmt = $this->pdo()->prepare(sprintf(
            'SELECT %s FROM a2a_tasks WHERE message_id = :message_id ORDER BY created_at ASC LIMIT 1',
            self::COLUMNS,
        ));
        $stmt->execute(['message_id' => $messageId]);

        /** @var mixed $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $this->toRecord($row);
    }

    /**
     * @throws A2aError
     */
    #[Override]
    public function transition(string $taskId, TaskState $next, string $text = '', ?string $error = null): TaskRecord
    {
        return $this->transaction(function () use ($taskId, $next, $text, $error): TaskRecord {
            $current = $this->get($taskId);
            $updated = $current->withState($next, $text, $error);

            $this->update($taskId, static function (TaskRecord $fresh) use ($updated): TaskRecord {
                return $fresh->with(
                    state: $updated->state,
                    text: $updated->text,
                    error: $updated->error,
                    workerId: $updated->workerId,
                    leaseExpiresAt: $updated->leaseExpiresAt,
                    updatedAt: $updated->updatedAt,
                    // Retention reads this. Dropping it here would leave every
                    // task with a null completion time and nothing ever expiring.
                    completedAt: $updated->completedAt,
                );
            });

            return $this->get($taskId);
        });
    }

    #[Override]
    public function appendEvent(string $taskId, ExecutionEvent $event): void
    {
        if ($event->type === ExecutionEventType::Diagnostic) {
            $rawType = $event->metadata['raw_type'] ?? null;
            $rawData = $event->metadata['data'] ?? null;

            $this->appendEventRow(
                $taskId,
                is_string($rawType) && $rawType !== '' ? $rawType : 'diagnostic',
                is_array($rawData) ? $rawData : [],
            );

            return;
        }

        $data = ['sequence' => $event->sequence, 'metadata' => $event->metadata];

        if ($event->state !== null) {
            $data['state'] = $event->state->value;
        }

        if ($event->message !== null) {
            // Full message (all parts) for current readers; `text` kept so
            // older readers that only recover plain text keep working.
            $data['message'] = $event->message->toArray();
            $data['text']    = $event->message->plainText();
        }

        if ($event->artifact !== null) {
            $data['artifact'] = \A2aForge\Core\ArtifactJsonCodec::encode($event->artifact);
            if ($event->artifactAppend) {
                $data['artifactAppend'] = true;
            }
            if ($event->artifactLastChunk !== null) {
                $data['artifactLastChunk'] = $event->artifactLastChunk;
            }
        }

        $this->appendEventRow($taskId, $event->type->value, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[Override]
    public function appendDiagnostic(string $taskId, string $type, array $data): void
    {
        // Dedicated internal path (E2 §9): writes the log row directly; no
        // sink fan-out and no listener notification can re-enter from here.
        $this->appendEventRow($taskId, $type, $data);
    }

    /**
     * @param array<string, mixed> $data
     * @throws A2aError
     */
    private function appendEventRow(string $taskId, string $type, array $data): void
    {
        $this->transaction(function () use ($taskId, $type, $data): void {
            // Touching the record keeps the event tied to a task that exists and
            // raises TaskNotFoundError before anything is written.
            $at = $this->get($taskId)->withEvent(['type' => $type, 'data' => $data])->updatedAt;

            $this->pdo()->prepare(
                'INSERT INTO a2a_task_events (task_id, seq, type, data, at)
                 VALUES (:task_id, (SELECT COALESCE(MAX(seq), 0) + 1 FROM a2a_task_events WHERE task_id = :task_id),
                         :type, :data, :at)',
            )->execute([
                'task_id' => $taskId,
                'type'    => $type,
                'data'    => json_encode($data),
                'at'      => $at,
            ]);
        });
    }

    /**
     * @return list<array{type: string, data: array<string, mixed>|object, at: string}>
     */
    public function history(string $taskId): array
    {
        // Deliberately not get(): get() hydrates, and hydration loads history.
        if (! $this->has($taskId)) {
            throw A2aError::taskNotFound($taskId);
        }
        $stmt = $this->pdo()->prepare(
            'SELECT type, data, at FROM a2a_task_events WHERE task_id = :task_id ORDER BY seq ASC',
        );
        $stmt->execute(['task_id' => $taskId]);

        $events = [];

        /** @var mixed $row */
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (! is_array($row)) {
                continue;
            }

            /** @var mixed $type */
            $type = $row['type'] ?? null;
            /** @var mixed $data */
            $data = $row['data'] ?? null;
            /** @var mixed $at */
            $at = $row['at'] ?? null;

            /** @var mixed $decoded */
            $decoded = is_string($data) ? json_decode($data, true) : [];

            $events[] = [
                'type' => is_string($type) ? $type : 'event',
                'data' => $decoded,
                'at'   => is_string($at) ? $at : '',
            ];
        }

        return $events;
    }

    /**
     * Event payloads are free-form JSON objects, but the record's declared shape
     * is string-keyed, so numeric keys are dropped instead of widening the type.
     *
     * @param array<array-key, mixed> $map
     * @return array<string, mixed>
     */
    private function stringKeyed(array $map): array
    {
        $result = [];
        foreach ($map as $key => $value) {
            $result[(string) $key] = $value;
        }
        return $result;
    }

    /**
     * S0/G3 cursor read over the persisted history. The database
     * sequence is the `seq` column (per-task, gap-free, assigned in
     * appendEventRow's transaction); it is selected explicitly here
     * because history() deliberately does not expose it. At most
     * `limit` rows are examined, diagnostic rows included; the page
     * cursor is the last examined row's `seq`.
     *
     * @throws A2aError
     * @throws InvalidArgumentException
     */
    #[Override]
    public function eventsAfter(string $taskId, int $afterDatabaseSequence, int $limit): TaskEventPage
    {
        self::assertValidCursorRead($afterDatabaseSequence, $limit);

        // Only the context id is needed to rehydrate events; fetching
        // the full record here would hydrate the entire history on
        // every poll (see toRecord()).
        $contextId = $this->contextIdFor($taskId);
        $stmt      = $this->pdo()->prepare(
            'SELECT seq, type, data FROM a2a_task_events
             WHERE task_id = :task_id AND seq > :after ORDER BY seq ASC LIMIT :limit',
        );
        $stmt->bindValue('task_id', $taskId);
        $stmt->bindValue('after', $afterDatabaseSequence, PDO::PARAM_INT);
        $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $events = [];
        $cursor = $afterDatabaseSequence;

        /** @var mixed $row */
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $cursor = (int) ($row['seq'] ?? $cursor);

            /** @var mixed $decoded */
            $decoded = is_string($row['data'] ?? null) ? json_decode($row['data'], true) : [];

            $event = ExecutionEvent::fromPersistedRow(
                $taskId,
                $contextId,
                is_string($row['type'] ?? null) ? $row['type'] : '',
                is_array($decoded) ? $decoded : [],
            );

            if ($event !== null) {
                $events[] = $event;
            }
        }

        return new TaskEventPage($events, $cursor);
    }

    /**
     * S0/G3 snapshot: record and latest database sequence are read in
     * one transaction, so in WAL mode both come from the same read
     * snapshot — an event appended concurrently either is fully
     * visible in both or in neither, and is in any case reachable by
     * a later eventsAfter() from the returned cursor. No write lock
     * is taken: the deferred read transaction suffices.
     *
     * @throws A2aError
     */
    #[Override]
    public function snapshotWithCursor(string $taskId): TaskSnapshot
    {
        return $this->transaction(function () use ($taskId): TaskSnapshot {
            // Lightweight record: snapshot consumers need task state
            // fields, not the full history (which cursor reads exist
            // to serve incrementally). get() would hydrate it all.
            $record = $this->lightweightRecord($taskId);

            $stmt = $this->pdo()->prepare(
                'SELECT COALESCE(MAX(seq), 0) FROM a2a_task_events WHERE task_id = :task_id',
            );
            $stmt->execute(['task_id' => $taskId]);

            return new TaskSnapshot($record, (int) $stmt->fetchColumn());
        });
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function assertValidCursorRead(int $afterDatabaseSequence, int $limit): void
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Cursor read limit must be at least 1.');
        }

        if ($afterDatabaseSequence < 0) {
            throw new InvalidArgumentException('Cursor must be at least 0.');
        }
    }

    /**
     * @throws A2aError
     */
    #[Override]
    public function requestCancel(string $taskId): TaskRecord
    {
        return $this->transaction(function () use ($taskId): TaskRecord {
            $current = $this->get($taskId);

            if ($current->isTerminal()) {
                throw A2aError::taskNotCancelable($taskId);
            }

            $now = TaskRecord::now();

            $this->update($taskId, static fn (TaskRecord $f): TaskRecord => $f->with(
                cancelRequestedAt: $now,
                updatedAt: $now,
            ));

            // Unclaimed work can be canceled outright. Claimed work is left to
            // the worker: it may be mid-execution, and the spec is explicit
            // that cancellation is best-effort.
            if ($this->get($taskId)->state === TaskState::Submitted) {
                return $this->transition($taskId, TaskState::Canceled);
            }

            return $this->get($taskId);
        });
    }

    #[Override]
    public function isCancelRequested(string $taskId): bool
    {
        $stmt = $this->pdo()->prepare(
            'SELECT cancel_requested_at FROM a2a_tasks WHERE task_id = :task_id',
        );
        $stmt->execute(['task_id' => $taskId]);

        /** @var mixed $value */
        $value = $stmt->fetchColumn();

        return is_string($value) && $value !== '';
    }

    #[Override]
    public function claimNext(string $workerId, int $leaseSeconds = 60): ?TaskRecord
    {
        return $this->transaction(function () use ($workerId, $leaseSeconds): ?TaskRecord {
            $now = TaskRecord::now();

            // Runnable = never started, or started by a worker whose lease has
            // lapsed (it died). A live lease blocks everyone, including the
            // worker holding it, so a worker never re-claims its own in-flight
            // task; restart recovery is the expired-lease path.
            // Dual vocabulary (E2 §4): rows written before the writer flip
            // carry lowercase kernel values, new rows protocol values. Both
            // are runnable; unknown states match neither branch and can
            // never be claimed (F-01).
            $stmt = $this->pdo()->prepare(sprintf(
                'SELECT %s FROM a2a_tasks
                 WHERE state IN (:submitted, :submitted_legacy)
                    OR (state IN (:working, :working_legacy) AND (lease_expires_at IS NULL OR lease_expires_at < :now))
                 ORDER BY created_at ASC
                 LIMIT 1',
                self::COLUMNS,
            ));
            $stmt->execute([
                'submitted'        => TaskState::Submitted->value,
                'submitted_legacy' => 'submitted',
                'working'          => TaskState::Working->value,
                'working_legacy'   => 'working',
                'now'              => $now,
            ]);

            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (! is_array($row)) {
                return null;
            }

            $taskId     = (string) $row['task_id'];
            $priorState = (string) $row['state'];
            $priorLease = is_string($row['lease_expires_at']) ? $row['lease_expires_at'] : null;
            $leaseEnd   = $this->leaseEnd($leaseSeconds);

            // Compare-and-swap: only claim if the row is still what we read.
            $cas = $this->pdo()->prepare(
                'UPDATE a2a_tasks
                 SET state = :working, worker_id = :worker, lease_expires_at = :lease,
                     attempts = attempts + 1, updated_at = :now
                 WHERE task_id = :task_id AND state = :prior_state
                   AND (worker_id IS :prior_worker OR worker_id = :worker)',
            );
            $cas->execute([
                'working'      => TaskState::Working->value,
                'worker'       => $workerId,
                'lease'        => $leaseEnd,
                'now'          => $now,
                'task_id'      => $taskId,
                'prior_state'  => $priorState,
                'prior_worker' => $priorLease === null ? null : $row['worker_id'],
            ]);

            // Lost the race. The winner holds the lease; report no work rather
            // than stealing it.
            if ($cas->rowCount() === 0) {
                return null;
            }

            return $this->get($taskId);
        });
    }

    #[Override]
    public function heartbeat(string $taskId, string $workerId, int $leaseSeconds = 60): bool
    {
        $stmt = $this->pdo()->prepare(
            'UPDATE a2a_tasks
             SET lease_expires_at = :lease, updated_at = :now
             WHERE task_id = :task_id AND worker_id = :worker AND state IN (:working, :working_legacy)',
        );
        $stmt->execute([
            'lease'          => $this->leaseEnd($leaseSeconds),
            'now'            => TaskRecord::now(),
            'task_id'        => $taskId,
            'worker'         => $workerId,
            'working'        => TaskState::Working->value,
            'working_legacy' => 'working',
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param callable(TaskRecord): TaskRecord $mutate
     */
    private function update(string $taskId, callable $mutate): void
    {
        $fresh   = $this->get($taskId);
        $updated = $mutate($fresh);
        $row     = $updated->toRow();

        $stmt = $this->pdo()->prepare(
            'UPDATE a2a_tasks
             SET context_id = :context_id, state = :state, agent_id = :agent_id, input = :input,
                  text = :text, error = :error, model = :model, updated_at = :updated_at,
                  worker_id = :worker_id, lease_expires_at = :lease_expires_at,
                  attempts = :attempts, cancel_requested_at = :cancel_requested_at,
                  message_id = :message_id, completed_at = :completed_at, metadata = :metadata,
                  artifacts = :artifacts
              WHERE task_id = :task_id',
        );

        // created_at is written once at creation; the UPDATE has no such
        // placeholder, and PDO rejects surplus named params.
        unset($row['created_at']);
        $row['task_id'] = $taskId;
        $stmt->execute($row);
    }

    /**
     * Turn a raw PDO row into a record, or null when the row is not usable.
     *
     * PDO hands back mixed, so the narrowing happens once here instead of at
     * every call site.
     */
    private function toRecord(mixed $row, bool $withHistory = true): ?TaskRecord
    {
        if (! is_array($row)) {
            return null;
        }

        /** @var array<array-key, mixed> $cells */
        $cells = $row;

        $taskId = $cells['task_id'] ?? null;

        if (! is_string($taskId) || $taskId === '') {
            return null;
        }

        $record = TaskRecord::fromRow($cells);

        return $withHistory ? $record->with(history: $this->history($taskId)) : $record;
    }

    /**
     * The task's context id without hydrating its record (and, with
     * it, its full history). Cursor polling needs only this.
     *
     * @throws A2aError TASK_NOT_FOUND
     */
    private function contextIdFor(string $taskId): string
    {
        $stmt = $this->pdo()->prepare('SELECT context_id FROM a2a_tasks WHERE task_id = :task_id');
        $stmt->execute(['task_id' => $taskId]);

        /** @var mixed $contextId */
        $contextId = $stmt->fetchColumn();

        if (! is_string($contextId)) {
            throw A2aError::taskNotFound($taskId);
        }

        return $contextId;
    }

    /**
     * The task record without its history: every `a2a_tasks` column,
     * no `a2a_task_events` hydration. Used by snapshot reads, whose
     * consumers need state fields plus the cursor (history is served
     * incrementally by eventsAfter()).
     *
     * @throws A2aError TASK_NOT_FOUND
     */
    private function lightweightRecord(string $taskId): TaskRecord
    {
        $stmt = $this->pdo()->prepare(sprintf(
            'SELECT %s FROM a2a_tasks WHERE task_id = :task_id',
            self::COLUMNS,
        ));
        $stmt->execute(['task_id' => $taskId]);

        /** @var mixed $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $record = $this->toRecord($row, withHistory: false);

        if ($record === null) {
            throw A2aError::taskNotFound($taskId);
        }

        return $record;
    }

    private function leaseEnd(int $leaseSeconds): string
    {
        return (new DateTimeImmutable())
            ->modify(sprintf('+%d seconds', $leaseSeconds))
            ->format(TaskRecord::FORMAT);
    }

    #[Override]
    public function purgeExpiredTerminalTasks(int $retentionDays = 30): int
    {
        return $this->transaction(function () use ($retentionDays): int {
            $cutoff = (new DateTimeImmutable())
                ->modify(sprintf('-%d days', max(1, $retentionDays)))
                ->format(TaskRecord::FORMAT);

            // Terminal states only. submitted, working and input_required are
            // never in this list, so cleanup cannot take a task away from a
            // worker that is still running it, no matter how old it is.
            //
            // COALESCE(completed_at, updated_at) keeps a terminal row written
            // before the completed_at column existed eligible on the same
            // completion-time clock instead of being retained forever.
            $stmt = $this->pdo()->prepare(
                'DELETE FROM a2a_tasks
                 WHERE state IN (:completed, :failed, :canceled, :rejected,
                                 :completed_legacy, :failed_legacy, :canceled_legacy)
                   AND COALESCE(completed_at, updated_at) < :cutoff',
            );

            $stmt->execute([
                'completed'        => TaskState::Completed->value,
                'failed'           => TaskState::Failed->value,
                'canceled'         => TaskState::Canceled->value,
                'rejected'         => TaskState::Rejected->value,
                'completed_legacy' => 'completed',
                'failed_legacy'    => 'failed',
                'canceled_legacy'  => 'canceled',
                'cutoff'           => $cutoff,
            ]);

            // Events are removed by ON DELETE CASCADE, so an event can never
            // outlive its task or survive the removal of one. The explicit
            // sweep is only a safety net for databases written before foreign
            // keys were enforced.
            $this->pdo()->exec(
                'DELETE FROM a2a_task_events
                 WHERE task_id NOT IN (SELECT task_id FROM a2a_tasks)',
            );

            return $stmt->rowCount();
        });
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function transaction(callable $work): mixed
    {
        $pdo = $this->pdo();

        // PDO has no nested transactions. A public method that composes another
        // public method (requestCancel -> transition) must join the outer
        // transaction rather than open a second one, so the whole operation
        // still commits or rolls back as a unit.
        if ($pdo->inTransaction()) {
            return $work();
        }

        $pdo->beginTransaction();

        try {
            $result = $work();
            $pdo->commit();

            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }

    private function isUniqueViolation(PDOException $e): bool
    {
        return str_contains($e->getMessage(), 'UNIQUE constraint failed');
    }

    private function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        if ($this->path !== ':memory:') {
            $dir = dirname($this->path);
            if (! is_dir($dir)) {
                mkdir($dir, 0o775, true);
            }
        }

        $pdo = new PDO('sqlite:' . $this->path, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        // WAL lets GetTask read while a worker writes. busy_timeout makes
        // concurrent writers wait instead of failing instantly.
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = ' . self::BUSY_TIMEOUT_MS);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA synchronous = NORMAL');

        $this->migrate($pdo);

        if ($this->path !== ':memory:') {
            // PDO creates the file with the process umask, which on some hosts is
            // world-readable. The table holds delegated task content.
            chmod($this->path, 0o640);
        }

        return $this->pdo = $pdo;
    }

    private function migrate(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS a2a_tasks (
                task_id             TEXT PRIMARY KEY,
                context_id          TEXT NOT NULL,
                state               TEXT NOT NULL,
                agent_id            TEXT NOT NULL,
                input               TEXT NOT NULL,
                text                TEXT NOT NULL DEFAULT "",
                error               TEXT NULL,
                model               TEXT NULL,
                created_at          TEXT NOT NULL,
                updated_at          TEXT NOT NULL,
                worker_id           TEXT NULL,
                lease_expires_at    TEXT NULL,
                attempts            INTEGER NOT NULL DEFAULT 0,
                cancel_requested_at TEXT NULL,
                 message_id          TEXT NULL,
                 completed_at        TEXT NULL,
                 metadata            TEXT NULL,
                 artifacts           TEXT NULL
             )',
        );

        // The claim query filters on state, lease and ordering, so index the
        // columns it actually touches.
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_a2a_tasks_claim ON a2a_tasks (state, lease_expires_at, created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_a2a_tasks_created ON a2a_tasks (created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_a2a_tasks_worker ON a2a_tasks (worker_id)');
        // Additive columns have to exist before any index or statement that
        // names them. Running this last would let CREATE INDEX fail on a
        // database written by an earlier build.
        $this->addMissingColumns($pdo);

        $pdo->exec(
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_a2a_tasks_message
             ON a2a_tasks (message_id) WHERE message_id IS NOT NULL',
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS a2a_task_events (
                id      INTEGER PRIMARY KEY AUTOINCREMENT,
                task_id TEXT NOT NULL REFERENCES a2a_tasks (task_id) ON DELETE CASCADE,
                seq     INTEGER NOT NULL,
                type    TEXT NOT NULL,
                data    TEXT NULL,
                at      TEXT NOT NULL
            )',
        );
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_a2a_events_seq ON a2a_task_events (task_id, seq)');

        // The purge predicate is terminal state plus completion time, so that is
        // the only combination worth an index. Retention scans would otherwise
        // table-scan every task on every cleanup run.
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_a2a_tasks_retention
             ON a2a_tasks (state, completed_at)',
        );
    }

    /**
     * Additive migration for stores created before a column existed.
     *
     * CREATE TABLE IF NOT EXISTS silently leaves an existing table alone, so a
     * database written by an earlier build keeps its old shape. Columns added
     * after this table shipped are therefore backfilled here. Both are nullable,
     * and a terminal task with a null completed_at falls back to updated_at at
     * read time, so the backfill is a refinement rather than a requirement.
     */
    private function addMissingColumns(PDO $pdo): void
    {
        $existing = [];

        /** @var mixed $column */
        foreach ($pdo->query('PRAGMA table_info(a2a_tasks)') ?: [] as $column) {
            if (! is_array($column)) {
                continue;
            }

            /** @var mixed $columnName */
            $columnName = $column['name'] ?? null;

            if (is_string($columnName)) {
                $existing[$columnName] = true;
            }
        }

        if (! isset($existing['completed_at'])) {
            $pdo->exec('ALTER TABLE a2a_tasks ADD COLUMN completed_at TEXT NULL');
        }

        if (! isset($existing['artifacts'])) {
            $pdo->exec('ALTER TABLE a2a_tasks ADD COLUMN artifacts TEXT NULL');
        }
    }
}
