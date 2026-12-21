<?php

namespace App\Services\SimpleFin;

use App\Models\SimpleFin\SimpleFinAccount;
use App\Models\SimpleFin\SimpleFinOrganization;
use App\Models\SimpleFin\SimpleFinTransaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SimpleFinIntakeService
{
    public function intake(User $user, array $data, array $pendingData = [], ?Carbon $oldestTransactionDate = null): void
    {
        if (empty($data['accounts'])) {

            return;
        }

        // Create a map of pending transaction IDs for each account
        $pendingTxnIdsByAccount = [];
        if (! empty($pendingData['accounts'])) {
            foreach ($pendingData['accounts'] as $pendingAccount) {
                $pendingTxnIdsByAccount[$pendingAccount['id']] = collect($pendingAccount['transactions'])->pluck('id')->toArray();
            }
        }

        // Extract IDs from non-pending data to identify what's definitely NOT pending
        $nonPendingTxnIdsByAccount = [];
        foreach ($data['accounts'] as $accountData) {
            $nonPendingTxnIdsByAccount[$accountData['id']] = collect($accountData['transactions'])->pluck('id')->toArray();
        }

        foreach ($data['accounts'] as $accountData) {
            DB::transaction(function () use ($accountData, $user, $oldestTransactionDate, $pendingTxnIdsByAccount, $nonPendingTxnIdsByAccount, $pendingData) {
                // 1. Sync Organization
                $orgData = $accountData['org'];
                $organization = SimpleFinOrganization::updateOrCreate(
                    ['id' => $orgData['id']],
                    [
                        'name' => $orgData['name'],
                        'domain' => $orgData['domain'] ?? null,
                        'url' => $orgData['url'] ?? null,
                        'sfin_url' => $orgData['sfin-url'] ?? null,
                    ]
                );

                // 2. Sync Account
                $account = SimpleFinAccount::updateOrCreate(
                    ['id' => $accountData['id']],
                    [
                        'user_id' => $user->id,
                        'simple_fin_organization_id' => $organization->id,
                        'name' => $accountData['name'],
                        'currency' => $accountData['currency'],
                        'balance' => $accountData['balance'],
                        'available_balance' => $accountData['available-balance'],
                        'balance_date' => Carbon::createFromTimestamp($accountData['balance-date']),
                    ]
                );

                // 3. Sync Transactions
                $incomingTransactionIds = [];

                // Combine transactions from both sets for this account
                $allTransactions = $accountData['transactions'];

                // Add transactions from pendingData that aren't already in accountData
                if (isset($pendingTxnIdsByAccount[$account->id])) {
                    $existingIds = collect($allTransactions)->pluck('id')->toArray();
                    $pendingAccountData = collect($pendingData['accounts'] ?? [])->firstWhere('id', $account->id);
                    if ($pendingAccountData) {
                        foreach ($pendingAccountData['transactions'] as $pTxn) {
                            if (! in_array($pTxn['id'], $existingIds)) {
                                $allTransactions[] = $pTxn;
                            }
                        }
                    }
                }

                foreach ($allTransactions as $txnData) {
                    $incomingTransactionIds[] = $txnData['id'];
                    $postedTs = max(1, (int) ($txnData['posted'] ?? 0));
                    $postedDate = Carbon::createFromTimestamp($postedTs);

                    // Differentiate pending:
                    // A transaction is pending if it is in pendingData BUT NOT in the regular (non-pending) data.
                    // ALSO, a transaction is pending if posted date is 0 (epoch).
                    $isPending = false;
                    if ($txnData['posted'] == 0) {
                        $isPending = true;
                    } elseif (isset($pendingTxnIdsByAccount[$account->id]) && in_array($txnData['id'], $pendingTxnIdsByAccount[$account->id])) {
                        if (! isset($nonPendingTxnIdsByAccount[$account->id]) || ! in_array($txnData['id'], $nonPendingTxnIdsByAccount[$account->id])) {
                            $isPending = true;
                        }
                    }

                    SimpleFinTransaction::updateOrCreate(
                        ['id' => $txnData['id']],
                        [
                            'simple_fin_account_id' => $account->id,
                            'posted' => $postedDate,
                            'amount' => $txnData['amount'],
                            'description' => $txnData['description'],
                            'payee' => $txnData['payee'] ?? null,
                            'memo' => $txnData['memo'] ?? null,
                            'transacted_at' => (isset($txnData['transacted_at']) && (int) $txnData['transacted_at'] >= 1)
                                ? Carbon::createFromTimestamp(max(1, (int) $txnData['transacted_at']))
                                : null,
                            'is_pending' => $isPending,
                        ]
                    );

                }

                // Remove missing transactions for this account ONLY if $oldestTransactionDate is provided
                if ($oldestTransactionDate) {
                    $account->transactions()
                        ->whereNotIn('id', $incomingTransactionIds)
                        ->where('posted', '>=', $oldestTransactionDate)
                        ->delete();

                }
            });
        }

        // Trigger categorization after intake
        SimpleFinCategorizationService::categorize($user);

    }
}
