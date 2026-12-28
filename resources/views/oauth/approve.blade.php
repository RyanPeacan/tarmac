<x-filament-panels::layout.simple>
    <div class="fi-simple-page">
        <div class="fi-simple-page-content">
            <x-filament-panels::header.simple :heading="'Connect '.$client->name" />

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
                    @if ($isThisComputer)
                        <strong>Sends you back to an app on this computer</strong>
                        <p>Only allow this if you just started connecting that app yourself.</p>
                    @else
                        <strong>Sends you back to {{ $host }}</strong>
                    @endif
                    <code>{{ $address }}</code>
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
</x-filament-panels::layout.simple>
