<?php
declare(strict_types=1);

namespace Budgetcontrol\jobs\Cli;

use Budgetcontrol\jobs\Domain\Entities\NotificationData;
use Budgetcontrol\jobs\Facade\Mail;
use Budgetcontrol\jobs\Facade\Notification;
use Budgetcontrol\Library\Model\User;
use GuzzleHttp\Client;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class SyncBankAccounts extends JobCommand
{
    protected string $command = 'bank:sync';

    protected function configure(): void
    {
        $this->setName($this->command)->setDescription('Synchronize configured bank accounts');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $base = rtrim((string) env('SYNC_API_BASE_URL', ''), '/');
        $apiSecret = (string) env('API_SECRET', '');
        $jobSecret = (string) env('SYNC_JOB_SECRET', '');
        if ($base === '' || $apiSecret === '' || $jobSecret === '') {
            $output->writeln('<error>Sync job is not configured.</error>');
            return Command::FAILURE;
        }
        $status = $this->synchronize($output, $base, $apiSecret, $jobSecret);
        // Expired consents are found by date too, so notify even when the Sync service fails.
        try {
            $notified = $this->notifyOutOfSyncWallets();
        } catch (\Throwable $e) {
            Log::error('Unable to check wallets out of sync: ' . get_class($e));
            $notified = false;
        }
        if (!$notified) {
            $output->writeln('<error>Some out of sync notifications were not sent; they will be retried.</error>');
            return Command::FAILURE;
        }
        return $status;
    }

    protected function synchronize(OutputInterface $output, string $base, string $apiSecret, string $jobSecret): int
    {
        try {
            $response = (new Client(['timeout' => 900, 'connect_timeout' => 10, 'http_errors' => false]))
                ->post($base . '/internal/scheduled-sync', ['headers' => [
                    'X-API-SECRET' => $apiSecret,
                    'X-Sync-Job-Secret' => $jobSecret,
                ]]);
            $result = json_decode((string) $response->getBody(), true);
            foreach (($result['workspace_ids'] ?? []) as $workspaceId) {
                $this->invokeClearCache('entry', (int) $workspaceId);
                $this->invokeClearCache('label', (int) $workspaceId);
            }
            if ($response->getStatusCode() !== 200 || !is_array($result) || !isset($result['processed'], $result['failed'])) {
                $output->writeln('<error>Bank synchronization failed; check Sync service logs.</error>');
                return Command::FAILURE;
            }
            $output->writeln(sprintf('Bank accounts synchronized: %d; failed: %d; out of sync: %d.',
                $result['processed'], $result['failed'], $result['out_of_sync'] ?? 0));
            return (int) $result['failed'] === 0 ? Command::SUCCESS : Command::FAILURE;
        } catch (\Throwable $e) {
            $output->writeln('<error>Sync service unavailable.</error>');
            return Command::FAILURE;
        }
    }

    /**
     * Sends one email and one push per user and workspace when wallets stop synchronizing.
     * Sync resets the timestamps when the connection works again or is renewed.
     *
     * @return bool False when a message could not be sent and must be retried
     */
    private function notifyOutOfSyncWallets(): bool
    {
        // Allows the job to be deployed before the new schema.
        if (!DB::schema()->hasColumn('sync_account_settings', 'out_of_sync_mail_sent_at')) return true;

        $settings = DB::table('sync_account_settings as s')
            ->join('sync_connections as c', 'c.id', '=', 's.connection_id')
            ->join('wallets as w', 'w.id', '=', 's.account_id')
            ->whereNull('w.deleted_at')->where('w.archived', false)
            ->where(fn ($q) => $q->whereNotNull('c.out_of_sync_at')->orWhere('c.valid_until', '<=', gmdate('Y-m-d H:i:s')))
            ->where(fn ($q) => $q->whereNull('s.out_of_sync_mail_sent_at')->orWhereNull('s.out_of_sync_push_sent_at'))
            ->orderBy('w.name')
            ->get(['s.id', 's.user_uuid', 's.workspace_id', 's.out_of_sync_mail_sent_at', 's.out_of_sync_push_sent_at', 'w.name']);

        $success = true;
        foreach ($settings->groupBy(fn ($setting) => $setting->user_uuid . ':' . $setting->workspace_id) as $group) {
            $user = User::where('uuid', $group->first()->user_uuid)->first();
            if (!$user) {
                Log::warning('User not found for wallets out of sync');
                continue;
            }
            $mail = $this->deliver($group, 'out_of_sync_mail_sent_at', fn (string $title, string $message) => Mail::contact([
                'to' => $user->email,
                'subject' => $title,
                'message' => $message,
                'user_name' => $user->name,
                'email' => $user->email,
                'privacy' => true,
            ]));
            $push = $this->deliver($group, 'out_of_sync_push_sent_at', fn (string $title, string $message) =>
                Notification::sendNotification(new NotificationData($user->uuid, $message, $title)));
            $success = $success && $mail && $push;
        }
        return $success;
    }

    private function deliver(Collection $settings, string $column, callable $send): bool
    {
        $pending = $settings->whereNull($column);
        if ($pending->isEmpty()) return true;

        //FIXME: should be in user language, as for the other job notifications
        $names = $pending->pluck('name')->map(fn ($name) => strip_tags((string) $name))->implode(', ');
        $message = ($pending->count() === 1 ? "Il wallet {$names} non è più sincronizzato" : "I wallet {$names} non sono più sincronizzati")
            . ' con la banca. Ricollega il conto da Impostazioni > Wallet > Open Banking per riprendere la sincronizzazione.';
        try {
            $send('Sincronizzazione bancaria interrotta', $message);
        } catch (\Throwable $e) {
            // The message can contain the recipient: log only the error type.
            Log::error('Out of sync notification failed', ['channel' => $column, 'type' => get_class($e)]);
            return false;
        }
        DB::table('sync_account_settings')->whereIn('id', $pending->pluck('id')->all())->update([$column => gmdate('Y-m-d H:i:s')]);
        return true;
    }
}
