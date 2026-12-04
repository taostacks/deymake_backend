<?php

namespace App\Http\Controllers\Api;

use App\Contracts\SmsSender;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\RegisterWithPhoneRequest;
use App\Http\Requests\Auth\SendPhoneCodeRequest;
use App\Http\Requests\Auth\VerifyPhoneCodeRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Notifications\SendEmailVerificationCode;
use App\Notifications\SendPasswordResetLink;
use App\Support\Username;
use App\Support\UserDefaults;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use RuntimeException;
use Throwable;

/**
 * Authentication controller.
 *
 * Handles the full auth surface: registration (email + phone), login,
 * email/phone verification codes, password reset, and the current-user
 * (me) endpoint. Issues Sanctum tokens for subsequent API calls.
 *
 * Routes: POST /auth/register, /auth/login, /auth/logout, /auth/verify-*,
 * /auth/password/*, GET /me (see routes/api.php).
 * Frontend consumers: pages/Login.jsx, SignUp.jsx, VerifyEmail.jsx,
 * ForgotPassword.jsx; context/AuthContext.jsx orchestrates the session.
 * Related: User model, UserResource, SmsSender contract.
 * See PROJECT_OVERVIEW.md §3.1 for the full data-flow map.
 */
class AuthController extends Controller
{
    private const OAUTH_PROVIDERS = ['google', 'facebook'];

    private const VERIFICATION_CODE_TTL_MINUTES = 10;

    private const LOGIN_MAX_ATTEMPTS = 6;

    private const LOGIN_DECAY_SECONDS = 60;

    private const PHONE_LOGIN_MAX_ATTEMPTS = 5;

    private const PHONE_LOGIN_DECAY_SECONDS = 60;

    public function register(RegisterRequest $request): JsonResponse
    {
        $attributes = [
            'name' => $request->string('fullName')->toString(),
            'username' => Username::normalize(
                $request->string('username')->toString(),
                Str::before($request->string('email')->toString(), '@'),
            ),
            'email' => $request->string('email')->toString(),
            'password' => $request->string('password')->toString(),
            'preferences' => UserDefaults::preferences(),
            'is_online' => false,
        ];

        if ($request->filled('dateOfBirth')) {
            $attributes['date_of_birth'] = $request->date('dateOfBirth');
        }

        $user = User::create($attributes);

        $this->issueVerificationCode($user);

        return $this->verificationRequiredResponse($user, __('messages.auth.verification_code_sent'), 201);
    }

    public function sendPhoneCode(SendPhoneCodeRequest $request, SmsSender $sms): JsonResponse
    {
        $phone = $request->string('phone')->toString();

        $this->issuePhoneCode($phone, 'signup', $sms, 'messages.auth.phone_code_sms_message');

        return response()->json([
            'message' => __('messages.auth.phone_code_sent'),
            'data' => [
                'phone' => $phone,
                'expiresInMinutes' => self::VERIFICATION_CODE_TTL_MINUTES,
            ],
        ]);
    }

    public function sendPhoneLoginCode(SendPhoneCodeRequest $request, SmsSender $sms): JsonResponse
    {
        $phone = $request->string('phone')->toString();
        $ipKey = 'phone-login:ip:'.$request->ip();
        $phoneKey = 'phone-login:phone:'.$phone;

        if ($response = $this->rateLimitedResponse($ipKey, self::PHONE_LOGIN_MAX_ATTEMPTS)) {
            return $response;
        }
        if ($response = $this->rateLimitedResponse($phoneKey, self::PHONE_LOGIN_MAX_ATTEMPTS)) {
            return $response;
        }

        RateLimiter::hit($ipKey, self::PHONE_LOGIN_DECAY_SECONDS);
        RateLimiter::hit($phoneKey, self::PHONE_LOGIN_DECAY_SECONDS);

        $user = User::query()->where('phone', $phone)->first();

        if ($user) {
            if ($user->isBlocked()) {
                return $this->blockedAccountResponse($user);
            }

            $this->issuePhoneCode($phone, 'login', $sms, 'messages.auth.phone_login_code_sms_message');
        }

        return response()->json([
            'message' => __('messages.auth.phone_login_code_sent'),
            'data' => [
                'phone' => $phone,
                'expiresInMinutes' => self::VERIFICATION_CODE_TTL_MINUTES,
            ],
        ]);
    }

    public function loginWithPhone(VerifyPhoneCodeRequest $request): JsonResponse
    {
        $phone = $request->string('phone')->toString();
        $code = $request->string('code')->toString();
        $ipKey = 'phone-login-verify:ip:'.$request->ip();
        $phoneKey = 'phone-login-verify:phone:'.$phone;

        if ($response = $this->rateLimitedResponse($ipKey, self::LOGIN_MAX_ATTEMPTS)) {
            return $response;
        }
        if ($response = $this->rateLimitedResponse($phoneKey, self::LOGIN_MAX_ATTEMPTS)) {
            return $response;
        }

        $user = User::query()->where('phone', $phone)->first();

        if (! $user || ! $this->phoneCodeIsValid($phone, $code, 'login')) {
            RateLimiter::hit($ipKey, self::LOGIN_DECAY_SECONDS);
            RateLimiter::hit($phoneKey, self::LOGIN_DECAY_SECONDS);

            return response()->json([
                'message' => __('messages.auth.phone_login_code_invalid'),
                'errors' => [
                    'code' => [__('messages.auth.phone_login_code_invalid')],
                    'reason' => ['invalid_code'],
                ],
            ], 422);
        }

        if ($user->isBlocked()) {
            return $this->blockedAccountResponse($user);
        }

        RateLimiter::clear($ipKey);
        RateLimiter::clear($phoneKey);

        DB::table('phone_verification_codes')
            ->where('phone', $phone)
            ->where('purpose', 'login')
            ->delete();

        $user->forceFill([
            'phone_verified_at' => $user->phone_verified_at ?? now(),
            'is_online' => true,
            'last_active_at' => now(),
        ])->save();

        return $this->authenticatedResponse($user, __('messages.auth.login_success'));
    }

    public function verifyPhoneCode(VerifyPhoneCodeRequest $request): JsonResponse
    {
        $phone = $request->string('phone')->toString();
        $code = $request->string('code')->toString();

        if (! $this->phoneCodeIsValid($phone, $code, 'signup')) {
            return response()->json([
                'message' => __('messages.auth.phone_code_invalid'),
                'errors' => [
                    'code' => [__('messages.auth.phone_code_invalid')],
                ],
            ], 422);
        }

        return response()->json([
            'message' => __('messages.auth.phone_verified'),
            'data' => [
                'phone' => $phone,
                'verified' => true,
            ],
        ]);
    }

    public function registerWithPhone(RegisterWithPhoneRequest $request): JsonResponse
    {
        $phone = $request->string('phone')->toString();
        $code = $request->string('code')->toString();

        if (! $this->phoneCodeIsValid($phone, $code, 'signup')) {
            return response()->json([
                'message' => __('messages.auth.phone_code_invalid'),
                'errors' => [
                    'code' => [__('messages.auth.phone_code_invalid')],
                ],
            ], 422);
        }

        $attributes = [
            'name' => $request->string('fullName')->toString(),
            'username' => Username::normalize(
                $request->string('username')->toString(),
                'user',
            ),
            'phone' => $phone,
            'country_code' => $request->filled('countryCode') ? $request->string('countryCode')->toString() : null,
            'phone_verified_at' => now(),
            'password' => $request->string('password')->toString(),
            'preferences' => UserDefaults::preferences(),
            'is_online' => true,
            'last_active_at' => now(),
        ];

        if ($request->filled('dateOfBirth')) {
            $attributes['date_of_birth'] = $request->date('dateOfBirth');
        }

        $user = User::create($attributes);

        DB::table('phone_verification_codes')
            ->where('phone', $phone)
            ->where('purpose', 'signup')
            ->delete();

        return $this->authenticatedResponse($user, __('messages.auth.registered'), 201);
    }

    private function issuePhoneCode(string $phone, string $purpose, SmsSender $sms, string $messageKey): void
    {
        $code = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);

        DB::table('phone_verification_codes')->updateOrInsert(
            ['phone' => $phone, 'purpose' => $purpose],
            [
                'code' => $code,
                'expires_at' => now()->addMinutes(self::VERIFICATION_CODE_TTL_MINUTES),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        $sms->send($phone, __($messageKey, [
            'code' => $code,
            'minutes' => self::VERIFICATION_CODE_TTL_MINUTES,
        ]));
    }

    private function phoneCodeIsValid(string $phone, string $code, string $purpose): bool
    {
        $verification = DB::table('phone_verification_codes')
            ->where('phone', $phone)
            ->where('purpose', $purpose)
            ->first();

        if (! $verification || ! hash_equals((string) $verification->code, $code)) {
            return false;
        }

        if (Carbon::parse($verification->expires_at)->isPast()) {
            DB::table('phone_verification_codes')
                ->where('phone', $phone)
                ->where('purpose', $purpose)
                ->delete();

            return false;
        }

        return true;
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $identifier = trim($request->string('identifier')->toString());
        $ipKey = 'login:ip:'.$request->ip();
        $identifierKey = 'login:id:'.Str::lower($identifier);

        if ($response = $this->rateLimitedResponse($ipKey, self::LOGIN_MAX_ATTEMPTS)) {
            return $response;
        }
        if ($response = $this->rateLimitedResponse($identifierKey, self::LOGIN_MAX_ATTEMPTS)) {
            return $response;
        }

        $user = $this->findLoginCandidate($identifier);

        if (! $user || ! Hash::check($request->string('password')->toString(), $user->password)) {
            RateLimiter::hit($ipKey, self::LOGIN_DECAY_SECONDS);
            RateLimiter::hit($identifierKey, self::LOGIN_DECAY_SECONDS);

            return response()->json([
                'message' => __('messages.auth.invalid_credentials'),
                'errors' => [
                    'identifier' => [__('messages.auth.invalid_credentials_detail')],
                    'reason' => ['invalid_credentials'],
                ],
            ], 422);
        }

        if ($user->isBlocked()) {
            return $this->blockedAccountResponse($user);
        }

        if (! $user->email_verified_at && ! $user->phone_verified_at) {
            return response()->json([
                'message' => __('messages.auth.verification_required'),
                'errors' => [
                    'reason' => ['email_not_verified'],
                    'email' => [$user->email],
                ],
            ], 403);
        }

        RateLimiter::clear($ipKey);
        RateLimiter::clear($identifierKey);

        DB::table('email_verification_codes')->where('email', $user->email)->delete();

        $user->forceFill([
            'is_online' => true,
            'last_active_at' => now(),
        ])->save();

        return $this->authenticatedResponse($user, __('messages.auth.login_success'));
    }

    private function findLoginCandidate(string $identifier): ?User
    {
        if ($identifier === '') {
            return null;
        }

        if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            return User::query()->where('email', $identifier)->first();
        }

        if (preg_match('/^\+?[0-9]{7,20}$/', $identifier)) {
            return User::query()->where('phone', $identifier)->first();
        }

        return User::query()->where('username', Username::normalize($identifier))->first();
    }

    private function rateLimitedResponse(string $key, int $maxAttempts): ?JsonResponse
    {
        if (! RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            return null;
        }

        $seconds = RateLimiter::availableIn($key);

        return response()->json([
            'message' => __('messages.auth.too_many_attempts', ['seconds' => $seconds]),
            'errors' => [
                'reason' => ['too_many_attempts'],
                'retryAfter' => [$seconds],
            ],
        ], 429)->header('Retry-After', (string) $seconds);
    }

    public function verifyEmailCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', Rule::exists('users', 'email')],
            'code' => ['required', 'string', 'size:4'],
        ]);

        $user = User::query()->where('email', $validated['email'])->firstOrFail();

        if ($user->isBlocked()) {
            return $this->blockedAccountResponse($user);
        }

        if ($user->email_verified_at) {
            return response()->json([
                'message' => __('messages.auth.already_verified'),
                'errors' => [
                    'email' => [__('messages.auth.already_verified_detail')],
                ],
            ], 422);
        }

        $verification = DB::table('email_verification_codes')
            ->where('email', $validated['email'])
            ->first();

        if (! $verification || ! hash_equals((string) $verification->code, $validated['code'])) {
            return response()->json([
                'message' => __('messages.auth.verification_code_invalid'),
                'errors' => [
                    'code' => [__('messages.auth.verification_code_invalid_detail')],
                ],
            ], 422);
        }

        if (Carbon::parse($verification->expires_at)->isPast()) {
            DB::table('email_verification_codes')->where('email', $validated['email'])->delete();

            return response()->json([
                'message' => __('messages.auth.verification_code_expired'),
                'errors' => [
                    'code' => [__('messages.auth.verification_code_expired_detail')],
                ],
            ], 422);
        }

        $user->forceFill([
            'email_verified_at' => now(),
            'is_online' => true,
            'last_active_at' => now(),
        ])->save();

        DB::table('email_verification_codes')->where('email', $validated['email'])->delete();

        return $this->authenticatedResponse($user, __('messages.auth.email_verified'));
    }

    public function resendVerificationCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', Rule::exists('users', 'email')],
        ]);

        $user = User::query()->where('email', $validated['email'])->firstOrFail();

        if ($user->email_verified_at) {
            return response()->json([
                'message' => __('messages.auth.already_verified'),
                'errors' => [
                    'email' => [__('messages.auth.already_verified_detail')],
                ],
            ], 422);
        }

        $this->issueVerificationCode($user);

        return response()->json([
            'message' => __('messages.auth.verification_code_resent'),
            'data' => [
                'email' => $user->email,
                'expiresInMinutes' => self::VERIFICATION_CODE_TTL_MINUTES,
            ],
        ]);
    }

    public function sendAccountEmailVerificationCode(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->email_verified_at) {
            return response()->json([
                'message' => __('messages.auth.already_verified'),
                'data' => [
                    'user' => new UserResource($user),
                ],
            ]);
        }

        $this->issueVerificationCode($user);

        return response()->json([
            'message' => __('messages.auth.verification_code_sent'),
            'data' => [
                'email' => $user->email,
                'expiresInMinutes' => self::VERIFICATION_CODE_TTL_MINUTES,
            ],
        ]);
    }

    public function verifyAccountEmailCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'size:4'],
        ]);

        /** @var User $user */
        $user = $request->user();
        if ($user->email_verified_at) {
            return response()->json([
                'message' => __('messages.auth.already_verified'),
                'data' => [
                    'user' => new UserResource($user),
                ],
            ]);
        }

        $verification = DB::table('email_verification_codes')
            ->where('email', $user->email)
            ->where('user_id', $user->id)
            ->first();

        if (! $verification || ! hash_equals((string) $verification->code, $validated['code'])) {
            return response()->json([
                'message' => __('messages.auth.verification_code_invalid'),
                'errors' => [
                    'code' => [__('messages.auth.verification_code_invalid_detail')],
                ],
            ], 422);
        }

        if (Carbon::parse($verification->expires_at)->isPast()) {
            DB::table('email_verification_codes')->where('email', $user->email)->delete();

            return response()->json([
                'message' => __('messages.auth.verification_code_expired'),
                'errors' => [
                    'code' => [__('messages.auth.verification_code_expired_detail')],
                ],
            ], 422);
        }

        $user->forceFill(['email_verified_at' => now()])->save();
        DB::table('email_verification_codes')->where('email', $user->email)->delete();

        return response()->json([
            'message' => __('messages.auth.email_verified'),
            'data' => [
                'user' => new UserResource($user->fresh()),
            ],
        ]);
    }

    public function sendAccountPhoneVerificationCode(Request $request, SmsSender $sms): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $phone = trim((string) $user->phone);

        if ($phone === '') {
            return response()->json([
                'message' => __('validation.required', ['attribute' => 'phone']),
                'errors' => [
                    'phone' => [__('validation.required', ['attribute' => 'phone'])],
                ],
            ], 422);
        }

        if ($user->phone_verified_at) {
            return response()->json([
                'message' => __('messages.auth.already_verified'),
                'data' => [
                    'user' => new UserResource($user),
                ],
            ]);
        }

        $this->issuePhoneCode($phone, 'account_verification', $sms, 'messages.auth.phone_code_sms_message');

        return response()->json([
            'message' => __('messages.auth.phone_code_sent'),
            'data' => [
                'phone' => $phone,
                'expiresInMinutes' => self::VERIFICATION_CODE_TTL_MINUTES,
            ],
        ]);
    }

    public function verifyAccountPhoneCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'size:4'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $phone = trim((string) $user->phone);
        if ($phone === '') {
            return response()->json([
                'message' => __('validation.required', ['attribute' => 'phone']),
                'errors' => [
                    'phone' => [__('validation.required', ['attribute' => 'phone'])],
                ],
            ], 422);
        }

        if ($user->phone_verified_at) {
            return response()->json([
                'message' => __('messages.auth.already_verified'),
                'data' => [
                    'user' => new UserResource($user),
                ],
            ]);
        }

        if (! $this->phoneCodeIsValid($phone, $validated['code'], 'account_verification')) {
            return response()->json([
                'message' => __('messages.auth.phone_code_invalid'),
                'errors' => [
                    'code' => [__('messages.auth.phone_code_invalid')],
                ],
            ], 422);
        }

        $user->forceFill(['phone_verified_at' => now()])->save();
        DB::table('phone_verification_codes')
            ->where('phone', $phone)
            ->where('purpose', 'account_verification')
            ->delete();

        return response()->json([
            'message' => __('messages.auth.phone_verified'),
            'data' => [
                'user' => new UserResource($user->fresh()),
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'message' => __('messages.auth.me_retrieved'),
            'data' => [
                'user' => new UserResource($request->user()),
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        $user->forceFill(['is_online' => false])->save();

        if ($user->currentAccessToken()) {
            $user->currentAccessToken()->delete();
        } else {
            $user->tokens()->delete();
        }

        return response()->json([
            'message' => __('messages.auth.logout_success'),
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $ipKey = 'forgot-password:ip:'.$request->ip();
        $emailKey = 'forgot-password:email:'.Str::lower($validated['email']);

        if ($response = $this->rateLimitedResponse($ipKey, self::PHONE_LOGIN_MAX_ATTEMPTS)) {
            return $response;
        }
        if ($response = $this->rateLimitedResponse($emailKey, self::PHONE_LOGIN_MAX_ATTEMPTS)) {
            return $response;
        }

        RateLimiter::hit($ipKey, self::PHONE_LOGIN_DECAY_SECONDS);
        RateLimiter::hit($emailKey, self::PHONE_LOGIN_DECAY_SECONDS);

        $user = User::query()->where('email', $validated['email'])->first();

        if ($user && ! $user->isBlocked()) {
            $token = Str::random(64);

            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $validated['email']],
                [
                    'token' => Hash::make($token),
                    'created_at' => now(),
                ]
            );

            Notification::locale(app()->getLocale())
                ->send($user, new SendPasswordResetLink($token, $validated['email'], 60));
        }

        return response()->json([
            'message' => __('messages.auth.password_reset_link_sent'),
            'data' => [
                'email' => $validated['email'],
                'expiresInMinutes' => 60,
            ],
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', Password::min(8)->mixedCase()->numbers()],
        ]);

        $user = User::query()->where('email', $validated['email'])->first();
        $reset = $user
            ? DB::table('password_reset_tokens')->where('email', $validated['email'])->first()
            : null;

        if (! $user || ! $reset || now()->diffInMinutes($reset->created_at) > 60 || ! Hash::check($validated['token'], $reset->token)) {
            return response()->json([
                'message' => __('messages.auth.reset_token_invalid'),
                'errors' => [
                    'token' => [__('messages.auth.reset_token_invalid_detail')],
                    'reason' => ['invalid_reset_token'],
                ],
            ], 422);
        }

        $user->forceFill(['password' => $validated['password']])->save();
        $user->tokens()->delete();

        DB::table('password_reset_tokens')->where('email', $validated['email'])->delete();

        return response()->json([
            'message' => __('messages.auth.password_reset_success'),
            'data' => [
                'user' => new UserResource($user),
            ],
        ]);
    }

    public function oauthRedirect(Request $request, string $provider): JsonResponse|RedirectResponse
    {
        abort_unless(in_array($provider, self::OAUTH_PROVIDERS, true), 404);

        if ($response = $this->ensureOauthProviderIsConfigured($request, $provider)) {
            return $response;
        }

        $state = Str::random(48);
        $returnTo = $this->resolveOauthReturnTo($request);

        Cache::put(
            $this->oauthStateCacheKey($provider, $state),
            ['return_to' => $returnTo],
            now()->addMinutes(10),
        );

        return redirect()->away($this->buildProviderAuthorizationUrl($provider, $state));
    }

    public function oauthCallback(Request $request, string $provider): JsonResponse|RedirectResponse
    {
        abort_unless(in_array($provider, self::OAUTH_PROVIDERS, true), 404);

        if ($response = $this->ensureOauthProviderIsConfigured($request, $provider)) {
            return $response;
        }

        if ($request->filled('error')) {
            return $this->oauthErrorResponse(
                $request,
                $provider,
                (string) $request->query('error_description', $request->query('error')),
            );
        }

        $state = (string) $request->query('state', '');
        $code = (string) $request->query('code', '');

        $stateData = $state !== '' ? Cache::pull($this->oauthStateCacheKey($provider, $state)) : null;

        if ($stateData === null) {
            return $this->oauthErrorResponse($request, $provider, __('messages.auth.oauth.invalid_state'));
        }

        $returnTo = is_array($stateData) ? ($stateData['return_to'] ?? null) : null;

        if ($code === '') {
            return $this->oauthErrorResponse($request, $provider, __('messages.auth.oauth.missing_code'), 422, true, $returnTo);
        }

        try {
            $token = $this->exchangeOauthCodeForAccessToken($provider, $code);
            $profile = $this->fetchOauthProfile($provider, $token['access_token']);
            $user = $this->resolveOauthUser($provider, $profile);

            if ($user->provider === $provider && (string) $user->provider_id === $profile['id']) {
                $user->forceFill([
                    'provider_token' => $token['access_token'],
                    'provider_refresh_token' => $token['refresh_token'] ?? $user->provider_refresh_token,
                ])->save();
            }

            if ($user->isBlocked()) {
                $user->tokens()->delete();

                return $this->oauthErrorResponse($request, $provider, __($user->isBanned() ? 'messages.auth.account_banned' : 'messages.auth.account_suspended'), 403, true, $returnTo);
            }

            $authToken = $this->issueSingleSessionToken($user);

            return redirect()->away($this->buildFrontendCallbackUrl($provider, [
                'token' => $authToken,
            ], $returnTo));
        } catch (Throwable $exception) {
            report($exception);

            return $this->oauthErrorResponse(
                $request,
                $provider,
                __('messages.auth.oauth.signin_failed', ['provider' => ucfirst($provider)]),
                502,
                true,
                $returnTo,
            );
        }
    }

    private function ensureOauthProviderIsConfigured(Request $request, string $provider): JsonResponse|RedirectResponse|null
    {
        $config = $this->oauthConfig($provider);

        if ($config['client_id'] !== '' && $config['client_secret'] !== '' && $config['redirect'] !== '') {
            return null;
        }

        return $this->oauthErrorResponse(
            $request,
            $provider,
            __('messages.auth.oauth.provider_not_configured', ['provider' => ucfirst($provider)]),
            503,
            false,
        );
    }

    private function oauthConfig(string $provider): array
    {
        return match ($provider) {
            'google' => [
                'client_id' => (string) config('services.google.client_id', ''),
                'client_secret' => (string) config('services.google.client_secret', ''),
                'redirect' => (string) config('services.google.redirect', ''),
                'authorize_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
                'token_url' => 'https://oauth2.googleapis.com/token',
                'profile_url' => 'https://www.googleapis.com/oauth2/v2/userinfo',
                'scope' => 'openid profile email',
            ],
            'facebook' => [
                'client_id' => (string) config('services.facebook.client_id', ''),
                'client_secret' => (string) config('services.facebook.client_secret', ''),
                'redirect' => (string) config('services.facebook.redirect', ''),
                'authorize_url' => 'https://www.facebook.com9.0/dialog/oauth',
                'token_url' => 'https://graph.facebook.com9.0/oauth/access_token',
                'profile_url' => 'https://graph.facebook.com/me',
                'scope' => 'email,public_profile',
            ],
        };
    }

    private function buildProviderAuthorizationUrl(string $provider, string $state): string
    {
        $config = $this->oauthConfig($provider);

        $query = [
            'client_id' => $config['client_id'],
            'redirect_uri' => $config['redirect'],
            'response_type' => 'code',
            'scope' => $config['scope'],
            'state' => $state,
        ];

        if ($provider === 'google') {
            $query['access_type'] = 'offline';
            $query['prompt'] = 'consent select_account';
        }

        return $config['authorize_url'].'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function exchangeOauthCodeForAccessToken(string $provider, string $code): array
    {
        $config = $this->oauthConfig($provider);

        $response = match ($provider) {
            'google' => Http::asForm()->acceptJson()->post($config['token_url'], [
                'code' => $code,
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'redirect_uri' => $config['redirect'],
                'grant_type' => 'authorization_code',
            ]),
            'facebook' => Http::acceptJson()->get($config['token_url'], [
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'redirect_uri' => $config['redirect'],
                'code' => $code,
            ]),
        };

        $payload = $response->throw()->json();
        $accessToken = $payload['access_token'] ?? null;

        if (! is_string($accessToken) || $accessToken === '') {
            throw new RuntimeException(__('messages.auth.oauth.missing_access_token'));
        }

        return [
            'access_token' => $accessToken,
            'refresh_token' => is_string($payload['refresh_token'] ?? null)
                ? $payload['refresh_token']
                : null,
        ];
    }

    private function fetchOauthProfile(string $provider, string $accessToken): array
    {
        $config = $this->oauthConfig($provider);

        $payload = match ($provider) {
            'google' => Http::withToken($accessToken)->acceptJson()->get($config['profile_url'])->throw()->json(),
            'facebook' => Http::acceptJson()->get($config['profile_url'], [
                'fields' => 'id,name,email,picture.type(large)',
                'access_token' => $accessToken,
            ])->throw()->json(),
        };

        $providerId = (string) ($payload['id'] ?? '');
        $email = trim((string) ($payload['email'] ?? ''));

        if ($providerId === '') {
            throw new RuntimeException(__('messages.auth.oauth.missing_user_id'));
        }

        if ($email === '') {
            throw new RuntimeException(__('messages.auth.oauth.missing_email'));
        }

        return [
            'id' => $providerId,
            'email' => $email,
            'name' => trim((string) ($payload['name'] ?? Str::before($email, '@'))),
            'avatar_url' => $provider === 'google'
                ? Arr::get($payload, 'picture')
                : Arr::get($payload, 'picture.data.url'),
        ];
    }

    private function resolveOauthUser(string $provider, array $profile): User
    {
        $user = User::query()
            ->where('provider', $provider)
            ->where('provider_id', $profile['id'])
            ->first();

        if (! $user) {
            $user = User::query()->where('email', $profile['email'])->first();
        }

        if (! $user) {
            return User::create([
                'name' => $profile['name'],
                'username' => $this->uniqueUsernameFor($profile['name'], $profile['email']),
                'email' => $profile['email'],
                'email_verified_at' => now(),
                'password' => Str::password(32),
                'avatar_url' => $profile['avatar_url'] ?? null,
                'preferences' => UserDefaults::preferences(),
                'is_online' => true,
                'last_active_at' => now(),
                'provider' => $provider,
                'provider_id' => $profile['id'],
            ]);
        }

        $updates = [
            'name' => $profile['name'] ?: $user->name,
            'avatar_url' => $profile['avatar_url'] ?: $user->avatar_url,
            'is_online' => true,
            'last_active_at' => now(),
            'email_verified_at' => $user->email_verified_at ?? now(),
        ];

        if (! $user->username) {
            $updates['username'] = $this->uniqueUsernameFor($profile['name'], $profile['email'], $user);
        }

        if (! $user->provider || $user->provider === $provider) {
            $updates['provider'] = $provider;
            $updates['provider_id'] = $profile['id'];
        }

        $user->forceFill($updates)->save();

        return $user;
    }

    private function oauthErrorResponse(
        Request $request,
        string $provider,
        string $message,
        int $status = 422,
        bool $configured = true,
        ?string $returnTo = null,
    ): JsonResponse|RedirectResponse {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'data' => [
                    'provider' => $provider,
                    'configured' => $configured,
                ],
            ], $status);
        }

        return redirect()->away($this->buildFrontendCallbackUrl($provider, [
            'error' => $message,
        ], $returnTo));
    }

    private function buildFrontendCallbackUrl(string $provider, array $fragment = [], ?string $baseOverride = null): string
    {
        $base = $baseOverride !== null && $baseOverride !== ''
            ? $baseOverride
            : (string) config('app.frontend_url', 'http://localhost:5173');
        $baseUrl = rtrim($base, '/').'/auth/callback';
        $fragmentString = http_build_query([
            'provider' => $provider,
            ...array_filter($fragment, static fn ($value) => $value !== null && $value !== ''),
        ], '', '&', PHP_QUERY_RFC3986);

        return $fragmentString === '' ? $baseUrl : $baseUrl.'#'.$fragmentString;
    }

    private function oauthStateCacheKey(string $provider, string $state): string
    {
        return 'oauth_state:'.$provider.':'.$state;
    }

    private function resolveOauthReturnTo(Request $request): ?string
    {
        $candidate = trim((string) $request->query('return_to', ''));

        if ($candidate === '') {
            return null;
        }

        $parsed = parse_url($candidate);

        if (! is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
            return null;
        }

        $origin = $parsed['scheme'].'://'.$parsed['host'].(isset($parsed['port']) ? ':'.$parsed['port'] : '');

        $allowed = collect(explode(',', (string) config('services.oauth.frontend_allowlist', '')))
            ->map(static fn ($value) => rtrim(trim((string) $value), '/'))
            ->filter()
            ->push(rtrim((string) config('app.frontend_url', ''), '/'))
            ->filter()
            ->unique()
            ->all();

        return in_array($origin, $allowed, true) ? $origin : null;
    }

    private function uniqueUsernameFor(string $name, string $email, ?User $ignoreUser = null): string
    {
        $fallback = Str::before($email, '@');

        return Username::unique(
            $name !== '' ? $name : $fallback,
            static fn (string $candidate): bool => User::query()
                ->when($ignoreUser, fn ($query) => $query->whereKeyNot($ignoreUser->id))
                ->where('username', $candidate)
                ->exists(),
            $fallback !== '' ? $fallback : 'user',
        );
    }

    private function authenticatedResponse(User $user, string $message, int $status = 200): JsonResponse
    {
        $token = $this->issueSingleSessionToken($user);

        return response()->json([
            'message' => $message,
            'data' => [
                'user' => new UserResource($user),
                'token' => $token,
                'tokenType' => 'Bearer',
            ],
        ], $status);
    }

    private function issueSingleSessionToken(User $user): string
    {
        return DB::transaction(function () use ($user): string {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $lockedUser->tokens()->where('name', 'auth_token')->delete();

            return $lockedUser->createToken('auth_token')->plainTextToken;
        });
    }

    private function verificationRequiredResponse(User $user, string $message, int $status = 202): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'data' => [
                'user' => new UserResource($user),
                'verification' => [
                    'required' => true,
                    'email' => $user->email,
                    'expiresInMinutes' => self::VERIFICATION_CODE_TTL_MINUTES,
                ],
            ],
        ], $status);
    }

    private function blockedAccountResponse(?User $user = null): JsonResponse
    {
        $banned = $user?->isBanned() ?? false;

        return response()->json([
            'message' => __($banned ? 'messages.auth.account_banned' : 'messages.auth.account_suspended'),
            'errors' => [
                'account' => [__($banned ? 'messages.auth.account_banned_detail' : 'messages.auth.account_suspended_detail')],
                'reason' => [$banned ? 'account_banned' : 'account_suspended'],
            ],
        ], 403);
    }

    private function issueVerificationCode(User $user): void
    {
        $code = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);

        DB::table('email_verification_codes')->updateOrInsert(
            ['email' => $user->email],
            [
                'user_id' => $user->id,
                'code' => $code,
                'expires_at' => now()->addMinutes(self::VERIFICATION_CODE_TTL_MINUTES),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        Notification::locale(app()->getLocale())
            ->send($user, new SendEmailVerificationCode($code, self::VERIFICATION_CODE_TTL_MINUTES));
    }
}