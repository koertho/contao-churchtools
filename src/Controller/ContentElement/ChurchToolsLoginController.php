<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Controller\ContentElement;

use Contao\ContentModel;
use Contao\CoreBundle\Controller\ContentElement\AbstractContentElementController;
use Contao\CoreBundle\DependencyInjection\Attribute\AsContentElement;
use Contao\CoreBundle\Twig\FragmentTemplate;
use Contao\FrontendUser;
use Contao\PageModel;
use Koertho\ContaoChurchTools\Controller\OAuthController;
use Koertho\ContaoChurchTools\Login\Config\ClientConfigResolverInterface;
use Koertho\ContaoChurchTools\Login\Security\FrontendAuthenticator;
use Koertho\ContaoChurchTools\Login\Security\TargetUrlResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Logout\LogoutUrlGenerator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Renders the ChurchTools OAuth login button, logged-in logout view, and backend preview.
 */
#[AsContentElement(type: 'churchtools_login', category: 'user', template: 'content_element/churchtools_login')]
final class ChurchToolsLoginController extends AbstractContentElementController
{
    public const TRANSLATION_DOMAIN = 'church_tools_login';

    private const ATTR_ERRORS = '_churchtools_login_errors';
    private const ALLOWED_ERROR_KEYS = [
        FrontendAuthenticator::ERROR_RATE_LIMITED,
        FrontendAuthenticator::ERROR_ACCESS_DENIED,
        FrontendAuthenticator::ERROR_STATE,
        FrontendAuthenticator::ERROR_ACCOUNT_UNAVAILABLE,
        FrontendAuthenticator::ERROR_GENERIC,
    ];

    public function __construct(
        private readonly ClientConfigResolverInterface $configResolver,
        private readonly TargetUrlResolver $targetUrlResolver,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly UriSigner $uriSigner,
        private readonly LogoutUrlGenerator $logoutUrlGenerator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    protected function getResponse(FragmentTemplate $template, ContentModel $model, Request $request): Response
    {
        $config = $this->configResolver->resolve($request);

        if ($this->isBackendScope($request)) {
            $status = !$config->enabled ? 'disabled' : (!$config->isReady() ? 'incomplete' : 'ready');
            $rootPage = $this->targetUrlResolver->findRootPageForContentElement($model);
            $dns = $rootPage instanceof PageModel ? trim((string) $rootPage->dns) : '';
            if ('' !== $dns) {
                $scheme = (bool) $rootPage->useSSL ? 'https' : 'http';
                $redirectUri = $scheme.'://'.rtrim($dns, '/').$this->urlGenerator->generate(
                    OAuthController::ROUTE_CALLBACK,
                    [],
                    UrlGeneratorInterface::ABSOLUTE_PATH,
                );
            } else {
                $redirectUri = $this->urlGenerator->generate(
                    OAuthController::ROUTE_CALLBACK,
                    [],
                    UrlGeneratorInterface::ABSOLUTE_URL,
                );
            }

            $template->set('backend_status', $status);
            $template->set('instance_url', trim($config->instanceUrl));
            $template->set('redirect_uri', $redirectUri);

            return $template->getResponse();
        }

        if (!$config->isReady()) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        $user = $this->getUser();
        if ($user && !$user instanceof FrontendUser) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        $isRemembered = false;
        if ($user instanceof FrontendUser) {
            if ($this->container->has('security.authorization_checker') && $this->isGranted('IS_AUTHENTICATED_2FA_IN_PROGRESS')) {
                return new Response(status: Response::HTTP_NO_CONTENT);
            }

            $isRemembered = $this->container->has('security.authorization_checker') && $this->isGranted('IS_REMEMBERED');
            $canReauthenticate = 'error_401' === $this->getPageModel()?->type || null !== $this->resolveSignedRedirect($request);

            if (!$isRemembered || !$canReauthenticate) {
                $logoutTarget = $request->getUri();
                $targetPath = null;

                if ((bool) $model->redirectBack) {
                    [$targetPath] = $this->resolveRedirectTarget($request);
                    if (null !== $targetPath) {
                        $logoutTarget = $targetPath;
                    }
                }

                if (null === $targetPath && (bool) $this->getPageModel()?->protected) {
                    $logoutTarget = $this->targetUrlResolver->fallbackHomeUrl($request);
                }

                $fullName = trim(\sprintf('%s %s', (string) ($user->firstname ?? ''), (string) ($user->lastname ?? '')));
                $displayName = '' !== $fullName ? $fullName : $user->getUserIdentifier();

                $template->set('logout', true);
                $template->set('form_id', 'tl_logout_'.(int) $model->id);
                $template->set('logout_action', $this->logoutUrlGenerator->getLogoutPath());
                $template->set('logout_target_path', $logoutTarget);
                $template->set('logged_in_user', $displayName);

                $response = $template->getResponse();
                $response->setPrivate();
                $response->headers->addCacheControlDirective('no-store');

                return $response;
            }
        }

        $errors = $this->consumeFlashErrors($request);

        $params = (int) $model->id > 0 ? ['ce' => (int) $model->id] : [];
        $targetPath = null;
        $fromReferer = false;

        if ((bool) $model->redirectBack) {
            [$targetPath, $fromReferer] = $this->resolveRedirectTarget($request);
        }

        if (null !== $targetPath) {
            $params['redirect'] = $targetPath;
            $startUrl = $this->uriSigner->sign(
                $this->urlGenerator->generate(OAuthController::ROUTE_START, $params, UrlGeneratorInterface::ABSOLUTE_URL),
            );
        } else {
            $startUrl = $this->urlGenerator->generate(OAuthController::ROUTE_START, $params, UrlGeneratorInterface::ABSOLUTE_PATH);
        }

        $template->set('logout', false);
        $template->set('start_url', $startUrl);
        $template->set('errors', $errors);

        $response = $template->getResponse();
        if ([] !== $errors || $isRemembered) {
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');
        } elseif ($fromReferer) {
            $response->setPrivate();
        }

        return $response;
    }

    /**
     * @return list<string>
     */
    private function consumeFlashErrors(Request $request): array
    {
        $mainRequest = $this->container->has('request_stack')
            ? $this->container->get('request_stack')->getMainRequest()
            : null;
        $attributeBag = ($mainRequest instanceof Request ? $mainRequest : $request)->attributes;

        $cached = $attributeBag->get(self::ATTR_ERRORS);
        if (\is_array($cached)) {
            return $cached;
        }

        if (!$request->hasSession()) {
            return [];
        }

        $hasPreviousSession = $request->cookies->count() > 0 && $request->hasPreviousSession();
        $hasStartedSession = $request->hasSession(true) && $request->getSession()->isStarted();
        if (!$hasPreviousSession && !$hasStartedSession) {
            return [];
        }

        $session = $request->getSession();
        if (!$session instanceof FlashBagAwareSessionInterface) {
            return [];
        }

        $rawKeys = $session->getFlashBag()->get(FrontendAuthenticator::FLASH_ERROR_KEY);
        if ([] === $rawKeys) {
            return [];
        }

        $keys = array_values(array_unique(array_map(
            static fn (mixed $item): string => \is_string($item) && \in_array($item, self::ALLOWED_ERROR_KEYS, true)
                ? $item
                : FrontendAuthenticator::ERROR_GENERIC,
            $rawKeys,
        )));

        $errors = array_map(
            fn (string $key): string => $this->translator->trans($key, [], self::TRANSLATION_DOMAIN),
            $keys,
        );

        $attributeBag->set(self::ATTR_ERRORS, $errors);

        return $errors;
    }

    private function resolveSignedRedirect(Request $request): ?string
    {
        $query = $request->query->all();
        if (!\array_key_exists('redirect', $query) || !\is_string($query['redirect']) || !$this->uriSigner->checkRequest($request)) {
            return null;
        }

        return $this->targetUrlResolver->validateSafeTarget($request, $query['redirect']);
    }

    /**
     * @return array{0: ?string, 1: bool}
     */
    private function resolveRedirectTarget(Request $request): array
    {
        if (\array_key_exists('redirect', $request->query->all())) {
            return [$this->resolveSignedRedirect($request), false];
        }

        $referer = $request->headers->get('referer');
        if (\is_string($referer) && '' !== $referer) {
            $safeReferer = $this->targetUrlResolver->validateSafeTarget($request, $referer);

            return [$safeReferer, null !== $safeReferer];
        }

        return [null, false];
    }
}
