<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\Security;

use Contao\ArticleModel;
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

    public function findRootPageForContentElement(ContentModel $element): ?PageModel
    {
        $page = $this->findPageForContentElement($element);

        return $page instanceof PageModel ? $this->findRootPage($page) : null;
    }

    public function resolveElementPageUrl(Request $request, ContentModel $element): ?string
    {
        $page = $this->findPageForContentElement($element);
        if (!$page instanceof PageModel || 'regular' !== (string) $page->type) {
            return null;
        }

        try {
            $url = $this->contentUrlGenerator->generate($page, [], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (\Throwable) {
            return null;
        }

        return $this->validateSafeTarget($request, $url);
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
        if (!$this->isWithinSchedule((string) $element->start, (string) $element->stop, $now)) {
            return null;
        }

        $topElement = $this->resolveRootContentElement($element, true, $now);
        if (!$topElement instanceof ContentModel) {
            return null;
        }

        if ('tl_article' === (string) $topElement->ptable) {
            if ((int) $topElement->pid < 1) {
                return null;
            }

            $article = $this->framework->getAdapter(ArticleModel::class)->findById((int) $topElement->pid);
            if (
                !$article instanceof ArticleModel
                || !(bool) $article->published
                || !$this->isWithinSchedule((string) $article->start, (string) $article->stop, $now)
                || (int) $article->pid < 1
            ) {
                return null;
            }

            $page = $this->framework->getAdapter(PageModel::class)->findById((int) $article->pid);
            if (
                !$page instanceof PageModel
                || !(bool) $page->published
                || !$this->isWithinSchedule((string) $page->start, (string) $page->stop, $now)
            ) {
                return null;
            }

            $rootPage = $this->findRootPage($page);
            if (
                !$rootPage instanceof PageModel
                || !(bool) $rootPage->published
                || !$this->isWithinSchedule((string) $rootPage->start, (string) $rootPage->stop, $now)
            ) {
                return null;
            }
        }

        return $element;
    }

    private function findPageForContentElement(ContentModel $element): ?PageModel
    {
        $this->framework->initialize();
        $topElement = $this->resolveRootContentElement($element, false, 0);
        if (!$topElement instanceof ContentModel || 'tl_article' !== (string) $topElement->ptable || (int) $topElement->pid < 1) {
            return null;
        }

        $article = $this->framework->getAdapter(ArticleModel::class)->findById((int) $topElement->pid);
        if (!$article instanceof ArticleModel || (int) $article->pid < 1) {
            return null;
        }

        $page = $this->framework->getAdapter(PageModel::class)->findById((int) $article->pid);

        return $page instanceof PageModel ? $page : null;
    }

    private function resolveRootContentElement(ContentModel $element, bool $enforceVisibility, int $now): ?ContentModel
    {
        $contentAdapter = $this->framework->getAdapter(ContentModel::class);
        $cursor = $element;
        $visited = [(int) $element->id => true];

        while ('tl_content' === (string) $cursor->ptable) {
            $parentId = (int) $cursor->pid;
            if ($parentId < 1) {
                return null;
            }

            $parent = $contentAdapter->findById($parentId);
            if (!$parent instanceof ContentModel) {
                return null;
            }

            $resolvedParentId = (int) $parent->id;
            if (isset($visited[$resolvedParentId])) {
                return null;
            }
            $visited[$resolvedParentId] = true;

            if ($enforceVisibility && ((bool) $parent->invisible || !$this->isWithinSchedule((string) $parent->start, (string) $parent->stop, $now))) {
                return null;
            }

            $cursor = $parent;
        }

        return $cursor;
    }

    private function findRootPage(PageModel $page): ?PageModel
    {
        $pageAdapter = $this->framework->getAdapter(PageModel::class);
        $cursor = $page;
        $visited = [];

        while ($cursor instanceof PageModel) {
            $id = (int) $cursor->id;
            if (isset($visited[$id])) {
                return null;
            }
            $visited[$id] = true;

            if ('root' === (string) $cursor->type) {
                return $cursor;
            }

            $parentId = (int) $cursor->pid;
            if ($parentId < 1) {
                return null;
            }

            $cursor = $pageAdapter->findById($parentId);
        }

        return null;
    }

    private function isWithinSchedule(string $start, string $stop, int $now): bool
    {
        return ('' === $start || (int) $start <= $now) && ('' === $stop || (int) $stop > $now);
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
