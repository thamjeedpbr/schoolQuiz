<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\RegisterStudent;
use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

final class AuthController extends BaseController
{
    private const RELATIONS = ['grade', 'school.district', 'examCategory', 'profile'];

    public function register(RegisterRequest $request, RegisterStudent $register): JsonResponse
    {
        ['user' => $user, 'token' => $token] = $register(
            $request->validated(),
            $request->string('device_name', 'app')->value(),
        );

        return $this->created([
            'token' => $token,
            'user' => new UserResource($user->load(self::RELATIONS)),
        ], 'Registration successful.');
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::findByLogin($request->string('login')->value());

        if ($user === null || ! Hash::check($request->string('password')->value(), $user->password)) {
            // Deliberately one message for both cases - it must not reveal whether
            // an account exists.
            return $this->fail('These credentials do not match our records.', 401, errorCode: 'INVALID_CREDENTIALS');
        }

        if (! $user->status->canLogIn()) {
            return $this->fail('This account is not active.', 403, errorCode: 'ACCOUNT_INACTIVE');
        }

        $user->forceFill(['last_active_at' => now()])->save();

        return $this->ok([
            'token' => $user->createToken($request->string('device_name', 'app')->value())->plainTextToken,
            'user' => new UserResource($user->load(self::RELATIONS)),
        ], 'Login successful.');
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return $this->ok(null, 'Logged out.');
    }

    public function me(Request $request): JsonResponse
    {
        return $this->ok(new UserResource($request->user()->load(self::RELATIONS)));
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validated();

        // Choosing an exam board explicitly locks it, so later class changes leave
        // it alone; clearing it hands the student back to automatic derivation.
        if (array_key_exists('exam_category_id', $data)) {
            $user->exam_category_locked = $data['exam_category_id'] !== null;
        }

        $user->fill($data)->save();

        return $this->ok(
            new UserResource($user->fresh(self::RELATIONS)),
            'Profile updated.',
        );
    }
}
