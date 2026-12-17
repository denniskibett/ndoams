{{-- Staff two-step sign-in (App\Support\TwoFactor): a code from the authenticator app, a code sent by email, or a recovery code. --}}
@extends('layouts.guest')

@section('content')
<div class="flex min-h-screen w-full items-center justify-center bg-white p-6 dark:bg-gray-900">
  <div class="w-full max-w-md">
    <h1 class="mb-2 text-xl font-semibold text-gray-800 dark:text-white/90">Enter your code</h1>
    <p class="mb-6 text-sm text-gray-500 dark:text-gray-400">Open your authenticator app and enter the 6-digit code for this site.</p>
    @if (session('status'))
      <p class="mb-5 rounded-lg bg-green-50 px-4 py-3 text-sm text-green-700" role="status">{{ session('status') }}</p>
    @endif
    <form method="POST" action="{{ route('two-factor.verify') }}" class="space-y-4">
      @csrf
      <div>
        <label for="code" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400">Code</label>
        <input id="code" name="code" type="text" autocomplete="one-time-code" maxlength="20" required autofocus
               class="h-12 w-full rounded-lg border border-gray-300 bg-transparent px-4 text-center text-xl tracking-[0.3em] text-gray-800 focus:outline-none focus:ring focus:ring-brand-500/10 dark:border-gray-700 dark:text-white/90">
        @error('code')<div class="mt-2 text-sm text-red-600">{{ $message }}</div>@enderror
        <p class="mt-1.5 text-xs text-gray-500">No phone? Use one of your recovery codes, or have a code emailed to you.</p>
      </div>
      <button type="submit" class="flex w-full items-center justify-center rounded-lg bg-brand-500 px-4 py-3 text-sm font-medium text-white hover:bg-brand-600">Continue</button>
    </form>
    <div class="mt-3 space-y-1">
      <form method="POST" action="{{ route('two-factor.send') }}">@csrf<button type="submit" class="w-full py-2 text-sm font-medium text-brand-500 hover:text-brand-600">Email me a code instead</button></form>
      <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit" class="w-full py-2 text-sm text-gray-500 hover:text-gray-700">Log out</button></form>
    </div>
  </div>
</div>
@endsection
