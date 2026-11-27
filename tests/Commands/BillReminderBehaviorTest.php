<?php

namespace Budgetcontrol\jobs\Tests\Commands;

use Budgetcontrol\jobs\Cli\BillReminder;
use Budgetcontrol\jobs\Domain\Entities\NotificationData;
use Budgetcontrol\jobs\Domain\Repository\PlannedEntryRepository;
use Budgetcontrol\jobs\Service\PushNotificationService;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;

class BillReminderBehaviorTest extends TestCase
{
    protected function setUp(): void
    {
        Carbon::setTestNow('2026-11-30 12:00:00');
        $db = new Capsule();
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->setAsGlobal();
        $db->bootEloquent();
        $db->schema()->create('entries', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('uuid');
            $table->dateTime('date_time');
            $table->boolean('planned');
            $table->string('type');
            $table->softDeletes();
        });
        $db->schema()->create('labels', function (Blueprint $table): void {
            $table->increments('id');
            $table->softDeletes();
        });
        $db->schema()->create('planned_entry_labels', function (Blueprint $table): void {
            $table->integer('planned_entry_id');
            $table->integer('labels_id');
        });
        $db->schema()->create('planned_entries', function (Blueprint $table): void {
            $table->increments('id');
            $table->dateTime('date_time');
            $table->dateTime('end_date_time')->nullable();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    public function testOnlyPlannedExpensesAndDebitsDueTomorrowAreSelected(): void
    {
        $rows = [
            ['a', '2026-12-01 00:00:00', 1, 'expenses', null],
            ['b', '2026-12-01 23:59:59', 1, 'debit', null],
            ['c', '2026-11-30 23:59:59', 1, 'expenses', null],
            ['d', '2026-12-02 00:00:00', 1, 'expenses', null],
            ['e', '2026-12-01 12:00:00', 1, 'incoming', null],
            ['f', '2026-12-01 12:00:00', 0, 'expenses', null],
            ['g', '2026-12-01 12:00:00', 1, 'expenses', '2026-11-01 00:00:00'],
        ];
        foreach ($rows as [$uuid, $date, $planned, $type, $deleted]) {
            Capsule::table('entries')->insert(['uuid' => $uuid, 'date_time' => $date, 'planned' => $planned, 'type' => $type, 'deleted_at' => $deleted]);
        }
        $method = new \ReflectionMethod(BillReminder::class, 'findFuturePlannedEntries');
        $entries = $method->invoke(new BillReminder(), 1);
        $this->assertSame(['a', 'b'], array_map(fn ($entry) => $entry->uuid, $entries));
    }

    public function testRecurringEntriesOnFirstOfNextMonthAreAvailable(): void
    {
        Capsule::table('planned_entries')->insert(['date_time' => '2026-12-01 10:00:00']);
        $entries = (new PlannedEntryRepository())->plannedEntryOfTheMonth();
        $this->assertCount(1, $entries);
    }

    public function testPushUsesTheSpecificUserEndpoint(): void
    {
        $service = new class('http://localhost', 'secret') extends PushNotificationService {
            public array $request = [];
            protected function invoke(string $method, string $endpoint, array $data = []): void
            {
                $this->request = [$method, $endpoint, $data];
            }
        };
        $service->sendNotification(new NotificationData('user-id', 'Body', 'Title'));
        $this->assertSame('/notify/message/send/user-id', $service->request[1]);
        $this->assertSame('Body', $service->request[2]['body']);
    }
}
