<?php declare(strict_types=1);

namespace Budgetcontrol\jobs\Tests\Commands;

use Budgetcontrol\jobs\Cli\ManageCreditCardsWallet;
use Budgetcontrol\Library\Model\Transfer;
use Budgetcontrol\Library\Model\Wallet;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

final class RevolvingInstallmentBehaviorTest extends TestCase
{
    private DB $db;
    private ManageCreditCardsWallet $command;
    private ?string $previousAppKey;

    protected function setUp(): void
    {
        $this->previousAppKey = $_ENV['APP_KEY'] ?? null;
        $_ENV['APP_KEY'] = 'base64:' . base64_encode(str_repeat('k', 32));
        Carbon::setTestNow('2026-12-01 12:00:00');
        Log::swap(new NullLogger());
        $this->db = new DB();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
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
        // Schema Registry >= v1.5.6 owns wallet balance updates through database triggers.
        $this->db->getConnection()->statement('CREATE TRIGGER apply_wallet_payment AFTER INSERT ON entries
            WHEN NEW.confirmed = 1 AND NEW.planned = 0 AND NEW.deleted_at IS NULL
            BEGIN UPDATE wallets SET balance = balance + NEW.amount WHERE id = NEW.account_id; END');
        $this->db->table('wallets')->insert(['id' => 1, 'balance' => 1000]);
        $this->db->table('wallets')->insert([
            'id' => 2, 'type' => 'credit-card-revolving', 'balance' => -500,
            'installement' => true, 'installement_type' => 'percentage', 'installement_value' => 10,
            'payment_account' => 1, 'invoice_date' => '2026-12-01', 'closing_date' => '2026-11-20',
        ]);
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

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Log::clearResolvedInstance('log');
        if ($this->previousAppKey === null) {
            unset($_ENV['APP_KEY']);
        } else {
            $_ENV['APP_KEY'] = $this->previousAppKey;
        }
        $this->db->getConnection()->disconnect();
    }

    public function testPercentagePaymentUpdatesBothBalancesAndCreatesBalancedTransfers(): void
    {
        self::assertSame(0, (new CommandTester($this->command))->execute([]));
        self::assertSame(950.0, (float) Wallet::find(1)->balance);
        self::assertSame(-450.0, (float) Wallet::find(2)->balance);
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

        self::assertSame(905.0, (float) Wallet::find(1)->balance);
        self::assertSame(-405.0, (float) Wallet::find(2)->balance);
    }

    #[DataProvider('paymentConfigurations')]
    public function testPaymentRules(array $configuration, float $expectedPayment): void
    {
        $this->db->table('wallets')->where('id', 2)->update($configuration);
        self::assertSame(0, (new CommandTester($this->command))->execute([]));
        self::assertSame(1000 - $expectedPayment, (float) Wallet::find(1)->balance);
        $amount = (float) ($this->db->table('entries')->where('account_id', 2)->value('amount') ?? 0);
        self::assertSame($expectedPayment, $amount);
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
        self::assertSame(1000.0, (float) Wallet::find(1)->balance);
        self::assertSame(-500.0, (float) Wallet::find(2)->balance);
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
}
