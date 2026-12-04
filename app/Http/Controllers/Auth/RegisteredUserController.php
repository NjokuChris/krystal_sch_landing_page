<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /**
     * Show the registration page.
     */
    public function create(Request $request): Response
    {
        $plan = (string) $request->query('plan', '');
        $selectedPlan = in_array($plan, ['standard', 'premium', 'enterprise'], true) ? $plan : null;

        return Inertia::render('auth/register', [
            'selectedPlan' => $selectedPlan,
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email|max:255|unique:'.User::class,
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'plan' => ['nullable', 'string', 'in:standard,premium,enterprise'],
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        event(new Registered($user));

        Auth::login($user);
        $request->session()->regenerate();

        ActivityLog::record(
            event: 'register',
            description: "{$user->name} created a new account.",
            userId: $user->id,
            subjectType: User::class,
            subjectId: $user->id,
        );

        $selectedPlan = $request->input('plan');

        return redirect()->route(
            'organisation.create',
            $selectedPlan ? ['plan' => $selectedPlan] : []
        )->with('status', 'Account created! Complete your school setup below.');
    }
}
