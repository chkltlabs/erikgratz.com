<?php

namespace App\Services\Banking;

use App\Models\BankConnection;
use App\Models\Banking\BankFeedAccount as Feed;
use App\Models\Banking\BankTransaction as Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class HouseholdBanking
{
    public function canManage(?User $user): bool
    {
        return $user?->is_admin === true && $user->is(User::erik());
    }

    /** @return Collection<int, User> */
    public function profiles(User $manager): Collection
    {
        abort_unless($this->canManage($manager), 403);

        return new Collection(array_values(array_filter([$manager, User::amy()])));
    }

    public function profile(User $manager, int $id): User
    {
        return $this->profiles($manager)->find($id) ?? throw (new ModelNotFoundException)->setModel(User::class, [$id]);
    }

    public function canSync(?User $owner): bool
    {
        return $owner?->is_admin === true || ($owner?->is(User::amy()) && User::erik()?->is_admin === true);
    }

    public function feeds(User $manager): Builder
    {
        return Feed::withoutGlobalScope('feedOwner')->whereIn('user_id', $this->profiles($manager)->modelKeys())
            ->whereNotNull('source')->where('currency', 'USD');
    }

    public function transactions(User $manager): Builder
    {
        return Transaction::withoutGlobalScope('feedOwner')->whereIn('bank_feed_account_id', $this->feeds($manager)->select('id'))
            ->with(['account' => fn (BelongsTo $account) => $account->withoutGlobalScope('feedOwner')->with(['user', 'organization'])]);
    }

    public function connections(User $manager): Builder
    {
        $owners = $this->profiles($manager)->map(fn (User $profile): string => (string) $profile->id);

        return BankConnection::where('owner_type', 'user')->whereIn('owner_id', $owners)
            ->with('user');
    }
}
