<?php

declare(strict_types=1);

namespace Igniter\Socialite\Tests\Classes;

use Igniter\Api\Models\Token;
use Igniter\Cart\Models\Order;
use Igniter\Flame\Exception\SystemException;
use Igniter\Socialite\Classes\BaseProvider;
use Igniter\Socialite\Classes\ProviderManager;
use Igniter\Socialite\Models\Provider;
use Igniter\Socialite\Tests\Fixtures\TestProvider;
use Igniter\System\Classes\ExtensionManager;
use Igniter\System\Mail\AnonymousTemplateMailable;
use Igniter\User\Actions\RegisterCustomer;
use Igniter\User\Facades\Auth;
use Igniter\User\Models\Customer;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Two\User;
use Mockery;
use ReflectionClass;
use Symfony\Component\HttpFoundation\RedirectResponse;

it('returns null when provider is not found', function(): void {
    $providerManager = new ProviderManager;

    expect($providerManager->findProvider('nonexistent'))->toBeNull();
});

it('returns correct provider class name', function(): void {
    $providerManager = new ProviderManager;
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    expect($providerManager->resolveProvider('test'))->toBe(BaseProvider::class);
});

it('returns empty list when no providers are registered', function(): void {
    $extensionManager = Mockery::mock(ExtensionManager::class);
    $extensionManager->shouldReceive('getRegistrationMethodValues')->with('registerSocialiteProviders')->andReturn([]);
    app()->instance(ExtensionManager::class, $extensionManager);

    $providerManager = new ProviderManager;

    expect($providerManager->listProviders())->toBe([]);
});

it('returns correct list of provider links', function(): void {
    $provider = Mockery::mock(BaseProvider::class)->makePartial();
    $provider->shouldReceive('isEnabled')->andReturn(true);
    $provider->shouldReceive('makeEntryPointUrl')->with('auth')->andReturn('http://auth.url');

    $providerManager = Mockery::mock(ProviderManager::class)->makePartial();
    $providerManager->shouldReceive('makeProvider')->andReturn($provider);
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    expect($providerManager->listProviderLinks()->toArray())->toBe(['test' => 'http://auth.url']);
});

it('returns empty list for disabled provider links', function(): void {
    $provider = Mockery::mock(BaseProvider::class)->makePartial();
    $provider->shouldReceive('isEnabled')->andReturn(false);

    $providerManager = Mockery::mock(ProviderManager::class)->makePartial();
    $providerManager->shouldReceive('makeProvider')->andReturn($provider);
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    expect($providerManager->listProviderLinks()->toArray())->toBeEmpty();
});

it('registers providers correctly', function(): void {
    $providerManager = new ProviderManager;
    $providers = [
        BaseProvider::class => ['code' => 'test1', 'description' => 'test-description1', 'label' => 'test-label1'],
    ];

    $providerManager->registerProviders($providers);

    expect($providerManager->listProviders())->toHaveCount(1)
        ->and($providerManager->resolveProvider('test1'))->toBe(BaseProvider::class);
});

it('registers a single provider correctly', function(): void {
    $providerManager = new ProviderManager;
    $providerInfo = ['code' => 'test'];

    $providerManager->registerProvider(BaseProvider::class, $providerInfo);

    expect($providerManager->listProviders())->toHaveCount(1)
        ->and($providerManager->resolveProvider('test'))->toBe(BaseProvider::class);
});

it('registers a single provider correctly when code is missing', function(): void {
    $expectedCode = 'igniter_socialite_classes_baseprovider';
    $providerInfo = [];

    $providerManager = new ProviderManager;
    $providerManager->registerProvider(BaseProvider::class, $providerInfo);

    expect($providerManager->listProviders())->toHaveCount(1)
        ->and($providerManager->resolveProvider($expectedCode))->toBe(BaseProvider::class);
});

it('registers callback correctly', function(): void {
    $providerManager = new ProviderManager;
    $callback = function($manager): void {
        $manager->registerProvider(BaseProvider::class, ['code' => 'test']);
    };

    $providerManager->registerCallback($callback);
    $providerManager->loadProviders();

    expect($providerManager->resolveProvider('test'))->toBe(BaseProvider::class);
});

it('creates provider instance correctly', function(): void {
    $providerManager = new ProviderManager;
    $providerInfo = ['code' => 'test'];

    $providerManager->registerProvider(TestProvider::class, $providerInfo);
    $provider = $providerManager->makeProvider(TestProvider::class);

    expect($provider)->toBeInstanceOf(TestProvider::class)
        ->and($provider->getDriver())->toBe('test');
});

it('throws exception when provider class does not exist', function(): void {
    $providerManager = new ProviderManager;
    expect(fn() => $providerManager->makeProvider('NonExistentClass'))->toThrow(SystemException::class);
});

it('adds callback to resolveUserTypeCallbacks array', function(): void {
    $providerManager = new ProviderManager;
    $callback = fn(): string => 'custom_user_type';

    $providerManager->resolveUserType($callback);

    $reflection = new ReflectionClass($providerManager);
    $property = $reflection->getProperty('resolveUserTypeCallbacks');

    $callbacks = $property->getValue($providerManager);

    expect($callbacks)->toContain($callback);
});

it('executes resolveUserType callback correctly', function(): void {
    $providerManager = new ProviderManager;
    $callback = fn(): string => 'custom_user_type';

    $providerManager->resolveUserType($callback);

    $reflection = new ReflectionClass($providerManager);
    $method = $reflection->getMethod('resolveUserTypeCallback');

    $userType = $method->invoke($providerManager);

    expect($userType)->toBe('custom_user_type');
});

it('returns default user type when no callback is provided', function(): void {
    $providerManager = new ProviderManager;
    $reflection = new ReflectionClass($providerManager);
    $method = $reflection->getMethod('resolveUserTypeCallback');

    $userType = $method->invoke($providerManager);

    expect($userType)->toBe('customers');
});

it('runs entry point and redirects to provider', function(): void {
    $provider = Mockery::mock(BaseProvider::class)->makePartial();
    $provider->shouldReceive('redirectToProvider')->andReturn(new RedirectResponse('http://redirect.url'));

    $providerManager = Mockery::mock(ProviderManager::class)->makePartial();
    $providerManager->shouldReceive('makeProvider')->andReturn($provider);
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    $response = $providerManager->runEntryPoint('test', 'auth');

    expect($response->getTargetUrl())->toBe('http://redirect.url');
});

it('stores only success and error urls on this site when starting a sign-in', function(array $query, array $expected): void {
    request()->merge($query);

    $provider = Mockery::mock(BaseProvider::class)->makePartial();
    $provider->shouldReceive('redirectToProvider')->andReturn(new RedirectResponse('http://redirect.url'));

    $providerManager = Mockery::mock(ProviderManager::class)->makePartial();
    $providerManager->shouldReceive('makeProvider')->andReturn($provider);
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    $providerManager->runEntryPoint('test', 'auth');

    expect(session()->get('igniter_socialite_redirect'))->toBe($expected);
})->with([
    'paths' => [['success' => '/account', 'error' => '/login?x=1'], ['/account', '/login?x=1']],
    'absolute urls on this site' => fn(): array => [
        ['success' => url('/account'), 'error' => url('/login')],
        [url('/account'), url('/login')],
    ],
    'external urls' => [['success' => 'https://evil.test/a', 'error' => '//evil.test/b'], ['/', '/login']],
    'backslash trick and array' => [['success' => '/\\evil.test', 'error' => ['/login']], ['/', '/login']],
    'missing' => [[], ['/', '/login']],
]);

it('ignores success and error urls in the callback request', function(string $path): void {
    $response = $this->get($path.'?success=https://evil.test/a&error=https://evil.test/b');

    $response->assertRedirect('http://localhost/login');
})->with([
    'callback of a provider' => ['/igniter/socialite/google/callback'],
    'unknown provider' => ['/igniter/socialite/unknown/callback'],
]);

it('follows stored success and error urls only when they are on this site', function(): void {
    session()->put('igniter_socialite_redirect', ['https://evil.test/a', '//evil.test/b']);

    $this->get('/igniter/socialite/unknown/callback')
        ->assertRedirect('http://localhost/login');

    session()->put('igniter_socialite_redirect', ['/account', '/login?failed=1']);

    $this->get('/igniter/socialite/unknown/callback')
        ->assertRedirect('http://localhost/login?failed=1');
});

it('handles provider callback, creates user and returns redirect response', function(string $providerName): void {
    Event::fake();

    session()->put('igniter_socialite_redirect', ['/account', '/login']);
    $order = Order::factory()->create(['customer_id' => null, 'email' => 'john@example.com']);
    $providerUser = Mockery::mock(AbstractUser::class);
    $providerUser->id = 1;
    $providerUser->token = 'token';
    $providerUser->shouldReceive('getEmail')->andReturn('john@example.com');
    $providerUser->shouldReceive('getName')->andReturn('John Doe');
    $providerUser->shouldReceive('offsetGet')->andReturnValues(['John', 'Doe'])->twice();

    $provider = Mockery::mock(BaseProvider::class)->makePartial();
    $provider->shouldReceive('handleProviderCallback')->andReturn($providerUser);
    $provider->shouldReceive('getDriver')->andReturn($providerName);
    $provider->shouldReceive('emailIsVerifiedByProvider')->andReturnTrue();

    $providerManager = Mockery::mock(ProviderManager::class)->makePartial();
    $providerManager->shouldReceive('makeProvider')->andReturn($provider);
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    $response = $providerManager->runEntryPoint('test', 'callback');

    expect($response->getTargetUrl())->toBe('http://localhost/account');

    $customer = Customer::query()->where('email', 'john@example.com')->firstOrFail();
    expect($customer->hasVerifiedEmail())->toBeTrue()
        ->and($order->fresh()->customer_id)->toBe($customer->getKey());

    Event::assertDispatched('igniter.socialite.register');
    Event::assertDispatched('igniter.socialite.beforeLogin');
    Event::assertDispatched('igniter.socialite.login');
})->with([
    'google',
    'facebook',
    'sign-in-with-apple',
]);

it('creates an unverified customer and sends a verification link when the provider did not verify the email', function(): void {
    Event::fake(['igniter.socialite.register', 'igniter.socialite.beforeLogin', 'igniter.socialite.login']);
    Mail::fake();

    session()->put('igniter_socialite_redirect', ['/account', '/login']);
    $order = Order::factory()->create(['customer_id' => null, 'email' => 'victim@example.com']);
    $providerUser = Mockery::mock(AbstractUser::class);
    $providerUser->id = 1;
    $providerUser->token = 'token';
    $providerUser->shouldReceive('getEmail')->andReturn('victim@example.com');
    $providerUser->shouldReceive('getName')->andReturn('Eve');

    $provider = Mockery::mock(BaseProvider::class)->makePartial();
    $provider->shouldReceive('handleProviderCallback')->andReturn($providerUser);
    $provider->shouldReceive('getDriver')->andReturn('twitter');

    $providerManager = Mockery::mock(ProviderManager::class)->makePartial();
    $providerManager->shouldReceive('makeProvider')->andReturn($provider);
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    $response = $providerManager->runEntryPoint('test', 'callback');

    $customer = Customer::query()->where('email', 'victim@example.com')->firstOrFail();
    expect($response->getTargetUrl())->toBe('http://localhost/login')
        ->and($customer->hasVerifiedEmail())->toBeFalse()
        ->and($customer->activation_code)->not->toBeNull()
        ->and($order->fresh()->customer_id)->toBeNull()
        ->and(Auth::customer())->toBeNull();

    Mail::assertQueued(AnonymousTemplateMailable::class, fn($mail): bool => $mail->getTemplateCode() === 'igniter.user::mail.activation'
        && str_starts_with($mail->viewData['account_activation_link'], page_url('account.register').'?code=')
        && hash('sha256', str($mail->viewData['account_activation_link'])->after('?code=')->toString()) === $customer->activation_code);
    expect(RegisterCustomer::isRegistrant($customer))->toBeTrue();
    Event::assertNotDispatched('igniter.socialite.beforeLogin');
    Event::assertNotDispatched('igniter.socialite.login');
});

it('handles provider callback, retrieves user and returns redirect response', function(): void {
    Event::fake();

    $customer = Customer::factory()->create(['email' => 'john@example.com']);

    session()->put('igniter_socialite_redirect', ['/account', '/login']);
    $providerUser = Mockery::mock(AbstractUser::class);
    $providerUser->id = 1;
    $providerUser->token = 'token';
    $providerUser->shouldReceive('getEmail')->andReturn($customer->email);
    $providerUser->shouldReceive('getName')->andReturn('John Doe');

    $provider = Mockery::mock(BaseProvider::class)->makePartial();
    $provider->shouldReceive('handleProviderCallback')->andReturn($providerUser);
    $provider->shouldReceive('getDriver')->andReturn('test');
    $provider->shouldReceive('emailIsVerifiedByProvider')->andReturnTrue();

    $providerManager = Mockery::mock(ProviderManager::class)->makePartial();
    $providerManager->shouldReceive('makeProvider')->andReturn($provider);
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    $response = $providerManager->runEntryPoint('test', 'callback');

    expect($response->getTargetUrl())->toBe('http://localhost/account');

    Event::assertDispatched('igniter.socialite.beforeLogin');
    Event::assertDispatched('igniter.socialite.login');
});

it('verifies an unverified existing customer when the provider verified the email', function(): void {
    $customer = Customer::factory()->create([
        'email' => 'john@example.com', 'password' => 'attacker-password',
        'email_verified_at' => null, 'is_activated' => true, 'status' => true,
    ]);
    $order = Order::factory()->create(['customer_id' => null, 'email' => 'john@example.com']);
    Token::createToken($customer, 'attacker-device', ['*']);
    Provider::create([
        'user_type' => $customer->getMorphClass(),
        'user_id' => $customer->getKey(),
        'provider' => 'facebook',
        'provider_id' => 'attacker-facebook-id',
    ]);

    session()->put('igniter_socialite_redirect', ['/account', '/login']);
    $providerUser = Mockery::mock(AbstractUser::class);
    $providerUser->id = 1;
    $providerUser->token = 'token';
    $providerUser->shouldReceive('getEmail')->andReturn($customer->email);

    $provider = Mockery::mock(BaseProvider::class)->makePartial();
    $provider->shouldReceive('handleProviderCallback')->andReturn($providerUser);
    $provider->shouldReceive('getDriver')->andReturn('google');
    $provider->shouldReceive('emailIsVerifiedByProvider')->andReturnTrue();

    $providerManager = Mockery::mock(ProviderManager::class)->makePartial();
    $providerManager->shouldReceive('makeProvider')->andReturn($provider);
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    $providerManager->runEntryPoint('test', 'callback');

    expect($customer->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and($order->fresh()->customer_id)->toBe($customer->getKey())
        ->and(Auth::customer()?->getKey())->toBe($customer->getKey())
        ->and(Hash::check('attacker-password', $customer->fresh()->password))->toBeFalse()
        ->and($customer->tokens()->count())->toBe(0)
        ->and(Provider::query()->where('provider_id', 'attacker-facebook-id')->exists())->toBeFalse()
        ->and(Provider::query()->where('provider_id', '1')->value('user_id'))->toBe($customer->getKey());
});

it('keeps the password of a verified existing customer when signing in with a verified email', function(): void {
    $customer = Customer::factory()->create([
        'email' => 'john@example.com', 'password' => 'owner-password',
        'email_verified_at' => now(), 'is_activated' => true, 'status' => true,
    ]);

    session()->put('igniter_socialite_redirect', ['/account', '/login']);
    $providerUser = Mockery::mock(AbstractUser::class);
    $providerUser->id = 1;
    $providerUser->token = 'token';
    $providerUser->shouldReceive('getEmail')->andReturn($customer->email);

    $provider = Mockery::mock(BaseProvider::class)->makePartial();
    $provider->shouldReceive('handleProviderCallback')->andReturn($providerUser);
    $provider->shouldReceive('getDriver')->andReturn('google');
    $provider->shouldReceive('emailIsVerifiedByProvider')->andReturnTrue();

    $providerManager = Mockery::mock(ProviderManager::class)->makePartial();
    $providerManager->shouldReceive('makeProvider')->andReturn($provider);
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    $providerManager->runEntryPoint('test', 'callback');

    expect(Hash::check('owner-password', $customer->fresh()->password))->toBeTrue()
        ->and(Auth::customer()?->getKey())->toBe($customer->getKey());
});

it('unlinks social sign-ins when the password of an unverified customer is reset', function(): void {
    $customer = Customer::factory()->create(['email_verified_at' => null]);
    Provider::create([
        'user_type' => $customer->getMorphClass(),
        'user_id' => $customer->getKey(),
        'provider' => 'twitter',
        'provider_id' => 'attacker-twitter-id',
    ]);
    $code = $customer->resetPassword();

    expect($customer->fresh()->completeResetPassword($code, 'new-password'))->toBeTrue()
        ->and(Provider::query()->where('provider_id', 'attacker-twitter-id')->exists())->toBeFalse();
});

it('keeps social sign-ins when the password of a verified customer is reset', function(): void {
    $customer = Customer::factory()->create(['email_verified_at' => now()]);
    Provider::create([
        'user_type' => $customer->getMorphClass(),
        'user_id' => $customer->getKey(),
        'provider' => 'google',
        'provider_id' => 'owner-google-id',
    ]);
    $code = $customer->resetPassword();

    expect($customer->fresh()->completeResetPassword($code, 'new-password'))->toBeTrue()
        ->and(Provider::query()->where('provider_id', 'owner-google-id')->exists())->toBeTrue();
});

it('does not sign in to an existing customer when the provider did not verify the email', function(): void {
    Event::fake(['igniter.socialite.beforeLogin', 'igniter.socialite.login']);

    $customer = Customer::factory()->create(['email' => 'victim@example.com']);

    session()->put('igniter_socialite_redirect', ['/account', '/login']);
    $providerUser = Mockery::mock(AbstractUser::class);
    $providerUser->id = 'attacker-facebook-id';
    $providerUser->token = 'token';
    $providerUser->shouldReceive('getEmail')->andReturn($customer->email);

    $provider = Mockery::mock(BaseProvider::class)->makePartial();
    $provider->shouldReceive('handleProviderCallback')->andReturn($providerUser);
    $provider->shouldReceive('getDriver')->andReturn('facebook');

    $providerManager = Mockery::mock(ProviderManager::class)->makePartial();
    $providerManager->shouldReceive('makeProvider')->andReturn($provider);
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    $response = $providerManager->runEntryPoint('test', 'callback');

    expect($response->getTargetUrl())->toBe('http://localhost/login')
        ->and(Auth::customer())->toBeNull()
        ->and(flash()->messages()->first())
        ->level->toBe('danger')
        ->message->toBe(lang('igniter.socialite::default.alert_email_exists'))
        ->and(Provider::query()->where('provider_id', 'attacker-facebook-id')->value('user_id'))->toBeNull();

    Event::assertNotDispatched('igniter.socialite.login');
});

it('signs in to the linked customer even after the customer changed their email', function(): void {
    $customer = Customer::factory()->create(['email' => 'new@example.com', 'is_activated' => true, 'status' => true]);
    Provider::create([
        'user_type' => 'customers',
        'provider' => 'facebook',
        'provider_id' => 'linked-id',
        'user_id' => $customer->getKey(),
    ]);

    session()->put('igniter_socialite_redirect', ['/account', '/login']);
    $providerUser = Mockery::mock(AbstractUser::class);
    $providerUser->id = 'linked-id';
    $providerUser->token = 'token';
    $providerUser->shouldReceive('getEmail')->andReturn('old@example.com');

    $provider = Mockery::mock(BaseProvider::class)->makePartial();
    $provider->shouldReceive('handleProviderCallback')->andReturn($providerUser);
    $provider->shouldReceive('getDriver')->andReturn('facebook');

    $providerManager = Mockery::mock(ProviderManager::class)->makePartial();
    $providerManager->shouldReceive('makeProvider')->andReturn($provider);
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    $response = $providerManager->runEntryPoint('test', 'callback');

    expect($response->getTargetUrl())->toBe('http://localhost/account')
        ->and(Auth::customer()?->getKey())->toBe($customer->getKey())
        ->and(Customer::query()->where('email', 'old@example.com')->exists())->toBeFalse();
});

it('does not trust an email address typed on the confirm email page', function(): void {
    Mail::fake();

    $order = Order::factory()->create(['customer_id' => null, 'email' => 'victim@example.com']);
    $providerUser = (new User)->setRaw(['email' => 'john@example.com', 'email_verified' => true])
        ->map(['id' => 'typed-id', 'email' => 'victim@example.com', 'name' => 'Eve']);
    $provider = Provider::create(['user_type' => 'customers', 'provider' => 'twitter', 'provider_id' => 'typed-id']);

    session()->put('igniter_socialite_redirect', ['/account', '/login']);
    session()->put('igniter_socialite_provider', (object)[
        'id' => $provider->getKey(),
        'user' => $providerUser,
        'verifiedEmail' => 'john@example.com',
    ]);

    $response = (new ProviderManager)->completeCallback();

    $customer = Customer::query()->where('email', 'victim@example.com')->firstOrFail();
    expect($response->getTargetUrl())->toBe('http://localhost/login')
        ->and($customer->hasVerifiedEmail())->toBeFalse()
        ->and($order->fresh()->customer_id)->toBeNull()
        ->and(Auth::customer())->toBeNull();
});

it('builds the email verification link for the register page', function(): void {
    expect((new ProviderManager)->emailVerificationLink('abc'))->toBe(page_url('account.register').'?code=abc');
});

it('lets a theme build the email verification link', function(): void {
    Event::listen('igniter.socialite.emailVerificationLink', fn(string $code): string => 'https://example.test/verify?code='.$code);

    expect((new ProviderManager)->emailVerificationLink('abc'))->toBe('https://example.test/verify?code=abc');
});

it('throws exception provider class handleProviderCallback fails', function(): void {
    Event::fake();

    $customer = Customer::factory()->create(['email' => 'john@example.com']);

    session()->put('igniter_socialite_redirect', ['/account', '/login']);
    $providerUser = Mockery::mock(AbstractUser::class);
    $providerUser->id = 1;
    $providerUser->token = 'token';
    $providerUser->shouldReceive('getEmail')->andReturn($customer->email);
    $providerUser->shouldReceive('getName')->andReturn('John Doe');

    $provider = Mockery::mock(BaseProvider::class)->makePartial();
    $provider->shouldReceive('handleProviderCallback')->andThrow(new SystemException('Provider error'));
    $provider->shouldReceive('getDriver')->andReturn('test');

    $providerManager = Mockery::mock(ProviderManager::class)->makePartial();
    $providerManager->shouldReceive('makeProvider')->andReturn($provider);
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    $providerManager->runEntryPoint('test', 'callback');

    expect(flash()->messages()->first())->level->toBe('danger')
        ->message->toContain('Provider error');
});

it('throws exception when unknown socialite provider is used', function(): void {
    $providerManager = new ProviderManager;
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    $providerManager->runEntryPoint('unknown', 'auth');

    expect(flash()->messages()->first())->level->toBe('danger')
        ->message->toBe('Unknown socialite provider: unknown.');
});

it('bails when provider user is not in session', function(): void {
    $providerManager = new ProviderManager;

    $response = $providerManager->completeCallback();

    expect($response)->toBeNull();
});

it('bails when provider user is not found', function(): void {
    $providerManager = new ProviderManager;
    session()->put('igniter_socialite_provider', (object)['id' => -1, 'user' => []]);

    $response = $providerManager->completeCallback();

    expect($response)->toBeNull();
});

it('bails when completeCallback event halts flow', function(): void {
    Event::listen('igniter.socialite.completeCallback', fn(): true => true);

    $provider = Provider::create([
        'code' => 'test',
        'name' => 'Test Provider',
        'class_name' => BaseProvider::class,
    ]);

    $providerManager = new ProviderManager;
    session()->put('igniter_socialite_provider', (object)['id' => $provider->id, 'user' => []]);

    $response = $providerManager->completeCallback();

    expect($response)->toBeNull();
});

it('bails when beforeLogin event halts flow', function(): void {
    Event::listen('igniter.socialite.beforeLogin', fn(): RedirectResponse => new RedirectResponse('http://redirect.url'));

    $providerUser = Mockery::mock(AbstractUser::class);
    $providerUser->shouldReceive('getEmail')->andReturn('john@example.com');
    $providerUser->shouldReceive('getName')->andReturn('John Doe');

    $provider = Provider::create([
        'code' => 'test',
        'name' => 'Test Provider',
        'class_name' => BaseProvider::class,
    ]);

    $providerManager = new ProviderManager;
    session()->put('igniter_socialite_provider', (object)[
        'id' => $provider->id,
        'user' => $providerUser,
        'verifiedEmail' => 'john@example.com',
    ]);

    $response = $providerManager->completeCallback();

    expect($response->getTargetUrl())->toBe('http://redirect.url');
});

it('uses the user returned by the register event', function(): void {
    $customer = Customer::factory()->create(['email' => 'existing@example.com']);

    Event::listen('igniter.socialite.register', fn(): Customer => $customer);

    session()->put('igniter_socialite_redirect', ['/account', '/login']);
    $providerUser = Mockery::mock(AbstractUser::class);
    $providerUser->id = 1;
    $providerUser->token = 'token';
    $providerUser->shouldReceive('getEmail')->andReturn('new@example.com');
    $providerUser->shouldReceive('getName')->andReturn('New User');

    $provider = Mockery::mock(BaseProvider::class)->makePartial();
    $provider->shouldReceive('handleProviderCallback')->andReturn($providerUser);
    $provider->shouldReceive('getDriver')->andReturn('test');

    $providerManager = Mockery::mock(ProviderManager::class)->makePartial();
    $providerManager->shouldReceive('makeProvider')->andReturn($provider);
    $providerManager->registerProvider(BaseProvider::class, ['code' => 'test']);

    $response = $providerManager->runEntryPoint('test', 'callback');

    expect($response->getTargetUrl())->toBe('http://localhost/account')
        ->and(Customer::where('email', 'new@example.com')->exists())->toBeFalse()
        ->and(Provider::query()->latest('id')->first()->user_id)->toBe($customer->getKey());
});
