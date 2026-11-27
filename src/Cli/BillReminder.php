<?php

namespace Budgetcontrol\jobs\Cli;

use Budgetcontrol\jobs\Facade\Cache;
use Budgetcontrol\jobs\Traits\Notify;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Budgetcontrol\jobs\Cli\JobCommand;
use Budgetcontrol\Library\Model\Entry;
use Budgetcontrol\jobs\Facade\Notification;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Illuminate\Support\Facades\Cache as SysCache;


class BillReminder extends JobCommand
{
    use Notify;
    protected string $command = 'entry:check-bill-reminder';

    private const ENTRY_TYPES = [
        \Budgetcontrol\Library\Entity\Entry::expenses->value,
        \Budgetcontrol\Library\Entity\Entry::debit->value
    ];

    public function configure()
    {
        $this->setName($this->command)
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Calendar days before the due date', 1)
            ->setDescription('Check bill reminders')
            ->setHelp("This command check if there are any bill reminders");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->output = $output;
        Log::info('Check bill reminders');
        $days = (int) $input->getOption('days');

        if ($days < 1) {
            $output->writeln('<error>Days must be at least 1.</error>');
            return Command::FAILURE;
        }

        $entries = $this->findFuturePlannedEntries($days);
        foreach ($entries as $entry) {
            Log::debug("Found planned entry {$entry->id} for date {$entry->date_time}");

            $users = $this->getUsersFromWorkspaceId($entry->workspace_id);
            if (is_null($users)) {
                Log::warning("No users found for workspace {$entry->workspace_id}, skipping entry {$entry->id}");
                continue;
            }

            // Get workspace name
            $workspace = \Budgetcontrol\jobs\Domain\Model\Workspace::find($entry->workspace_id);
            $workspaceName = $workspace ? $workspace->name : 'Unknown';

            // build message and push a notification
            //FIXME: should be in user language $user->language 
            $message = $this->message($entry, 'it', $workspaceName);
            $title = $this->title('it');
            try {

                foreach ($users as $user) {
                    // Set cache key per user and entry to prevent duplicate notifications
                    $this->setNotifyKey("bill_reminder_{$entry->uuid}_{$user->uuid}_" . Carbon::parse($entry->date_time)->format('Y-m-d'));
                    
                    $dataToNotify = new \Budgetcontrol\jobs\Domain\Entities\NotificationData(
                        $user->uuid,
                        $message,
                        $title,
                    );
                    $this->notify($dataToNotify);
                }

            } catch (\Exception $e) {
                $this->fail("Failed to send notification for entry {$entry->id}: {$e->getMessage()}");
                return Command::FAILURE;
            }
        }

        $this->heartbeats(null);
        return Command::SUCCESS;
    }

    /**
     * Finds planned entries that are scheduled for the future within a specified number of days.
     *
     * @param int $days The number of days ahead to look for planned entries. Defaults to 1.
     * @return array The list of future planned entries found within the specified time frame.
     */
    private function findFuturePlannedEntries(int $days = 1)
    {
        $start = Carbon::today()->addDays($days);
        $end = $start->copy()->addDay();

        $entries = Entry::where('date_time', '>=', $start->format('Y-m-d H:i:s'))
            ->where('date_time', '<', $end->format('Y-m-d H:i:s'))
            ->where('planned', true)
            ->whereIn('type', self::ENTRY_TYPES)
            ->get()
            ->all();

        return $entries;
    }

    private function message(Entry $entry, string $lang, string $workspaceName): string
    {
        $date = Carbon::parse($entry->date_time)->locale($lang);
        return match ($lang) {
            'en' => "at {$date->format('Y-m-d H:i:s')} with amount {$entry->amount} {$entry->note} (workspace: {$workspaceName})",
            'es' => "a las {$date->format('Y-m-d H:i:s')} con un monto de {$entry->amount} {$entry->note} (workspace: {$workspaceName})",
            'it' => "il {$date->format('d/m/Y')} di {$entry->amount} {$entry->note} (workspace: {$workspaceName})",
            default => throw new \InvalidArgumentException("Unsupported language: $lang"),
        };
    }

    private function title(string $lang): string
    {
        return match ($lang) {
            'en' => 'Bill Reminder',
            'es' => 'Recordatorio de factura',
            'it' => 'Pagamento in scadenza',
            default => throw new \InvalidArgumentException("Unsupported language: $lang"),
        };
    }

}
