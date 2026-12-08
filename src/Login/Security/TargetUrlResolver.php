<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\Security;

use Contao\ContentModel;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\FrontendUser;
use Contao\PageModel;
use Contao\StringUtil;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Validates same-origin login redirect targets and resolves post-login URLs.
 */
final class TargetUrlResolver
{
    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly ContentUrlGenerator $contentUrlGenerator,
        private readonly UriSigner $uriSigner,
        private readonly ?\Closure $clock = null,
    ) {
    }

    public function validateSafeTarget(Request $request, ?string $rawTarget): ?string
    {
        if (null === $rawTarget) {
            return null;
        }

        $target = trim($rawTarget);
        if ('' === $target || 1 === preg_match('/[\x00-\x1f\x7f]/', $target) || str_contains($target, '\\')) {
            return null;
        }

        if (str_starts_with($target, '/')) {
            if (str_starts_with($target, '//')) {
                return null;
            }

            return $request->getSchemeAndHttpHost().$target;
        }

        $parts = parse_url($target);
        if (!\is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!\in_array($scheme, ['http', 'https'], true) || '' === $host || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        if ($scheme !== strtolower($request->getScheme()) || $host !== strtolower((string) $request->getHost())) {
            return null;
        }

        $targetPort = isset($parts['port']) ? (int) $parts['port'] : ('https' === $scheme ? 443 : 80);
        if ($targetPort !== (int) $request->getPort()) {
            return null;
        }

        return $target;
    }

    public function extractRequestedTarget(Request $request): ?string
    {
        $query = $request->query->all();

        if (\array_key_exists('redirect', $query)) {
            $rawRedirect = $query['redirect'];
            if (!\is_string($rawRedirect) || !$this->uriSigner->checkRequest($request)) {
                return null;
            }

            return $this->validateSafeTarget($request, $rawRedirect);
        }

        if (\array_key_exists('target', $query) && \is_string($query['target'])) {
            return $this->validateSafeTarget($request, $query['target']);
        }

        return null;
    }

    public function findPublishedLoginElement(int $contentElementId): ?ContentModel
    {
        if ($contentElementId < 1) {
            return null;
        }

        $this->framework->initialize();
        $element = $this->framework->getAdapter(ContentModel::class)->findById($contentElementId);

        if (!$element instanceof ContentModel || 'churchtools_login' !== $element->type || (bool) $element->invisible) {
            return null;
        }

        $now = null !== $this->clock ? (int) ($this->clock)() : time();
        $start = (string) $element->start;
        $stop = (string) $element->stop;

        if (('' !== $start && (int) $start > $now) || ('' !== $stop && (int) $stop <= $now)) {
            return null;
        }

        return $element;
    }

    public function resolveSuccessUrl(
        Request $request,
        FrontendUser $user,
        ?int $contentElementId,
        ?string $savedTargetPath,
    ): string {
        $element = null !== $contentElementId ? $this->findPublishedLoginElement($contentElementId) : null;

        if ((($element instanceof ContentModel && (bool) $element->redirectBack) || null === $contentElementId)
            && null !== ($safeTarget = $this->validateSafeTarget($request, $savedTargetPath))) {
            return $safeTarget;
        }

        $this->framework->initialize();
        $pageAdapter = $this->framework->getAdapter(PageModel::class);
        $groups = StringUtil::deserialize($user->groups, true);

        if ([] !== $groups) {
            $groupPage = $pageAdapter->findFirstActiveByMemberGroups($groups);
            if ($groupPage instanceof PageModel) {
                return $this->contentUrlGenerator->generate($groupPage, [], UrlGeneratorInterface::ABSOLUTE_URL);
            }
        }

        if ($element instanceof ContentModel && (int) $element->jumpTo > 0) {
            $jumpToPage = $pageAdapter->findPublishedById((int) $element->jumpTo);
            if ($jumpToPage instanceof PageModel) {
                return $this->contentUrlGenerator->generate($jumpToPage, [], UrlGeneratorInterface::ABSOLUTE_URL);
            }
        }

        return $this->fallbackHomeUrl($request);
    }

    public function resolveFailureUrl(Request $request, ?string $savedFailurePath): string
    {
        return $this->validateSafeTarget($request, $savedFailurePath) ?? $this->fallbackHomeUrl($request);
    }

    public function fallbackHomeUrl(Request $request): string
    {
        return $request->getSchemeAndHttpHost().$request->getBasePath().'/';
    }
}
