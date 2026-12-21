<?php declare(strict_types=1);

namespace Budgetcontrol\jobs\Tests\Commands;

use Budgetcontrol\jobs\Cli\ActivatePlannedEntry;
use Carbon\Carbon;
use Symfony\Component\Console\Tester\CommandTester;

final class ActivatePlannedEntryBehaviorTest extends InMemoryDatabaseTestCase
{
    private ActivatePlannedEntry $command;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 12:00:00');
        $this->db->getConnection()->statement('CREATE TABLE wallets (id INTEGER PRIMARY KEY)');
        $this->db->getConnection()->statement('CREATE TABLE entries (id INTEGER PRIMARY KEY, uuid TEXT, account_id INTEGER, workspace_id INTEGER, date_time TEXT, planned BOOLEAN, transfer_relation TEXT, deleted_at TEXT, updated_at TEXT)');
        $this->db->table('wallets')->insert([['id' => 1], ['id' => 2]]);
        $this->command = new class extends ActivatePlannedEntry {
            public array $invalidated = [];
            public ?string $failure = null;
            protected function invokeClearCache(string $pattern, ?int $workspaceId = null): void { $this->invalidated[] = $workspaceId; }
            protected function heartbeats(?string $key): void {}
            protected function fail(string $exception): void { $this->failure = $exception; }
        };
    }

    public function testActivatesOnlyDueEntriesAndInvalidatesTheirWorkspace(): void
    {
        $this->entry(1, 'due', '2026-12-21 10:00:00');
        $this->entry(2, 'future', '2026-12-21 15:00:00');
        self::assertSame(0, (new CommandTester($this->command))->execute([]));
        self::assertSame(0, (int) $this->db->table('entries')->where('id', 1)->value('planned'));
        self::assertSame(1, (int) $this->db->table('entries')->where('id', 2)->value('planned'));
        self::assertSame([7], $this->command->invalidated);
        self::assertSame(0, (new CommandTester($this->command))->execute([]));
        self::assertSame([7], $this->command->invalidated);
    }

    public function testTransferActivationIsAtomicAndSafeToRetry(): void
    {
        $this->entry(1, 'a', '2026-12-21 10:00:00', 'b');
        $this->entry(2, 'b', '2026-12-21 10:00:00', 'a', 8);
        self::assertSame(0, (new CommandTester($this->command))->execute([]));
        self::assertSame(0, $this->db->table('entries')->where('planned', true)->count());
        self::assertSame([7, 8], $this->command->invalidated);
        self::assertSame(0, (new CommandTester($this->command))->execute([]));
        self::assertSame([7, 8], $this->command->invalidated);
    }

    public function testSecondHalfFailureRollsBackTheWholeActivation(): void
    {
        $this->entry(1, 'a', '2026-12-21 10:00:00', 'b');
        $this->entry(2, 'b', '2026-12-21 10:00:00', 'a');
        $this->db->getConnection()->statement("CREATE TRIGGER reject_activation BEFORE UPDATE OF planned ON entries WHEN OLD.uuid='b' BEGIN SELECT RAISE(ABORT, 'activation failed'); END");
        self::assertSame(1, (new CommandTester($this->command))->execute([]));
        self::assertSame(2, $this->db->table('entries')->where('planned', true)->count());
        self::assertStringContainsString('activation failed', $this->command->failure);
        self::assertSame([], $this->command->invalidated);
    }

    private function entry(int $id, string $uuid, string $date, ?string $relation = null, int $workspace = 7): void
    {
        $this->db->table('entries')->insert(['id' => $id, 'uuid' => $uuid, 'account_id' => $id,
            'workspace_id' => $workspace, 'date_time' => $date, 'planned' => true, 'transfer_relation' => $relation]);
    }
}
