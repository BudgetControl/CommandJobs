<?php

namespace Budgetcontrol\jobs\Cli;

use Throwable;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Budgetcontrol\jobs\Domain\Model\Entry;
use Budgetcontrol\jobs\Domain\Repository\EntryRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Class ActivatePlannedEntry
 *
 * This class extends the ActivatePlannedEntryJob class and is responsible for activating a planned entry.
 */
class ActivatePlannedEntry extends JobCommand
{
    protected string $command = 'entry:activate-planned';

    public function configure()
    {
        $this->setName($this->command)
            ->setDescription('Activate a planned entry')
            ->setHelp("This command allows you to activate a planned entry");
    }

    /**
     * Executes the command to activate a planned entry.
     *
     * @param InputInterface $input The input interface.
     * @param OutputInterface $output The output interface.
     * @return int The exit code.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $repository = new EntryRepository();
        Log::info('Activating planned entries');
        $this->output = $output;
        try {
            $entries = $repository->entryOfCurrentTime();

            if(is_null($entries)) {
                Log::info('No planned entries to activate');
                $this->heartbeats(env('HEARTBEAT_ACTIVATE_PLANNED_ENTRY'));
                return Command::SUCCESS;
            }

            foreach ($entries as $currentEntry) {
                $changed = DB::transaction(function () use ($currentEntry): array {
                    $seed = Entry::where('id', $currentEntry->id)->whereNull('deleted_at')->first();
                    if (!$seed) return [];
                    $group = Entry::whereIn('uuid', array_filter([$seed->uuid, $seed->transfer_relation]))
                        ->whereNull('deleted_at')->orderBy('uuid')->lockForUpdate()->get();
                    $entry = $group->firstWhere('id', $currentEntry->id);
                    if (!$entry || !$entry->planned || Carbon::parse($entry->date_time)->isFuture()) return [];
                    if ($entry->transfer_relation !== $seed->transfer_relation
                        || ($entry->transfer_relation && !$group->firstWhere('uuid', $entry->transfer_relation))) {
                        throw new \RuntimeException('Incomplete planned transfer; retry after repairing its relation');
                    }
                    DB::table('wallets')->whereIn('id', $group->pluck('account_id')->filter()->all())
                        ->orderBy('id')->lockForUpdate()->get();
                    foreach ($group as $item) {
                        if (Carbon::parse($item->date_time)->isFuture()
                            || ($item->transfer_relation && $item->transfer_relation !== ($item->uuid === $entry->uuid ? $entry->transfer_relation : $entry->uuid))) {
                            throw new \RuntimeException('Inconsistent planned transfer');
                        }
                        $item->planned = false;
                        $item->save();
                    }
                    return $group->pluck('workspace_id')->all();
                });
                // Invalidate each committed group even if a later group fails.
                foreach (array_unique($changed) as $workspaceId) $this->invokeClearCache('entry', $workspaceId);
            }

            $this->heartbeats(env('HEARTBEAT_ACTIVATE_PLANNED_ENTRY'));
            return Command::SUCCESS;
        } catch (Throwable $e) {
            Log::error('Error activating planned entry: ' . $e->getMessage());
            $this->fail($e->getMessage());
            return Command::FAILURE;
        }
    }
}
