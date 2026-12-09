<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\Security;

use Contao\CoreBundle\Monolog\ContaoContext;
use Contao\FrontendUser;
use Koertho\ContaoChurchTools\Controller\OAuthController;
use Koertho\ContaoChurchTools\Login\Config\ClientConfigResolverInterface;
use Koertho\ContaoChurchTools\Login\OAuth\OAuthClient;
use Koertho\ContaoChurchTools\Login\OAuth\OAuthException;
use Koertho\ContaoChurchTools\Login\OAuth\OAuthState;
use Koertho\ContaoChurchTools\Login\OAuth\StateStorage;
use Koertho\ContaoChurchTools\Login\Provisioning\MemberProvisioner;
use Koertho\ContaoChurchTools\Login\Provisioning\ProvisioningException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Authenticates Contao frontend members from ChurchTools OAuth 2.0 callbacks.
 */
final class FrontendAuthenticator extends AbstractAuthenticator implements InteractiveAuthenticatorInterface
{
    use TargetPathTrait;

    public const FLASH_ERROR_KEY = 'churchtools_login_error';
    public const ERROR_RATE_LIMITED = 'churchtools_login.error.rate_limited';
    public const ERROR_ACCESS_DENIED = 'churchtools_login.error.access_denied';
    public const ERROR_STATE = 'churchtools_login.error.state';
    public const ERROR_ACCOUNT_UNAVAILABLE = 'churchtools_login.error.account_unavailable';
    public const ERROR_GENERIC = 'churchtools_login.error.generic';

    private const ATTR_STATE = '_churchtools_oauth_consumed_state';
    private const ATTR_FAILURE_KEY = '_churchtools_oauth_failure_key';
    private const ATTR_FAILURE_PATH = '_churchtools_oauth_failure_path';

    /**
     * @param UserProviderInterface<FrontendUser> $userProvider
     */
    public function __construct(
        private readonly ClientConfigResolverInterface $configResolver,
        private readonly OAuthClient $oauthClient,
        private readonly StateStorage $stateStorage,
        private readonly MemberProvisioner $memberProvisioner,
        private readonly TargetUrlResolver $targetUrlResolver,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly UserProviderInterface $userProvider,
        private readonly RateLimiterFactoryInterface $callbackRateLimiter,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function isInteractive(): bool
    {
        return true;
    }

    public function supports(Request $request): ?bool
    {
        return 'GET' === $request->getMethod()
            && OAuthController::ROUTE_CALLBACK === $request->attributes->get('_route')
            && $this->configResolver->resolve($request)->isReady();
    }

    public function authenticate(Request $request): Passport
    {
        $limiter = $this->callbackRateLimiter->create($request->getClientIp() ?: 'unknown');
        if ($limiter->consume(0)->getRemainingTokens() <= 0) {
            $request->attributes->set(self::ATTR_FAILURE_KEY, self::ERROR_RATE_LIMITED);
            $this->logger?->warning('ChurchTools OAuth callback rate limit exceeded.', [
                'category' => 'rate_limited',
            ]);

            throw new CustomUserMessageAuthenticationException(self::ERROR_RATE_LIMITED);
        }

        if (!$request->hasSession()) {
            $request->attributes->set(self::ATTR_FAILURE_KEY, self::ERROR_STATE);
            $this->logger?->warning('ChurchTools OAuth callback arrived without session.', [
                'category' => OAuthException::CATEGORY_STATE,
            ]);

            throw new CustomUserMessageAuthenticationException(self::ERROR_STATE);
        }

        $query = $request->query->all();
        $returnedState = \is_string($query['state'] ?? null) ? $query['state'] : null;

        try {
            $oauthState = $this->stateStorage->consume($request->getSession(), $returnedState);
        } catch (OAuthException $e) {
            $request->attributes->set(self::ATTR_FAILURE_KEY, self::ERROR_STATE);
            if (null !== $e->failurePath) {
                $request->attributes->set(self::ATTR_FAILURE_PATH, $e->failurePath);
            }
            $this->logger?->warning('ChurchTools OAuth state validation failed.', [
                'category' => $e->category,
            ]);

            throw new CustomUserMessageAuthenticationException(self::ERROR_STATE);
        }

        $request->attributes->set(self::ATTR_STATE, $oauthState);

        $rawCode = \is_string($query['code'] ?? null) ? $query['code'] : null;
        $rawError = \is_string($query['error'] ?? null) ? $query['error'] : null;

        try {
            $code = $this->oauthClient->parseCallbackCode($rawCode, $rawError);
        } catch (OAuthException $e) {
            $failureKey = OAuthException::CATEGORY_ACCESS_DENIED === $e->category
                ? self::ERROR_ACCESS_DENIED
                : self::ERROR_GENERIC;
            $request->attributes->set(self::ATTR_FAILURE_KEY, $failureKey);
            $this->logger?->warning('ChurchTools OAuth callback reported an error.', [
                'category' => $e->category,
            ]);

            throw new CustomUserMessageAuthenticationException($failureKey);
        }

        $config = $this->configResolver->resolve($request);
        $redirectUri = $this->urlGenerator->generate(OAuthController::ROUTE_CALLBACK, [], UrlGeneratorInterface::ABSOLUTE_URL);

        try {
            $userInfo = $this->oauthClient->fetchUserInfoForCode($config, $code, $redirectUri, $oauthState->codeVerifier);
        } catch (OAuthException $e) {
            $request->attributes->set(self::ATTR_FAILURE_KEY, self::ERROR_GENERIC);
            $this->logger?->warning('ChurchTools OAuth token or userinfo exchange failed.', [
                'category' => $e->category,
            ]);

            throw new CustomUserMessageAuthenticationException(self::ERROR_GENERIC);
        }

        try {
            $username = $this->memberProvisioner->provision($userInfo, $config);
        } catch (ProvisioningException $e) {
            $request->attributes->set(self::ATTR_FAILURE_KEY, self::ERROR_ACCOUNT_UNAVAILABLE);
            $this->logger?->warning('ChurchTools member provisioning failed.', [
                'category' => $e->category,
            ]);

            throw new CustomUserMessageAuthenticationException(self::ERROR_ACCOUNT_UNAVAILABLE);
        }

        $badges = [];
        if ($config->rememberMe) {
            $badges[] = (new RememberMeBadge())->enable();
        }

        return new SelfValidatingPassport(
            new UserBadge($username, $this->userProvider->loadUserByIdentifier(...)),
            $badges,
        );
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        return new ChurchToolsToken($passport->getUser(), $firewallName, $passport->getUser()->getRoles());
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        $user = $token->getUser();
        $oauthState = $request->attributes->get(self::ATTR_STATE);

        if ($user instanceof FrontendUser) {
            $user->lastLogin = $user->currentLogin;
            $user->currentLogin = time();
            $user->save();

            $this->logger?->info(
                \sprintf('User "%s" has logged in via ChurchTools', $user->username),
                ['contao' => new ContaoContext(__METHOD__, ContaoContext::ACCESS, $user->username)],
            );

            $targetUrl = $this->targetUrlResolver->resolveSuccessUrl(
                $request,
                $user,
                $oauthState instanceof OAuthState ? $oauthState->contentElementId : null,
                $oauthState instanceof OAuthState ? $oauthState->targetPath : null,
            );
        } else {
            $targetUrl = $this->targetUrlResolver->fallbackHomeUrl($request);
        }

        if ($request->hasSession()) {
            $this->removeTargetPath($request->getSession(), $firewallName);
        }

        return new RedirectResponse($targetUrl, Response::HTTP_FOUND, ['Cache-Control' => 'no-store, private']);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        $attrKey = $request->attributes->get(self::ATTR_FAILURE_KEY);

        if (\is_string($attrKey)) {
            $flashKey = $attrKey;
        } elseif ($exception instanceof TooManyLoginAttemptsAuthenticationException) {
            $flashKey = self::ERROR_RATE_LIMITED;
        } elseif ($exception instanceof AccountStatusException) {
            $flashKey = self::ERROR_ACCOUNT_UNAVAILABLE;
        } else {
            $flashKey = self::ERROR_GENERIC;
        }

        if (self::ERROR_RATE_LIMITED !== $flashKey) {
            $this->callbackRateLimiter->create($request->getClientIp() ?: 'unknown')->consume(1);
        }

        if ($request->hasSession()) {
            $session = $request->getSession();
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add(self::FLASH_ERROR_KEY, $flashKey);
            }
        }

        $oauthState = $request->attributes->get(self::ATTR_STATE);
        $failurePath = $oauthState instanceof OAuthState
            ? $oauthState->failurePath
            : $request->attributes->get(self::ATTR_FAILURE_PATH);
        $redirectUrl = $this->targetUrlResolver->resolveFailureUrl(
            $request,
            \is_string($failurePath) ? $failurePath : null,
        );

        return new RedirectResponse($redirectUrl, Response::HTTP_FOUND, ['Cache-Control' => 'no-store, private']);
    }
}
