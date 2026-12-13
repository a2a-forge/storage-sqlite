<?php

declare(strict_types=1);

namespace A2aForge\Storage\Sqlite\Tests;

use A2aForge\Core\A2aTaskState;
use A2aForge\Core\TaskRecord;
use A2aForge\Storage\Sqlite\SqliteTaskStore;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function is_file;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * E1 characterization (Step 1C): pre-E1 SQLite rows carry lowercase kernel
 * state strings; the reader must keep them readable, and must also accept
 * native protocol state strings. Schema is unchanged.
 */
final class LegacySqliteStateCompatibilityTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/a2a-e1-legacy-' . uniqid('', true) . '.sqlite';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    #[Test]
    public function legacyKernelStateRowRemainsReadable(): void
    {
        $store = new SqliteTaskStore($this->path, 60);
        $store->create('legacy-1', 'ctx-1', 'chat-agent', 'hello');

        // Simulate a pre-E1 row: kernel lowercase state string.
        $pdo = new PDO('sqlite:' . $this->path);
        $pdo->exec("UPDATE a2a_tasks SET state = 'working' WHERE task_id = 'legacy-1'");

        $record = $store->get('legacy-1');

        self::assertSame(A2aTaskState::Working, $record->state);
    }

    #[Test]
    public function nativeProtocolStateRowIsReadable(): void
    {
        $store = new SqliteTaskStore($this->path, 60);
        $store->create('legacy-2', 'ctx-1', 'chat-agent', 'hello');

        // Simulate a row written with native protocol state values.
        $pdo = new PDO('sqlite:' . $this->path);
        $pdo->exec("UPDATE a2a_tasks SET state = 'TASK_STATE_WORKING' WHERE task_id = 'legacy-2'");

        $record = $store->get('legacy-2');

        self::assertSame(A2aTaskState::Working, $record->state);
    }

    /**
     * E2 §4 acceptance (i): every legacy kernel vocabulary value reads
     * back as its native equivalent through a fresh store instance.
     *
     * @return iterable<string, array{string, A2aTaskState}>
     */
    public static function legacyStateProvider(): iterable
    {
        yield 'submitted'      => ['submitted', A2aTaskState::Submitted];
        yield 'working'        => ['working', A2aTaskState::Working];
        yield 'input_required' => ['input_required', A2aTaskState::InputRequired];
        yield 'completed'      => ['completed', A2aTaskState::Completed];
        yield 'failed'         => ['failed', A2aTaskState::Failed];
        yield 'canceled'       => ['canceled', A2aTaskState::Canceled];
    }

    #[Test]
    #[DataProvider('legacyStateProvider')]
    public function everyLegacyKernelStateRemainsReadable(string $raw, A2aTaskState $expected): void
    {
        $store = $this->storeWithState('legacy-vocab', $raw);

        self::assertSame($expected, (new SqliteTaskStore($this->path))->get('legacy-vocab')->state);
    }

    /**
     * E2 §4 acceptance (ii): every native protocol value — including
     * Rejected, AuthRequired and Unspecified — reads back losslessly
     * through a fresh store instance.
     *
     * @return iterable<string, array{A2aTaskState}>
     */
    public static function nativeStateProvider(): iterable
    {
        foreach (A2aTaskState::cases() as $state) {
            yield $state->name => [$state];
        }
    }

    #[Test]
    #[DataProvider('nativeStateProvider')]
    public function everyNativeProtocolStateRoundTrips(A2aTaskState $expected): void
    {
        $store = $this->storeWithState('native-vocab', $expected->value);

        self::assertSame($expected, (new SqliteTaskStore($this->path))->get('native-vocab')->state);
    }

    /**
     * E2 §4 writer flip: the retyped store writes protocol vocabulary only
     * (no legacy lowercase values), and a fresh store instance reads its
     * own writes back with state, text and metadata intact.
     */
    #[Test]
    public function nativeWritesUseProtocolVocabularyAndRoundTrip(): void
    {
        $store = new SqliteTaskStore($this->path);
        $store->create('native-1', 'ctx-1', 'chat-agent', 'hello', null, ['k' => 'v']);
        $store->transition('native-1', A2aTaskState::Working);
        $store->transition('native-1', A2aTaskState::Completed, 'done');

        $pdo  = new PDO('sqlite:' . $this->path);
        $rows = $pdo->query('SELECT state FROM a2a_tasks')->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame(['TASK_STATE_COMPLETED'], $rows);

        $reloaded = (new SqliteTaskStore($this->path))->get('native-1');

        self::assertSame(A2aTaskState::Completed, $reloaded->state);
        self::assertSame('done', $reloaded->text);
        self::assertSame('hello', $reloaded->input);
        self::assertSame(['k' => 'v'], $reloaded->metadata);
    }

    #[Test]
    public function unknownPersistedStateThrowsWithRawValueRetained(): void
    {
        $store = $this->storeWithState('corrupt-1', 'bogus-state');

        try {
            $store->get('corrupt-1');
            self::fail('Expected InvalidArgumentException for unknown persisted state.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('bogus-state', $e->getMessage());
            self::assertStringContainsString('corrupt-1', $e->getMessage());
        }
    }

    #[Test]
    public function emptyPersistedStateThrows(): void
    {
        $store = $this->storeWithState('corrupt-2', '');

        $this->expectException(InvalidArgumentException::class);
        $store->get('corrupt-2');
    }

    #[Test]
    public function futureProtocolStateThrowsInsteadOfBecomingExecutable(): void
    {
        $store = $this->storeWithState('corrupt-3', 'TASK_STATE_FUTURE_X');

        try {
            $store->get('corrupt-3');
            self::fail('Expected InvalidArgumentException for unrecognized future state.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('TASK_STATE_FUTURE_X', $e->getMessage());
        }
    }

    #[Test]
    public function corruptRowIsNeverClaimedAndDoesNotBlockListing(): void
    {
        $store = $this->storeWithState('corrupt-4', 'bogus-state');
        $store->create('good-1', 'ctx-1', 'chat-agent', 'hello');

        // The corrupt row is older but invisible to claim selection.
        $claimed = $store->claimNext('worker-1');
        self::assertNotNull($claimed);
        self::assertSame('good-1', $claimed->taskId);

        // Bulk listing isolates the corrupt row instead of failing outright.
        $ids = array_map(static fn (TaskRecord $r): string => $r->taskId, $store->all());
        self::assertSame(['good-1'], $ids);
    }

    private function storeWithState(string $taskId, string $rawState): SqliteTaskStore
    {
        $store = new SqliteTaskStore($this->path, 60);
        $store->create($taskId, 'ctx-1', 'chat-agent', 'hello');

        $pdo = new PDO('sqlite:' . $this->path);
        $stmt = $pdo->prepare('UPDATE a2a_tasks SET state = :state WHERE task_id = :id');
        $stmt->execute(['state' => $rawState, 'id' => $taskId]);

        return $store;
    }
}
