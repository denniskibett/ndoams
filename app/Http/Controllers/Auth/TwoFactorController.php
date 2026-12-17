<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\TwoFactor;
use Illuminate\Http\Request;

/** Staff two-step sign-in (App\Support\TwoFactor): set up the authenticator app, enter a code, reset a colleague's. */
class TwoFactorController extends Controller
{
    public function setup(Request $request)
    {
        $user = $request->user();
        if (TwoFactor::enabled($user)) {
            return redirect()->route('two-factor.challenge');
        }
        $secret = $request->session()->get('two_factor_setup') ?? tap(TwoFactor::newSecret(), fn ($s) => $request->session()->put('two_factor_setup', $s));

        return view('auth.two-factor-setup', ['secret' => $secret, 'qr' => TwoFactor::qrSvg(TwoFactor::uri($user, $secret)), 'codes' => null]);
    }

    public function confirm(Request $request)
    {
        $request->validate(['code' => 'required|string|max:12']);
        $secret = $request->session()->get('two_factor_setup');
        if (! $secret || ! TwoFactor::verifyCode($secret, $request->input('code'))) {
            TwoFactor::log('setup.wrong', $request->user());

            return back()->withErrors(['code' => 'That code is not right. Check the time on your phone is automatic, then try the newest code.']);
        }
        $codes = TwoFactor::confirm($request->user(), $secret);
        $request->session()->forget('two_factor_setup');
        $request->session()->put(TwoFactor::SESSION, now()->timestamp);

        return view('auth.two-factor-setup', ['secret' => null, 'qr' => null, 'codes' => $codes]);
    }

    public function challenge(Request $request)
    {
        if (! TwoFactor::enabled($request->user())) {
            return redirect()->route('two-factor.setup');
        }

        return view('auth.two-factor-challenge');
    }

    public function verify(Request $request)
    {
        $request->validate(['code' => 'required|string|max:20']);
        if (! TwoFactor::check($request->user(), $request->input('code'))) {
            return back()->withErrors(['code' => 'That code is not right. Try the newest code from your app.']);
        }
        $request->session()->regenerate();
        $request->session()->put(TwoFactor::SESSION, now()->timestamp);

        return redirect()->intended(route('dashboard'));
    }

    /** Lost the phone: a code to their email. */
    public function send(Request $request)
    {
        $where = TwoFactor::sendCode($request->user());
        if (! $where) {
            return back()->withErrors(['code' => 'There is no email on your account. Ask an admin to reset your two-step sign-in.']);
        }

        return back()->with('status', 'We sent a code to '.$where.'. It expires in '.TwoFactor::SENT_TTL_MINUTES.' minutes.');
    }

    /** An admin resets a colleague's two-step sign-in (lost phone and recovery codes). Never their own. */
    public function reset(Request $request, User $user)
    {
        abort_unless($request->user()->isAdmin(), 403);
        abort_if($user->is($request->user()), 403, 'Another admin resets yours.');
        TwoFactor::reset($user, $request->user());

        return back()->with('success', $user->name.' sets up two-step sign-in again at their next sign-in.');
    }
}
