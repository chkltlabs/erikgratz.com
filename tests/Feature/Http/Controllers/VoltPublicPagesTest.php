<?php

namespace Tests\Feature\Http\Controllers;

use App\Events\ContactReqCreated;
use App\Livewire\Page\Contact;
use App\Livewire\Page\Home;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class VoltPublicPagesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function home_returns_ok(): void
    {
        $this->get(route('home'))->assertOk();
    }

    #[Test]
    public function home_reads_work_history(): void
    {
        $roles = Livewire::test(Home::class)->instance()->jerbs();

        $this->assertSame('Pocketnest', $roles[0]['company']);
        $this->assertSame('Developer', $roles[1]['title']);
        $this->assertSame('Internet Things', $roles[2]['company']);
        $this->assertSame('PHP Developer', $roles[2]['title']);

        $this->get('/home')
            ->assertOk()
            ->assertSee('Pocketnest')
            ->assertSee('Senior Software Engineer, Backend');
    }

    #[Test]
    public function contact_returns_ok(): void
    {
        $this->get(route('contact'))->assertOk();
    }

    #[Test]
    public function portfolio_returns_ok(): void
    {
        $this->get('/portfolio')->assertOk();
    }

    #[Test]
    public function header_places_portfolio_where_work_was(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSeeInOrder([
                'href="/home"',
                'href="/portfolio"',
                'href="/experience"',
                'href="/fit"',
                'href="/photo"',
                'href="/contact"',
            ], false)
            ->assertDontSee('href="/work"', false);
    }

    #[Test]
    public function play_returns_ok_when_enabled(): void
    {
        config(['app.playground_enabled' => true]);

        $this->get('/play')->assertOk();
    }

    #[Test]
    public function play_returns_not_found_when_disabled(): void
    {
        config(['app.playground_enabled' => false]);

        $this->get('/play')->assertNotFound();
    }

    #[Test]
    public function contact_form_persists_contact(): void
    {
        $data = [
            'contact' => 'visitor@example.com',
            'name' => 'Test User',
            'message' => 'Hello from the test suite.',
        ];

        Livewire::test(Contact::class)
            ->set($data)
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('contacts', $data);
    }

    #[Test]
    public function projects_have_canonical_links_and_known_slugs_only(): void
    {
        $this->get(route('home'))->assertSee('Selected work')->assertSee('andromeda-720.webp')
            ->assertSee('Skip to content')->assertSee('aria-controls="primary"', false);
        foreach (['openbrain', 'laravel-porthole', 'travel-wallet'] as $slug) {
            $url = route('portfolio.show', $slug);
            $this->get($url)->assertOk()->assertSee('How it works')->assertSee('What changed')
                ->assertSee('rel="canonical" href="'.$url.'"', false);
        }
        $this->get('/portfolio/travel-wallet')->assertSee('Fictional prices');
        $this->get('/portfolio/missing')->assertNotFound();
    }

    #[Test]
    public function the_photo_viewer_and_fit_disclosure_are_available(): void
    {
        $this->get(route('photo'))->assertOk()->assertSee('Enlarge Andromeda')->assertSee('Photo viewer');
        $this->get(route('fit'))->assertOk()->assertSee('Clear resets this view only')->assertSee('Try a question');
    }

    #[Test]
    public function overlong_contact_fields_fail_before_writing(): void
    {
        Livewire::test(Contact::class)
            ->set('name', str_repeat('N', 46))
            ->set('contact', str_repeat('a', 39).'@example.org')
            ->set('message', 'Question')
            ->call('submit')->assertHasErrors(['name' => 'max', 'contact' => 'max']);
        $this->assertDatabaseCount('contacts', 0);
    }

    #[Test]
    public function inquiries_are_rate_limited_and_broadcast_privately_without_personal_details(): void
    {
        Event::fake([ContactReqCreated::class]);
        $form = Livewire::test(Contact::class);
        $data = ['name' => 'Sam', 'contact' => 'sender@example.org', 'message' => 'Website request'];
        for ($i = 0; $i < 5; $i++) {
            $form->set($data)->call('submit')->assertHasNoErrors();
        }
        $form->set($data)->call('submit')->assertHasErrors(['message']);
        $this->assertDatabaseCount('contacts', 5);
        Event::assertDispatched(ContactReqCreated::class,
            fn ($event): bool => $event->broadcastOn()->name === 'private-contacts'
                && $event->broadcastWith() === ['id' => $event->contact->id]);
    }
}
