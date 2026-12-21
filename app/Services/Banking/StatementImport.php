<?php

namespace App\Services\Banking;

use App\Models\SimpleFin\SimpleFinAccount as Feed;
use App\Models\User;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StatementImport
{
    public function __construct(private StatementParser $parser, private BankLedger $ledger) {}

    /** @return array{digest:string, new:int, skipped:int, sample:array, balance:?string, as_of:?string, name:string} */
    public function run(User $owner, UploadedFile $file, string $target, bool $reverse, ?string $approval = null): array
    {
        $statement = $this->parser->parse($file, $reverse);
        $digest = hash('sha256', serialize([$owner->id, $target, $reverse, $statement]));
        if ($approval !== null && ! hash_equals($digest, $approval)) {
            throw new DomainException('The file or destination changed. Preview it again.');
        }

        return DB::transaction(function () use ($owner, $target, $statement, $digest, $approval): array {
            $account = $this->ledger->target($owner, $target);
            $kind = $account->getMorphClass();
            if (isset($statement['kind']) && $statement['kind'] !== $kind) {
                throw new DomainException('Choose a destination that matches this statement.');
            }
            $id = 'file-'.hash('sha256', $owner->id.'|'.$target);
            $feed = Feed::firstOrNew(['id' => $id, 'user_id' => $owner->id]);
            if ($feed->statement_account && $statement['account'] && $feed->statement_account !== $statement['account']) {
                throw new DomainException('This file identifies a different account. Check the destination.');
            }
            $seen = [];
            $new = [];
            $existing = $feed->exists ? $feed->transactions()->withTrashed()->pluck('id')->flip() : collect();
            foreach ($statement['rows'] as $row) {
                $key = $row['reference'];
                if ($key === '') {
                    $match = $row['posted'].'|'.$row['amount'].'|'.Str::lower(Str::squish($row['description']));
                    $seen[$match] = ($seen[$match] ?? 0) + 1;
                    $key = 'csv:'.$match.'|'.$seen[$match];
                }
                $hash = hash('sha256', $id.'|'.$key);
                if (! $existing->has($hash)) {
                    $new[$hash] = $row;
                }
            }

            if ($approval !== null) {
                $feed->fill([
                    'simple_fin_organization_id' => $this->ledger->organization('Statement imports'),
                    'source' => 'file', 'kind' => $kind, 'currency' => 'USD', 'name' => $account->name,
                ]);
                $feed->statement_account ??= $statement['account'];
                $feed->associated()->associate($account);
                $fresh = $statement['balance'] !== null && (! $feed->balance_date || $feed->balance_date->toDateString() < $statement['as_of']);
                if ($fresh) {
                    $feed->balance = $statement['balance'];
                    $feed->balance_date = $statement['as_of'];
                }
                $feed->save();
                foreach ($new as $key => $row) {
                    unset($row['reference']);
                    $this->ledger->record($feed, $key, $row);
                }
                if ($fresh) {
                    $this->ledger->publish($feed);
                }
            }

            return [
                'digest' => $digest, 'new' => count($new), 'skipped' => count($statement['rows']) - count($new),
                'sample' => collect($new)->take(4)->map(fn (array $row): array => array_diff_key($row, ['reference' => true]))->values()->all(),
                'balance' => $statement['balance'], 'as_of' => $statement['as_of'], 'name' => $account->name,
            ];
        });
    }
}
