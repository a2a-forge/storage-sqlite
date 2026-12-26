<?php

declare(strict_types=1);

namespace A2aForge\Storage\Sqlite\Tests;

use A2aForge\Core\A2aError;
use A2aForge\Core\Artifact;
use A2aForge\Core\DataPart;
use A2aForge\Core\Message;
use A2aForge\Core\RawFilePart;
use A2aForge\Core\Role;
use A2aForge\Core\TaskState;
use A2aForge\Core\TextPart;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Storage\Sqlite\SqliteTaskStore;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;
use function file_exists;
use function json_encode;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * S0/G3: database-sequence cursor reads on the SQLite store. Mirrors
 * the CORE InMemoryTaskStore cursor semantics (parity) and adds the
 * persistence-specific properties: restart durability, concurrent
 * appends through a second connection, and raw-row corruption.
 */
final class SqliteTaskEventCursorReaderTest extends TestCase
{
    private string $path;

    private SqliteTaskStore $store;

    protected function setUp(): void
    {
        $this->path  = sys_get_temp_dir() . '/a2a-sqlite-cursor-' . uniqid('', true) . '.sqlite';
        $this->store = new SqliteTaskStore($this->path);
        $this->store->create('t-1', 'ctx-1', 'agent-1', 'input');
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (file_exists($this->path . $suffix)) {
                unlink($this->path . $suffix);
            }
        }
    }

    #[Test]
    public function eventsAfterRehydratesEveryEventFieldFromPersistedRows(): void
    {
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Working,
            state: TaskState::Working,
            sequence: 7,
            metadata: ['phase' => 'retrieve'],
        ));
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Message,
            message: Message::text('hello world', 'ctx-1'),
            sequence: 8,
        ));
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new Artifact(
                artifactId: 'a-1',
                name: 'report',
                parts: [new TextPart('body')],
            ),
            sequence: 9,
        ));
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Completed,
            state: TaskState::Completed,
            sequence: 10,
        ));

        $page = $this->store->eventsAfter('t-1', 0, 100);

        self::assertSame(4, $page->databaseCursor);
        self::assertCount(4, $page->events);
        self::assertSame(TaskState::Working, $page->events[0]->state);
        self::assertSame(7, $page->events[0]->sequence);
        self::assertSame('ctx-1', $page->events[0]->contextId);
        self::assertSame(['phase' => 'retrieve'], $page->events[0]->metadata);
        self::assertSame('hello world', $page->events[1]->message?->plainText());
        self::assertSame('report', $page->events[2]->artifact->name);
    }

    #[Test]
    public function databaseCursorIsIndependentFromExecutionSequence(): void
    {
        foreach ([10, 20, 25] as $execSeq) {
            $this->appendWorking($execSeq);
        }

        $page = $this->store->eventsAfter('t-1', 0, 100);

        self::assertSame([10, 20, 25], array_map(static fn (ExecutionEvent $e): int => $e->sequence, $page->events));
        self::assertSame(3, $page->databaseCursor);
    }

    #[Test]
    public function pagingWalksAllRowsWithoutGapsOrDuplicates(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->appendWorking($i);
        }
        $this->store->appendDiagnostic('t-1', 'listener_failure', ['hook' => 'event']);

        $seen   = [];
        $cursor = 0;
        $pages  = 0;
        do {
            $page = $this->store->eventsAfter('t-1', $cursor, 2);
            ++$pages;
            $cursor = $page->databaseCursor;
            foreach ($page->events as $event) {
                $seen[] = $event->sequence;
            }
        } while ($cursor < 6 && $pages < 10);

        self::assertSame([1, 2, 3, 4, 5], $seen);
        self::assertSame(6, $cursor);
    }

    #[Test]
    public function diagnosticOnlyPageAdvancesCursorAndTerminates(): void
    {
        $this->store->appendDiagnostic('t-1', 'listener_failure', ['hook' => 'event']);
        $this->store->appendDiagnostic('t-1', 'listener_failure', ['hook' => 'downstream']);
        $this->store->appendDiagnostic('t-1', 'listener_failure', ['hook' => 'event']);
        $this->appendWorking(9);

        $first = $this->store->eventsAfter('t-1', 0, 2);
        self::assertSame([], $first->events);
        self::assertSame(2, $first->databaseCursor);

        $second = $this->store->eventsAfter('t-1', $first->databaseCursor, 2);
        self::assertCount(1, $second->events);
        self::assertSame(4, $second->databaseCursor);
    }

    #[Test]
    public function diagnosticsInterleavedWithEventsAreSkippedExactlyOnce(): void
    {
        $this->appendWorking(1);
        $this->store->appendDiagnostic('t-1', 'listener_failure', ['hook' => 'event']);
        $this->appendWorking(2);

        $page = $this->store->eventsAfter('t-1', 0, 100);

        self::assertSame([1, 2], array_map(static fn (ExecutionEvent $e): int => $e->sequence, $page->events));
        self::assertSame(3, $page->databaseCursor);
    }

    #[Test]
    public function cursorAtOrBeyondEndReturnsEmptyPageWithUnchangedCursor(): void
    {
        $this->appendWorking(1);

        $atEnd = $this->store->eventsAfter('t-1', 1, 100);
        self::assertSame([], $atEnd->events);
        self::assertSame(1, $atEnd->databaseCursor);

        $beyond = $this->store->eventsAfter('t-1', 999, 100);
        self::assertSame([], $beyond->events);
        self::assertSame(999, $beyond->databaseCursor);
    }

    #[Test]
    public function invalidLimitAndCursorAreRejected(): void
    {
        foreach ([0, -1] as $badLimit) {
            try {
                $this->store->eventsAfter('t-1', 0, $badLimit);
                self::fail('expected InvalidArgumentException for limit ' . $badLimit);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('limit', $e->getMessage());
            }
        }

        try {
            $this->store->eventsAfter('t-1', -1, 10);
            self::fail('expected InvalidArgumentException for negative cursor');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Cursor', $e->getMessage());
        }
    }

    #[Test]
    public function unknownTaskIsTaskNotFoundForBothOperations(): void
    {
        foreach (
            [
            fn () => $this->store->eventsAfter('missing', 0, 10),
            fn () => $this->store->snapshotWithCursor('missing'),
            ] as $call
        ) {
            try {
                $call();
                self::fail('expected A2aError');
            } catch (A2aError $e) {
                self::assertSame(-32001, $e->rpcCode);
            }
        }
    }

    #[Test]
    public function emptyHistoryHasStableZeroCursor(): void
    {
        $snapshot = $this->store->snapshotWithCursor('t-1');
        self::assertSame('t-1', $snapshot->task->taskId);
        self::assertSame(0, $snapshot->databaseCursor);

        $page = $this->store->eventsAfter('t-1', 0, 10);
        self::assertSame([], $page->events);
        self::assertSame(0, $page->databaseCursor);
    }

    #[Test]
    public function snapshotCursorCoversExactlyTheEventsAppendedAfterIt(): void
    {
        $this->appendWorking(1);
        $this->appendWorking(2);

        $snapshot = $this->store->snapshotWithCursor('t-1');
        self::assertSame(2, $snapshot->databaseCursor);

        $this->appendWorking(3);
        $this->store->appendDiagnostic('t-1', 'listener_failure', ['hook' => 'event']);
        $this->appendWorking(4);

        $page = $this->store->eventsAfter('t-1', $snapshot->databaseCursor, 100);
        self::assertSame([3, 4], array_map(static fn (ExecutionEvent $e): int => $e->sequence, $page->events));
        self::assertSame(5, $page->databaseCursor);
    }

    #[Test]
    public function readsSurviveAStoreRestartOnTheSameFile(): void
    {
        $this->appendWorking(11);
        $this->store->appendDiagnostic('t-1', 'listener_failure', ['hook' => 'event']);
        $this->appendWorking(12);

        $restarted = new SqliteTaskStore($this->path);
        $page      = $restarted->eventsAfter('t-1', 0, 100);

        self::assertSame([11, 12], array_map(static fn (ExecutionEvent $e): int => $e->sequence, $page->events));
        self::assertSame(3, $page->databaseCursor);
        self::assertSame(3, $restarted->snapshotWithCursor('t-1')->databaseCursor);
    }

    #[Test]
    public function concurrentAppenderThroughSecondConnectionIsCoveredBySnapshot(): void
    {
        $this->appendWorking(1);

        $snapshot = $this->store->snapshotWithCursor('t-1');
        self::assertSame(1, $snapshot->databaseCursor);

        // A second connection (the worker side) appends after the snapshot.
        $other = new SqliteTaskStore($this->path);
        $other->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Working,
            state: TaskState::Working,
            sequence: 2,
        ));
        $other->appendDiagnostic('t-1', 'listener_failure', ['hook' => 'event']);
        $other->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Completed,
            state: TaskState::Completed,
            sequence: 3,
        ));

        // The first connection's cursor must still reach every later row.
        $page = $this->store->eventsAfter('t-1', $snapshot->databaseCursor, 100);
        self::assertSame([2, 3], array_map(static fn (ExecutionEvent $e): int => $e->sequence, $page->events));
        self::assertSame(4, $page->databaseCursor);
        self::assertSame(4, $other->snapshotWithCursor('t-1')->databaseCursor);
    }

    #[Test]
    public function rawCorruptNormalRowSurfacesAsErrorNotFabricatedEvent(): void
    {
        $pdo = new PDO('sqlite:' . $this->path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec("INSERT INTO a2a_task_events (task_id, seq, type, data, at)
                    VALUES ('t-1', 1, 'working', '{\"bogus\":true}', '2026-01-01T00:00:00+00:00')");

        try {
            $this->store->eventsAfter('t-1', 0, 100);
            self::fail('expected corruption to surface');
        } catch (A2aError $e) {
            self::assertSame(-32006, $e->rpcCode);
        }
    }

    #[Test]
    public function rawUnknownHostDiagnosticRowIsSkippedAndAdvancesCursor(): void
    {
        $pdo = new PDO('sqlite:' . $this->path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec("INSERT INTO a2a_task_events (task_id, seq, type, data, at)
                    VALUES ('t-1', 1, 'some_host_event', '{\"anything\":1}', '2026-01-01T00:00:00+00:00')");
        $this->appendWorking(5);

        $page = $this->store->eventsAfter('t-1', 0, 100);

        self::assertSame([5], array_map(static fn (ExecutionEvent $e): int => $e->sequence, $page->events));
        self::assertSame(2, $page->databaseCursor);
    }

    #[Test]
    public function fileAndDataMessagePartsSurvivePersistedRoundTrip(): void
    {
        $parts = [
            new TextPart('see attachments'),
            new RawFilePart('hello', null, 'hello.txt', 'text/plain'),
            new DataPart(['key' => 'value', 'count' => 3]),
        ];

        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Message,
            message: new Message('msg-1', Role::Agent, $parts, 'ctx-1'),
            sequence: 1,
        ));
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new Artifact(
                artifactId: 'a-1',
                parts: [new TextPart('chunk')],
            ),
            sequence: 2,
            artifactAppend: true,
        ));

        $page = $this->store->eventsAfter('t-1', 0, 100);

        self::assertEquals($parts, $page->events[0]->message?->parts);
        self::assertTrue($page->events[1]->artifactAppend);
    }

    #[Test]
    public function snapshotAndCursorReadsDoNotHydrateFullHistory(): void
    {
        // Seed a history long enough that hydration would be visible.
        for ($i = 1; $i <= 25; ++$i) {
            $this->appendWorking($i);
        }

        // Control: the full-record read does hydrate history.
        self::assertCount(25, $this->store->get('t-1')->history);

        // The snapshot read must not: same state fields, empty history,
        // correct cursor — history is served by eventsAfter().
        $snapshot = $this->store->snapshotWithCursor('t-1');
        self::assertSame([], $snapshot->task->history);
        self::assertSame('t-1', $snapshot->task->taskId);
        self::assertSame('ctx-1', $snapshot->task->contextId);
        self::assertSame(25, $snapshot->databaseCursor);

        // Cursor reads return the same logical events without the
        // snapshot/read needing the hydrated record either.
        $page = $this->store->eventsAfter('t-1', 20, 100);
        self::assertSame([21, 22, 23, 24, 25], array_map(static fn (ExecutionEvent $e): int => $e->sequence, $page->events));
        self::assertSame('ctx-1', $page->events[0]->contextId);
        self::assertSame(25, $page->databaseCursor);
    }

    /**
     * Store spy that records every call to the history-hydrating get().
     * Cursor paths (eventsAfter(), snapshotWithCursor()) must never call
     * get() — they use contextIdFor() and lightweightRecord() instead.
     */
    #[Test]
    public function eventsAfterNeverCallsHistoryHydratingGet(): void
    {
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Working,
            state: TaskState::Working,
        ));

        $spy = new GetCallSpy($this->store);

        $spy->eventsAfter('t-1', 0, 100);

        self::assertSame([], $spy->getCalls, 'eventsAfter() must not hydrate full history via get()');
    }

    #[Test]
    public function snapshotWithCursorNeverCallsHistoryHydratingGet(): void
    {
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Working,
            state: TaskState::Working,
        ));

        $spy = new GetCallSpy($this->store);

        $spy->snapshotWithCursor('t-1');

        self::assertSame([], $spy->getCalls, 'snapshotWithCursor() must not hydrate full history via get()');
    }

    private function appendWorking(int $sequence): void
    {
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Working,
            state: TaskState::Working,
            sequence: $sequence,
        ));
    }
}

final class GetCallSpy
{
    /** @var list<string> */
    public array $getCalls = [];

    public function __construct(
        private SqliteTaskStore $store,
    ) {
    }

    public function get(string $taskId): \A2aForge\Core\TaskRecord
    {
        $this->getCalls[] = $taskId;

        return $this->store->get($taskId);
    }

    public function eventsAfter(string $taskId, int $afterDatabaseSequence, int $limit): \A2aForge\Core\TaskEventPage
    {
        return $this->store->eventsAfter($taskId, $afterDatabaseSequence, $limit);
    }

    public function snapshotWithCursor(string $taskId): \A2aForge\Core\TaskSnapshot
    {
        return $this->store->snapshotWithCursor($taskId);
    }
}
