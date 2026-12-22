<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Authorize access') }} · {{ config('app.name') }}</title>
    <style>
        :root {
            color-scheme: light dark;
            --page: #f4f3fa;
            --panel: #fff;
            --ink: #1b1830;
            --muted: #514d63;
            --line: #817a96;
            --accent: #5132a3;
            --on-accent: #fff;
            --hover: #eee9fa;
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --page: #10121c;
                --panel: #1a1d2b;
                --ink: #f3f4fc;
                --muted: #c0c2d4;
                --line: #88899f;
                --accent: #c4afff;
                --on-accent: #1a1130;
                --hover: #2a2b3c;
            }
        }

        * { box-sizing: border-box }

        body {
            display: grid;
            min-height: 100dvh;
            place-items: center;
            margin: 0;
            padding: 1rem;
            background: var(--page);
            color: var(--ink);
            font: 1rem/1.5 system-ui, sans-serif;
        }

        main {
            width: min(100%, 32rem);
            padding: clamp(1.25rem, 5vw, 2rem);
            border: 1px solid var(--line);
            border-radius: 1rem;
            background: var(--panel);
            overflow-wrap: anywhere;
        }

        h1, h2, p, dl, dd { margin: 0 }
        h1 { font-size: clamp(1.5rem, 4vw, 2rem); line-height: 1.2 }
        h2, dt { font-size: .875rem; font-weight: 650; color: var(--muted) }
        dl, section { margin-top: 1.25rem }
        dl > div + div { margin-top: .75rem }
        dd { margin-top: .125rem }
        ul { margin: .25rem 0 0; padding-left: 1.25rem }
        li::marker { color: var(--accent) }

        .actions {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: .75rem;
            margin-top: 1.5rem;
        }

        button {
            width: 100%;
            min-height: 2.75rem;
            padding: .5rem .75rem;
            border: 1px solid var(--line);
            border-radius: .625rem;
            background: var(--panel);
            color: var(--ink);
            font: inherit;
            font-weight: 650;
            cursor: pointer;
        }

        button:hover { background: var(--hover) }
        button:focus-visible { outline: 3px solid var(--accent); outline-offset: 3px }
        .approve { background: var(--accent); border-color: var(--accent); color: var(--on-accent) }
        .approve:hover { background: var(--accent); text-decoration: underline }

        @media (max-width: 24rem) {
            .actions { grid-template-columns: 1fr }
        }
    </style>
</head>
<body>
    <main aria-labelledby="consent-title">
        <h1 id="consent-title">{{ __('Authorize :name', ['name' => $client->name]) }}</h1>

        <dl>
            <div>
                <dt>{{ __('Signed in as') }}</dt>
                <dd>{{ $user->email }}</dd>
            </div>
            @if ($redirectUri = $request->query('redirect_uri') ?? $client->redirect_uris[0] ?? null)
                <div>
                    <dt>{{ __('Callback URL') }}</dt>
                    <dd>{{ $redirectUri }}</dd>
                </div>
            @endif
        </dl>

        @if (count($scopes) > 0)
            <section aria-labelledby="requested-access">
                <h2 id="requested-access">{{ __('Requested access') }}</h2>
                <ul>
                    @foreach ($scopes as $scope)
                        <li>{{ $scope->description }}</li>
                    @endforeach
                </ul>
            </section>
        @endif

        <div class="actions">
            <form method="post" action="{{ route('passport.authorizations.approve') }}">
                @csrf
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <button class="approve" type="submit">{{ __('Authorize access') }}</button>
            </form>

            <form method="post" action="{{ route('passport.authorizations.deny') }}">
                @csrf
                @method('DELETE')
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <button type="submit">{{ __('Deny access') }}</button>
            </form>
        </div>
    </main>
</body>
</html>
