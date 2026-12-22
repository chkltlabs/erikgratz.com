<?php

namespace App\Filament\Pages;

use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Banking\BankFeedAccount as Feed;
use App\Models\Card;
use App\Models\User;
use App\Services\Banking\BankLedger;
use App\Services\Banking\PlaidClient;
use App\Services\Banking\PlaidSync;
use App\Services\Banking\Reconciliation;
use App\Services\Banking\StatementImport;
use BackedEnum;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use UnitEnum;

class Banking extends Page
{
    use WithFileUploads;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-library';

    protected static string|UnitEnum|null $navigationGroup = 'Banking';

    protected static ?int $navigationSort = -10;

    protected static ?string $navigationLabel = 'Connections & imports';

    protected string $view = 'filament.pages.banking';

    public ?TemporaryUploadedFile $statement = null;

    public string $destination = '';

    public string $institutionSearch = '';

    #[Locked]
    public ?array $coverage = null;

    public bool $reverse = false;

    #[Locked]
    public ?array $preview = null;

    public array $mapping = [];

    public array $publish = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->is_admin === true;
    }

    private function owner(): User
    {
        abort_unless(static::canAccess(), 403);

        return auth()->user();
    }

    public function mount(): void
    {
        foreach ($this->feeds() as $feed) {
            $this->mapping[$feed->id] = $feed->associated_id ? $feed->associated_type.':'.$feed->associated_id : '';
            $this->publish[$feed->id] = $feed->use_balance;
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'institutionSearch') {
            $this->coverage = null;
        }
        if (in_array($property, ['statement', 'destination', 'reverse'], true)) {
            $this->preview = null;
            $this->resetErrorBag();
        }
    }

    public function previewFile(StatementImport $import): void
    {
        $this->validate(['statement' => 'required|file|max:2048', 'destination' => 'required|string']);
        $this->preview = null;
        $this->attempt(function () use ($import): void {
            $this->preview = $import->run($this->owner(), $this->statement, $this->destination, $this->reverse);
        });
    }

    public function importFile(StatementImport $import): void
    {
        if (! $this->preview || ! $this->statement) {
            $this->addError('statement', 'Preview the current file before importing.');

            return;
        }

        $this->attempt(function () use ($import): void {
            $result = $import->run($this->owner(), $this->statement, $this->destination, $this->reverse, $this->preview['digest']);
            $this->discard();
            $this->mount();
            $this->success($result['new'].' imported · '.$result['skipped'].' duplicates skipped');
        });
    }

    public function discard(): void
    {
        $this->statement?->delete();
        $this->reset('statement', 'preview', 'reverse');
        $this->resetErrorBag();
    }

    public function checkCoverage(PlaidClient $client): void
    {
        $this->owner();
        $this->coverage = null;
        $this->validate(['institutionSearch' => 'required|string|max:150']);
        $this->attempt(function () use ($client): void {
            $this->coverage = $client->coverage($this->institutionSearch);
        });
    }

    public function startLink(PlaidClient $client, ?int $connectionId = null): void
    {
        $this->attempt(function () use ($connectionId, $client): void {
            $returnUrl = rtrim(config('app.url'), '/').static::getUrl(['plaid_return' => 1], isAbsolute: false);
            $this->redirect($client->begin($this->owner(), $returnUrl, $connectionId));
        });
    }

    public function finishLink(PlaidClient $client, PlaidSync $sync, bool $retryWhilePending = false): void
    {
        $this->attempt(function () use ($client, $sync, $retryWhilePending): void {
            $connection = $client->finish($this->owner(), $retryWhilePending);
            $run = $sync->run($connection);
            $this->success($run?->status === 'waiting'
                ? 'Connection verified. Plaid is preparing account history.'
                : 'Connection verified. Review the balances before using them.');
        });
    }

    public function cancelLink(): void
    {
        session()->forget('banking.link');
        $this->resetErrorBag();
    }

    public function syncBank(int $id, PlaidSync $sync): void
    {
        $this->attempt(function () use ($id, $sync): void {
            $run = $sync->run(BankConnection::forUser($this->owner())->findOrFail($id));
            $this->success($run?->status === 'waiting' ? 'Plaid is preparing account history.' : 'Bank activity updated');
        });
    }

    public function disconnect(int $id, PlaidClient $client): void
    {
        $this->attempt(function () use ($id, $client): void {
            $client->disconnect(BankConnection::forUser($this->owner())->findOrFail($id));
            $this->mount();
            $this->success('Sync stopped. Check linked apps at the bank to revoke remaining permissions.');
        });
    }

    public function mapFeed(string $id, BankLedger $ledger): void
    {
        $this->attempt(function () use ($id, $ledger): void {
            $ledger->map($this->owner(), $id, $this->mapping[$id] ?? '', ($this->publish[$id] ?? false) === true);
            $this->mount();
            $this->success('Balance settings saved');
        });
    }

    public function pair(string $debit, string $credit, Reconciliation $reconciliation): void
    {
        $this->attempt(fn () => $reconciliation->pair($this->owner(), $debit, $credit));
    }

    public function undoPair(string $pair, Reconciliation $reconciliation): void
    {
        $reconciliation->undo($this->owner(), $pair);
    }

    private function attempt(callable $action): void
    {
        $this->resetErrorBag();
        try {
            $action();
        } catch (ModelNotFoundException) {
            abort(404);
        } catch (DomainException $error) {
            $this->addError('banking', $error->getMessage());
        }
    }

    private function success(string $message): void
    {
        Notification::make()->title($message)->success()->send();
    }

    private function feeds(): Collection
    {
        return Feed::where('user_id', $this->owner()->id)->whereNotNull('source')
            ->with(['associated', 'connection'])->orderBy('name')->get();
    }

    protected function getViewData(): array
    {
        $owner = $this->owner();
        $client = app(PlaidClient::class);
        $accounts = Account::forUser($owner)->where('currency', 'USD')->get()->mapWithKeys(fn (Account $account): array => ['account:'.$account->id => $account->name]);
        $cards = Card::forUser($owner)->get()->mapWithKeys(fn (Card $card): array => ['card:'.$card->id => $card->name]);

        return [
            'configured' => $client->configured(), 'environment' => $client->environment(),
            'connections' => BankConnection::forUser($owner)->where('environment', $client->environment())
                ->where(fn ($query) => $query->where('status', '!=', 'disconnected')->orWhere('health_action', 'stop_sync'))
                ->with('ledgerFeeds')->orderBy('institution')->get(),
            'targets' => ['account' => $accounts, 'card' => $cards], 'feeds' => $this->feeds(),
            ...app(Reconciliation::class)->summary($owner),
        ];
    }
}
