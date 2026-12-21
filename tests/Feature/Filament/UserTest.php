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
    public function the_user_list_shows_panel_access_status(): void
    {
        $user = User::factory()->create();
        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$user])
            ->assertSee('No panel access');
    }

    public static array $unsetAttributesBeforeCompare = ['password', 'email_verified_at'];
}
