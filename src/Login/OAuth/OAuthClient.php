<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\OAuth;

use Koertho\ContaoChurchTools\ChurchToolsBundle;
use Koertho\ContaoChurchTools\Login\Config\OAuthClientConfig;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OAuth 2.0 + PKCE client for ChurchTools /oauth/* endpoints.
 */
final class OAuthClient
{
    private const MAX_RESPONSE_BYTES = 1048576;

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public function buildCodeChallenge(#[\SensitiveParameter] string $codeVerifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
    }

    public function buildAuthorizationUrl(
        OAuthClientConfig $config,
        string $redirectUri,
        string $state,
        #[\SensitiveParameter] string $codeVerifier,
    ): string {
        $origin = $this->validateClientConfig($config);
        $this->validateRedirectUri($redirectUri);

        if ('' === trim($state) || '' === trim($codeVerifier)) {
            throw new OAuthException('Missing OAuth state or PKCE verifier.', OAuthException::CATEGORY_CONFIGURATION);
        }

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => trim($config->clientId),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => $this->buildCodeChallenge($codeVerifier),
            'code_challenge_method' => 'S256',
        ], '', '&', \PHP_QUERY_RFC3986);

        return $origin.'/oauth/authorize?'.$query;
    }

    public function parseCallbackCode(?string $code, ?string $error): string
    {
        if (null !== $error && '' !== trim($error)) {
            if ('access_denied' === trim($error)) {
                throw new OAuthException('ChurchTools login was denied.', OAuthException::CATEGORY_ACCESS_DENIED);
            }

            throw new OAuthException('ChurchTools returned an OAuth error.', OAuthException::CATEGORY_PROVIDER_ERROR);
        }

        if (null === $code || '' === trim($code)) {
            throw new OAuthException('Missing OAuth authorization code.', OAuthException::CATEGORY_PROVIDER_ERROR);
        }

        return trim($code);
    }

    public function fetchUserInfoForCode(
        OAuthClientConfig $config,
        #[\SensitiveParameter] string $code,
        string $redirectUri,
        #[\SensitiveParameter] string $codeVerifier,
    ): UserInfo {
        $origin = $this->validateClientConfig($config);
        $this->validateRedirectUri($redirectUri);

        if ('' === trim($code) || '' === trim($codeVerifier)) {
            throw new OAuthException('Missing OAuth authorization code or PKCE verifier.', OAuthException::CATEGORY_CONFIGURATION);
        }

        $formBody = [
            'grant_type' => 'authorization_code',
            'client_id' => trim($config->clientId),
            'redirect_uri' => $redirectUri,
            'code' => $code,
            'code_verifier' => $codeVerifier,
        ];
        if ('' !== $config->clientSecret) {
            $formBody['client_secret'] = $config->clientSecret;
        }

        $tokenPayload = $this->requestJson(
            'POST',
            $origin.'/oauth/access_token',
            [
                'headers' => ['Accept' => 'application/json'],
                'body' => $formBody,
            ],
            'ChurchTools OAuth token exchange failed.',
            OAuthException::CATEGORY_TOKEN_EXCHANGE,
        );

        if (\array_key_exists('token_type', $tokenPayload)
            && (!\is_string($tokenPayload['token_type']) || 'bearer' !== strtolower($tokenPayload['token_type']))) {
            throw new OAuthException('ChurchTools OAuth token exchange failed.', OAuthException::CATEGORY_TOKEN_EXCHANGE);
        }

        $accessToken = $tokenPayload['access_token'] ?? null;
        if (!\is_string($accessToken) || '' === $accessToken || 1 === preg_match('/[\x00-\x20\x7f]/', $accessToken)) {
            throw new OAuthException('ChurchTools OAuth token exchange failed.', OAuthException::CATEGORY_TOKEN_EXCHANGE);
        }

        // Fetch identity immediately and discard the bearer token afterwards without persisting it.
        $userInfoPayload = $this->requestJson(
            'GET',
            $origin.'/oauth/userinfo',
            [
                'headers' => [
                    'Authorization' => 'Bearer '.$accessToken,
                    'Accept' => 'application/json',
                ],
            ],
            'ChurchTools OAuth userinfo request failed.',
            OAuthException::CATEGORY_USERINFO,
        );
        unset($accessToken);

        return $this->parseUserInfo($userInfoPayload);
    }

    /**
     * @return array<mixed>
     */
    private function requestJson(
        string $method,
        string $url,
        #[\SensitiveParameter] array $options,
        string $errorMessage,
        string $category,
    ): array {
        $headers = [];
        foreach ($options['headers'] ?? [] as $name => $value) {
            if ((\is_string($name) && 'user-agent' === strtolower($name))
                || (\is_int($name) && \is_string($value) && str_starts_with(strtolower(ltrim($value)), 'user-agent:'))
            ) {
                continue;
            }
            $headers[$name] = $value;
        }
        $headers['User-Agent'] = ChurchToolsBundle::USER_AGENT;
        $options['headers'] = $headers;

        $response = null;
        $status = 0;

        try {
            $response = $this->http->request($method, $url, array_replace($options, [
                'max_redirects' => 0,
                'timeout' => 20,
                'max_duration' => 30,
            ]));

            $status = $response->getStatusCode();
            if (200 !== $status) {
                throw new OAuthException($errorMessage, $category, $status);
            }

            $content = '';
            foreach ($this->http->stream($response) as $chunk) {
                $part = $chunk->getContent();
                if (\strlen($content) + \strlen($part) > self::MAX_RESPONSE_BYTES) {
                    throw new OAuthException($errorMessage, $category, $status);
                }
                $content .= $part;
            }

            $decoded = json_decode($content, true, 64, \JSON_THROW_ON_ERROR);
            if (!\is_array($decoded)) {
                throw new OAuthException($errorMessage, $category, $status);
            }

            return $decoded;
        } catch (OAuthException $e) {
            throw $e;
        } catch (ExceptionInterface|\JsonException|\InvalidArgumentException) {
            throw new OAuthException($errorMessage, $category, $status);
        } finally {
            $response?->cancel();
        }
    }

    /**
     * @param array<mixed> $payload
     */
    private function parseUserInfo(array $payload): UserInfo
    {
        $record = \is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

        $id = $this->parsePositiveId($record['id'] ?? $record['sub'] ?? null);
        $email = $this->parseEmail($record['email'] ?? null);
        $firstName = $this->parseOptionalName($record, 'firstName');
        $lastName = $this->parseOptionalName($record, 'lastName');
        $userName = $this->parseOptionalUserName($record);
        $isArchived = $this->parseIsArchived($record);
        $groups = $this->parseGroupsAndRoles($record);

        return new UserInfo(
            id: $id,
            firstName: $firstName,
            lastName: $lastName,
            email: $email,
            userName: $userName,
            groups: $groups,
            isArchived: $isArchived,
        );
    }

    private function parsePositiveId(mixed $rawId): int
    {
        if (\is_int($rawId)) {
            if ($rawId < 1) {
                throw new OAuthException('ChurchTools OAuth userinfo request failed.', OAuthException::CATEGORY_USERINFO);
            }

            return $rawId;
        }

        if (\is_string($rawId) && 1 === preg_match('/^[0-9]+$/', $rawId)) {
            $validated = filter_var($rawId, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (false !== $validated) {
                return $validated;
            }
        }

        throw new OAuthException('ChurchTools OAuth userinfo request failed.', OAuthException::CATEGORY_USERINFO);
    }

    private function parseEmail(mixed $rawEmail): string
    {
        if (!\is_string($rawEmail)) {
            throw new OAuthException('ChurchTools OAuth userinfo request failed.', OAuthException::CATEGORY_USERINFO);
        }

        $email = trim($rawEmail);
        if ('' === $email || \strlen($email) > 255 || false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw new OAuthException('ChurchTools OAuth userinfo request failed.', OAuthException::CATEGORY_USERINFO);
        }

        return $email;
    }

    /**
     * @param array<mixed> $record
     */
    private function parseOptionalName(array $record, string $key): string
    {
        if (!\array_key_exists($key, $record) || null === $record[$key]) {
            return '';
        }

        if (!\is_string($record[$key])) {
            throw new OAuthException('ChurchTools OAuth userinfo request failed.', OAuthException::CATEGORY_USERINFO);
        }

        return mb_substr(trim($record[$key]), 0, 255, 'UTF-8');
    }

    /**
     * @param array<mixed> $record
     */
    private function parseOptionalUserName(array $record): ?string
    {
        if (!\array_key_exists('userName', $record) || null === $record['userName']) {
            return null;
        }

        if (!\is_string($record['userName'])) {
            throw new OAuthException('ChurchTools OAuth userinfo request failed.', OAuthException::CATEGORY_USERINFO);
        }

        $userName = trim($record['userName']);

        return '' === $userName ? null : $userName;
    }

    /**
     * @param array<mixed> $record
     */
    private function parseIsArchived(array $record): bool
    {
        if (!\array_key_exists('isArchived', $record) || null === $record['isArchived']) {
            return false;
        }

        if (!\is_bool($record['isArchived'])) {
            throw new OAuthException('ChurchTools OAuth userinfo request failed.', OAuthException::CATEGORY_USERINFO);
        }

        return $record['isArchived'];
    }

    /**
     * @param array<mixed> $record
     *
     * @return list<string>|null
     */
    private function parseGroupsAndRoles(array $record): ?array
    {
        foreach (['groups', 'roles'] as $field) {
            if (\array_key_exists($field, $record) && null !== $record[$field] && !\is_array($record[$field])) {
                throw new OAuthException('ChurchTools OAuth userinfo request failed.', OAuthException::CATEGORY_USERINFO);
            }
        }

        $rawGroups = $record['groups'] ?? null;
        $rawRoles = $record['roles'] ?? null;
        if (!\is_array($rawGroups) && !\is_array($rawRoles)) {
            return null;
        }

        $collected = [];
        foreach ([$rawGroups, $rawRoles] as $list) {
            if (!\is_array($list)) {
                continue;
            }
            foreach ($list as $item) {
                if (!\is_string($item)) {
                    throw new OAuthException('ChurchTools OAuth userinfo request failed.', OAuthException::CATEGORY_USERINFO);
                }
                $trimmed = trim($item);
                if ('' !== $trimmed) {
                    $collected[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($collected));
    }

    private function validateClientConfig(OAuthClientConfig $config): string
    {
        if (!$config->isReady()) {
            throw new OAuthException('ChurchTools OAuth login is not configured or enabled.', OAuthException::CATEGORY_CONFIGURATION);
        }

        $origin = $config->instanceUrl;
        if (1 === preg_match('/[\x00-\x20\x7f]/', $origin) || str_contains($origin, '?') || str_contains($origin, '#')) {
            throw new OAuthException('Configure a valid HTTPS ChurchTools origin.', OAuthException::CATEGORY_CONFIGURATION);
        }

        $parts = parse_url($origin);
        if (
            !\is_array($parts)
            || 'https' !== ($parts['scheme'] ?? '')
            || '' === ($parts['host'] ?? '')
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || !\in_array($parts['path'] ?? '', ['', '/'], true)
        ) {
            throw new OAuthException('Configure a valid HTTPS ChurchTools origin.', OAuthException::CATEGORY_CONFIGURATION);
        }

        if (1 === preg_match('/[\x00-\x1f\x7f]/', $config->clientId)) {
            throw new OAuthException('Configure a valid ChurchTools OAuth client ID.', OAuthException::CATEGORY_CONFIGURATION);
        }

        return rtrim($origin, '/');
    }

    private function validateRedirectUri(string $redirectUri): void
    {
        if ('' === $redirectUri || 1 === preg_match('/[\x00-\x20\x7f]/', $redirectUri) || str_contains($redirectUri, '#')) {
            throw new OAuthException('Invalid OAuth redirect URI.', OAuthException::CATEGORY_CONFIGURATION);
        }

        $parts = parse_url($redirectUri);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (
            !\is_array($parts)
            || !\in_array($scheme, ['http', 'https'], true)
            || '' === ($parts['host'] ?? '')
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
        ) {
            throw new OAuthException('Invalid OAuth redirect URI.', OAuthException::CATEGORY_CONFIGURATION);
        }
    }
}
