<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Photos\Pages\CreatePhoto;
use App\Filament\Resources\Photos\Pages\EditPhoto;
use App\Filament\Resources\Photos\Pages\ListPhotos;
use App\Filament\Resources\Photos\PhotoResource;
use App\Models\Photo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Filament\Parent\Resource;

class PhotoTest extends Resource
{
    public static string $resourceClass = PhotoResource::class;

    public static string $modelClass = Photo::class;

    public static string $listPage = ListPhotos::class;

    public static string $createPage = CreatePhoto::class;

    public static string $editPage = EditPhoto::class;

    #[Test]
    public function test_resource_can_create(): void
    {
        Storage::fake('public');
        $this->get(route('photo'))->assertDontSee('Blue hour');
        Livewire::test(CreatePhoto::class)
            ->fillForm([
                'title' => 'Blue hour',
                'path' => UploadedFile::fake()->image('blue-hour.jpg', 320, 200),
                'tags' => ['sky'],
            ])
            ->call('create')->assertHasNoFormErrors();

        $photo = Photo::whereTitle('Blue hour')->sole();
        Storage::disk('public')->assertExists($photo->path);
        $this->get(route('photo'))->assertOk()->assertSee('Blue hour')->assertSee($photo->url);
    }

    #[Test]
    public function uploads_require_an_image(): void
    {
        Storage::fake('public');
        Livewire::test(CreatePhoto::class)
            ->fillForm(['title' => 'Unsupported upload', 'path' => UploadedFile::fake()->create('file.txt', 2, 'text/plain')])
            ->call('create')->assertHasFormErrors(['path']);
        $this->assertDatabaseCount('photos', 0);
    }

    public static array $unsetAttributesBeforeCompare = ['title', 'path', 'url', 'description', 'tags'];
}
