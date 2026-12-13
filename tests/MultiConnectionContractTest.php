<?php

declare(strict_types=1);

namespace A2aForge\Storage\Sqlite\Tests;

use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Storage\Sqlite\SqliteTaskStore;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_slice;
use function is_file;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function usleep;

/**
 * Cross-connection guarantees that a single-connection suite cannot show:
 * claim ordering across processes, history sequence integrity under
 * interleaved appends from two connections, and the full
 * TaskExecutionService lifecycle persisted in SQLite.
 */
final class MultiConnectionContractTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/a2a-sqlite-multi-' . uniqid('', true) . '.sqlite';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    #[Test]
    public function claimsFollowCreationOrderAcrossConnections(): void
    {
        $writer = new SqliteTaskStore($this->path);
        $writer->create('fifo-1', 'ctx', 'agent', 'one');
        usleep(2_000);
        $writer->create('fifo-2', 'ctx', 'agent', 'two');
        usleep(2_000);
        $writer->create('fifo-3', 'ctx', 'agent', 'three');

        $claimer = new SqliteTaskStore($this->path);
        self::assertSame('fifo-1', $claimer->claimNext('worker-1')?->taskId);
        self::assertSame('fifo-2', $claimer->claimNext('worker-1')?->taskId);
        self::assertSame('fifo-3', $claimer->claimNext('worker-1')?->taskId);
        self::assertNull($claimer->claimNext('worker-1'));
    }

    #[Test]
    public function interleavedAppendsFromTwoConnectionsKeepSequenceIntegrity(): void
    {
        $a = new SqliteTaskStore($this->path);
        $b = new SqliteTaskStore($this->path);
        $a->create('shared-1', 'ctx', 'agent', 'hi');

        for ($i = 0; $i < 10; $i++) {
            $a->appendEvent('shared-1', new ExecutionEvent(
                type: ExecutionEventType::Working,
                taskId: 'shared-1',
                contextId: 'ctx',
                state: A2aTaskState::Working,
                metadata: ['origin' => 'a', 'n' => $i],
            ));
            $b->appendEvent('shared-1', new ExecutionEvent(
                type: ExecutionEventType::Working,
                taskId: 'shared-1',
                contextId: 'ctx',
                state: A2aTaskState::Working,
                metadata: ['origin' => 'b', 'n' => $i],
            ));
        }

        $history = (new SqliteTaskStore($this->path))->history('shared-1');

        self::assertCount(20, $history);
        self::assertSame(
            ['a0', 'b0', 'a1', 'b1', 'a2', 'b2'],
            array_map(
                static fn (array $e): string => (string) ($e['data']['metadata']['origin'] ?? '?')
                    . (string) ($e['data']['metadata']['n'] ?? '?'),
                array_slice($history, 0, 6),
            ),
        );
    }

    #[Test]
    public function executionServiceLifecyclePersistsInSqlite(): void
    {
        $store   = new SqliteTaskStore($this->path);
        $service = new TaskExecutionService($this->completingExecutor(), $store, null, 'echo-agent');

        $submitted = $service->submit(new ExecutionRequest(
            A2aMessage::text('hello', 'ctx-1', 'm-1'),
            taskId: 't-1',
        ));
        self::assertSame(A2aTaskState::Submitted, $submitted->state);
        self::assertSame(A2aTaskState::Submitted, (new SqliteTaskStore($this->path))->get('t-1')->state);

        $claimed = $store->claimNext('worker-1');
        self::assertNotNull($claimed);

        $done = $service->executeRecord($claimed);
        self::assertSame(A2aTaskState::Completed, $done->state);
        self::assertSame(A2aTaskState::Completed, (new SqliteTaskStore($this->path))->get('t-1')->state);

        // Idempotent submission: the same message id never creates a second
        // task, even through a fresh connection.
        $fresh  = new SqliteTaskStore($this->path);
        $again  = (new TaskExecutionService($this->completingExecutor(), $fresh, null, 'echo-agent'))
            ->submit(new ExecutionRequest(A2aMessage::text('hello again', 'ctx-1', 'm-1'), taskId: 't-other'));
        self::assertSame('t-1', $again->taskId);
        self::assertSame('t-1', $fresh->findByMessageId('m-1')?->taskId);
    }

    private function completingExecutor(): AgentExecutorInterface
    {
        return new class implements AgentExecutorInterface {
            #[Override]
            public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
            {
                return new ExecutionResult(
                    taskId: (string) $request->taskId,
                    contextId: $request->message->contextId,
                    state: A2aTaskState::Completed,
                    messages: [A2aMessage::text('done', $request->message->contextId)],
                );
            }
        };
    }
}
