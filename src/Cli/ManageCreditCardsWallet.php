<?php
declare(strict_types=1);

namespace Budgetcontrol\jobs\Cli;

use Carbon\Carbon;
use Ramsey\Uuid\Uuid;
use Budgetcontrol\Library\Definition\Format;
use Budgetcontrol\Library\Entity\Wallet as EntityWallet;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Capsule\Manager as DB;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Budgetcontrol\Library\Model\Transfer;
use Budgetcontrol\Library\Model\Wallet; 

/**
 * The ManageCreditCardsWallet class is responsible for managing credit cards in the wallet.
 * It extends the JobCommand class.
 */
class ManageCreditCardsWallet extends JobCommand
{
    protected string $command = 'wallet:update-credit-card';

    public function configure()
    {
        $this->setName($this->command)
            ->setDescription('Manage credit cards in the wallet')
            ->setHelp("This command allows you to manage credit cards in the wallet, such as adding, removing, and updating credit cards invoice date and recursive payments.");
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
        Log::info('Managing credit cards');
        $this->output = $output;

        $creditCards = Wallet::whereIn('type', [EntityWallet::creditCard->value, EntityWallet::creditCardRevolving->value])
        ->where('invoice_date', '<=', Carbon::now()->format(Format::dateTime->value))
        ->where("deleted_at", null)
        ->where('archived', false)
        ->get();

        try {

            foreach ($creditCards as $creditCard) {
                $this->manageCreditCard($creditCard);
                $this->invokeClearCache('wallet', $creditCard->workspace_id);
            }

        } catch (\Throwable $e) {
            $this->fail($e->getMessage());
            return Command::FAILURE;
        }

        $this->heartbeats(env('HEARTBEAT_MANAGE_CREDIT_CARDS'));
        Log::info('Credit cards managed successfully');
        return Command::SUCCESS;
    }

    private function manageCreditCard(Wallet $creditCard)
    {
        DB::transaction(function () use ($creditCard): void {
            // All writers acquire multiple wallet locks in the same order.
            Wallet::whereIn('id', array_filter([$creditCard->id, $creditCard->payment_account]))
                ->orderBy('id')->lockForUpdate()->get();
            $creditCard = Wallet::where('id', $creditCard->id)->lockForUpdate()->firstOrFail();
            if (Carbon::parse($creditCard->invoice_date)->startOfDay()->gt(Carbon::today())) {
                return;
            }

            // Calculate once, before either side of the payment changes a balance.
            $balance = DB::table('aggregated_balances')->where('id', $creditCard->id)->value('balance');
            $amount = $this->installmentAmount($creditCard, (float) $balance);
            if ($amount > 0) {
                Wallet::where('id', $creditCard->payment_account)
                    ->where('workspace_id', $creditCard->workspace_id)
                    ->lockForUpdate()->firstOrFail();
                $negativeEntry = $this->createTransferNegativeEntry($creditCard, $amount);
                $positiveEntry = $this->createTransferPositiveEntry($creditCard, $amount);
                $this->updateTransferRelastionField($negativeEntry, $positiveEntry);
            }

            $this->changeWalletDate($creditCard);
        });
    }

    protected function installmentAmount(Wallet $wallet, ?float $currentBalance = null): float
    {
        $balance = max(0.0, -($currentBalance ?? (float) $wallet->balance));
        if ($balance === 0.0 || $wallet->type === EntityWallet::creditCard->value) {
            return $balance;
        }

        $type = $wallet->installement_type ?? 'fixed';
        $value = (float) $wallet->installement_value;
        if (!in_array($type, ['fixed', 'percentage'], true) || !is_finite($value) || $value <= 0 || ($type === 'percentage' && $value > 100)) {
            throw new \InvalidArgumentException('Invalid revolving installment configuration');
        }

        $amount = $type === 'percentage' ? $balance * $value / 100 : $value;
        return round(min($balance, $amount), 2);
    }

    /**
     * Creates a debit negative entry for the given wallet.
     *
     * @param Wallet $wallet The wallet for which the debit negative entry will be created.
     *
     * @return Transfer
     */
    protected function createTransferNegativeEntry(Wallet $wallet, ?float $amount = null): Transfer
    {
        $amount = $amount ?? $this->installmentAmount($wallet);
        $entry = $this->createTransferEntry($wallet);
        $entry->account_id = $wallet->payment_account;
        $entry->amount = -$amount;
        $entry->save();

        Log::debug("Save new debit entry [NEGATIVE] ".json_encode($entry->toArray()));

        return $entry;
    }

    /**
     * Creates a positive debit entry in the specified wallet.
     *
     * @param Wallet $wallet The wallet in which to create the debit entry.
     * @param string|null $transferRelation Optional transfer relation, if any.
     *
     * @return Transfer The created debit entry.
     */
    protected function createTransferPositiveEntry(Wallet $wallet, ?float $amount = null): Transfer
    {
        $amount = $amount ?? $this->installmentAmount($wallet);
        $entry = $this->createTransferEntry($wallet);
        $entry->account_id = $wallet->id;
        $entry->amount = $amount;
        $entry->save();

        Log::debug("Save new debit entry [POSITIVE] ".json_encode($entry->toArray()));

        return $entry;

    }

     /**
     * Updates the relation field between two transfer entries.
     *
     * Associates a negative transfer entry with a positive one, typically
     * used when handling credit card wallet transfers.
     *
     * @param Transfer $entryNegative The negative transfer entry
     * @param Transfer $entryPositive The positive transfer entry
     * @return void
     */
    protected function updateTransferRelastionField(Transfer $entryNegative, Transfer $entryPositive): void
    {
        // update the transfer relation field
        $entryNegative->transfer_relation = $entryPositive->uuid;
        $entryNegative->save();

        $entryPositive->transfer_relation = $entryNegative->uuid;
        $entryPositive->save();

        Log::debug("Update transfer relation for [NEGATIVE] entry {$entryNegative->uuid} to {$entryPositive->uuid}");
    }

    /**
     * Creates a debit entry for the given wallet.
     *
     * @param Wallet $wallet The wallet for which the debit entry is to be created.
     * @return Transfer The created debit entry.
     */
    private function createTransferEntry(Wallet $wallet): Transfer
    {
        $transactionUUID = Uuid::uuid4();

        $entry = new Transfer();
        $entry->uuid = $transactionUUID;
        $entry->date_time = Carbon::now()->format(Format::dateTime->value);
        $entry->note = 'Credit card payment: '.$transactionUUID;
        $entry->planned = false;
        $entry->confirmed = true;
        $entry->currency_id = $wallet->currency;
        $entry->payment_type = 2; //FIXME:
        $entry->category_id = 75; //FIXME:
        $entry->workspace_id = $wallet->workspace_id;
        $entry->transfer = true;

        return $entry;

    }

    /**
     * Changes the date of the given wallet.
     *
     * @param Wallet $wallet The wallet whose date needs to be changed.
     *
     * @return void
     */
    private function changeWalletDate(Wallet $wallet): void
    {
        // move date to next month
        $newInvoiceDate = Carbon::parse($wallet->invoice_date)->addMonthNoOverflow();
        $newClosingDate = Carbon::parse($wallet->closing_date)->addMonthNoOverflow();

        $wallet->invoice_date = $newInvoiceDate->format(Format::date->value . ' 00:00:00');
        $wallet->closing_date = $newClosingDate->format(Format::date->value . ' 00:00:00');
        $wallet->save();

        log::debug('Credit card updated', ['creditCard' => $wallet->toArray()]);
    }

}
