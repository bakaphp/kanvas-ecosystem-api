<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Mutations\Auth;

use App\GraphQL\Concerns\LimitsPasswordResets;
use App\GraphQL\Concerns\RunsOncePerRequest;
use Baka\Support\IPInfo;
use Baka\Validations\PasswordValidation;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Database\Eloquent\ModelNotFoundException as EloquentModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException as LaravelValidationException;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Actions\RegisterUsersAction;
use Kanvas\Auth\Actions\SocialLoginAction;
use Kanvas\Auth\DataTransferObject\LoginInput;
use Kanvas\Auth\DataTransferObject\RegisterInput;
use Kanvas\Auth\Jobs\SendPasswordResetCodeJob;
use Kanvas\Auth\Services\AuthenticationService;
use Kanvas\Auth\Services\EmailVerification;
use Kanvas\Auth\Services\ForgotPassword as ForgotPasswordService;
use Kanvas\Auth\Services\PasswordResetCode;
use Kanvas\Auth\Socialite\SocialManager;
use Kanvas\Auth\Traits\AuthTrait;
use Kanvas\Auth\Traits\TokenTrait;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Enums\AppEnums;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Sessions\Models\Sessions;
use Kanvas\Users\Actions\SwitchCompanyBranchAction;
use Kanvas\Users\Enums\UserConfigEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use Throwable;

class AuthManagementMutation
{
    use TokenTrait;
    use AuthTrait;
    use LimitsPasswordResets;
    use RunsOncePerRequest;

    private const int RESET_EMAILS_PER_HOUR = 5;
    private const int RESET_CODE_SENDS_PER_HOUR = 5;
    private const int RESET_CODE_CHECKS_PER_HOUR = 25;
    // A whole office can share one IP.
    private const int RESET_CODE_SENDS_PER_HOUR_AND_IP = 30;
    private const int RESET_CODE_CHECKS_PER_HOUR_AND_IP = 100;

    public function loginMutation(
        mixed $rootValue,
        array $request,
        ?GraphQLContext $context = null,
        ?ResolveInfo $resolveInfo = null
    ): array {
        $this->assertFirstCallInRequest('login');

        $app = app(Apps::class);
        $email = $request['data']['email'];
        $password = $request['data']['password'];
        $deviceId = $request['data']['device_id'] ?? null;
        $request = request();

        $user = $this->login(
            LoginInput::from([
                'email' => $email,
                'password' => $password,
                'ip' => IPInfo::getClientIp($request),
                'deviceId' => $deviceId,
            ])
        );

        //$userApp = $user->getAppProfile($app);
        $logLogin = $app->get('log_login_attempts');
        if ($logLogin) {
            Log::info('auth.2fa_login_triggered', [
                'user_id' => $user->getId(),
                'email' => $email,
                'app_id' => $app->getId(),
                'app_name' => $app->name,
                'ip' => IPInfo::getClientIp($request),
                'device_id' => $deviceId,
                'user_agent' => $request->userAgent(),
            ]);
        }

        return $user->createToken(
            name: AppEnums::DEFAULT_APP_JWT_TOKEN_NAME->getValue(),
            deviceId: $deviceId
        )->toArray();
    }

    /**
     * Logout from the current JWT token
     */
    public function logout(mixed $rootValue, array $request): bool
    {
        $session = new Sessions();
        $app = app(Apps::class);
        $user = auth()->user();
        $userApp = $user->getAppProfile($app);

        //if the user has 2fa enabled and the 30 days validation is not enabled
        if (! $user->get(UserConfigEnum::TWO_FACTOR_AUTH_30_DAYS->value) && $userApp->phone_verified_at) {
            $userApp->phone_verified_at = null;
            $userApp->save();
        }

        return $session->end(
            $user,
            $app,
            auth()->getRequestJwtToken()->claims()->get('sessionId')
        );
    }

    /**
     * Logout from all devices
     */
    public function logoutFromAllDevices(mixed $rootValue, array $request): bool
    {
        $session = new Sessions();

        return $session->end(
            auth()->user(),
            app(Apps::class)
        );
    }

    public function register(
        mixed $rootValue,
        array $request,
        ?GraphQLContext $context = null,
        ?ResolveInfo $resolveInfo = null
    ): array {
        $this->assertFirstCallInRequest('register');

        $app = app(Apps::class);

        $this->enforceRegistrationRateLimit($app);

        Validator::make(
            $request['data'],
            [
                'password' => [
                    'required',
                    'confirmed',
                    Password::min(8),
                ],
            ]
        )->validate();
        PasswordValidation::validateArray($request['data'], $app);

        $branch = AuthenticationService::getAppDefaultAssignCompanyBranch($app);
        $data = RegisterInput::fromArray($request['data'], $branch);
        $user = new RegisterUsersAction($data, $app);
        $user->enableExtraValidation();
        $user->enableEmailSpamProtection();
        $request = request();

        $registeredUser = $user->execute();
        $tokenResponse = EmailVerification::isRequiredFor($app)
            ? null
            : $registeredUser->createToken(AppEnums::DEFAULT_APP_JWT_TOKEN_NAME->getValue())->toArray();

        return [
            'user' => $registeredUser,
            'token' => $tokenResponse,
        ];
    }

    public function refreshToken(mixed $rootValue, array $req): array
    {
        $token = $this->decodeToken($req['refresh_token']);

        if (! $this->validateJwtToken($token)) {
            throw new AuthorizationException('Invalid Token');
        }

        if ($token->isExpired(now())) {
            throw new AuthorizationException('Token Expired');
        }

        $app = app(Apps::class);
        $user = Sessions::getById($token->claims()->get('sessionId'), $app)->user;

        if (! $user) {
            throw new AuthorizationException('Invalid Token');
        }

        AuthenticationService::ensureCanAuthenticate($user->getAppProfile($app), $app);

        return $user->createToken(AppEnums::DEFAULT_APP_JWT_TOKEN_NAME->getValue())->toArray();
    }

    /**
     * switchCompanyBranch
     */
    public function switchCompanyBranch(mixed $root, array $req): bool
    {
        return new SwitchCompanyBranchAction(
            auth()->user(),
            $req['company_branch_id']
        )->execute();
    }

    /**
     * Login with social login
     */
    public function socialLogin(mixed $root, array $req): array
    {
        $this->assertFirstCallInRequest('socialLogin');

        $data = $req['data'];
        $token = $data['token'];
        $provider = $data['provider'];
        $app = app(Apps::class);
        $user = SocialManager::getDriver($provider, $app)->getUserFromToken($token);
        $socialLogin = new SocialLoginAction($user, $provider, $app);

        $loggedUser = $socialLogin->execute();
        $tokenResponse = $loggedUser->createToken(name: AppEnums::DEFAULT_APP_JWT_TOKEN_NAME->getValue())->toArray();

        return $tokenResponse;
    }

    /**
     * @throws \Exception
     */
    public function forgot(
        mixed $rootValue,
        array $request,
        ?GraphQLContext $context = null,
        ?ResolveInfo $resolveInfo = null
    ): bool {
        $this->assertFirstCallInRequest('forgotPassword');

        $user = new ForgotPasswordService();
        $app = app(Apps::class);
        $companyBranch = AuthenticationService::getAppDefaultAssignCompanyBranch($app) ?? app(CompaniesBranches::class);

        if (! $this->mayEmailReset($app, $request['data']['email'])) {
            return true;
        }

        try {
            $user->forgot($request['data']['email'])->fireWorkflow(
                WorkflowEnum::REQUEST_FORGOT_PASSWORD->value,
                true,
                [
                    'app' => $app,
                    'profile' => $user,
                    'company' => $companyBranch?->company,
                ]
            );
        } catch (EloquentModelNotFoundException | ModelNotFoundException) {
            // Same answer as a known email, so the form doesn't say who has an account.
        } catch (Throwable $e) {
            report($e);
        }

        return true;
    }

    /**
     * Reset user password.
     */
    public function reset(
        mixed $rootValue,
        array $request,
        ?GraphQLContext $context = null,
        ?ResolveInfo $resolveInfo = null
    ): bool {
        $this->assertFirstCallInRequest('resetPassword');

        $user = new ForgotPasswordService();

        $user->reset($request['data']['new_password'], $request['data']['hash_key']);

        return true;
    }

    /**
     * True whether or not the account exists or the option is one of its own.
     */
    public function requestResetCode(mixed $rootValue, array $request): bool
    {
        $this->assertFirstCallInRequest('requestPasswordResetCode');

        $app = app(Apps::class);
        $identifier = $request['data']['identifier'];

        $this->limitPasswordReset(
            app: $app,
            action: 'send',
            identifier: $identifier,
            perAccount: self::RESET_CODE_SENDS_PER_HOUR,
            perIp: self::RESET_CODE_SENDS_PER_HOUR_AND_IP
        );

        SendPasswordResetCodeJob::dispatch($app, $identifier, $request['data']['option_id']);

        return true;
    }

    /**
     * Returns the hash_key resetPassword takes.
     */
    public function verifyResetCode(mixed $rootValue, array $request): string
    {
        $this->assertFirstCallInRequest('verifyPasswordResetCode');

        $app = app(Apps::class);
        $identifier = $request['data']['identifier'];

        $this->limitPasswordReset(
            app: $app,
            action: 'check',
            identifier: $identifier,
            perAccount: self::RESET_CODE_CHECKS_PER_HOUR,
            perIp: self::RESET_CODE_CHECKS_PER_HOUR_AND_IP
        );

        return app(PasswordResetCode::class, ['app' => $app])->verify($identifier, $request['data']['code']);
    }

    public function verifyEmail(mixed $rootValue, array $request): bool
    {
        $app = app(Apps::class);

        return new EmailVerification($app)->verify($request['token']);
    }

    public function resendVerificationEmail(mixed $rootValue, array $request): bool
    {
        $user = auth()->user();
        $app = app(Apps::class);

        $rateLimitKey = 'email-verification-resend:' . $app->getId() . ':' . $user->getId();
        $maxAttempts = 4;
        $decaySeconds = 28800;

        if (RateLimiter::tooManyAttempts($rateLimitKey, $maxAttempts)) {
            throw new ValidationException('Too many verification requests. Please try again later.');
        }

        RateLimiter::hit($rateLimitKey, $decaySeconds);

        return new EmailVerification($app)->send($user);
    }

    /**
     * False once an address had its reset emails for the hour, known or not.
     */
    protected function mayEmailReset(Apps $app, string $email): bool
    {
        return RateLimiter::attempt(
            'password_reset_email:' . $app->getId() . ':' . sha1(strtolower(trim($email))),
            self::RESET_EMAILS_PER_HOUR,
            static fn (): bool => true,
            3600
        );
    }

    protected function enforceRegistrationRateLimit(Apps $app): void
    {
        $ip = IPInfo::getClientIp();
        $key = 'register_attempt:' . $app->getId() . ':' . $ip;
        $maxAttempts = (int) ($app->get(AppSettingsEnums::REGISTRATION_RATE_LIMIT->getValue()) ?: 10);

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($key);

            Log::warning('auth.registration_rate_limit_exceeded', [
                'app_id' => $app->getId(),
                'app_name' => $app->name,
                'ip' => $ip,
                'max_attempts' => $maxAttempts,
                'user_agent' => request()->userAgent(),
            ]);

            throw LaravelValidationException::withMessages([
                'email' => ["Too many registration attempts. Please try again in {$seconds} seconds."],
            ]);
        }

        RateLimiter::hit($key, 60);
    }
}
