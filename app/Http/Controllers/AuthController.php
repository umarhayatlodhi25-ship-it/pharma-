<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\FirebaseIdentityService;
use App\Services\FirebaseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function showLogin()
    {
        return view('auth.login');
    }

    /**
     * Get redirect path based on user role.
     */
    public function redirectForUser(User $user): string
    {
        return match ($user->role) {
            'doctor' => '/doctor-portal/dashboard',
            'cashier' => '/pos',
            'hospital' => '/opd/tokens',
            default => '/dashboard',
        };
    }

    /**
     * Local offline-capable authentication (no Firebase or internet dependency).
     */
    public function login(Request $request)
    {
        $request->merge([
            'email' => strtolower(trim((string) $request->input('email'))),
        ]);

        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $email = $request->input('email');
        $password = $request->input('password');
        $remember = $request->boolean('remember');

        $throttleKey = Str::transliterate('login|' . $email . '|' . $request->ip());
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            return back()->withInput($request->only('email', 'remember'))->withErrors([
                'email' => "Too many login attempts. Please wait {$seconds} seconds before retrying.",
            ]);
        }

        $credentials = [
            'email' => $email,
            'password' => $password,
        ];

        if (Auth::attempt($credentials, $remember)) {
            RateLimiter::clear($throttleKey);
            $user = Auth::user();

            if ($user->status === 'pending_approval') {
                Auth::logout();
                return redirect()->route('doctor.pending-approval')
                    ->with('info', 'Your doctor portal registration request is pending administrator review and approval.');
            }
            if ($user->status === 'rejected' || $user->status === 'suspended') {
                Auth::logout();
                return back()->withInput($request->only('email', 'remember'))->withErrors([
                    'email' => 'Your account is currently suspended or rejected. Please contact the administrator.',
                ]);
            }

            if ($request->hasSession()) {
                $request->session()->regenerate();
            }

            return redirect($this->redirectForUser($user));
        }

        RateLimiter::hit($throttleKey, 60);

        return back()->withInput($request->only('email', 'remember'))->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ]);
    }

    public function showRegister()
    {
        return view('auth.register');
    }

    /**
     * Public registration strictly restricted to non-privileged 'cashier' role.
     * Administrator, Pharmacist, and other privileged accounts must be created by an Admin.
     */
    public function register(Request $request)
    {
        $request->merge([
            'email' => strtolower(trim((string) $request->input('email'))),
        ]);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8',
            'role' => 'nullable|in:cashier',
        ]);

        $user = User::create([
            'name' => trim($request->name),
            'email' => $request->email,
            'password' => $request->password,
            'role' => 'cashier',
            'status' => 'active',
        ]);

        Auth::login($user);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return redirect($this->redirectForUser($user));
    }

    /**
     * Firebase Google Auth Login — strictly verifies Firebase ID Token server-side
     * and NEVER auto-provisions administrator accounts.
     */
    public function firebaseLogin(Request $request, FirebaseIdentityService $identityService)
    {
        if (!config('firebase.auth_enabled', false)) {
            return response()->json([
                'success' => false,
                'message' => 'Firebase authentication is currently disabled.',
            ], 503);
        }

        $request->validate([
            'id_token' => 'required|string',
        ]);

        $claims = FirebaseService::verifyIdToken((string) $request->input('id_token'));
        if (!$claims || empty($claims['email'])) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired Firebase authentication token.',
            ], 401);
        }

        $resolution = $identityService->resolveOrBindUser($claims);
        if (!$resolution['ok']) {
            return response()->json([
                'success' => false,
                'message' => $resolution['message'] ?? 'Firebase identity resolution failed.',
            ], $resolution['status']);
        }

        $user = $resolution['user'];
        Auth::login($user);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return response()->json([
            'success' => true,
            'redirect' => $this->redirectForUser($user),
        ]);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect('/login');
    }

    public function showForgotPassword()
    {
        return view('auth.forgot-password');
    }

    /**
     * Generate a secure, time-limited password reset token without leaking account existence
     * or granting unauthenticated access to reset forms.
     */
    public function processForgotPassword(Request $request)
    {
        $request->merge([
            'email' => strtolower(trim((string) $request->input('email'))),
        ]);

        $request->validate([
            'email' => 'required|email',
        ]);

        $throttleKey = Str::transliterate('forgot-pw|' . $request->email . '|' . $request->ip());
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            return back()->withErrors([
                'email' => "Too many password reset requests. Please wait {$seconds} seconds.",
            ]);
        }
        RateLimiter::hit($throttleKey, 60);

        $user = User::where('email', $request->email)->first();
        if ($user) {
            $plainToken = Str::random(64);
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $user->email],
                [
                    'token' => Hash::make($plainToken),
                    'created_at' => now(),
                ]
            );
            // In offline LAN deployments without SMTP, an Administrator issues/resets passwords
            // or delivers the generated token out-of-band. Never expose the token in HTTP redirects.
        }

        return back()->with(
            'status',
            'If an account exists for that email, a password reset request has been recorded. For offline LAN deployments, contact your system administrator to reset your password.'
        );
    }

    public function showResetPassword(Request $request, $email = null)
    {
        $email = $email ?: $request->query('email');
        $token = $request->query('token');
        return view('auth.reset-password', compact('email', 'token'));
    }

    /**
     * Process Password Reset — requires a valid, unexpired token from password_reset_tokens.
     */
    public function processResetPassword(Request $request)
    {
        $request->merge([
            'email' => strtolower(trim((string) $request->input('email'))),
        ]);

        $request->validate([
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $record = DB::table('password_reset_tokens')
            ->where('email', $request->email)
            ->first();

        if (!$record || !Hash::check((string) $request->token, (string) $record->token)) {
            return back()->withErrors([
                'token' => 'Invalid or expired password reset token.',
            ])->withInput($request->only('email'));
        }

        // Enforce 60-minute token expiration
        if (now()->diffInMinutes($record->created_at) > 60) {
            DB::table('password_reset_tokens')->where('email', $request->email)->delete();
            return back()->withErrors([
                'token' => 'This password reset token has expired. Please request a new one.',
            ])->withInput($request->only('email'));
        }

        $user = User::where('email', $request->email)->first();
        if (!$user) {
            return back()->withErrors([
                'email' => 'Unable to reset password for this account.',
            ])->withInput($request->only('email'));
        }

        $user->password = $request->password;
        $user->save();

        DB::table('password_reset_tokens')->where('email', $request->email)->delete();

        return redirect()->route('login')->with('message', 'Password updated successfully! Please login with your new password.');
    }

    /**
     * Get current user's active role (for real-time status check).
     */
    public function userRoleStatus()
    {
        if (!Auth::check()) {
            return response()->json(['authenticated' => false], 401);
        }

        $user = Auth::user()->fresh();

        return response()->json([
            'authenticated' => true,
            'role' => $user->role ?? 'user',
            'redirect' => $this->redirectForUser($user),
        ]);
    }
}
