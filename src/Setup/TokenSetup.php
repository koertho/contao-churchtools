<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Setup;

use Koertho\ContaoChurchTools\Api\ApiException;
use Koertho\ContaoChurchTools\Api\Transport;

final class TokenSetup
{
    public const string ENV_VAR_PATTERN = '/^_?[A-Z][A-Z0-9_]*$/D';

    public function __construct(
        private readonly Transport $transport,
        #[\SensitiveParameter] private readonly string $username,
        #[\SensitiveParameter] private readonly string $password,
    ) {
    }

    /** Authenticates with setup credentials and returns a verified login token. */
    public function retrieve(): string
    {
        if ($this->username === '' || $this->password === '') {
            throw new ApiException('Configure setup credentials before explicit token setup.');
        }
        [$login, $headers] = $this->transport->request('POST', '/api/login', [
            'json' => ['username' => $this->username, 'password' => $this->password],
        ]);
        $personId = $login['data']['personId'] ?? null;
        if (!is_int($personId) || $personId < 1) {
            throw new ApiException('Token setup login did not identify an account.');
        }
        $cookies = [];
        foreach ($headers['set-cookie'] ?? [] as $cookie) {
            $pair = explode(';', $cookie, 2)[0];
            if (str_contains($pair, '=') && !preg_match('/[\r\n]/', $pair)) {
                $cookies[] = $pair;
            }
        }
        if ($cookies === []) {
            throw new ApiException('Token setup did not receive a login session.');
        }
        $session = ['headers' => ['Cookie' => implode('; ', $cookies)]];
        [$account] = $this->transport->request('GET', '/api/whoami', $session + ['query' => ['only_allow_authenticated' => 'true']]);
        if (($account['data']['id'] ?? null) !== $personId) {
            throw new ApiException('Token setup account verification failed.');
        }
        [$response] = $this->transport->request('GET', '/api/persons/'.$personId.'/logintoken', $session);
        $token = $response['data'];
        if (!is_string($token) || $token === '' || preg_match('/[\x00-\x20\x7f]/', $token)) {
            throw new ApiException('Token setup received an invalid token.');
        }
        // No Cookie header or password: verify independent token authentication.
        [$verified] = $this->transport->request('GET', '/api/whoami', [
            'headers' => ['Authorization' => 'Login '.$token], 'query' => ['only_allow_authenticated' => 'true'],
        ]);
        if (($verified['data']['id'] ?? null) !== $personId) {
            throw new ApiException('Token-only account verification failed.');
        }

        return $token;
    }

    /** Creates a new raw-token file, never replaces an existing file or symlink. */
    public function save(string $destination): void
    {
        if (!str_starts_with($destination, '/') || str_contains($destination, "\0")
            || !is_dir(dirname($destination)) || file_exists($destination) || is_link($destination)) {
            throw new ApiException('Select a new absolute local secret file in an existing private directory.');
        }
        $token = $this->retrieve();
        $this->writeNewPrivateFile($destination, $token);
    }

    /** Writes or updates a token variable in a dotenv file, refusing symlinks. */
    public function saveToEnvFile(string $destination, string $variableName, bool $overwrite = false): void
    {
        if (!preg_match(self::ENV_VAR_PATTERN, $variableName)) {
            throw new ApiException('Select a valid uppercase environment variable name (A-Z, 0-9, _).');
        }
        if (!str_starts_with($destination, '/') || str_contains($destination, "\0")
            || !is_dir(dirname($destination)) || is_link($destination)
            || (file_exists($destination) && !is_file($destination))) {
            throw new ApiException('Select a valid absolute local environment file in an existing directory.');
        }

        $pattern = '/^([ \t]*(?:export[ \t]+)?)'.preg_quote($variableName, '/').'[ \t]*=[^\r\n]*(\r?)$/m';
        $exists = file_exists($destination);
        if ($exists) {
            $existing = @file_get_contents($destination);
            if ($existing === false) {
                throw new ApiException('Cannot read the selected environment file.');
            }
            if (!$overwrite && preg_match($pattern, $existing) === 1) {
                throw new ApiException(sprintf('Environment variable %s already exists in the selected file. Pass --force to overwrite it.', $variableName));
            }
        }

        $token = $this->retrieve();
        $formattedValue = $this->formatEnvValue($token);
        $entry = $variableName.'='.$formattedValue;

        clearstatcache(true, $destination);
        if (is_link($destination)) {
            throw new ApiException('Select a valid absolute local environment file in an existing directory.');
        }

        if (!file_exists($destination)) {
            $file = @fopen($destination, 'xb');
            if ($file === false) {
                throw new ApiException('Cannot create the selected environment file.');
            }
            try {
                $content = $entry."\n";
                if (@fwrite($file, $content) !== strlen($content) || !@fflush($file)) {
                    throw new ApiException('Cannot write the selected environment file.');
                }
            } catch (\Throwable) {
                @unlink($destination);
                throw new ApiException('Cannot write the selected environment file.');
            } finally {
                fclose($file);
            }

            return;
        }

        if (!is_file($destination)) {
            throw new ApiException('Select a valid absolute local environment file in an existing directory.');
        }

        $file = @fopen($destination, 'r+b');
        if ($file === false) {
            throw new ApiException('Cannot open the selected environment file for writing.');
        }
        try {
            if (!flock($file, LOCK_EX)) {
                throw new ApiException('Cannot lock the selected environment file.');
            }
            try {
                $existing = stream_get_contents($file);
                if (!is_string($existing)) {
                    throw new ApiException('Cannot read the selected environment file.');
                }
                if (preg_match($pattern, $existing) === 1) {
                    if (!$overwrite) {
                        throw new ApiException(sprintf('Environment variable %s already exists in the selected file. Pass --force to overwrite it.', $variableName));
                    }
                    $updated = preg_replace_callback(
                        $pattern,
                        static fn (array $matches): string => $matches[1].$entry.$matches[2],
                        $existing,
                    );
                    if (!is_string($updated)) {
                        throw new ApiException('Cannot update the selected environment file.');
                    }
                } else {
                    $eol = str_contains($existing, "\r\n") ? "\r\n" : "\n";
                    $separator = $existing !== '' && !str_ends_with($existing, "\n") ? $eol : '';
                    $updated = $existing.$separator.$entry.$eol;
                }

                if (!rewind($file) || !ftruncate($file, 0) || @fwrite($file, $updated) !== strlen($updated) || !@fflush($file)) {
                    throw new ApiException('Cannot write the selected environment file.');
                }
            } finally {
                flock($file, LOCK_UN);
            }
        } finally {
            fclose($file);
        }
    }

    private function formatEnvValue(#[\SensitiveParameter] string $token): string
    {
        if (str_contains($token, "'")) {
            throw new ApiException('Token contains characters that cannot be safely encoded in a dotenv file.');
        }

        return "'".$token."'";
    }

    private function writeNewPrivateFile(string $destination, #[\SensitiveParameter] string $content): void
    {
        $mask = umask(0077);
        try {
            $file = @fopen($destination, 'x');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new ApiException('Cannot create the selected secret file.');
        }
        try {
            if (@fwrite($file, $content) !== strlen($content) || !@fflush($file)) {
                throw new ApiException('Cannot write the selected secret file.');
            }
        } catch (\Throwable) {
            @unlink($destination);
            throw new ApiException('Cannot write the selected secret file.');
        } finally {
            fclose($file);
        }
    }
}
