<?php

namespace Budgetcontrol\jobs\Tests\Commands;

use Budgetcontrol\Library\Model\Entry;
use Budgetcontrol\Library\Model\PlannedEntry;
use Budgetcontrol\jobs\Cli\AddPlannedEntry;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\Console\Command\Command;

class AddPlannedEntryTest extends CommandTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->application->add(new AddPlannedEntry());
    }

    public function testCommandIsRegistered(): void
    {
        $this->assertTrue($this->application->has('entry:add-planned'));
    }

    public function testCommandConfiguration(): void
    {
        $command = $this->application->find('entry:add-planned');
        
        $this->assertEquals('entry:add-planned', $command->getName());
        $this->assertEquals('Add planned entry', $command->getDescription());
        $this->assertNotEmpty($command->getHelp());
    }

    public function testCommandExecutesSuccessfully(): void
    {
        $exitCode = $this->executeCommand('entry:add-planned');
        
        $this->assertEquals(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Job completed', $this->getDisplay());
    }

    #[RunInSeparateProcess]
    public function testCommandUsesPlanningFieldForRecurringEntries(): void
    {
        $this->useInMemoryDatabase();
        $scheduledAt = Carbon::now()->startOfMonth()->setTime(10, 30);

        $plannedEntry = new PlannedEntry();
        $plannedEntry->date_time = $scheduledAt;
        $plannedEntry->planning = 'monthly';
        $plannedEntry->amount = 42.50;
        $plannedEntry->type = 'expense';
        $plannedEntry->category_id = 1;
        $plannedEntry->account_id = 1;
        $plannedEntry->currency_id = 1;
        $plannedEntry->workspace_id = 1;
        $plannedEntry->save();

        $exitCode = $this->executeCommand('entry:add-planned');

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertCount(1, Entry::all());
        $this->assertSame($scheduledAt->toDateString(), Carbon::parse(Entry::first()->date_time)->toDateString());
        $this->assertSame($scheduledAt->copy()->addMonth()->toDateString(), Carbon::parse($plannedEntry->fresh()->date_time)->toDateString());
    }

    private function useInMemoryDatabase(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $schema = $capsule->schema();
        $schema->create('wallets', function (Blueprint $table): void { $table->increments('id'); });
        $capsule->table('wallets')->insert(['id' => 1]);
        $schema->create('planned_entries', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('uuid')->unique();
            $table->dateTime('date_time');
            $table->dateTime('end_date_time')->nullable();
            $table->string('planning')->nullable();
            $table->float('amount');
            $table->string('type');
            $table->integer('category_id')->nullable();
            $table->integer('account_id')->nullable();
            $table->integer('currency_id')->nullable();
            $table->integer('workspace_id');
            $table->timestamps();
            $table->softDeletes();
        });
        $schema->create('entries', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('uuid')->unique();
            $table->dateTime('date_time');
            $table->float('amount');
            $table->text('note')->nullable();
            $table->string('type');
            $table->boolean('transfer');
            $table->boolean('waranty');
            $table->boolean('confirmed');
            $table->boolean('planned');
            $table->integer('category_id')->nullable();
            $table->integer('account_id')->nullable();
            $table->integer('currency_id')->nullable();
            $table->integer('workspace_id');
            $table->timestamps();
            $table->softDeletes();
        });
        $schema->create('labels', function (Blueprint $table): void {
            $table->increments('id');
            $table->softDeletes();
        });
        $schema->create('planned_entry_labels', function (Blueprint $table): void {
            $table->integer('planned_entry_id');
            $table->integer('labels_id');
        });
        $schema->create('failed_jobs', function (Blueprint $table): void {
            $table->string('uuid')->primary();
            $table->string('command');
            $table->text('exception');
            $table->dateTime('failed_at');
        });
    }
}
