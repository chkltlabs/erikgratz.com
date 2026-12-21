<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\Pages\EditProfile;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminMfaTest extends TestCase
{
    #[Test]
    public function admin_cannot_disable_app_authentication_with_an_incorrect_password(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->saveAppAuthenticationSecret('test-secret');
        $this->actingAs($admin);

        Livewire::test(EditProfile::class)
            ->callAction(TestAction::make('disableAppAuthentication')->schemaComponent(schema: 'content'), [
                'password' => 'incorrect-password',
            ])
            ->assertHasActionErrors(['password' => 'current_password']);

        $this->assertSame('test-secret', $admin->fresh()->getAppAuthenticationSecret());
    }
}
