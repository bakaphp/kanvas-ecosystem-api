<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter as RateLimiterFacade;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Contracts\PhoneVerificationProvider;
use Kanvas\Auth\Jobs\SendPasswordResetCodeJob;
use Kanvas\Auth\Services\PasswordResetCode;
use Kanvas\Notifications\Templates\ResetPasswordCode;
use Kanvas\Templates\Enums\EmailTemplateEnum;
use Kanvas\Templates\Models\Templates;
use Kanvas\Templates\Support\TemplateSandbox;
use Kanvas\Users\Models\Users;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

final class PasswordResetCodeTest extends TestCase
{
    private const string INVALID = 'The code is invalid or has expired.';
    private const string TOO_MANY = 'Too many requests. Please try again later.';

    private Apps $currentApp;
    private Users $user;
    private object $phones;
    private string $ip;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Sleep::fake();

        $this->currentApp = app(Apps::class);
        $this->user = $this->createUser();
        // Limits live in Redis and outlast the test, so each test is its own visitor.
        $this->ip = 'test-' . uniqid('', true);
        $this->phones = $this->fakePhones();
        $this->app->instance(PhoneVerificationProvider::class, $this->phones);
        Auth::forgetGuards();
    }

    public function testAnEmailedCodeOpensTheExistingReset(): void
    {
        $this->ask($this->user->email, 'EMAIL')->assertJsonPath('data.requestPasswordResetCode', true);

        $code = $this->emailedCode();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertResetsThePassword($this->check($this->user->email, $code));
    }

    public function testATextedCodeOpensTheExistingReset(): void
    {
        $this->setPhones(twoStep: null, cell: '3055550100');
        $this->ask($this->user->email, 'SMS')->assertJsonPath('data.requestPasswordResetCode', true);

        Notification::assertSentTimes(ResetPasswordCode::class, 0);
        $this->assertResetsThePassword($this->check($this->user->email, $this->phones->lastCode()));
    }

    public function testEveryContactIsOfferedAndTheCodeGoesOnlyToThePickedOne(): void
    {
        $this->setPhones('3055550101', '3055550102');
        $this->user->forceFill(['phone_number' => '3055550103'])->saveOrFail();
        $this->user->set('contact_email', 'personal@example.com');

        $options = $this->askOptions($this->user->email)
            ->assertGraphQLErrorFree()
            ->json('data.passwordResetOptions');

        $this->assertSame(
            [
                ['SMS', '•••-•••-0101'],
                ['SMS', '•••-•••-0102'],
                ['EMAIL', Str::maskEmailKeepingEnds($this->user->email)],
                ['EMAIL', 'pe•••al@example.com'],
            ],
            array_map(static fn (array $option): array => [$option['channel'], $option['hint']], $options)
        );

        // Four sends in one hour: the limit leaves room to try each contact.
        foreach ($options as $option) {
            $this->askFor($this->user->email, $option['id'])->assertGraphQLErrorFree();
        }

        $this->assertSame(['+13055550101', '+13055550102'], $this->phones->texted);
        $this->assertSame([$this->user->email, 'personal@example.com'], $this->emailedTo());
    }

    #[DataProvider('messyPhones')]
    public function testUnusableAndRepeatedPhonesAreLeftOut(?string $twoStep, ?string $cell, array $texted): void
    {
        $this->setPhones($twoStep, $cell);

        foreach (collect($this->contactsOf($this->user->email))->where('channel', 'SMS') as $option) {
            $this->askFor($this->user->email, $option['id']);
        }

        $this->assertSame($texted, $this->phones->texted);
    }

    public static function messyPhones(): array
    {
        return [
            'one number in two formats' => ['+1 (305) 555-0101', '3055550101', ['+13055550101']],
            'the two-step is unusable' => ['555', '3055550102', ['+13055550102']],
            'the 1 is missing after the plus' => [null, '+3055550102', ['+13055550102']],
            'not a phone we can text' => [null, '+34612345678', []],
            'none' => [null, null, []],
        ];
    }

    #[TestWith(['same'])]
    #[TestWith(['not-an-email'])]
    #[TestWith([''])]
    public function testAnUnusableOrRepeatedAlternativeEmailIsLeftOut(string $alternative): void
    {
        $this->setPhones(null, null);
        $this->user->set('contact_email', $alternative === 'same' ? strtoupper($this->user->email) : $alternative);

        $this->assertSame(
            [Str::maskEmailKeepingEnds($this->user->email)],
            array_column($this->contactsOf($this->user->email), 'hint')
        );
    }

    public function testAnOptionIdOnlyWorksForItsOwnUserAndTellsNothing(): void
    {
        // The same phone on both accounts, so only the user can tell the two ids apart.
        $this->setPhones(null, '3055550100');
        $other = $this->createUser();
        $other->forceFill(['cell_phone_number' => '3055550100'])->saveOrFail();
        $mine = $this->optionId($this->user->email, 'SMS');
        $theirs = $this->optionId($other->email, 'SMS');

        $this->assertNotSame($mine, $theirs);
        $this->assertMatchesRegularExpression('/^c_[0-9a-f]{32}$/', $theirs);

        foreach ([$theirs, 'made-up'] as $id) {
            $this->askFor($this->user->email, $id)
                ->assertExactJson(['data' => ['requestPasswordResetCode' => true]]);
        }

        $this->assertSame([], $this->phones->texted);
        Notification::assertSentTimes(ResetPasswordCode::class, 0);
    }

    public function testAnotherContactReplacesTheFirstCode(): void
    {
        $this->setPhones('3055550101', '3055550102');
        $ids = array_column($this->contactsOf($this->user->email), 'id');

        $codes = [];
        foreach ([$ids[0], $ids[1], $ids[2]] as $i => $id) {
            $this->askFor($this->user->email, $id);
            $codes[] = $i < 2 ? $this->phones->lastCode() : $this->emailedCode();
        }

        foreach (array_diff([$codes[0], $codes[1]], [$codes[2]]) as $old) {
            $this->assertInvalid($this->check($this->user->email, $old));
        }

        $this->assertValid($this->check($this->user->email, $codes[2]));
    }

    public function testTheRequestCannotNameADestination(): void
    {
        $id = $this->optionId($this->user->email, 'EMAIL');

        foreach (['phone' => '+13055550199', 'to' => 'someone@example.com'] as $field => $value) {
            $this->send(
                'mutation ($data: RequestPasswordResetCodeInput!) { requestPasswordResetCode(data: $data) }',
                ['identifier' => $this->user->email, 'option_id' => $id, $field => $value]
            )->assertJsonStructure(['errors']);
        }

        $this->assertSame([], $this->phones->texted);
        Notification::assertSentTimes(ResetPasswordCode::class, 0);
    }

    public function testKnownUnknownAndPhonelessAccountsGetTheSameAnswers(): void
    {
        $this->setPhones(null, null);
        $withPhone = $this->createUser();
        $withPhone->forceFill(['cell_phone_number' => '3055550100'])->saveOrFail();
        $unknown = uniqid('nobody-', true) . '@example.com';

        foreach (['SMS', 'EMAIL'] as $channel) {
            $asked = [];
            $checked = [];

            foreach ([$withPhone->email, $this->user->email, $unknown] as $email) {
                $asked[] = $this->ask($email, $channel)->json();
                $error = $this->check($email, 'wrong')->json('errors.0');
                // Only present in debug.
                unset($error['extensions']['trace'], $error['extensions']['file'], $error['extensions']['line']);
                // Only on the first call of a query: the parsed copy Lighthouse caches has none.
                unset($error['locations']);
                $checked[] = $error;
            }

            $this->assertSame(['data' => ['requestPasswordResetCode' => true]], $asked[0]);
            $this->assertSame([$asked[0], $asked[0], $asked[0]], $asked);
            $this->assertSame(self::INVALID, $checked[0]['message']);
            $this->assertSame([$checked[0], $checked[0], $checked[0]], $checked);
        }
    }

    public function testTheRequestLeavesTheLookupToTheQueue(): void
    {
        Queue::fake();
        $unknown = uniqid('nobody-', true) . '@example.com';

        $this->ask($this->user->email, 'EMAIL');
        $this->ask($unknown, 'EMAIL');

        Queue::assertPushedOn('notifications', SendPasswordResetCodeJob::class);
        Queue::assertPushedTimes(SendPasswordResetCodeJob::class, 2);
        Notification::assertSentTimes(ResetPasswordCode::class, 0);
    }

    public function testEveryFailedCheckIsPaddedToTheSameTime(): void
    {
        $this->ask($this->user->email, 'EMAIL');
        $this->check($this->user->email, 'wrong');
        $this->check(uniqid('nobody-', true) . '@example.com', 'wrong');

        Sleep::assertSleptTimes(2);
    }

    public function testAProviderFailureAnswersTheSame(): void
    {
        $this->setPhones(null, '3055550100');
        $this->phones->failure = new RuntimeException('Provider is down');

        $this->ask($this->user->email, 'SMS')
            ->assertExactJson(['data' => ['requestPasswordResetCode' => true]]);

        $this->phones->failure = null;
        $this->ask($this->user->email, 'SMS');
        $this->phones->failure = new RuntimeException('Provider is down');
        $this->assertInvalid($this->check($this->user->email, $this->phones->lastCode()));
    }

    #[DataProvider('channels')]
    public function testANewCodeIsSentWhenTheOldOneCannotBeCanceled(string $channel): void
    {
        $this->codeSentBy('SMS');
        $this->phones->cancelFailure = new RuntimeException('Provider is down');

        $code = $this->codeSentBy($channel);

        $this->assertCount($channel === 'SMS' ? 2 : 1, $this->phones->texted);
        $this->assertValid($this->check($this->user->email, $code));
    }

    public function testABannedUserIsNotTexted(): void
    {
        $this->setPhones(null, '3055550100');
        $profile = $this->user->getAppProfile($this->currentApp);
        $profile->banned = 1;
        $profile->saveOrFail();

        $this->ask($this->user->email, 'SMS')->assertJsonPath('data.requestPasswordResetCode', true);

        $this->assertSame([], $this->phones->texted);
    }

    #[DataProvider('channels')]
    public function testACodeExpiresAfterTenMinutes(string $channel): void
    {
        $code = $this->codeSentBy($channel);
        $this->travel(601)->seconds();

        $this->assertInvalid($this->check($this->user->email, $code));
    }

    #[DataProvider('channels')]
    public function testACodeStillWorksJustBeforeTenMinutes(string $channel): void
    {
        $code = $this->codeSentBy($channel);
        $this->travel(590)->seconds();

        $this->assertValid($this->check($this->user->email, $code));
    }

    #[DataProvider('channels')]
    public function testACodeDiesAfterFiveWrongTries(string $channel): void
    {
        $code = $this->codeSentBy($channel);

        for ($i = 0; $i < 5; $i++) {
            $this->assertInvalid($this->check($this->user->email, 'wrong'));
        }

        $this->assertInvalid($this->check($this->user->email, $code));
    }

    #[DataProvider('channels')]
    public function testACodeSurvivesFourWrongTriesAndWorksOnce(string $channel): void
    {
        $code = $this->codeSentBy($channel);

        for ($i = 0; $i < 4; $i++) {
            $this->assertInvalid($this->check($this->user->email, 'wrong'));
        }

        $this->assertValid($this->check($this->user->email, $code));
        $this->assertInvalid($this->check($this->user->email, $code));
    }

    #[DataProvider('channels')]
    public function testANewCodeReplacesTheOldOne(string $channel): void
    {
        $old = $this->codeSentBy($channel);

        do {
            $new = $this->codeSentBy($channel);
        } while ($new === $old);

        $this->assertInvalid($this->check($this->user->email, $old));
        $this->assertValid($this->check($this->user->email, $new));
    }

    public function testAnEmailedCodeReplacesATextedOne(): void
    {
        $texted = $this->codeSentBy('SMS');
        $emailed = $this->codeSentBy('EMAIL');

        if ($texted !== $emailed) {
            $this->assertInvalid($this->check($this->user->email, $texted));
        }

        $this->assertValid($this->check($this->user->email, $emailed));
    }

    public static function channels(): array
    {
        return ['sms' => ['SMS'], 'email' => ['EMAIL']];
    }

    public function testACodeOnlyWorksForItsOwnAccount(): void
    {
        $code = $this->codeSentBy('EMAIL');
        $other = $this->createUser();
        $this->ask($other->email, 'EMAIL');

        if ($this->emailedCode($other) !== $code) {
            $this->assertInvalid($this->check($other->email, $code));
        }

        $this->assertValid($this->check($this->user->email, $code));
    }

    public function testSendsAreLimitedPerAccountKnownOrNot(): void
    {
        foreach ([$this->user->email, uniqid('nobody-', true) . '@example.com'] as $email) {
            for ($i = 0; $i < 5; $i++) {
                $this->ask($i % 2 ? $email : strtoupper($email), 'EMAIL')->assertGraphQLErrorFree();
            }

            $this->assertTooMany($this->ask($email, 'EMAIL'));
        }

        Notification::assertSentToTimes($this->user, ResetPasswordCode::class, 5);
    }

    /**
     * The request counts what was typed, so an email and a username would each get their own sends.
     */
    public function testAUserIsLimitedWhateverWasTyped(): void
    {
        for ($i = 0; $i < 6; $i++) {
            app(PasswordResetCode::class, ['app' => $this->currentApp])
                ->send($this->user->email, $this->optionId($this->user->email, 'EMAIL'));
        }

        Notification::assertSentToTimes($this->user, ResetPasswordCode::class, 5);
    }

    public function testAUserGetsTenCodesADay(): void
    {
        // Redis expires its keys in real time; the array store follows travel().
        $this->app->instance(RateLimiter::class, new RateLimiter(Cache::store('array')));
        RateLimiterFacade::clearResolvedInstance(RateLimiter::class);
        $codes = app(PasswordResetCode::class, ['app' => $this->currentApp]);
        $id = $this->optionId($this->user->email, 'EMAIL');
        $send = fn () => $codes->send($this->user->email, $id);

        // The sixth is refused by the hour and must not count for the day.
        foreach (range(1, 6) as $i) {
            $send();
        }

        $this->travel(61)->minutes();

        foreach (range(1, 4) as $i) {
            $send();
        }

        $this->travel(61)->minutes();
        $send();
        Notification::assertSentToTimes($this->user, ResetPasswordCode::class, 10);

        // 23h32 after the first: refused by the day, and must not count for the hour.
        $this->travel(1290)->minutes();

        foreach (range(1, 5) as $i) {
            $send();
        }

        Notification::assertSentToTimes($this->user, ResetPasswordCode::class, 10);
        $this->travel(30)->minutes();

        foreach (range(1, 5) as $i) {
            $send();
        }

        Notification::assertSentToTimes($this->user, ResetPasswordCode::class, 15);
    }

    public function testChecksAreLimitedPerAccountKnownOrNot(): void
    {
        foreach ([$this->user->email, uniqid('nobody-', true) . '@example.com'] as $email) {
            for ($i = 0; $i < 25; $i++) {
                $this->assertInvalid($this->check($email, 'wrong'));
            }

            $this->assertTooMany($this->check($email, 'wrong'));
        }
    }

    public function testSendsAndChecksAreLimitedPerAddress(): void
    {
        Queue::fake();

        for ($i = 0; $i < 30; $i++) {
            $this->ask("nobody-{$i}-{$this->ip}@example.com", 'EMAIL')->assertGraphQLErrorFree();
        }

        $this->assertTooMany($this->ask($this->user->email, 'EMAIL'));

        for ($i = 0; $i < 100; $i++) {
            $this->assertInvalid($this->check("nobody-{$i}-{$this->ip}@example.com", 'wrong'));
        }

        $this->assertTooMany($this->check($this->user->email, 'wrong'));
    }

    public function testOneRequestCannotCarrySeveralTries(): void
    {
        $code = $this->codeSentBy('EMAIL');
        $this->nextRequest();

        $response = $this->graphQL(
            'mutation ($a: VerifyPasswordResetCodeInput!, $b: VerifyPasswordResetCodeInput!) {
                a: verifyPasswordResetCode(data: $a)
                b: verifyPasswordResetCode(data: $b)
            }',
            [
                'a' => ['identifier' => $this->user->email, 'code' => $code],
                'b' => ['identifier' => $this->user->email, 'code' => 'wrong'],
            ],
            [],
            ['X-Forwarded-For' => $this->ip]
        );

        $this->assertSame(
            ['Only one verifyPasswordResetCode is allowed per request.'],
            array_column($response->json('errors'), 'message')
        );
    }

    public function testTheEmailShowsTheCode(): void
    {
        $code = $this->codeSentBy('EMAIL');
        $mail = Notification::sent($this->user, ResetPasswordCode::class)->last();

        $body = TemplateSandbox::renderHtml(
            file_get_contents(resource_path('views/emails/resetPasswordCode.twig')),
            $mail->getData()
        );

        $this->assertStringContainsString($code, $body);
        $this->assertStringNotContainsString($code, (string) $mail->getSubject());
    }

    public function testTheFirstSendInstallsTheTemplateEveryAppFallsBackTo(): void
    {
        $this->codeSentBy('EMAIL');

        $this->assertTrue(
            Templates::query()
                ->notDeleted()
                ->where('name', EmailTemplateEnum::RESET_PASSWORD_CODE->value)
                ->where('apps_id', 0)
                ->exists()
        );
    }

    public function testTheCodeIsNeitherStoredNorQueuedInTheClear(): void
    {
        $code = $this->codeSentBy('EMAIL');
        $stored = Cache::get('password_reset_code:' . $this->currentApp->getId() . ':' . $this->user->getId());

        $this->assertNotContains($code, $stored);
        $this->assertNotSame(hash('sha256', $code), $stored['hash']);
        $this->assertTrue(is_a(ResetPasswordCode::class, ShouldBeEncrypted::class, true));
    }

    #[TestWith(['abcxyz', 'ab•••yz'])]
    #[TestWith(['a.much.longer.name', 'a.•••me'])]
    #[TestWith(['abcde', 'a•••'])]
    #[TestWith(['a', 'a•••'])]
    public function testTheOptionsMaskTheEmail(string $name, string $masked): void
    {
        $domain = uniqid('mask') . '.example.com';
        $this->user->forceFill(['email' => "{$name}@{$domain}"])->saveOrFail();
        $this->setPhones(null, null);
        $profile = $this->user->getAppProfile($this->currentApp);

        $response = $this->askOptions($profile->email);

        // assertExactJson: nothing but the id, the channel and the hint.
        $response->assertExactJson(['data' => ['passwordResetOptions' => [[
            'id' => $this->optionId($profile->email, 'EMAIL'),
            'channel' => 'EMAIL',
            'hint' => "{$masked}@{$domain}",
        ]]]]);
    }

    public function testTheOptionsOfAnUnknownOrBannedUserAreEmpty(): void
    {
        $empty = ['data' => ['passwordResetOptions' => []]];
        $this->askOptions(uniqid('nobody-', true) . '@example.com')->assertExactJson($empty);

        $profile = $this->user->getAppProfile($this->currentApp);
        $profile->banned = 1;
        $profile->saveOrFail();
        $this->askOptions($this->user->email)->assertExactJson($empty);
    }

    public function testTheOptionsAreLimitedPerAccountKnownOrNotAndPerAddress(): void
    {
        foreach ([$this->user->email, uniqid('nobody-', true) . '@example.com'] as $identifier) {
            for ($i = 0; $i < 10; $i++) {
                $this->askOptions($identifier)->assertGraphQLErrorFree();
            }

            $this->assertTooMany($this->askOptions($identifier));
        }

        // The 22 above count too.
        for ($i = 0; $i < 8; $i++) {
            $this->askOptions("nobody-{$i}-{$this->ip}")->assertGraphQLErrorFree();
        }

        $this->assertTooMany($this->askOptions("nobody-last-{$this->ip}"));
    }

    public function testAResetOpensALockedSignInAtOnce(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame('Invalid email or password.', $this->login('wrong')->json('errors.0.message'));
        }

        $this->assertStringContainsString('has been locked', $this->login('wrong')->json('errors.0.message'));

        $password = $this->assertResetsThePassword($this->check($this->user->email, $this->codeSentBy('EMAIL')));

        $signedIn = $this->login($password)->assertGraphQLErrorFree()->json('data.login.id');
        $this->assertSame($this->user->getId(), (int) $signedIn);
    }

    private function login(string $password): TestResponse
    {
        return $this->send(
            'mutation ($data: LoginInput!) { login(data: $data) { id } }',
            ['email' => $this->user->email, 'password' => $password]
        );
    }

    private function askOptions(string $identifier): TestResponse
    {
        $this->nextRequest();

        return $this->graphQL(
            'query ($identifier: String!) { passwordResetOptions(identifier: $identifier) { id channel hint } }',
            ['identifier' => $identifier],
            [],
            ['X-Forwarded-For' => $this->ip]
        );
    }

    private function codeSentBy(string $channel): string
    {
        $this->setPhones(null, '3055550100');
        $this->ask($this->user->email, $channel)->assertGraphQLErrorFree();

        return $channel === 'SMS' ? $this->phones->lastCode() : $this->emailedCode();
    }

    private function emailedCode(?Users $user = null): string
    {
        return Notification::sent($user ?? $this->user, ResetPasswordCode::class)->last()->getData()['code'];
    }

    /**
     * The addresses on the mail itself, not the ones it was asked to use.
     */
    private function emailedTo(): array
    {
        return Notification::sent($this->user, ResetPasswordCode::class)
            ->flatMap(fn (ResetPasswordCode $mail): array => array_column($mail->toMail($this->user)->to, 'address'))
            ->all();
    }

    private function setPhones(?string $twoStep, ?string $cell): void
    {
        $this->user->forceFill(['cell_phone_number' => $cell])->saveOrFail();
        $profile = $this->user->getAppProfile($this->currentApp);
        $profile->two_step_phone_number = $twoStep;
        $profile->saveOrFail();
    }

    private function ask(string $email, string $channel): TestResponse
    {
        return $this->askFor($email, $this->optionId($email, $channel));
    }

    private function askFor(string $email, string $optionId): TestResponse
    {
        return $this->send(
            'mutation ($data: RequestPasswordResetCodeInput!) { requestPasswordResetCode(data: $data) }',
            ['identifier' => $email, 'option_id' => $optionId]
        );
    }

    private function optionId(string $email, string $channel): string
    {
        return collect($this->contactsOf($email))->firstWhere('channel', $channel)['id'] ?? 'not-an-option';
    }

    private function contactsOf(string $email): array
    {
        return app(PasswordResetCode::class, ['app' => $this->currentApp])->options($email);
    }

    private function check(string $email, string $code): TestResponse
    {
        return $this->send(
            'mutation ($data: VerifyPasswordResetCodeInput!) { verifyPasswordResetCode(data: $data) }',
            ['identifier' => $email, 'code' => $code]
        );
    }

    private function send(string $mutation, array $data): TestResponse
    {
        $this->nextRequest();

        return $this->graphQL(
            $mutation,
            ['data' => $data],
            [],
            ['X-Forwarded-For' => $this->ip]
        );
    }

    private function nextRequest(): void
    {
        $attributes = request()->attributes;

        foreach (preg_grep('/^once_per_request\./', $attributes->keys()) as $key) {
            $attributes->remove($key);
        }
    }

    private function assertResetsThePassword(TestResponse $checked): string
    {
        $password = fake()->password(12);

        $this->send(
            'mutation ($data: ResetPasswordInput!) { resetPassword(data: $data) }',
            [
                'new_password' => $password,
                'verify_password' => $password,
                'hash_key' => $checked->assertGraphQLErrorFree()->json('data.verifyPasswordResetCode'),
            ]
        )->assertJsonPath('data.resetPassword', true);

        $this->assertTrue(Hash::check($password, $this->user->getAppProfile($this->currentApp)->password));

        return $password;
    }

    private function assertValid(TestResponse $response): void
    {
        $response->assertGraphQLErrorFree();
        $this->assertNotEmpty($response->json('data.verifyPasswordResetCode'));
    }

    private function assertInvalid(TestResponse $response): void
    {
        $this->assertSame(self::INVALID, $response->json('errors.0.message'));
        $this->assertSame('invalid_code', $response->json('errors.0.extensions.reason'));
    }

    private function assertTooMany(TestResponse $response): void
    {
        $this->assertSame(self::TOO_MANY, $response->json('errors.0.message'));
        $this->assertSame('too_many_requests', $response->json('errors.0.extensions.reason'));
    }

    /**
     * Like Twilio Verify, it sends its same code again until the pending verification is canceled.
     */
    private function fakePhones(): PhoneVerificationProvider
    {
        return new class () implements PhoneVerificationProvider {
            public array $texted = [];
            public ?RuntimeException $failure = null;
            public ?RuntimeException $cancelFailure = null;
            private array $pending = [];
            private string $last = '';

            #[Override]
            public function send(AppInterface $app, string $phone): string
            {
                $this->failure === null || throw $this->failure;
                $this->texted[] = $phone;
                $id = array_key_first($this->pending) ?? uniqid('VE', true);
                $this->pending[$id] ??= (string) random_int(100000, 999999);
                $this->last = $this->pending[$id];

                return $id;
            }

            #[Override]
            public function check(AppInterface $app, string $verificationId, string $code): bool
            {
                $this->failure === null || throw $this->failure;

                return ($this->pending[$verificationId] ?? null) === $code;
            }

            #[Override]
            public function cancel(AppInterface $app, string $verificationId): void
            {
                $this->cancelFailure === null || throw $this->cancelFailure;
                unset($this->pending[$verificationId]);
            }

            public function lastCode(): string
            {
                return $this->last;
            }
        };
    }
}
