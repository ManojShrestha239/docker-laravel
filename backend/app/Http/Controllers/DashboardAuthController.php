<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreFcmTokenRequest;
use App\Models\User;
use App\Services\FcmService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class DashboardAuthController extends Controller
{
    /**
     * Serve the chat SPA (Bootstrap 3 + vanilla JS).
     * Auth-gated by the route group.
     */
    public function index(): View
    {
        /** @var User $user */
        $user = Auth::user();

        $user->loadMissing('chatIdentity');

        return view('chat', [
            'userName' => $user->name,
            'identityId' => $user->chatIdentity?->id,
        ]);
    }

    public function loginPage(): View
    {
        return view('login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, (bool) $request->boolean('remember'))) {
            return back()->withErrors(['email' => 'Invalid credentials.'])->withInput();
        }

        $request->session()->regenerate();

        return redirect()->intended('/');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    /**
     * Session-authenticated web-push token registration (dashboard side).
     */
    public function registerFcmToken(StoreFcmTokenRequest $request, FcmService $fcm): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $identity = $user->chatIdentity;

        if ($identity === null) {
            return response()->json(['message' => 'No chat identity yet.'], 422);
        }

        $fcm->registerToken($identity, $request->string('token')->toString(), 'web');

        return response()->json(['message' => 'Token registered.']);
    }
}
