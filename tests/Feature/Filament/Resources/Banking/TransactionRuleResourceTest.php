<?php

namespace Tests\Feature\Filament\Resources\Banking;

use App\Filament\Resources\Banking\TransactionRuleResource;
use App\Filament\Resources\Banking\TransactionRuleResource\Pages\CreateTransactionRule;
use App\Filament\Resources\Banking\TransactionRuleResource\Pages\EditTransactionRule;
use App\Filament\Resources\Banking\TransactionRuleResource\Pages\ListTransactionRules;
use App\Models\TransactionRule;
use Tests\Feature\Filament\Parent\Resource;

class TransactionRuleResourceTest extends Resource
{
    public static string $resourceClass = TransactionRuleResource::class;

    public static string $modelClass = TransactionRule::class;

    public static string $listPage = ListTransactionRules::class;

    public static string $createPage = CreateTransactionRule::class;

    public static string $editPage = EditTransactionRule::class;
}
