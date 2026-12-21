<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Filament\Parent\Resource;

class UserTest extends Resource
{
    public static string $resourceClass = UserResource::class;

    public static string $modelClass = User::class;

    public static string $listPage = ListUsers::class;

    public static string $createPage = CreateUser::class;

    public static string $editPage = EditUser::class;

    #[Test]
    public function the_user_list_does_not_expose_the_bank_connection_url(): void
    {
        $user = User::factory()->create(['simple_fin_url' => 'https://example.test/secret-connection']);
        $this->assertArrayNotHasKey('simple_fin_url', $user->toArray());
        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$user])->assertDontSee('SimpleFIN setup token')
            ->assertSee('No panel access')->assertDontSee('secret-connection');
    }

    public static array $unsetAttributesBeforeCompare = ['password', 'email_verified_at'];
}
