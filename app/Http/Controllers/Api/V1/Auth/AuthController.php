<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\IssueStudentToken;
use App\Actions\RegisterStudent;
use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\StudentResource;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Account authentication.
 *
 * An account logs in; a STUDENT answers questions. Login therefore returns the
 * account with its children and a token already bound to the default student, so
 * the common case - one login, one child - needs no extra step.
 */
final class AuthController extends BaseController
{
    private const STUDENT_RELATIONS = ['students.grade', 'students.school', 'students.examCategory'];

    public function register(RegisterRequest $request, RegisterStudent $register): JsonResponse
    {
        ['user' => $user, 'student' => $student, 'token' => $token] = $register(
            $request->validated(),
            $request->string('device_name', 'app')->value(),
        );

        return $this->created([
            'token' => $token,
            'user' => new UserResource($user->load(self::STUDENT_RELATIONS)),
            'student' => new StudentResource($student),
        ], 'Registration successful.');
    }

    public function login(LoginRequest $request, IssueStudentToken $issueToken): JsonResponse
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
        $user->load(self::STUDENT_RELATIONS);

        // Bound to the default child, so a single-child account can start straight
        // away; a parent with several switches with POST /students/{id}/token.
        $student = $user->defaultStudent();

        return $this->ok([
            'token' => $issueToken($user, $student, $request->string('device_name', 'app')->value()),
            'user' => new UserResource($user),
            'student' => $student === null ? null : new StudentResource($student),
        ], 'Login successful.');
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return $this->ok(null, 'Logged out.');
    }

    public function me(Request $request): JsonResponse
    {
        return $this->ok(new UserResource($request->user()->load(self::STUDENT_RELATIONS)));
    }
}
