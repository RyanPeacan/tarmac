{{-- A component tag would drop the page, and with it the title. --}}
@component('filament-panels::components.layout.simple', ['livewire' => $page])
    <div class="fi-simple-page">
        <div class="fi-simple-page-content">
            <header class="fi-simple-header">
                <x-filament-panels::logo />
                <div class="approve-app-title">
                    <span class="card-avatar is-agent" aria-hidden="true">
                        <svg width="14" height="14" viewBox="0 0 14 14" fill="none"><path d="M5 1.8v2.8M9 1.8v2.8M3.4 4.6h7.2v2.1a3.6 3.6 0 01-7.2 0V4.6ZM7 10.3v2" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round" /></svg>
                    </span>
                    <div>
                        <p>Connect an app</p>
                        <h1 class="fi-simple-header-heading">{{ $client->name }}</h1>
                    </div>
                </div>
            </header>

            <div class="approve-app">
                <p>
                    Signed in as <strong>{{ $user->name }}</strong> (<span class="is-mono">{{ $user->email }}</span>).
                    <strong>{{ $client->name }}</strong> wants to use Tarmac as you.
                </p>

                <form id="approve" method="post" action="{{ route('passport.authorizations.approve') }}">
                    @csrf
                    <input type="hidden" name="auth_token" value="{{ $authToken }}">

                    <fieldset class="approve-app-choices">
                        <legend>What can it do?</legend>
                        <label>
                            <input type="radio" name="access" value="read" class="fi-radio-input" checked>
                            <span><strong>Read-only</strong> See the cards, comments and projects you can see.</span>
                        </label>
                        <label>
                            <input type="radio" name="access" value="full" class="fi-radio-input">
                            <span><strong>Full access</strong> Also create, change, move and comment on cards as you.</span>
                        </label>
                    </fieldset>
                </form>

                <p class="approve-app-hint">
                    @if ($user->isAdmin())
                        It never gets your admin rights.
                    @endif
                    You can disconnect it at any time in Connected apps.
                </p>

                <div @class(['approve-app-address', 'is-warning' => $isThisComputer])>
                    <x-filament::icon icon="heroicon-o-link" />
                    <div>
                        @if ($isThisComputer)
                            <strong>Sends you back to an app on this computer</strong>
                            <p>Only allow this if you just started connecting that app yourself.</p>
                        @else
                            <strong>Sends you back to {{ $host }}</strong>
                        @endif
                        <code>{{ $address }}</code>
                    </div>
                </div>

                <div class="approve-app-actions">
                    <form method="post" action="{{ route('passport.authorizations.deny') }}">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="auth_token" value="{{ $authToken }}">
                        <x-filament::button type="submit" color="gray">Cancel</x-filament::button>
                    </form>
                    <x-filament::button type="submit" form-id="approve">Allow</x-filament::button>
                </div>
            </div>
        </div>
    </div>
@endcomponent
