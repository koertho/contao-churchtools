<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Login;

use Contao\Input;
use Contao\Model\Registry;
use Doctrine\DBAL\Connection;
use Koertho\ContaoChurchTools\Login\OAuth\OAuthClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Exercises active OAuth 2.0 + PKCE frontend login end-to-end inside a real ContaoKernel.
 */
final class LoginFrontendHttpAcceptance
{
    public static function run(
        HttpKernelInterface $kernel,
        Connection $db,
        MockHttpClient $mockHttpClient,
        \Closure $check,
        string $prefix,
    ): void {
        $baseHost = 'https://site.example.invalid';
        $loginPath = '/'.$prefix.'-login';
        $membersPath = '/'.$prefix.'-members';
        $ctPersonId = random_int(900000000, 999999999);
        $unlinkedUsername = $prefix.'_local';
        $unlinkedPassword = 'ValidPass123!';
        $now = time();

        $themeId = null;
        $layoutId = null;
        $rootId = null;
        $loginPageId = null;
        $membersPageId = null;
        $loginArticleId = null;
        $membersArticleId = null;
        $wrapperId = null;
        $ceId = null;
        $nativeLoginId = null;
        $defaultGroupId = null;
        $syncedGroupId = null;
        $manualGroupId = null;
        $unlinkedMemberId = null;

        $cookies = [];
        $previousObjPage = $GLOBALS['objPage'] ?? null;
        $previousLanguage = $GLOBALS['TL_LANGUAGE'] ?? null;

        $send = static function (
            string $method,
            string $url,
            array $post = [],
            array $headers = [],
        ) use ($kernel, &$cookies, $baseHost): Response {
            $server = ['HTTPS' => 'on'];
            if ('POST' === strtoupper($method)) {
                $headers += [
                    'Origin' => $baseHost,
                    'Sec-Fetch-Site' => 'same-origin',
                ];
            }
            foreach ($headers as $name => $value) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
            }

            $_GET = [];
            $_POST = [];
            $_REQUEST = [];
            $_COOKIE = [];
            Registry::getInstance()->reset();
            if (method_exists(Input::class, 'resetCache')) {
                Input::resetCache();
            }

            $request = Request::create($url, $method, $post, $cookies, [], $server);
            $response = $kernel->handle($request);
            if ($kernel instanceof \Symfony\Component\HttpKernel\TerminableInterface) {
                $kernel->terminate($request, $response);
            }

            foreach ($response->headers->getCookies() as $cookie) {
                if ($cookie->isCleared() || null === $cookie->getValue() || '' === $cookie->getValue()) {
                    unset($cookies[$cookie->getName()]);
                } else {
                    $cookies[$cookie->getName()] = $cookie->getValue();
                }
            }

            if ($kernel instanceof \Symfony\Component\HttpKernel\KernelInterface && $kernel->getContainer()->has('services_resetter')) {
                $kernel->getContainer()->get('services_resetter')->reset();
            }

            return $response;
        };

        $resolveUrl = static function (string $location, string $fallbackBase) use ($baseHost): string {
            if ('' === $location) {
                return $fallbackBase;
            }

            if (str_starts_with($location, 'http://') || str_starts_with($location, 'https://')) {
                return $location;
            }

            if (str_starts_with($location, '/')) {
                return $baseHost.$location;
            }

            return rtrim($fallbackBase, '/').'/'.ltrim($location, '/');
        };

        try {
            // Groups
            $db->insert('tl_member_group', [
                'name' => $prefix.' Default',
                'tstamp' => $now,
                'ct_default_group' => 1,
                'ct_group_identifier' => null,
            ]);
            $defaultGroupId = (int) $db->lastInsertId();

            $db->insert('tl_member_group', [
                'name' => $prefix.' Technik Leiter',
                'tstamp' => $now,
                'ct_default_group' => 0,
                'ct_group_identifier' => 'Technik_Leiter',
            ]);
            $syncedGroupId = (int) $db->lastInsertId();

            $db->insert('tl_member_group', [
                'name' => $prefix.' Manual',
                'tstamp' => $now,
                'ct_default_group' => 0,
                'ct_group_identifier' => null,
            ]);
            $manualGroupId = (int) $db->lastInsertId();

            // Theme & Layout
            $db->insert('tl_theme', ['name' => $prefix.' Theme', 'tstamp' => $now]);
            $themeId = (int) $db->lastInsertId();

            $layoutData = [
                'pid' => $themeId,
                'name' => $prefix.' Layout',
                'tstamp' => $now,
                'template' => 'page/layout',
                'modules' => serialize([['mod' => 0, 'col' => 'main', 'enable' => 1]]),
            ];
            if ($db->createSchemaManager()->introspectTable('tl_layout')->hasColumn('type')) {
                $layoutData['type'] = 'modern';
            }
            $db->insert('tl_layout', $layoutData);
            $layoutId = (int) $db->lastInsertId();

            // Pages
            $db->insert('tl_page', [
                'pid' => 0,
                'title' => $prefix.' Root',
                'alias' => $prefix.'-root',
                'type' => 'root',
                'dns' => 'site.example.invalid',
                'useSSL' => 1,
                'language' => 'en',
                'fallback' => 1,
                'published' => 1,
                'includeLayout' => 1,
                'layout' => $layoutId,
                'enforceTwoFactor' => 1,
                'dateFormat' => 'Y-m-d',
                'timeFormat' => 'H:i',
                'datimFormat' => 'Y-m-d H:i',
                'urlSuffix' => '',
                'tstamp' => $now,
            ]);
            $rootId = (int) $db->lastInsertId();

            $db->insert('tl_page', [
                'pid' => $rootId,
                'title' => $prefix.' Members',
                'alias' => $prefix.'-members',
                'type' => 'regular',
                'published' => 1,
                'protected' => 1,
                'groups' => serialize([(string) $defaultGroupId]),
                'sorting' => 128,
                'tstamp' => $now,
            ]);
            $membersPageId = (int) $db->lastInsertId();

            $db->insert('tl_page', [
                'pid' => $rootId,
                'title' => $prefix.' Login',
                'alias' => $prefix.'-login',
                'type' => 'regular',
                'published' => 1,
                'sorting' => 256,
                'tstamp' => $now,
            ]);
            $loginPageId = (int) $db->lastInsertId();

            // Articles & content elements
            $db->insert('tl_article', [
                'pid' => $membersPageId,
                'title' => $prefix.' Members Article',
                'alias' => $prefix.'-members-article',
                'inColumn' => 'main',
                'published' => 1,
                'sorting' => 128,
                'tstamp' => $now,
            ]);
            $membersArticleId = (int) $db->lastInsertId();

            $db->insert('tl_article', [
                'pid' => $loginPageId,
                'title' => $prefix.' Login Article',
                'alias' => $prefix.'-login-article',
                'inColumn' => 'main',
                'published' => 1,
                'sorting' => 128,
                'tstamp' => $now,
            ]);
            $loginArticleId = (int) $db->lastInsertId();

            $db->insert('tl_content', [
                'pid' => $loginArticleId,
                'ptable' => 'tl_article',
                'type' => 'element_group',
                'sorting' => 128,
                'tstamp' => $now,
            ]);
            $wrapperId = (int) $db->lastInsertId();

            $db->insert('tl_content', [
                'pid' => $wrapperId,
                'ptable' => 'tl_content',
                'type' => 'churchtools_login',
                'redirectBack' => 1,
                'jumpTo' => $membersPageId,
                'sorting' => 128,
                'tstamp' => $now,
            ]);
            $ceId = (int) $db->lastInsertId();

            $db->insert('tl_content', [
                'pid' => $loginArticleId,
                'ptable' => 'tl_article',
                'type' => 'login',
                'jumpTo' => $membersPageId,
                'sorting' => 256,
                'tstamp' => $now,
            ]);
            $nativeLoginId = (int) $db->lastInsertId();

            // 1. Anonymous render & HTTP-cache safety (nested element_group rendering verified too)
            $anonLogin = $send('GET', $baseHost.$loginPath);
            $anonHtml = (string) $anonLogin->getContent();
            $check(Response::HTTP_OK === $anonLogin->getStatusCode(), 'Anonymous login page returns HTTP 200; got '.$anonLogin->getStatusCode());
            $check(str_contains($anonHtml, 'Sign in with ChurchTools'), 'Nested churchtools_login renders sign-in button');
            $check(1 === preg_match('/href="([^"]*\/_churchtools\/oauth\/start[^"]*)"/', $anonHtml, $startMatches), 'Login button links to /_churchtools/oauth/start');
            $check(!\array_key_exists('MOCKSESSID', $cookies), 'Anonymous login view does not start a PHP session');
            $startPath = html_entity_decode($startMatches[1], \ENT_QUOTES | \ENT_HTML5);
            $check(str_contains($startPath, 'ce='.$ceId), 'Login start link carries nested element ID');

            // 2. First-time OAuth 2.0 + PKCE login
            $startResponse = $send('GET', $resolveUrl($startPath, $baseHost), [], ['Referer' => $baseHost.$loginPath]);
            $check(Response::HTTP_FOUND === $startResponse->getStatusCode(), 'OAuth start redirects with HTTP 302; got '.$startResponse->getStatusCode());
            $check(str_contains((string) $startResponse->headers->get('Cache-Control'), 'no-store'), 'OAuth start sets no-store');
            $authorizeUrl = (string) $startResponse->headers->get('Location');
            $check(str_starts_with($authorizeUrl, 'https://churchtools.example.invalid/oauth/authorize?'), 'OAuth start redirects to ChurchTools authorize endpoint');
            parse_str((string) parse_url($authorizeUrl, \PHP_URL_QUERY), $authQuery);
            $check('code' === ($authQuery['response_type'] ?? null), 'Authorize request sets response_type=code');
            $check('matrix-client-id' === ($authQuery['client_id'] ?? null), 'Authorize request sends configured client_id');
            $check($baseHost.'/_churchtools/oauth/callback' === ($authQuery['redirect_uri'] ?? null), 'Authorize request sends exact callback redirect_uri');
            $check('S256' === ($authQuery['code_challenge_method'] ?? null), 'Authorize request uses PKCE S256');
            $check(\is_string($authQuery['state'] ?? null) && '' !== $authQuery['state'], 'Authorize request includes non-empty state');
            $check(\is_string($authQuery['code_challenge'] ?? null) && '' !== $authQuery['code_challenge'], 'Authorize request includes PKCE challenge');

            $expectedChallenge = $authQuery['code_challenge'];
            $tokenCalled = false;
            $userinfoCalled = false;
            $mockHttpClient->setResponseFactory(static function (string $method, string $url, array $options) use (
                $baseHost,
                $expectedChallenge,
                $ctPersonId,
                $prefix,
                &$tokenCalled,
                &$userinfoCalled,
            ): MockResponse {
                if ('POST' === $method && 'https://churchtools.example.invalid/oauth/access_token' === $url) {
                    $tokenCalled = true;
                    parse_str((string) ($options['body'] ?? ''), $form);
                    $verifier = (string) ($form['code_verifier'] ?? '');
                    $computedChallenge = (new OAuthClient(new MockHttpClient()))->buildCodeChallenge($verifier);
                    if (
                        'authorization_code' !== ($form['grant_type'] ?? null)
                        || 'matrix-client-id' !== ($form['client_id'] ?? null)
                        || 'matrix-client-secret' !== ($form['client_secret'] ?? null)
                        || $baseHost.'/_churchtools/oauth/callback' !== ($form['redirect_uri'] ?? null)
                        || 'code-1' !== ($form['code'] ?? null)
                        || !hash_equals($expectedChallenge, $computedChallenge)
                    ) {
                        return new MockResponse('{"error":"invalid_grant"}', ['http_code' => 400]);
                    }

                    return new MockResponse(json_encode([
                        'token_type' => 'Bearer',
                        'expires_in' => 3600,
                        'access_token' => 'first-access-token',
                    ], \JSON_THROW_ON_ERROR));
                }

                if ('GET' === $method && 'https://churchtools.example.invalid/oauth/userinfo' === $url) {
                    $userinfoCalled = true;
                    if (!\in_array('Authorization: Bearer first-access-token', $options['headers'] ?? [], true)) {
                        return new MockResponse('{"error":"unauthorized"}', ['http_code' => 401]);
                    }

                    return new MockResponse(json_encode([
                        'id' => $ctPersonId,
                        'firstName' => 'Ada',
                        'lastName' => 'Lovelace',
                        'email' => $prefix.'-ada@example.invalid',
                        'groups' => ['Technik'],
                        'roles' => ['Technik_Leiter'],
                    ], \JSON_THROW_ON_ERROR));
                }

                return new MockResponse('{"error":"unexpected_request"}', ['http_code' => 500]);
            });

            $callbackResponse = $send('GET', $baseHost.'/_churchtools/oauth/callback?code=code-1&state='.rawurlencode($authQuery['state']));
            $check($tokenCalled, 'Callback exchanged authorization code at /oauth/access_token');
            $check($userinfoCalled, 'Callback fetched identity at /oauth/userinfo');
            $check(Response::HTTP_FOUND === $callbackResponse->getStatusCode(), 'Callback redirects after successful login; got '.$callbackResponse->getStatusCode());
            $check(str_contains((string) $callbackResponse->headers->get('Cache-Control'), 'no-store'), 'Callback response sets no-store');
            $check($baseHost.$membersPath === $callbackResponse->headers->get('Location'), 'First login redirects to element jumpTo; got '.(string) $callbackResponse->headers->get('Location'));

            $memberRow = $db->fetchAssociative('SELECT id, username, password, firstname, lastname, groups, currentLogin, ct_last_sync FROM tl_member WHERE ct_person_id = ?', [$ctPersonId]);
            $check(\is_array($memberRow), 'Provisioned member row exists by ct_person_id');
            $check('ct_'.$ctPersonId === $memberRow['username'], 'Provisioned username is ct_<personId>');
            $check('' === $memberRow['password'], 'Provisioned member has empty local password');
            $check('Ada' === $memberRow['firstname'] && 'Lovelace' === $memberRow['lastname'], 'Provisioned profile matches userinfo');
            $assignedGroups = self::deserializeIds($memberRow['groups'] ?? null);
            $check(\in_array($defaultGroupId, $assignedGroups, true) && \in_array($syncedGroupId, $assignedGroups, true), 'Default and mapped groups assigned on creation');
            $check((int) $memberRow['currentLogin'] > 0 && (int) $memberRow['ct_last_sync'] > 0, 'currentLogin and ct_last_sync populated');

            // 3. Protected page access (also verifies ChurchToolsToken bypasses enforceTwoFactor=1) & logout view
            $membersResponse = $send('GET', $baseHost.$membersPath);
            $check(Response::HTTP_OK === $membersResponse->getStatusCode(), 'Protected page accessible with ChurchToolsToken despite root enforceTwoFactor=1; got '.$membersResponse->getStatusCode());

            $loggedInView = $send('GET', $baseHost.$loginPath);
            $loggedInHtml = (string) $loggedInView->getContent();
            $check(Response::HTTP_OK === $loggedInView->getStatusCode(), 'Logged-in login page returns HTTP 200');
            $check($loggedInView->headers->hasCacheControlDirective('private') && $loggedInView->headers->hasCacheControlDirective('no-store'), 'Logged-in view sets private, no-store');
            $check(str_contains($loggedInHtml, 'Signed in as Ada Lovelace.'), 'Logged-in view displays member name');
            [$logoutAction, $logoutPost] = self::extractForm($loggedInHtml, 'tl_logout_'.$ceId);

            // 4. Native Contao logout POST
            $logoutResponse = $send('POST', $resolveUrl($logoutAction, $baseHost.$loginPath), $logoutPost);
            $check(Response::HTTP_FOUND === $logoutResponse->getStatusCode(), 'Native logout POST redirects with HTTP 302; got '.$logoutResponse->getStatusCode());
            $afterLogout = $send('GET', $baseHost.$membersPath);
            $check(Response::HTTP_OK !== $afterLogout->getStatusCode(), 'Protected page denied after logout; got '.$afterLogout->getStatusCode());

            // 5. Password login lock (PasswordLoginGuardListener) in full Symfony Security stack
            $passwordHash = password_hash($unlinkedPassword, PASSWORD_DEFAULT);
            $db->update('tl_member', ['password' => $passwordHash], ['id' => (int) $memberRow['id']]);

            $cookies = [];
            $lockedFormPage = $send('GET', $baseHost.$loginPath);
            [$loginAction, $loginPost] = self::extractForm((string) $lockedFormPage->getContent(), 'tl_login_'.$nativeLoginId);
            $loginPost['username'] = 'ct_'.$ctPersonId;
            $loginPost['password'] = $unlinkedPassword;
            $lockedSubmit = $send('POST', $resolveUrl($loginAction, $baseHost.$loginPath), $loginPost);
            $check(Response::HTTP_FOUND === $lockedSubmit->getStatusCode() || Response::HTTP_OK === $lockedSubmit->getStatusCode(), 'Locked member password login returns valid HTTP response; got '.$lockedSubmit->getStatusCode());
            $lockedMembers = $send('GET', $baseHost.$membersPath);
            $check(Response::HTTP_OK !== $lockedMembers->getStatusCode(), 'Password login blocked for ChurchTools-linked member');

            // Control: unlinked member with the exact same password succeeds
            $db->insert('tl_member', [
                'username' => $unlinkedUsername,
                'email' => $prefix.'-local@example.invalid',
                'firstname' => 'Local',
                'lastname' => 'Member',
                'password' => $passwordHash,
                'login' => 1,
                'disable' => 0,
                'groups' => serialize([(string) $defaultGroupId]),
                'ct_person_id' => null,
                'tstamp' => $now,
                'dateAdded' => $now,
            ]);
            $unlinkedMemberId = (int) $db->lastInsertId();

            $cookies = [];
            $unlinkedFormPage = $send('GET', $baseHost.$loginPath);
            [$unlinkedAction, $unlinkedPost] = self::extractForm((string) $unlinkedFormPage->getContent(), 'tl_login_'.$nativeLoginId);
            $unlinkedPost['username'] = $unlinkedUsername;
            $unlinkedPost['password'] = $unlinkedPassword;
            $unlinkedSubmit = $send('POST', $resolveUrl($unlinkedAction, $baseHost.$loginPath), $unlinkedPost);
            $check(Response::HTTP_FOUND === $unlinkedSubmit->getStatusCode(), 'Unlinked member password login redirects with HTTP 302; got '.$unlinkedSubmit->getStatusCode());
            // Temporarily disable root enforceTwoFactor so the unlinked control member (without 2FA) can access the protected page.
            $db->update('tl_page', ['enforceTwoFactor' => 0], ['id' => $rootId]);
            $unlinkedMembers = $send('GET', $baseHost.$membersPath);
            $db->update('tl_page', ['enforceTwoFactor' => 1], ['id' => $rootId]);
            $check(Response::HTTP_OK === $unlinkedMembers->getStatusCode(), 'Unlinked member password login succeeds and grants protected page access; got '.$unlinkedMembers->getStatusCode());

            // 6. Repeat OAuth login: profile update, mapped group removal, default + manual groups retained
            $db->update(
                'tl_member',
                ['groups' => serialize([(string) $defaultGroupId, (string) $syncedGroupId, (string) $manualGroupId])],
                ['id' => (int) $memberRow['id']],
            );
            $cookies = [];
            $repeatStart = $send('GET', $baseHost.'/_churchtools/oauth/start?ce='.$ceId, [], ['Referer' => $baseHost.$loginPath]);
            parse_str((string) parse_url((string) $repeatStart->headers->get('Location'), \PHP_URL_QUERY), $repeatQuery);
            $mockHttpClient->setResponseFactory(static function (string $method, string $url) use ($ctPersonId, $prefix): MockResponse {
                if ('POST' === $method && 'https://churchtools.example.invalid/oauth/access_token' === $url) {
                    return new MockResponse('{"token_type":"Bearer","access_token":"repeat-access-token"}');
                }
                if ('GET' === $method && 'https://churchtools.example.invalid/oauth/userinfo' === $url) {
                    return new MockResponse(json_encode([
                        'id' => $ctPersonId,
                        'firstName' => 'Grace',
                        'lastName' => 'Hopper',
                        'email' => $prefix.'-ada@example.invalid',
                        'groups' => [],
                        'roles' => [],
                    ], \JSON_THROW_ON_ERROR));
                }

                return new MockResponse('{"error":"unexpected_request"}', ['http_code' => 500]);
            });
            $repeatCallback = $send('GET', $baseHost.'/_churchtools/oauth/callback?code=code-2&state='.rawurlencode($repeatQuery['state']));
            $check(Response::HTTP_FOUND === $repeatCallback->getStatusCode(), 'Repeat OAuth login succeeds');
            $updatedRow = $db->fetchAssociative('SELECT firstname, lastname, groups FROM tl_member WHERE id = ?', [(int) $memberRow['id']]);
            $check('Grace' === $updatedRow['firstname'] && 'Hopper' === $updatedRow['lastname'], 'Repeat OAuth login updates profile fields');
            $updatedGroups = self::deserializeIds($updatedRow['groups'] ?? null);
            $check(
                \in_array($defaultGroupId, $updatedGroups, true)
                && \in_array($manualGroupId, $updatedGroups, true)
                && !\in_array($syncedGroupId, $updatedGroups, true),
                'Repeat OAuth login removes revoked mapped group while preserving default and manual groups',
            );

            // 7. OAuth failure without Referer (no-referrer fallback to element page + flash message)
            $cookies = [];
            $noRefStart = $send('GET', $baseHost.'/_churchtools/oauth/start?ce='.$ceId);
            parse_str((string) parse_url((string) $noRefStart->headers->get('Location'), \PHP_URL_QUERY), $noRefQuery);
            $deniedCallback = $send('GET', $baseHost.'/_churchtools/oauth/callback?error=access_denied&state='.rawurlencode($noRefQuery['state']));
            $check(Response::HTTP_FOUND === $deniedCallback->getStatusCode(), 'Denied OAuth callback redirects with HTTP 302');
            $check($baseHost.$loginPath === $deniedCallback->headers->get('Location'), 'Denied callback without Referer falls back to login element page; got '.(string) $deniedCallback->headers->get('Location'));
            $flashPage = $send('GET', (string) $deniedCallback->headers->get('Location'));
            $check(Response::HTTP_OK === $flashPage->getStatusCode(), 'Failure redirect page returns HTTP 200');
            $check($flashPage->headers->hasCacheControlDirective('private') && $flashPage->headers->hasCacheControlDirective('no-store'), 'Failure flash page sets private, no-store');
            $check(str_contains((string) $flashPage->getContent(), 'Sign-in via ChurchTools was cancelled.'), 'Failure page renders translated access_denied flash message');
        } finally {
            $GLOBALS['objPage'] = $previousObjPage;
            $GLOBALS['TL_LANGUAGE'] = $previousLanguage;

            $provisionedMemberId = $db->fetchOne('SELECT id FROM tl_member WHERE ct_person_id = ?', [$ctPersonId]);
            if (false !== $provisionedMemberId) {
                $db->delete('tl_member', ['id' => (int) $provisionedMemberId]);
            }
            if (null !== $unlinkedMemberId) {
                $db->delete('tl_member', ['id' => $unlinkedMemberId]);
            }
            foreach ([$ceId, $nativeLoginId, $wrapperId] as $id) {
                if (null !== $id) {
                    $db->delete('tl_content', ['id' => $id]);
                }
            }
            foreach ([$loginArticleId, $membersArticleId] as $id) {
                if (null !== $id) {
                    $db->delete('tl_article', ['id' => $id]);
                }
            }
            foreach ([$loginPageId, $membersPageId, $rootId] as $id) {
                if (null !== $id) {
                    $db->delete('tl_page', ['id' => $id]);
                }
            }
            if (null !== $layoutId) {
                $db->delete('tl_layout', ['id' => $layoutId]);
            }
            if (null !== $themeId) {
                $db->delete('tl_theme', ['id' => $themeId]);
            }
            foreach ([$defaultGroupId, $syncedGroupId, $manualGroupId] as $id) {
                if (null !== $id) {
                    $db->delete('tl_member_group', ['id' => $id]);
                }
            }
            $db->executeStatement('DELETE FROM tl_log WHERE username LIKE ? OR username = ?', [$prefix.'%', 'ct_'.$ctPersonId]);

            $check(false === $db->fetchOne('SELECT id FROM tl_member WHERE ct_person_id = ?', [$ctPersonId]), 'Cleanup removed provisioned member');
            $check(0 === (int) $db->fetchOne('SELECT COUNT(*) FROM tl_page WHERE alias LIKE ?', [$prefix.'%']), 'Cleanup removed fixture pages');
        }
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function extractForm(string $html, string $formId): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $forms = $xpath->query('//form[@id="'.$formId.'"]');
        if (false === $forms || 0 === $forms->length || !$forms->item(0) instanceof \DOMElement) {
            throw new \RuntimeException('Missing form #'.$formId.' in rendered HTML.');
        }

        $action = $forms->item(0)->getAttribute('action');
        $pairs = [];
        foreach ($xpath->query('//form[@id="'.$formId.'"]//*[@name]') as $control) {
            if (!$control instanceof \DOMElement || $control->hasAttribute('disabled')) {
                continue;
            }
            $name = $control->getAttribute('name');
            $type = $control->getAttribute('type');
            if (\in_array($type, ['submit', 'button'], true) || (\in_array($type, ['checkbox', 'radio'], true) && !$control->hasAttribute('checked'))) {
                continue;
            }
            $pairs[] = rawurlencode($name).'='.rawurlencode($control->getAttribute('value'));
        }

        parse_str(implode('&', $pairs), $post);
        if (!isset($post['REQUEST_TOKEN'])) {
            throw new \RuntimeException('Expected CSRF REQUEST_TOKEN in form #'.$formId.'.');
        }

        return [$action, $post];
    }

    /**
     * @return list<int>
     */
    private static function deserializeIds(mixed $raw): array
    {
        if (!\is_string($raw) || '' === $raw) {
            return [];
        }
        $data = @unserialize($raw, ['allowed_classes' => false]);
        if (!\is_array($data)) {
            return [];
        }

        return array_values(array_map('intval', $data));
    }
}
