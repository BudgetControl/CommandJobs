<?php declare(strict_types=1);

namespace Budgetcontrol\jobs\Tests\Commands;

use Budgetcontrol\jobs\Cli\SyncBankAccounts;
use Budgetcontrol\jobs\Facade\Mail;
use Budgetcontrol\jobs\Facade\Notification;
use Budgetcontrol\Library\Model\User;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Schema\Blueprint;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class SyncBankAccountsTest extends InMemoryDatabaseTestCase
{
    private const ENV = ['SYNC_API_BASE_URL' => 'http://sync', 'API_SECRET' => 'a', 'SYNC_JOB_SECRET' => 'b'];
    private array $previousEnv = [];
    private object $mail;
    private object $push;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENV as $key => $value) {
            $this->previousEnv[$key] = $_ENV[$key] ?? null;
            $_ENV[$key] = $value;
        }
        $schema = $this->db->schema();
        $schema->create('users', function (Blueprint $t): void {
            $t->increments('id'); $t->string('uuid'); $t->text('name'); $t->text('email'); $t->text('password')->nullable();
            $t->timestamps(); $t->softDeletes();
        });
        $schema->create('wallets', function (Blueprint $t): void {
            $t->increments('id'); $t->string('name'); $t->boolean('archived')->default(false); $t->softDeletes();
        });
        $schema->create('sync_connections', function (Blueprint $t): void {
            $t->increments('id'); $t->dateTime('valid_until')->nullable(); $t->dateTime('out_of_sync_at')->nullable();
        });
        $schema->create('sync_account_settings', function (Blueprint $t): void {
            $t->increments('id'); $t->integer('connection_id'); $t->integer('account_id'); $t->string('user_uuid'); $t->integer('workspace_id');
            $t->dateTime('out_of_sync_mail_sent_at')->nullable(); $t->dateTime('out_of_sync_push_sent_at')->nullable();
        });
        $user = new User();
        $user->uuid = 'user-1';
        $user->name = 'Test User';
        $user->email = 'user@example.com';
        $user->save();

        DB::table('sync_connections')->insert([
            ['id' => 1, 'valid_until' => '2099-01-01 00:00:00', 'out_of_sync_at' => null],
            ['id' => 2, 'valid_until' => '2020-01-01 00:00:00', 'out_of_sync_at' => null],
            ['id' => 3, 'valid_until' => '2099-01-01 00:00:00', 'out_of_sync_at' => '2026-12-01 00:00:00'],
        ]);
        foreach ([[1, 'Active', false], [2, 'Expired', false], [3, 'Revoked', false], [2, 'Archived', true]] as $i => [$connection, $name, $archived]) {
            DB::table('wallets')->insert(['id' => $i + 1, 'name' => $name, 'archived' => $archived]);
            DB::table('sync_account_settings')->insert(['connection_id' => $connection, 'account_id' => $i + 1, 'user_uuid' => 'user-1', 'workspace_id' => 1]);
        }
        $this->mail = new class {
            public array $sent = [];
            public bool $fail = false;
            public function contact(array $data): void
            {
                if ($this->fail) throw new \RuntimeException('mail down');
                $this->sent[] = $data;
            }
        };
        $this->push = new class {
            public array $sent = [];
            public function sendNotification($data): void { $this->sent[] = $data; }
        };
        Mail::swap($this->mail);
        Notification::swap($this->push);
    }

    protected function tearDown(): void
    {
        foreach ($this->previousEnv as $key => $value) {
            if ($value === null) unset($_ENV[$key]); else $_ENV[$key] = $value;
        }
        parent::tearDown();
    }

    public function testExpiredAndRevokedWalletsAreNotifiedOnceOnBothChannels(): void
    {
        self::assertSame(Command::SUCCESS, $this->runJob());
        self::assertCount(1, $this->mail->sent);
        self::assertSame('user@example.com', $this->mail->sent[0]['to']);
        self::assertStringContainsString('I wallet Expired, Revoked non sono', $this->mail->sent[0]['message']);
        self::assertCount(1, $this->push->sent);
        self::assertSame('user-1', $this->push->sent[0]->getUserUuid());

        $this->runJob();
        self::assertCount(1, $this->mail->sent);
        self::assertCount(1, $this->push->sent);
    }

    public function testFailedEmailIsRetriedWithoutRepeatingThePush(): void
    {
        $this->mail->fail = true;
        self::assertSame(Command::FAILURE, $this->runJob());
        self::assertCount(1, $this->push->sent);

        $this->mail->fail = false;
        self::assertSame(Command::SUCCESS, $this->runJob());
        self::assertCount(1, $this->mail->sent);
        self::assertCount(1, $this->push->sent);
    }

    public function testNotificationsAreSentEvenWhenSyncFails(): void
    {
        self::assertSame(Command::FAILURE, $this->runJob(Command::FAILURE));
        self::assertCount(1, $this->mail->sent);
    }

    public function testOldSchemaIsSupported(): void
    {
        $this->db->schema()->drop('sync_account_settings');
        self::assertSame(Command::SUCCESS, $this->runJob());
        self::assertSame([], $this->mail->sent);
    }

    private function runJob(int $syncStatus = Command::SUCCESS): int
    {
        $command = new class($syncStatus) extends SyncBankAccounts {
            public function __construct(private int $syncStatus) { parent::__construct(); }
            protected function synchronize(OutputInterface $output, string $base, string $apiSecret, string $jobSecret): int { return $this->syncStatus; }
        };
        return (new CommandTester($command))->execute([]);
    }
}
