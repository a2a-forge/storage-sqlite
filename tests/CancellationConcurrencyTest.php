<?php

declare(strict_types=1);

namespace A2aForge\Storage\Sqlite\Tests;

use A2aForge\Core\A2aError;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Storage\Sqlite\SqliteTaskStore;
use A2aForge\Core\InvalidStateTransitionException;
use A2aForge\Core\TaskExecutionService;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function is_file;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * E2 §2.1 acceptance (F-A1): cancellation under real SQLite cross-connection
 * semantics. Two independent {@see SqliteTaskStore} instances (separate PDO
 * connections) share one database file, exactly like two processes would.
 * Interleavings are ordered deterministically by construction:
 *
 *  1. the cancelling connection commits the cancel flag before the
 *     executing service reaches its finish checkpoint — Canceled wins;
 *  2. the finish checkpoint and the terminal write commit first — the
 *     executor's Completed stands and a later cancel is rejected.
 *
 * No shared in-memory state is involved: visibility of the flag depends on
 * the second connection's transaction committing to the shared file.
 */
final class CancellationConcurrencyTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/a2a-cancel-concurrency-' . uniqid('', true) . '.sqlite';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    #[Test]
    public function cancelCommittedBeforeTheFinishCheckpointWins(): void
    {
        $executing = new SqliteTaskStore($this->path);
        $cancelling = new SqliteTaskStore($this->path);
        $claimed = $this->claimedWorkingRecord($executing);

        $executor = new CancellingExecutor($cancelling);
        $service = new TaskExecutionService($executor, $executing, null, 'chat-agent');

        $done = $service->executeRecord($claimed);

        self::assertSame(A2aTaskState::Canceled, $done->state);

        // Both connections and a fresh third connection agree: exactly one
        // terminal outcome, Canceled, written once.
        $fresh = new SqliteTaskStore($this->path);
        self::assertSame(A2aTaskState::Canceled, $fresh->get('t-1')->state);
        self::assertSame(A2aTaskState::Canceled, $cancelling->get('t-1')->state);
        self::assertNotNull($fresh->get('t-1')->completedAt);

        // No second terminal transition is possible from either connection.
        try {
            $cancelling->transition('t-1', A2aTaskState::Completed);
            self::fail('expected terminal state to be absorbing');
        } catch (InvalidStateTransitionException) {
        }

        self::assertSame(A2aTaskState::Canceled, $fresh->get('t-1')->state);
        self::assertSame([], $fresh->history('t-1'));
    }

    #[Test]
    public function cancelAfterTheFinishCheckpointKeepsTheCompletedResult(): void
    {
        $executing = new SqliteTaskStore($this->path);
        $cancelling = new SqliteTaskStore($this->path);
        $claimed = $this->claimedWorkingRecord($executing);

        $service = new TaskExecutionService(new CompletingExecutor(), $executing, null, 'chat-agent');

        $done = $service->executeRecord($claimed);

        self::assertSame(A2aTaskState::Completed, $done->state);
        self::assertSame('answer', $done->text);

        // The checkpoint has passed and Completed is committed: a cancel
        // landing now is rejected and the result stands.
        try {
            $cancelling->requestCancel('t-1');
            self::fail('expected taskNotCancelable');
        } catch (A2aError $e) {
            self::assertSame('TASK_NOT_CANCELABLE', $e->reason);
        }

        $fresh = new SqliteTaskStore($this->path);
        $record = $fresh->get('t-1');
        self::assertSame(A2aTaskState::Completed, $record->state);
        self::assertSame('answer', $record->text);
        self::assertSame([], $fresh->history('t-1'));
    }

    private function claimedWorkingRecord(SqliteTaskStore $store): \A2aForge\Core\TaskRecord
    {
        $store->create('t-1', 'ctx', 'chat-agent', 'hi');
        $claimed = $store->claimNext('worker-1');
        self::assertNotNull($claimed);
        self::assertSame(A2aTaskState::Working, $claimed->state);

        return $claimed;
    }
}

/** Executor that commits a cancellation through a second store connection mid-run. */
final class CancellingExecutor implements AgentExecutorInterface
{
    public function __construct(private readonly SqliteTaskStore $cancellingStore)
    {
    }

    #[Override]
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        // Separate PDO connection, own transaction: the flag is committed
        // to the shared file before this executor returns.
        $this->cancellingStore->requestCancel((string) $request->taskId);

        return new ExecutionResult(
            (string) $request->taskId,
            $request->message->contextId,
            A2aTaskState::Completed,
            messages: [A2aMessage::text('answer', $request->message->contextId)],
        );
    }
}

/** Executor that simply completes; cancellation lands only after it returns. */
final class CompletingExecutor implements AgentExecutorInterface
{
    #[Override]
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        return new ExecutionResult(
            (string) $request->taskId,
            $request->message->contextId,
            A2aTaskState::Completed,
            messages: [A2aMessage::text('answer', $request->message->contextId)],
        );
    }
}
