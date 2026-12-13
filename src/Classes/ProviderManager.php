<?php

declare(strict_types=1);

namespace Igniter\Socialite\Classes;

use Exception;
use Igniter\Flame\Exception\ApplicationException;
use Igniter\Flame\Exception\SystemException;
use Igniter\Socialite\Models\Provider;
use Igniter\System\Classes\ExtensionManager;
use Igniter\User\Actions\RegisterCustomer;
use Igniter\User\Facades\Auth;
use Igniter\User\Models\Customer;
use Igniter\User\Models\CustomerGroup;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Socialite\AbstractUser as ProviderUser;
use LogicException;
use Symfony\Component\HttpFoundation\RedirectResponse;

class ProviderManager
{
    /**
     * @var array An array of provider types.
     */
    protected $providers;

    /**
     * @var array Cache of social provider registration callbacks.
     */
    protected $providerCallbacks = [];

    /**
     * @var array An array of social provider codes and class names.
     */
    protected $providerHints;

    protected $resolveUserTypeCallbacks = [];

    protected const string DEFAULT_SUCCESS_URL = '/';

    protected const string DEFAULT_ERROR_URL = '/login';

    public function emailVerificationLink(string $code): string
    {
        $link = Event::dispatch('igniter.socialite.emailVerificationLink', [$code], true);

        return is_string($link) && $link !== ''
            ? $link
            : page_url('account.register').'?code='.$code;
    }

    /**
     * Returns a single provider information
     *
     * @return array|null
     */
    public function findProvider($name)
    {
        $name = $this->resolveProvider($name) ?? $name;
        if (!isset($this->providers[$name])) {
            return null;
        }

        return $this->providers[$name];
    }

    /**
     * Returns a class name from a social provide code
     * @return null|string The class name resolved, or null.
     */
    public function resolveProvider($name)
    {
        if ($this->providers === null) {
            $this->listProviders();
        }

        return $this->providerHints[$name] ?? null;
    }

    /**
     * Returns a list of registered social providers.
     * @return array Array keys are class names.
     */
    public function listProviders()
    {
        if ($this->providers === null) {
            $this->loadProviders();
        }

        return $this->providers;
    }

    /**
     * Returns a list of social provider links
     */
    public function listProviderLinks()
    {
        return collect($this->listProviders())->mapWithKeys(function(array $info, $className): array {
            $provider = $this->makeProvider($className, $info);
            if ($provider->isEnabled()) {
                return [$info['code'] => $provider->makeEntryPointUrl('auth')];
            }

            return [];
        });
    }

    /**
     * Load the registered social providers
     */
    public function loadProviders(): void
    {
        $this->providers = [];
        $this->providerHints = [];

        foreach ($this->providerCallbacks as $callback) {
            $callback($this);
        }

        $registeredProviders = resolve(ExtensionManager::class)->getRegistrationMethodValues('registerSocialiteProviders');
        foreach ($registeredProviders as $socialProviders) {
            $this->registerProviders($socialProviders);
        }
    }

    /**
     * Registers the social providers
     */
    public function registerProviders($providers): void
    {
        foreach ($providers as $className => $providerInfo) {
            $this->registerProvider($className, $providerInfo);
        }
    }

    /**
     * Registers a single social provider.
     */
    public function registerProvider($className, $providerInfo = null): void
    {
        $providerCode = $providerInfo['code'] ?? null;
        if (!$providerCode) {
            $providerCode = Str::getClassId($className);
        }

        $this->providers[$className] = $providerInfo;
        $this->providerHints[$providerCode] = $className;
    }

    /**
     * Manually registers social providers for consideration.
     * Usage:
     * <pre>
     *   ProviderManager::registerCallback(function($manager){
     *       $manager->registerProviders([
     *
     *       ]);
     *   });
     * </pre>
     */
    public function registerCallback(callable $definitions): void
    {
        $this->providerCallbacks[] = $definitions;
    }

    /**
     * Makes a social provider object with the supplied configuration
     *
     * @param array|null $providerInfo
     * @return BaseProvider
     * @throws SystemException
     */
    public function makeProvider($className, $providerInfo = null)
    {
        $providerInfo ??= $this->findProvider($className);

        if (!class_exists($className)) {
            throw new SystemException(sprintf("The socialite provider class name '%s' has not been registered", $className));
        }

        $code = array_get($providerInfo, 'code');

        return new $className($code);
    }

    public function resolveUserType(callable $callback): void
    {
        $this->resolveUserTypeCallbacks[] = $callback;
    }

    /**
     * Executes an entry point for registered social providers, defined in routes.php file.
     *
     * @param string $code Social provider code
     * @param string $action auth: redirect to provider or callback: handle response
     *
     * @return RedirectResponse
     */
    public function runEntryPoint($code, $action)
    {
        [$successUrl, $errorUrl] = $this->getRedirectUrls();

        try {
            if (!$providerClassName = $this->resolveProvider($code)) {
                throw new LogicException(sprintf('Unknown socialite provider: %s.', $providerClassName));
            }

            $providerClass = $this->makeProvider($providerClassName);

            if ($action === 'auth') {
                // Only the sign-in link chooses where to return to, and only to a page on this site.
                // The callback and errors use the stored targets, never the request.
                $successUrl = safe_redirect_url(request()->get('success'), self::DEFAULT_SUCCESS_URL);
                $errorUrl = safe_redirect_url(request()->get('error'), self::DEFAULT_ERROR_URL);

                session()->put('igniter_socialite_redirect', [$successUrl, $errorUrl]);

                event('igniter.socialite.beforeRedirect', [$providerClass]);

                return $providerClass->redirectToProvider();
            }

            if ($redirect = $this->handleProviderCallback($providerClass, $errorUrl)) {
                return $redirect;
            }

            // Grab the user associated with this provider. Creates or attach one if need be.
            $redirectUrl = $this->completeCallback();

            session()->forget([
                'igniter_socialite_redirect',
                'igniter_socialite_provider',
            ]);

            return $redirectUrl ?: redirect()->to($successUrl);
        } catch (Exception $ex) {
            flash()->error($ex->getMessage());

            return redirect()->to($errorUrl);
        }
    }

    public function completeCallback(): ?RedirectResponse
    {
        $providerData = $this->getProviderData();

        if (!$providerData || !isset($providerData->user)) {
            return null;
        }

        $providerUser = $providerData->user;
        if (is_null($provider = Provider::find($providerData->id))) {
            return null;
        }

        /** @var Provider $provider */
        $result = event('igniter.socialite.completeCallback', [$providerUser, $provider], true);
        /** @var bool $result */
        if ($result === true) {
            return null;
        }

        // The provider verified this email address only when it is the one stored
        // at callback time. An address typed on the confirm email page is not.
        $verifiedEmail = $providerData->verifiedEmail ?? null;
        $emailVerified = is_string($verifiedEmail) && $verifiedEmail !== ''
            && strcasecmp($verifiedEmail, (string)$providerUser->getEmail()) === 0;

        $user = $this->createOrUpdateUser($providerUser, $provider, $emailVerified);

        $provider->applyUser($user)->save();

        // A new account whose email address was not verified by the provider must
        // be verified with the emailed link before the customer can sign in.
        if ($user instanceof Customer && !$user->hasVerifiedEmail() && $user->wasRecentlyCreated) {
            $user->sendEmailVerification(fn(string $code): string => $this->emailVerificationLink($code));

            flash()->overlay(lang('igniter.user::default.login.alert_account_activation'));

            [, $errorUrl] = $this->getRedirectUrls();

            return redirect()->to($errorUrl);
        }

        // Support custom login handling
        /** @var null|RedirectResponse $result */
        $result = Event::dispatch('igniter.socialite.beforeLogin', [$providerUser, $user], true);
        if ($result instanceof RedirectResponse) {
            return $result;
        }

        Auth::login($user, true);

        Event::dispatch('igniter.socialite.login', [$user], true);

        return null;
    }

    /**
     * Returns the stored success and error URLs. They are checked again when read,
     * so a target stored before this check existed cannot leave this site.
     *
     * @return array{0: string, 1: string}
     */
    protected function getRedirectUrls(): array
    {
        $urls = session()->get('igniter_socialite_redirect');
        $urls = is_array($urls) ? array_values($urls) : [];

        return [
            safe_redirect_url($urls[0] ?? null, self::DEFAULT_SUCCESS_URL),
            safe_redirect_url($urls[1] ?? null, self::DEFAULT_ERROR_URL),
        ];
    }

    public function getProviderData()
    {
        return session()->get('igniter_socialite_provider');
    }

    public function setProviderData(object $providerData): void
    {
        session()->put('igniter_socialite_provider', $providerData);
    }

    protected function handleProviderCallback($providerClass, $errorUrl)
    {
        try {
            $providerUser = $providerClass->handleProviderCallback();

            /** @var Provider $provider */
            $provider = Provider::firstOrNew([
                'user_type' => $this->resolveUserTypeCallback(),
                'provider' => $providerClass->getDriver(),
                'provider_id' => $providerUser->id,
            ]);

            $provider->token = $providerUser->token;
            $provider->save();

            $this->setProviderData((object)[
                'id' => $provider->getKey(),
                'user' => $providerUser,
                'verifiedEmail' => $providerClass->emailIsVerifiedByProvider($providerUser)
                    ? $providerUser->getEmail()
                    : null,
            ]);

            if ($providerClass->shouldConfirmEmail($providerUser)) {
                return redirect()->to(page_url('/confirm-email'));
            }
        } catch (Exception $ex) {
            $providerClass->handleProviderException($ex);

            return redirect()->to($errorUrl);
        }

        return null;
    }

    protected function createOrUpdateUser(ProviderUser $providerUser, Provider $provider, bool $emailVerified = false)
    {
        // A provider account that is already linked signs in to the linked customer,
        // even when the customer has changed their email address since.
        if ($provider->user_id && ($user = Auth::getProvider()->retrieveById($provider->user_id))) {
            return $user;
        }

        if ($user = Auth::getByCredentials(['email' => $providerUser->getEmail()])) {
            // Only link to an existing account when the provider verified the email
            // address, otherwise anyone could take over an account by its email address.
            throw_unless($emailVerified, new ApplicationException(lang('igniter.socialite::default.alert_email_exists')));

            if (!$user->hasVerifiedEmail()) {
                $this->takeOverUnverifiedCustomer($user, $provider);
            }

            return $user;
        }

        $data = [
            'first_name' => $providerUser->getName() ?? 'blank name',
            'email' => $providerUser->getEmail(),
            'password' => str_random(),
            'customer_group_id' => optional(CustomerGroup::getDefault())->getKey(),
            'status' => true,
        ];

        switch ($provider->provider) {
            case 'facebook':
                $data['first_name'] = $providerUser->offsetGet('first_name');
                $data['last_name'] = $providerUser->offsetGet('last_name');
                break;
            case 'google':
                $data['first_name'] = $providerUser->offsetGet('given_name');
                $data['last_name'] = $providerUser->offsetGet('family_name');
                break;
            case 'sign-in-with-apple':
                $data['first_name'] = $providerUser->offsetGet('first_name') ?? $providerUser->getName();
                $data['last_name'] = $providerUser->offsetGet('last_name');
                break;
        }

        if (!$user = Event::dispatch('igniter.socialite.register', [$providerUser, $provider], true)) {
            $user = Auth::getProvider()->register($data, true);

            // The new customer is unverified unless the provider verified the email address.
            if ($emailVerified && $user instanceof Customer) {
                $user->markEmailAsVerified();
                $user->saveCustomerGuestOrder();
            } elseif ($user instanceof Customer) {
                // Guest data is claimed if the verification link is opened in this browser.
                RegisterCustomer::rememberRegistrant($user);
            }
        }

        return $user;
    }

    /**
     * The provider verified the email address of an existing, unverified account.
     * Whoever registered that account never proved they own the address, so the
     * credentials they set (password, API tokens, other social sign-ins) are
     * revoked before the address is verified and guest data is claimed. Otherwise
     * someone could register with another person's email address and wait for them
     * to sign in with a social account (pre-registration account takeover).
     */
    protected function takeOverUnverifiedCustomer(Customer $customer, Provider $provider): void
    {
        $customer->password = str_random(40);
        $customer->save();

        $customer->revokeSessions();

        Provider::query()
            ->whereUser($customer)
            ->whereKeyNot($provider->getKey())
            ->delete();

        $customer->markEmailAsVerified();
        $customer->saveCustomerGuestOrder();
    }

    protected function resolveUserTypeCallback()
    {
        foreach ($this->resolveUserTypeCallbacks as $callback) {
            if ($userType = $callback($this)) {
                return $userType;
            }
        }

        return 'customers';
    }
}
