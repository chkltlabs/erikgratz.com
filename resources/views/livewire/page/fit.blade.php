<?php

use App\Exceptions\Ai\AiUserMessage;
use App\Exceptions\Ai\UserSafeAiException;
use App\Services\Ai\PublicFitAssistant;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('livewire.components.layouts.app', ['pageTitle' => 'Fit'])] class extends Component
{
    public string $question = '';

    public string $jobDescription = '';

    public ?string $sessionToken = null;

    public ?string $answer = null;

    public ?string $displayedQuestion = null;

    /** @var list<string> */
    public array $citedRoles = [];

    public ?string $error = null;

    public function ask(PublicFitAssistant $assistant): void
    {
        $this->error = null;
        $this->answer = null;

        try {
            $result = $assistant->ask(
                question: $this->question,
                jobDescription: $this->jobDescription !== '' ? $this->jobDescription : null,
                sessionToken: $this->sessionToken,
                ip: request()->ip(),
            );

            $this->sessionToken = $result['session_token'];
            $this->displayedQuestion = $this->question;
            $this->answer = $result['answer'];
            $this->citedRoles = $result['cited_roles'];
            $this->question = '';
        } catch (UserSafeAiException $e) {
            $this->error = AiUserMessage::from($e, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);
            $this->error = AiUserMessage::from(
                $e,
                'Something went wrong answering that. Please try again.',
            );
        }
    }

    public function resetChat(): void
    {
        $this->sessionToken = null;
        $this->answer = null;
        $this->displayedQuestion = null;
        $this->citedRoles = [];
        $this->question = '';
        $this->jobDescription = '';
        $this->error = null;
    }
};
?>
<div class="page">
    <h1>Role Fit</h1>
    <p class="lead">Compare a role with my experience. Each answer uses only my public work history and projects.</p>
    <div class="study">
        <form class="pane" wire:submit="ask">
            <label for="question">Your question</label>
            <textarea id="question" wire:model="question" required maxlength="2000" rows="3" placeholder="How well does Erik fit this role?"></textarea>
            <label for="jobDescription">Job description (optional)</label>
            <textarea id="jobDescription" wire:model="jobDescription" rows="6" maxlength="8000"></textarea>
            <p class="fine">Your text goes to an AI provider. This site stores questions, descriptions and answers for review. Leave out confidential information. Clear resets this view only.</p>
            @if($error)<p role="alert">{{ $error }}</p>@endif
            <div class="actions">
                <button class="primary" wire:loading.attr="disabled" type="submit">
                    <span wire:loading.remove wire:target="ask">Ask about Erik →</span><span wire:loading wire:target="ask">Checking experience…</span>
                </button>
                <button type="button" class="secondary" wire:click="resetChat">Clear</button>
            </div>
        </form>
        <section aria-live="polite">
            @if($answer)
                <h2>{{ $displayedQuestion }}</h2>
                @foreach (preg_split('/\R/', $answer, -1, PREG_SPLIT_NO_EMPTY) as $line)
                    <p>{{ ltrim($line, '•-* ') }}</p>
                @endforeach
                <div class="actions">
                    @foreach($citedRoles as $company)
                        <a href="{{ route('experience') }}#{{ Str::slug($company) }}">{{ $company }} →</a>
                    @endforeach
                    @foreach(config('portfolio') as $project)
                        @if (Str::contains($answer, $project['title'], true))
                            <a href="{{ route('portfolio') }}#{{ Str::slug($project['title']) }}">{{ $project['title'] }} →</a>
                        @endif
                    @endforeach
                    <a href="{{ route('contact') }}" wire:navigate>Get in touch →</a>
                </div>
            @else
                <h2>Try a question</h2>
                @foreach (['How has Erik scaled a backend?', 'What AI systems has Erik built?', 'What Laravel experience does Erik have?', 'Which requirements in this role need more evidence?'] as $prompt)
                    <button class="prompt" type="button" x-on:click="$wire.question = @js($prompt); document.getElementById('question').focus()">{{ $prompt }} <span class="diagonal" aria-hidden="true">→</span></button>
                @endforeach
            @endif
        </section>
    </div>
</div>
