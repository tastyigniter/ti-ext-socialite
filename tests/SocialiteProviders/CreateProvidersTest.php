<?php

declare(strict_types=1);

namespace Igniter\Socialite\Tests\SocialiteProviders;

use GeneaLabs\LaravelSignInWithApple\Providers\SignInWithAppleProvider;
use Igniter\Socialite\Models\Settings;
use Igniter\Socialite\SocialiteProviders\Apple;
use Igniter\Socialite\SocialiteProviders\Facebook;
use Igniter\Socialite\SocialiteProviders\Google;
use Igniter\Socialite\SocialiteProviders\Twitter;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\One\TwitterProvider;
use Laravel\Socialite\Two\FacebookProvider;
use Laravel\Socialite\Two\GoogleProvider;

// Socialite is not faked here: Laravel decides what $this is inside the function that creates a provider
it('creates the provider through Socialite', function(string $class, string $code, string $expected): void {
    Settings::set('providers', [$code => [
        'client_id' => 'the-id',
        'client_secret' => 'the-secret',
        'identifier' => 'the-id',
        'secret' => 'the-secret',
    ]]);

    new $class($code);

    expect(Socialite::driver($code))->toBeInstanceOf($expected);
})->with([
    'Facebook' => [Facebook::class, 'facebook', FacebookProvider::class],
    'Google' => [Google::class, 'google', GoogleProvider::class],
    'Twitter' => [Twitter::class, 'twitter', TwitterProvider::class],
    'Apple' => [Apple::class, 'sign-in-with-apple', SignInWithAppleProvider::class],
]);

it('redirects to the sign-in page with the saved client and callback address', function(): void {
    Settings::set('providers', ['google' => ['client_id' => 'the-id', 'client_secret' => 'the-secret']]);
    request()->setLaravelSession(session()->driver());

    $provider = new Google('google');

    expect($provider->redirectToProvider()->getTargetUrl())
        ->toStartWith('https://accounts.google.com/')
        ->toContain('client_id=the-id')
        ->toContain('redirect_uri='.urlencode($provider->makeEntryPointUrl('callback')));
});
