<?php

declare(strict_types=1);

namespace A2aForge\Storage\Sqlite\Tests;

use DateTimeImmutable;
use A2aForge\Core\A2aError;
use A2aForge\Core\TaskRecord;
use A2aForge\Storage\Sqlite\SqliteTaskStore;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\InvalidStateTransitionException;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_map;
use function dirname;
use function file_exists;
use function getmypid;
use function json_encode;
use function mkdir;
use function sprintf;
use function sys_get_temp_dir;
use function uniqid;

/**
 * The SQLite store has to behave exactly like InMemoryTaskStore, and it has to
 * survive a new connection: that second property is the whole point of the
 * store and cannot be tested against the in-memory double.
 */
final class SqliteTaskStoreTest extends TestCase
{
    private string $path;

    private SqliteTaskStore $store;

    protected function setUp(): void
    {
        // File-backed (not :memory:) so tests can seed/age rows directly.
        $this->path  = $this->tempPath();
        $this->store = new SqliteTaskStore($this->path);
    }

    /**
     * Insert a crafted record straight into the table, bypassing create()'s
     * Submitted + now() stamping, so tests can control state and timestamps.
     */
    private function insertRecord(TaskRecord $record): TaskRecord
    {
        // Force directory + schema creation on the current path first.
        (new SqliteTaskStore($this->path))->has('__probe__');

        $pdo  = new PDO('sqlite:' . $this->path);
        $stmt = $pdo->prepare(
            'INSERT INTO a2a_tasks
                (task_id, context_id, state, agent_id, input, text, error, model,
                 created_at, updated_at, worker_id, lease_expires_at, attempts,
                 cancel_requested_at, message_id, completed_at, metadata)
             VALUES
                (:task_id, :context_id, :state, :agent_id, :input, :text, :error, :model,
                 :created_at, :updated_at, :worker_id, :lease_expires_at, :attempts,
                 :cancel_requested_at, :message_id, :completed_at, :metadata)',
        );
        $stmt->execute($record->toRow());

        return $record;
    }

    private function submitted(
        string $taskId,
        ?string $messageId = null,
        string $createdAt = '',
    ): TaskRecord {
        return new TaskRecord(
            $taskId,
            'ctx',
            A2aTaskState::Submitted,
            'chat-agent',
            'hi',
            createdAt: $createdAt,
            messageId: $messageId,
        );
    }

    #[Test]
    public function storesAndRetrievesByTaskId(): void
    {
        $this->insertRecord($this->submitted('t1'));

        self::assertTrue($this->store->has('t1'));
        self::assertSame('t1', $this->store->get('t1')->taskId);
    }

    #[Test]
    public function unknownTaskReportsNotFound(): void
    {
        self::assertFalse($this->store->has('nope'));

        $this->expectException(A2aError::class);
        $this->expectExceptionMessage('nope');
        $this->store->get('nope');
    }

    #[Test]
    public function creatingTheSameTaskIdTwiceIsRejected(): void
    {
        $this->insertRecord($this->submitted('t1'));

        $this->expectException(A2aError::class);
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');
    }

    #[Test]
    public function aTaskWrittenByOneProcessIsVisibleToAnother(): void
    {
        $this->path = $this->tempPath();
        $writer     = new SqliteTaskStore($this->path);
        $writer->create('t1', 'ctx', 'chat-agent', 'hi', 'msg-1');

        // A brand new connection, as a separate worker process would open.
        $reader = new SqliteTaskStore($this->path);

        self::assertTrue($reader->has('t1'));
        self::assertSame('t1', $reader->findByMessageId('msg-1')?->taskId);
    }

    #[Test]
    public function aTaskClaimedByOneProcessIsVisibleToAnother(): void
    {
        $this->path = $this->tempPath();
        (new SqliteTaskStore($this->path))->create('t1', 'ctx', 'chat-agent', 'hi');

        $claimed = (new SqliteTaskStore($this->path))->claimNext('worker-a', 60);

        self::assertNotNull($claimed);
        self::assertSame(A2aTaskState::Working, $claimed->state);
        self::assertSame('worker-a', $claimed->workerId);

        // A second store object sees the claim, so the lease really is shared.
        $other = new SqliteTaskStore($this->path);

        self::assertSame('worker-a', $other->get('t1')->workerId);
        self::assertTrue($other->heartbeat('t1', 'worker-a', 60));
        self::assertFalse($other->heartbeat('t1', 'worker-b', 60));
    }

    #[Test]
    public function onlyOneClaimerWinsTheSameTask(): void
    {
        $this->path = $this->tempPath();
        (new SqliteTaskStore($this->path))->create('t1', 'ctx', 'chat-agent', 'hi');

        $first  = (new SqliteTaskStore($this->path))->claimNext('worker-a', 60);
        $second = (new SqliteTaskStore($this->path))->claimNext('worker-b', 60);

        self::assertNotNull($first);
        self::assertNull($second);
        self::assertSame(1, (new SqliteTaskStore($this->path))->get('t1')->attempts);
    }

    #[Test]
    public function aLiveLeaseBlocksOtherWorkers(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);

        self::assertNull($this->store->claimNext('worker-b', 60));
    }

    #[Test]
    public function aWorkerNeverReclaimsItsOwnLiveTask(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);

        // Otherwise a worker would spin on the same task forever.
        self::assertNull($this->store->claimNext('worker-a', 60));
    }

    #[Test]
    public function anExpiredLeaseIsRecoverable(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('dead-worker', -1);

        $rescued = $this->store->claimNext('rescuer', 60);

        self::assertSame('rescuer', $rescued?->workerId);
        self::assertSame(2, $rescued?->attempts);
    }

    #[Test]
    public function transitionWalksTheStateMachineAndReleasesTheLease(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);

        $done = $this->store->transition('t1', A2aTaskState::Completed, 'answer');

        self::assertSame(A2aTaskState::Completed, $done->state);
        self::assertSame('answer', $done->text);
        self::assertNull($done->workerId);
        self::assertNull($done->leaseExpiresAt);
    }

    #[Test]
    public function anIllegalTransitionIsRejectedAndLeavesTheRowUnchanged(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);
        $this->store->transition('t1', A2aTaskState::Completed, 'answer');

        try {
            $this->store->transition('t1', A2aTaskState::Working);
            self::fail('expected the state machine to reject the transition');
        } catch (InvalidStateTransitionException) {
            // expected
        }

        self::assertSame(A2aTaskState::Completed, $this->store->get('t1')->state);
    }

    #[Test]
    public function eventsArePersistedSeparatelyAndReloadWithTheTask(): void
    {
        $this->path = $this->tempPath();
        $store      = new SqliteTaskStore($this->path);
        $this->insertRecord($this->submitted('t1'));
        $store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working, metadata: ['n' => 1]));
        $store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Message, metadata: ['name' => 'search']));

        $reloaded = (new SqliteTaskStore($this->path))->get('t1')->history;

        self::assertCount(2, $reloaded);
        self::assertSame('working', $reloaded[0]['type']);
        self::assertSame(['n' => 1], $reloaded[0]['data']['metadata'] ?? null);
        self::assertSame('message', $reloaded[1]['type']);
    }

    /**
     * F-A4 regression: diagnostic events persist the raw host type/data row,
     * preserving the legacy history shape (e.g. AutonomousRunner checkpoints
     * that resume scans by exact type).
     */
    #[Test]
    public function diagnosticEventsPersistRawTypeAndData(): void
    {
        $this->path = $this->tempPath();
        $store      = new SqliteTaskStore($this->path);
        $this->insertRecord($this->submitted('t1'));
        $store->appendEvent('t1', new ExecutionEvent(
            't1',
            'ctx',
            ExecutionEventType::Diagnostic,
            metadata: ['raw_type' => 'checkpoint', 'data' => ['cycle' => 2, 'response_text' => 'half']],
        ));

        $history = (new SqliteTaskStore($this->path))->history('t1');

        self::assertSame('checkpoint', $history[0]['type']);
        self::assertSame(['cycle' => 2, 'response_text' => 'half'], $history[0]['data']);
    }

    /**
     * E2 §2.3: the persisted append order (store seq) is authoritative;
     * sink sequence hints arriving out of order do not reorder history.
     */
    #[Test]
    public function historyOrderIsAppendOrderNotSinkSequence(): void
    {
        $this->path = $this->tempPath();
        $store      = new SqliteTaskStore($this->path);
        $this->insertRecord($this->submitted('t1'));
        $store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Message, sequence: 5));
        $store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working, sequence: 3));

        $history = (new SqliteTaskStore($this->path))->history('t1');

        self::assertSame(['message', 'working'], array_column($history, 'type'));
    }

    /**
     * E2 §2.3: a returned record is an immutable snapshot; later appends
     * never mutate a previously returned instance.
     */
    #[Test]
    public function recordSnapshotIsImmutableAgainstLaterAppends(): void
    {
        $this->path = $this->tempPath();
        $store      = new SqliteTaskStore($this->path);
        $this->insertRecord($this->submitted('t1'));
        $store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working));

        $snapshot = $store->get('t1');
        self::assertCount(1, $snapshot->history);

        $store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Message));

        self::assertCount(1, $snapshot->history);
        self::assertCount(2, $store->get('t1')->history);
    }

    #[Test]
    public function diagnosticEntriesAreVisibleInHistory(): void
    {
        $this->path = $this->tempPath();
        $store      = new SqliteTaskStore($this->path);
        $this->insertRecord($this->submitted('t1'));
        $store->appendDiagnostic('t1', 'state_unmapped', ['native_state' => 'TASK_STATE_UNSPECIFIED']);

        $history = (new SqliteTaskStore($this->path))->history('t1');

        self::assertSame(['state_unmapped'], array_column($history, 'type'));
        self::assertSame('TASK_STATE_UNSPECIFIED', $history[0]['data']['native_state'] ?? null);
    }

    #[Test]
    public function requestCancelWritesNoHistoryEntry(): void
    {
        $this->path = $this->tempPath();
        $store      = new SqliteTaskStore($this->path);
        $this->insertRecord($this->submitted('t1'));

        $store->requestCancel('t1');

        self::assertSame([], $store->history('t1'));
        self::assertSame(A2aTaskState::Canceled, $store->get('t1')->state);
    }

    #[Test]
    public function cancelingAnUnclaimedTaskIsImmediate(): void
    {
        $this->insertRecord($this->submitted('t1'));

        self::assertSame(A2aTaskState::Canceled, $this->store->requestCancel('t1')->state);
        self::assertTrue($this->store->isCancelRequested('t1'));
    }

    #[Test]
    public function cancelingARunningTaskOnlyFlagsIt(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);

        self::assertSame(A2aTaskState::Working, $this->store->requestCancel('t1')->state);
        self::assertTrue($this->store->isCancelRequested('t1'));

        // The worker's own transition is what makes it terminal.
        self::assertSame(A2aTaskState::Canceled, $this->store->transition('t1', A2aTaskState::Canceled)->state);
    }

    #[Test]
    public function cancelingATerminalTaskIsRejected(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->requestCancel('t1');

        $this->expectExceptionMessage('cannot be canceled');
        $this->store->requestCancel('t1');
    }

    #[Test]
    public function messageIdIsIdempotentAndUnique(): void
    {
        self::assertNull($this->store->findByMessageId('m1'));

        $this->insertRecord($this->submitted('t1', 'm1'));
        $this->insertRecord($this->submitted('t2'));

        self::assertSame('t1', $this->store->findByMessageId('m1')?->taskId);

        $this->expectExceptionMessage('already been submitted');
        $this->store->create('t3', 'ctx', 'chat-agent', 'hi', 'm1');
    }

    #[Test]
    public function aTaskWithoutAMessageIdDoesNotCollide(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->insertRecord($this->submitted('t2'));

        self::assertCount(2, $this->store->all());
        self::assertNull($this->store->findByMessageId(''));
    }

    #[Test]
    public function allCanBeLimitedAndPaged(): void
    {
        $this->insertRecord($this->submitted('t1', createdAt: '2026-01-01T00:00:00.000000+00:00'));
        $this->insertRecord($this->submitted('t2', createdAt: '2026-01-01T00:00:01.000000+00:00'));
        $this->insertRecord($this->submitted('t3', createdAt: '2026-01-01T00:00:02.000000+00:00'));

        self::assertSame('t1', $this->store->all(1)[0]->taskId);

        $page = $this->store->all(50, '2026-01-01T00:00:00.000000+00:00');

        self::assertSame(['t2', 't3'], array_map(
            static fn (TaskRecord $r): string => $r->taskId,
            $page,
        ));
    }

    #[Test]
    public function aTerminalTaskIsNotReclaimable(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);
        $this->store->transition('t1', A2aTaskState::Completed, 'done');

        self::assertNull($this->store->claimNext('worker-b', 60));
    }

    /**
     * A Working task that carries Coordinator resume metadata (resume_messages,
     * delegation_id, agent_id) must be claimable once its lease expires, and the
     * metadata must survive the claim so resumeRecord() can find it.
     */
    #[Test]
    public function aWorkingTaskWithResumeMetadataAndExpiredLeaseIsClaimableWithMetadataPreserved(): void
    {
        // Create a Submitted task carrying Coordinator resume metadata.
        $this->store->create('t-coord', 'ctx-1', 'coordinator', 'Research quantum computing', null, [
            'resume_messages' => [
                ['role' => 'user', 'content' => 'Research quantum computing'],
                [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [['id' => 'call_1', 'function' => ['name' => 'delegate.to.agent', 'arguments' => []]]],
                ],
                ['role' => 'tool', 'content' => json_encode(['result' => ['still_running' => true]]), 'tool_call_id' => 'call_1'],
            ],
            'delegation_id' => 'delegation-1',
            'agent_id'      => 'researcher',
        ]);

        // A dead worker claims it with an expired lease: state → Working, lease in the past.
        self::assertNotNull($this->store->claimNext('dead-worker', -1));

        // Another worker must be able to reclaim it because the lease expired,
        // and the resume metadata must survive the claim.
        $claimed = $this->store->claimNext('rescuer', 60);

        self::assertNotNull($claimed);
        self::assertSame('rescuer', $claimed->workerId);
        self::assertSame(A2aTaskState::Working, $claimed->state);
        self::assertSame(2, $claimed->attempts);
        self::assertArrayHasKey('resume_messages', $claimed->metadata);
        self::assertArrayHasKey('delegation_id', $claimed->metadata);
        self::assertArrayHasKey('agent_id', $claimed->metadata);
        self::assertSame('delegation-1', $claimed->metadata['delegation_id']);
        self::assertSame('researcher', $claimed->metadata['agent_id']);
    }

    /**
     * A Working task whose lease is still valid must not be claimable by any
     * worker, so a live Coordinator execution is not stolen mid-resume.
     */
    #[Test]
    public function aWorkingTaskWithValidLeaseIsNotReclaimable(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);

        self::assertNull($this->store->claimNext('worker-b', 60));
        self::assertNull($this->store->claimNext('worker-a', 60));
    }

    #[Test]
    public function saveResultStoresAndAdvances(): void
    {
        $created = $this->store->saveResult(
            new ExecutionResult(
                't1',
                'ctx',
                A2aTaskState::Completed,
                messages: [new A2aMessage('m1', 'ctx', [['text' => 'text']], 'agent')],
            ),
            'chat-agent',
        );

        self::assertSame(A2aTaskState::Completed, $created->state);
        self::assertSame('text', $created->text);

        $this->insertRecord($this->submitted('t2'));
        $advanced = $this->store->saveResult(new ExecutionResult(
            't2',
            'ctx',
            A2aTaskState::Completed,
            messages: [new A2aMessage('m2', 'ctx', [['text' => 'two']], 'agent')],
        ), 'chat-agent');

        // submitted -> working -> completed
        self::assertSame(A2aTaskState::Completed, $advanced->state);
    }

    #[Test]
    public function aFileBackedStoreCreatesItsDirectoryAndFile(): void
    {
        $this->path = $this->tempPath();

        self::assertFalse(file_exists($this->path));

        $store = new SqliteTaskStore($this->path);
        $store->create('t1', 'ctx', 'chat-agent', 'hi');

        self::assertTrue(file_exists($this->path));
    }

    #[Test]
    public function purgingRemovesTerminalTasksPastTheRetentionWindow(): void
    {
        $this->insertRecord($this->finished('old-completed', $this->daysAgo(40)));
        $this->insertRecord($this->finished('old-failed', $this->daysAgo(40), A2aTaskState::Failed));
        $this->insertRecord($this->finished('old-canceled', $this->daysAgo(40), A2aTaskState::Canceled));

        self::assertSame(3, $this->store->purgeExpiredTerminalTasks(30));

        self::assertFalse($this->store->has('old-completed'));
        self::assertFalse($this->store->has('old-failed'));
        self::assertFalse($this->store->has('old-canceled'));
    }

    #[Test]
    public function purgingKeepsTerminalTasksStillInsideTheRetentionWindow(): void
    {
        $this->insertRecord($this->finished('recent', $this->daysAgo(3)));

        self::assertSame(0, $this->store->purgeExpiredTerminalTasks(30));

        self::assertTrue($this->store->has('recent'));
    }

    /**
     * The dangerous case: a long-running task must survive cleanup no matter how
     * old its submission is, or a worker could have its task deleted mid-run.
     */
    #[Test]
    public function purgingNeverRemovesAnActiveTaskHoweverOldItIs(): void
    {
        $this->insertRecord($this->working('long-running', $this->daysAgo(90)));
        $this->insertRecord($this->submitted('never-claimed', createdAt: $this->daysAgo(90)));
        $this->insertRecord($this->working('awaiting-input', $this->daysAgo(90), A2aTaskState::InputRequired));

        self::assertSame(0, $this->store->purgeExpiredTerminalTasks(1));

        self::assertTrue($this->store->has('long-running'));
        self::assertTrue($this->store->has('never-claimed'));
        self::assertTrue($this->store->has('awaiting-input'));
    }

    /**
     * Expiry is measured from completion, not submission. A task that ran for a
     * month and finished a minute ago is not eligible.
     */
    #[Test]
    public function purgingMeasuresFromCompletionTimeNotSubmissionTime(): void
    {
        $this->insertRecord($this->finished('ran-forever', $this->daysAgo(0), createdAt: $this->daysAgo(120)));

        self::assertSame(0, $this->store->purgeExpiredTerminalTasks(30));

        self::assertTrue($this->store->has('ran-forever'));
    }

    #[Test]
    public function purgingAlsoRemovesTheEventsOfTheTasksItRemoves(): void
    {
        // File-backed, because an orphan event is only observable in the table:
        // the store's own history view reads through the task, which is gone.
        $this->path = $this->tempPath();

        $store = new SqliteTaskStore($this->path);
        $this->insertRecord($this->finished('with-events', $this->daysAgo(40)));
        $store->appendEvent(
            'with-events',
            new ExecutionEvent('with-events', 'ctx', ExecutionEventType::Completed, state: A2aTaskState::Completed),
        );

        self::assertCount(1, $store->history('with-events'));
        self::assertCount(1, $this->eventRowsFor('with-events'));

        self::assertSame(1, $store->purgeExpiredTerminalTasks(30));

        // An orphaned event would be a row no task can ever explain.
        self::assertSame([], $this->eventRowsFor('with-events'));
    }

    #[Test]
    public function purgingKeepsTheEventsOfTasksItKeeps(): void
    {
        $this->insertRecord($this->finished('survivor', $this->daysAgo(2)));
        $this->store->appendEvent(
            'survivor',
            new ExecutionEvent('survivor', 'ctx', ExecutionEventType::Completed, state: A2aTaskState::Completed),
        );

        $this->store->purgeExpiredTerminalTasks(30);

        self::assertTrue($this->store->has('survivor'));
        self::assertCount(1, $this->store->history('survivor'));
    }

    #[Test]
    public function purgingIsSafeToRunRepeatedly(): void
    {
        $this->insertRecord($this->finished('a', $this->daysAgo(40)));
        $this->insertRecord($this->finished('b', $this->daysAgo(41)));

        self::assertSame(2, $this->store->purgeExpiredTerminalTasks(30));
        self::assertSame(0, $this->store->purgeExpiredTerminalTasks(30));
        self::assertSame(0, $this->store->purgeExpiredTerminalTasks(30));

        // A task created after the first pass is still subject to the policy.
        $this->insertRecord($this->finished('c', $this->daysAgo(40)));

        self::assertSame(1, $this->store->purgeExpiredTerminalTasks(30));
    }

    /**
     * A non-positive window must not delete live records.
     */
    #[Test]
    public function purgingClampsANonPositiveRetentionWindowInsteadOfDeletingEverything(): void
    {
        $this->insertRecord($this->finished('just-finished', TaskRecord::now()));

        self::assertSame(0, $this->store->purgeExpiredTerminalTasks(0));

        self::assertTrue($this->store->has('just-finished'));
    }

    #[Test]
    public function aTerminalTaskStampsItsCompletionTime(): void
    {
        $this->insertRecord($this->submitted('stamped'));

        self::assertNull($this->store->get('stamped')->completedAt);

        // submitted -> completed is not a legal direct edge; the normal path
        // goes through working, which is what a real run does.
        $this->store->transition('stamped', A2aTaskState::Working);

        self::assertNull($this->store->get('stamped')->completedAt);

        $done = $this->store->transition('stamped', A2aTaskState::Completed, 'ok');

        self::assertNotNull($done->completedAt);
        self::assertSame($done->completedAt, $this->store->get('stamped')->completedAt);
    }

    private function daysAgo(int $days): string
    {
        return (new DateTimeImmutable())->modify(sprintf('-%d days', $days))->format(TaskRecord::FORMAT);
    }

    private function finished(
        string $taskId,
        string $completedAt,
        A2aTaskState $state = A2aTaskState::Completed,
        string $createdAt = '',
    ): TaskRecord {
        return new TaskRecord(
            $taskId,
            'ctx',
            $state,
            'chat-agent',
            'hi',
            createdAt: $createdAt,
            completedAt: $completedAt,
        );
    }

    private function working(
        string $taskId,
        string $createdAt,
        A2aTaskState $state = A2aTaskState::Working,
    ): TaskRecord {
        return new TaskRecord(
            $taskId,
            'ctx',
            $state,
            'chat-agent',
            'hi',
            createdAt: $createdAt,
        );
    }

    /**
     * Event rows for a task, read straight from the table.
     *
     * Deliberately bypasses the store: every read path in the store joins
     * through the task, so an event left behind by a cascade failure would be
     * invisible to the API and only the table shows it.
     *
     * @return list<string>
     */
    private function eventRowsFor(string $taskId): array
    {
        $pdo  = new PDO('sqlite:' . $this->path);
        $stmt = $pdo->prepare('SELECT task_id FROM a2a_task_events WHERE task_id = :task_id');
        $stmt->execute(['task_id' => $taskId]);

        /** @var list<string> $ids */
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return $ids;
    }

    /**
     * CREATE TABLE IF NOT EXISTS leaves an existing table alone, so a store
     * written before a column existed keeps its old shape and every statement
     * naming the new column fails. This is the case that bit first: the
     * retention index was created before the column was backfilled.
     */
    #[Test]
    public function aDatabaseWrittenBeforeTheCompletionColumnIsUpgradedInPlace(): void
    {
        $path = $this->tempPath();

        // Created here rather than left to the store, because the legacy schema
        // is opened directly.
        mkdir(dirname($path), 0o775, true);

        $legacy = new PDO('sqlite:' . $path);
        $legacy->exec(
            'CREATE TABLE a2a_tasks (
                task_id TEXT PRIMARY KEY, context_id TEXT NOT NULL, state TEXT NOT NULL,
                agent_id TEXT NOT NULL, input TEXT NOT NULL, text TEXT NOT NULL DEFAULT "",
                error TEXT, model TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                worker_id TEXT, lease_expires_at TEXT, attempts INTEGER NOT NULL DEFAULT 0,
                cancel_requested_at TEXT, message_id TEXT, metadata TEXT
            )',
        );
        $legacy->exec(
            'CREATE TABLE a2a_task_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT, task_id TEXT NOT NULL,
                seq INTEGER NOT NULL, type TEXT NOT NULL, data TEXT, at TEXT NOT NULL
            )',
        );

        $stale = (new DateTimeImmutable())->modify('-40 days')->format(TaskRecord::FORMAT);
        $legacy->exec(sprintf(
            "INSERT INTO a2a_tasks (task_id, context_id, state, agent_id, input, created_at, updated_at)
             VALUES ('legacy', 'ctx', 'completed', 'chat-agent', 'hi', '%s', '%s')",
            $stale,
            $stale,
        ));

        unset($legacy);

        // Opening the store must migrate rather than fail.
        $store = new SqliteTaskStore($path);

        self::assertTrue($store->has('legacy'));

        $names = [];
        foreach ((new PDO('sqlite:' . $path))->query('PRAGMA table_info(a2a_tasks)') as $column) {
            $names[] = $column['name'];
        }

        self::assertContains('completed_at', $names);

        // A row with no completion time still expires, on updated_at.
        self::assertSame(1, $store->purgeExpiredTerminalTasks(30));
    }

    private function tempPath(): string
    {
        $dir = sys_get_temp_dir() . '/devflow-a2a-' . getmypid() . '-' . uniqid();

        return $dir . '/tasks.sqlite';
    }
}
