<?php

namespace Tests\Feature\Filament\Parent;

use App\Filament\Resources\ActivityResource;
use App\Models\Activity;
use App\Models\PeriodicSpend;
use App\Models\User;
use Filament\Forms\Components\Repeater;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Filament\FilamentTestCase;
use Tests\Feature\Filament\Traits\PrepsForComparison;

class Resource extends FilamentTestCase
{
    use PrepsForComparison;

    public static string $resourceClass = ''; // must be overridden

    public static string $modelClass = ''; // must be overridden

    public static string $listPage = ''; // must be overridden

    public static string $createPage = ''; // must be overridden

    public static string $editPage = ''; // must be overridden

    protected function setUp(): void
    {
        parent::setUp();
        Repeater::fake();
    }

    public function test_resource_index_renders()
    {
        $this->get(static::$resourceClass::getUrl('index'))->assertSuccessful();
    }

    public function test_resource_create_renders()
    {
        $this->get(static::$resourceClass::getUrl('create'))->assertSuccessful();
    }

    public function test_resource_edit_renders()
    {
        $this->get(static::$resourceClass::getUrl('edit', [
            'record' => static::$modelClass::factory()->create()->getKey(),
        ]))->assertSuccessful();
    }

    public function test_resource_can_list()
    {
        $model = static::$modelClass::factory()->count(2)->create();

        $test = Livewire::test(static::$listPage);

        if (static::$modelClass === Activity::class) {
            $test->filterTable('archived', false);
        }

        $test->set('tableRecordsPerPage', 'all')
            ->assertCanSeeTableRecords($model);
    }

    public function test_resource_can_create()
    {
        $factory = static::$modelClass::factory();
        if (static::$modelClass === User::class) {
            $factory = $factory->state(['password' => 'password']);
        }
        $model = $factory->make();
        $data = $model->toArray();

        // Model attributes to verify against DB
        $dbData = $data;

        if (static::$modelClass === User::class) {
            $data['password'] = 'password';
            unset($dbData['password']);
            $dbData['email'] = $data['email'];
        }

        if (in_array(static::$modelClass, [Activity::class, PeriodicSpend::class])) {
            $data['start_end_date'] = ActivityResource::combineStartEndDate($data)['start_end_date'];
        }

        Livewire::test(static::$createPage)
            ->fillForm($data)
            ->call('create')
            ->assertHasNoFormErrors();

        // Remove virtual fields and complex fields that might not be in the simple where clause
        $verifyData = array_diff_key($dbData, array_flip(['start_end_date', 'tags', 'email_verified_at', 'posted', 'edited']));
        self::assertNotNull(static::$modelClass::where($verifyData)->first());
    }

    public function test_resource_edit_fills_form()
    {
        $model = static::$modelClass::factory()->create();

        $data = $model->toArray();

        if (property_exists(static::class, 'unsetAttributesBeforeCompare')) {
            foreach (static::$unsetAttributesBeforeCompare as $attribute) {
                unset($data[$attribute]);
            }
        }

        Livewire::test(static::$editPage, [
            'record' => $model->getKey(),
        ])
            ->assertFormSet($data);
    }

    public function test_resource_can_edit()
    {
        $model = static::$modelClass::factory()->create();
        $new = static::$modelClass::factory()->make();

        $data = $new->toArray();
        foreach ($data as $key => $value) {
            try {
                if (is_string($value) && Carbon::hasFormat($value, 'Y-m-d\TH:i:s.u\Z')) {
                    $data[$key] = Carbon::parse($value)->toDateString();
                } elseif (is_string($value) && Carbon::hasFormat($value, 'Y-m-d H:i:s')) {
                    $data[$key] = Carbon::parse($value)->toDateString();
                }
            } catch (\Exception $e) {
            }
        }
        if (in_array(static::$modelClass, [Activity::class, PeriodicSpend::class])) {
            $data = ActivityResource::combineStartEndDate($data);
        }

        Livewire::test(static::$editPage, [
            'record' => $model->getKey(),
        ])
            ->fillForm($data)
            ->call('save')
            ->assertHasNoFormErrors();

        $new->{$new->getKeyName()} = $model->getKey();
        self::assertModelsEqual($model, $new);
    }

    public function test_resource_can_delete()
    {
        $model = static::$modelClass::factory()->create();
        Livewire::test(static::$editPage, [
            'record' => $model->getKey(),
        ])
            ->callAction('delete')
            ->assertHasNoFormErrors();

        if (method_exists($model, 'bootSoftDeletes')) {
            // the model does softdeletes, so modelMissing will still find it
            $model->refresh();
            $this->assertNotNull($model->deleted_at);
        } else {
            $this->assertModelMissing($model);
        }
    }
}
