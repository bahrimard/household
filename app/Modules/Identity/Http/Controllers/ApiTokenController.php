<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Identity\Application\Credentials;
use App\Modules\Identity\Application\Mfa\TwoFactorService;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** REST API: tukar kredensial dengan token Sanctum per perangkat. */
final class ApiTokenController
{
    public function __construct(
        private readonly Auditor $auditor,
        private readonly TwoFactorService $twoFactor,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:100'],
            'otp' => ['nullable', 'string', 'max:32'],
        ]);
        $email = mb_strtolower(trim($data['email']));
        $key = 'api-login|'.$email.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => 'Terlalu banyak percobaan.']);
        }

        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();
        $hash = $user === null ? Credentials::dummyHash() : ($user->password ?? Credentials::dummyHash());
        $valid = Hash::check($data['password'], $hash) && $user !== null && $user->password !== null && $user->status === 'active';

        if (! $valid) {
            RateLimiter::hit($key, 60);
            $this->auditor->record('auth.api_login_failed', null, 'user', $user?->id, ['email_hash' => hash('sha256', $email)], $user?->id);
            throw ValidationException::withMessages(['email' => 'Email atau kata sandi salah.']);
        }

        if ($user->hasTwoFactorEnabled()) {
            if (empty($data['otp']) || ! $this->twoFactor->verifyChallenge($user, (string) $data['otp'])) {
                RateLimiter::hit($key, 60);

                return response()->json(['message' => 'Kode OTP diperlukan atau salah.', 'otp_required' => true], 422);
            }
        }
        RateLimiter::clear($key);

        $device = Device::query()->create([
            'user_id' => $user->id, 'name' => $data['device_name'], 'platform' => 'api',
            'last_ip' => $request->ip(), 'last_seen_at' => now(),
        ]);
        $token = $user->createToken('device:'.$device->id, ['*'], now()->addDays(30));
        $user->forceFill(['last_login_at' => now()])->save();
        $this->auditor->record('auth.api_login', null, 'user', $user->id, ['device_id' => $device->id], $user->id);

        return response()->json(['token' => $token->plainTextToken, 'device_id' => $device->id, 'expires_at' => now()->addDays(30)->toIso8601String()], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Token dicabut.']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'locale' => $user->locale, 'timezone' => $user->timezone]);
    }
}
