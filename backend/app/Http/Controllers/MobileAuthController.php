<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\MobileLoginRequest;
use App\Http\Requests\RegisterMobileUserRequest;
use App\Services\IdentityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Throwable;

class MobileAuthController extends Controller
{
    public function __construct(
        private readonly IdentityService $identities,
    ) {
    }

    /**
     * Register a mobile user, create their chat identity, and return a JWT.
     */
    public function register(RegisterMobileUserRequest $request): JsonResponse
    {
        $mobileUser = \App\Models\MobileUser::query()->create([
            'name' => $request->validated('name'),
            'email' => $request->validated('email'),
            'phone' => $request->validated('phone'),
            'password' => $request->validated('password'), // hashed by the model cast
        ]);

        // Unified identity immediately — the mobile user can chat right away.
        $this->identities->forMobileUser((int) $mobileUser->id);

        $token = Auth::guard('api')->login($mobileUser);

        return response()->json([
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => (int) config('jwt.ttl') * 60,
            'user' => [
                'id' => $mobileUser->id,
                'name' => $mobileUser->name,
                'email' => $mobileUser->email,
            ],
        ], 201);
    }

    /**
     * Login by email OR phone, return a JWT.
     */
    public function login(MobileLoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();
        $credentials = array_filter($credentials, fn (mixed $v): bool => $v !== null && $v !== '');

        if (! $token = Auth::guard('api')->attempt($credentials)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        /** @var \App\Models\MobileUser $user */
        $user = Auth::guard('api')->user();

        return response()->json([
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => (int) config('jwt.ttl') * 60,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
        ]);
    }

    public function logout(): JsonResponse
    {
        Auth::guard('api')->logout();

        return response()->json(['message' => 'Successfully logged out.']);
    }
}