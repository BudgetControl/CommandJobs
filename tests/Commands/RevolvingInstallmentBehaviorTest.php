<?php declare(strict_types=1);

namespace Budgetcontrol\jobs\Tests\Commands;

use Budgetcontrol\jobs\Cli\ManageCreditCardsWallet;
use Budgetcontrol\Library\Model\Transfer;
use Budgetcontrol\Library\Model\Wallet;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Phinx\Db\Adapter\SQLiteAdapter;
use Symfony\Component\Console\Output\NullOutput;

require_once (getenv('BUDGETCONTROL_BALANCE_MIGRATION') ?: __DIR__ . '/../../vendor/budgetcontrol/schema-registry-service/resources/migrations/20261221000000_calculate_manual_wallet_balances.php');

final class RevolvingInstallmentBehaviorTest extends InMemoryDatabaseTestCase
{
    private ManageCreditCardsWallet $command;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->db->schema()->create('wallets', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('workspace_id')->default(1);
            $table->string('type')->default('bank');
            $table->decimal('balance', 10, 2);
            $table->integer('currency')->default(1);
            $table->boolean('archived')->default(false);
            $table->boolean('installement')->default(false);
            $table->string('installement_type')->default('fixed');
            $table->decimal('installement_value', 10, 2)->nullable();
            $table->integer('payment_account')->nullable();
            $table->date('invoice_date')->nullable();
            $table->date('closing_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $this->db->schema()->create('entries', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('uuid');
            $table->string('type');
            $table->decimal('amount', 10, 2);
            $table->integer('account_id');
            $table->integer('workspace_id');
            $table->integer('currency_id');
            $table->dateTime('date_time');
            $table->text('note')->nullable();
            $table->boolean('planned');
            $table->boolean('confirmed');
            $table->boolean('transfer');
            $table->integer('payment_type');
            $table->integer('category_id');
            $table->integer('payee_id')->nullable();
            $table->string('transfer_relation')->nullable();
            $table->boolean('has_keywords')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });
        $this->db->getConnection()->statement('CREATE TABLE sync_account_settings (account_id INTEGER, workspace_id INTEGER)');
        $this->db->getConnection()->statement('CREATE VIEW aggregated_balances AS SELECT * FROM wallets');
        $migration = new \CalculateManualWalletBalances('test', 20261221000000, null, new NullOutput());
        $migration->setAdapter(new SQLiteAdapter(['adapter' => 'sqlite', 'connection' => $this->db->getConnection()->getPdo(), 'name' => ':memory:'], null, new NullOutput()));
        $migration->up();
        $this->db->table('wallets')->insert(['id' => 1, 'balance' => 1000]);
        $this->db->table('wallets')->insert([
            'id' => 2, 'type' => 'credit-card-revolving', 'balance' => -500,
            'installement' => true, 'installement_type' => 'percentage', 'installement_value' => 10,
            'payment_account' => 1, 'invoice_date' => '2026-12-01', 'closing_date' => '2026-11-20',
        ]);
        $this->db->getConnection()->statement('UPDATE wallets SET opening_balance = balance');
        $this->command = new class extends ManageCreditCardsWallet {
            public bool $failCredit = false;
            protected function invokeClearCache(string $pattern, ?int $workspaceId = null): void {}
            protected function heartbeats(?string $key): void {}
            protected function createTransferPositiveEntry(Wallet $wallet, ?float $amount = null): Transfer
            {
                if ($this->failCredit) throw new \RuntimeException('Simulated credit failure');
                return parent::createTransferPositiveEntry($wallet, $amount);
            }
        };
    }

    public function testPercentagePaymentUpdatesBothBalancesAndCreatesBalancedTransfers(): void
    {
        self::assertSame(0, (new CommandTester($this->command))->execute([]));
        self::assertSame(950.0, $this->balance(1));
        self::assertSame(-450.0, $this->balance(2));
        $entries = $this->db->table('entries')->orderBy('id')->get();
        self::assertCount(2, $entries);
        self::assertSame(-50.0, (float) $entries[0]->amount);
        self::assertSame(50.0, (float) $entries[1]->amount);
        self::assertSame($entries[1]->uuid, $entries[0]->transfer_relation);
        self::assertSame($entries[0]->uuid, $entries[1]->transfer_relation);
        self::assertStringStartsWith('2027-01-01', Wallet::find(2)->invoice_date);

        self::assertSame(0, (new CommandTester($this->command))->execute([]));
        self::assertSame(2, $this->db->table('entries')->count());
    }

    public function testNextMonthUsesTheUpdatedDebt(): void
    {
        (new CommandTester($this->command))->execute([]);
        Carbon::setTestNow('2027-01-01 12:00:00');
        self::assertSame(0, (new CommandTester($this->command))->execute([]));

        self::assertSame(905.0, $this->balance(1));
        self::assertSame(-405.0, $this->balance(2));
    }

    #[DataProvider('paymentConfigurations')]
    public function testPaymentRules(array $configuration, float $expectedPayment): void
    {
        if (array_key_exists('balance', $configuration)) $configuration['opening_balance'] = $configuration['balance'];
        $this->db->table('wallets')->where('id', 2)->update($configuration);
        self::assertSame(0, (new CommandTester($this->command))->execute([]));
        self::assertSame(1000 - $expectedPayment, $this->balance(1));
        $amount = (float) ($this->db->table('entries')->where('account_id', 2)->value('amount') ?? 0);
        self::assertSame($expectedPayment, $amount);
    }

    private function balance(int $id): float
    {
        return (float) $this->db->table('aggregated_balances')->where('id', $id)->value('balance');
    }

    public static function paymentConfigurations(): array
    {
        return [
            'fixed' => [['installement_type' => 'fixed', 'installement_value' => 100], 100.0],
            'fixed capped at debt' => [['installement_type' => 'fixed', 'installement_value' => 100, 'balance' => -40], 40.0],
            'fractional percentage' => [['installement_value' => 12.5, 'balance' => -123.45], 15.43],
            'half cent rounds up' => [['installement_value' => 10, 'balance' => -100.75], 10.08],
            'full debt percentage' => [['installement_value' => 100], 500.0],
            'no debt' => [['balance' => 0], 0.0],
            'positive balance' => [['balance' => 50], 0.0],
            'standard card' => [['type' => 'credit-card', 'installement_value' => null], 500.0],
            'future invoice' => [['invoice_date' => '2027-01-01'], 0.0],
            'archived' => [['archived' => true], 0.0],
        ];
    }

    public function testFailureRollsBackTheWholePayment(): void
    {
        $this->command->failCredit = true;
        $method = new \ReflectionMethod(ManageCreditCardsWallet::class, 'manageCreditCard');
        try {
            $method->invoke($this->command, Wallet::find(2));
            self::fail('Expected the simulated credit failure');
        } catch (\RuntimeException $exception) {
            self::assertSame('Simulated credit failure', $exception->getMessage());
        }
        self::assertSame(1000.0, $this->balance(1));
        self::assertSame(-500.0, $this->balance(2));
        self::assertSame(0, $this->db->table('entries')->count());
        self::assertStringStartsWith('2026-12-01', Wallet::find(2)->invoice_date);
    }

    public function testAnInvoiceOnThe31stDoesNotSkipFebruary(): void
    {
        Carbon::setTestNow('2027-01-31 12:00:00');
        $this->db->table('wallets')->where('id', 2)->update(['invoice_date' => '2027-01-31']);
        self::assertSame(0, (new CommandTester($this->command))->execute([]));
        self::assertStringStartsWith('2027-02-28', Wallet::find(2)->invoice_date);
    }

    public function testLinkedCardKeepsItsBankSnapshotAfterThePayment(): void
    {
        $this->db->table('sync_account_settings')->insert(['account_id' => 2, 'workspace_id' => 1]);
        self::assertSame(0, (new CommandTester($this->command))->execute([]));
        self::assertSame(950.0, $this->balance(1));
        self::assertSame(-500.0, $this->balance(2));
        self::assertSame(-500.0, (float) Wallet::find(2)->balance);
    }

    public function testLinkedPaymentAccountKeepsItsBankSnapshot(): void
    {
        $this->db->table('sync_account_settings')->insert(['account_id' => 1, 'workspace_id' => 1]);
        self::assertSame(0, (new CommandTester($this->command))->execute([]));
        self::assertSame(1000.0, $this->balance(1));
        self::assertSame(-450.0, $this->balance(2));
    }
}
