{{-- Staff two-step sign-in setup (App\Support\TwoFactor): scan the QR with an authenticator app, enter its code, keep the recovery codes. --}}
@extends('layouts.guest')

@section('content')
<div class="flex min-h-screen w-full items-center justify-center bg-white p-6 dark:bg-gray-900">
  <div class="w-full max-w-md">
    <h1 class="mb-2 text-xl font-semibold text-gray-800 dark:text-white/90">{{ $codes ? 'Two-step sign-in is on' : 'Set up two-step sign-in' }}</h1>
    @if ($codes)
      <p class="mb-4 text-sm text-gray-500 dark:text-gray-400">Keep these recovery codes somewhere safe (a password manager, or printed). Each works once if you lose your phone. You will not see them again.</p>
      <div class="mb-6 grid grid-cols-2 gap-2 rounded-lg bg-gray-100 p-4 font-mono text-sm text-gray-800 dark:bg-gray-800 dark:text-white/90">
        @foreach ($codes as $c)<span>{{ $c }}</span>@endforeach
      </div>
      <a href="{{ session('url.intended', route('dashboard')) }}" class="flex w-full items-center justify-center rounded-lg bg-brand-500 px-4 py-3 text-sm font-medium text-white hover:bg-brand-600">I saved them: continue</a>
    @else
      <p class="mb-5 text-sm text-gray-500 dark:text-gray-400">Staff accounts need a second step. Open an authenticator app (Google Authenticator, Microsoft Authenticator, 1Password), scan this code, then enter the 6 digits it shows.</p>
      <div class="mx-auto mb-3 w-[220px] rounded-lg bg-white p-2">{!! $qr !!}</div>
      <p class="mb-5 text-center text-xs text-gray-500 dark:text-gray-400">Can't scan? Enter this key: <span class="select-all font-mono">{{ trim(chunk_split($secret, 4, ' ')) }}</span></p>
      <form method="POST" action="{{ route('two-factor.confirm') }}" class="space-y-4">
        @csrf
        <div>
          <label for="code" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400">6-digit code from the app</label>
          <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required autofocus
                 class="h-12 w-full rounded-lg border border-gray-300 bg-transparent px-4 text-center text-xl tracking-[0.4em] text-gray-800 focus:outline-none focus:ring focus:ring-brand-500/10 dark:border-gray-700 dark:text-white/90">
          @error('code')<div class="mt-2 text-sm text-red-600">{{ $message }}</div>@enderror
        </div>
        <button type="submit" class="flex w-full items-center justify-center rounded-lg bg-brand-500 px-4 py-3 text-sm font-medium text-white hover:bg-brand-600">Turn on two-step sign-in</button>
      </form>
      <form method="POST" action="{{ route('logout') }}" class="mt-3">@csrf<button type="submit" class="w-full text-sm text-gray-500 hover:text-gray-700">Log out</button></form>
    @endif
  </div>
</div>
@endsection
