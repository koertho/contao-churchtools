<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Controller;

use Contao\ContentModel;
use Contao\FrontendUser;
use Koertho\ContaoChurchTools\Login\Config\ClientConfigResolverInterface;
use Koertho\ContaoChurchTools\Login\OAuth\OAuthClient;
use Koertho\ContaoChurchTools\Login\OAuth\OAuthException;
use Koertho\ContaoChurchTools\Login\OAuth\StateStorage;
use Koertho\ContaoChurchTools\Login\Security\FrontendAuthenticator;
use Koertho\ContaoChurchTools\Login\Security\TargetUrlResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Initiates the ChurchTools OAuth 2.0 + PKCE flow and provides the frontend-scoped callback route.
 */
#[AsController]
final class OAuthController
{
    public const ROUTE_START = 'koertho_churchtools_oauth_start';
    public const ROUTE_CALLBACK = 'koertho_churchtools_oauth_callback';

    public function __construct(
        private readonly ClientConfigResolverInterface $configResolver,
        private readonly OAuthClient $oauthClient,
        private readonly StateStorage $stateStorage,
        private readonly TargetUrlResolver $targetUrlResolver,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    #[Route('/_churchtools/oauth/start', name: self::ROUTE_START, defaults: ['_scope' => 'frontend'], methods: ['GET'])]
    public function start(Request $request): Response
    {
        $config = $this->configResolver->resolve($request);
        if (!$config->isReady()) {
            throw new NotFoundHttpException();
        }

        $element = $this->resolveOptionalContentElement($request);
        $ceId = $element instanceof ContentModel ? (int) $element->id : null;
        $requestedTarget = $this->targetUrlResolver->extractRequestedTarget($request);

        $token = $this->tokenStorage->getToken();
        $user = $token?->getUser();
        if ($user instanceof FrontendUser && !$token instanceof RememberMeToken) {
            return new RedirectResponse(
                $this->targetUrlResolver->resolveSuccessUrl($request, $user, $ceId, $requestedTarget),
                Response::HTTP_FOUND,
                ['Cache-Control' => 'no-store, private'],
            );
        }

        $failurePath = $this->targetUrlResolver->validateSafeTarget($request, $request->headers->get('referer'));
        if (null === $failurePath && $element instanceof ContentModel) {
            $failurePath = $this->targetUrlResolver->resolveElementPageUrl($request, $element);
        }
        $session = $request->getSession();
        $oauthState = $this->stateStorage->create($session, $ceId, $requestedTarget, $failurePath);
        $redirectUri = $this->urlGenerator->generate(self::ROUTE_CALLBACK, [], UrlGeneratorInterface::ABSOLUTE_URL);

        try {
            $authUrl = $this->oauthClient->buildAuthorizationUrl(
                $config,
                $redirectUri,
                $oauthState->state,
                $oauthState->codeVerifier,
            );
        } catch (OAuthException $e) {
            $this->logger?->warning('Failed to build ChurchTools OAuth authorization URL.', [
                'category' => $e->category,
            ]);

            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add(FrontendAuthenticator::FLASH_ERROR_KEY, FrontendAuthenticator::ERROR_GENERIC);
            }

            return new RedirectResponse(
                $this->targetUrlResolver->resolveFailureUrl($request, $failurePath),
                Response::HTTP_FOUND,
                ['Cache-Control' => 'no-store, private'],
            );
        }

        return new RedirectResponse($authUrl, Response::HTTP_FOUND, ['Cache-Control' => 'no-store, private']);
    }

    #[Route('/_churchtools/oauth/callback', name: self::ROUTE_CALLBACK, defaults: ['_scope' => 'frontend'], methods: ['GET'])]
    public function callback(): Response
    {
        // Normal requests are intercepted by FrontendAuthenticator; this action is the disabled fallback.
        throw new NotFoundHttpException();
    }

    private function resolveOptionalContentElement(Request $request): ?ContentModel
    {
        $query = $request->query->all();
        if (!\array_key_exists('ce', $query)) {
            return null;
        }

        $rawCe = $query['ce'];
        if (\is_int($rawCe)) {
            $ceId = $rawCe;
        } elseif (\is_string($rawCe) && 1 === preg_match('/^[1-9][0-9]*$/', $rawCe)) {
            $ceId = (int) $rawCe;
        } else {
            throw new NotFoundHttpException();
        }

        $element = $ceId >= 1 ? $this->targetUrlResolver->findPublishedLoginElement($ceId) : null;
        if (!$element instanceof ContentModel) {
            throw new NotFoundHttpException();
        }

        return $element;
    }
}
