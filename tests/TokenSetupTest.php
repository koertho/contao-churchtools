<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests;

use Koertho\ContaoChurchTools\Api\ApiException;
use Koertho\ContaoChurchTools\Api\Transport;
use Koertho\ContaoChurchTools\Command\SetupTokenCommand;
use Koertho\ContaoChurchTools\Setup\TokenSetup;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TokenSetupTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/church-tools-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (new \FilesystemIterator($this->directory, \FilesystemIterator::SKIP_DOTS) as $item) {
            unlink($item->getPathname());
        }
        rmdir($this->directory);
    }

    public function testSetupVerifiesWithoutSessionAndWritesPrivateFile(): void
    {
        $http = $this->responses(42);
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user-secret', 'password-secret')));
        self::assertSame(0, $command->execute(['--token-file' => $this->directory.'/token']));
        self::assertSame('token-secret', file_get_contents($this->directory.'/token'));
        self::assertSame(0600, fileperms($this->directory.'/token') & 0777);
        foreach (['token-secret', 'password-secret', 'user-secret', 'session-secret'] as $secret) {
            self::assertStringNotContainsString($secret, $command->getDisplay());
        }
        self::assertSame(4, $http->getRequestsCount());
    }

    public function testSetupPrintOutputsOnlyVerifiedToken(): void
    {
        $http = $this->responses(42);
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user-secret', 'password-secret')));
        self::assertSame(0, $command->execute(['--print' => true]));
        self::assertSame("token-secret\n", $command->getDisplay());
        foreach (['password-secret', 'user-secret', 'session-secret'] as $secret) {
            self::assertStringNotContainsString($secret, $command->getDisplay());
        }
        self::assertSame(4, $http->getRequestsCount());
    }

    public function testSetupPrintNeverOutputsUnverifiedToken(): void
    {
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($this->responses(99), 'https://example.org'), 'user-secret', 'password-secret')));
        self::assertSame(1, $command->execute(['--print' => true], ['capture_stderr_separately' => true]));
        self::assertSame('', $command->getDisplay());
        self::assertStringNotContainsString('token-secret', $command->getErrorOutput());
        self::assertNotSame('', $command->getErrorOutput());
    }

    public function testSetupPrintRejectsQuietModeBeforeNetwork(): void
    {
        $http = new MockHttpClient();
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user', 'password')));
        self::assertSame(2, $command->execute(['--print' => true], ['verbosity' => OutputInterface::VERBOSITY_QUIET, 'capture_stderr_separately' => true]));
        self::assertSame('', $command->getDisplay());
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testSetupEnvFileCreatesDefaultDotEnvLocalInProjectDir(): void
    {
        $http = $this->responses(42);
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user-secret', 'password-secret'), $this->directory));
        self::assertSame(0, $command->execute(['--env-file' => null]));
        $envFile = $this->directory.'/.env.local';
        self::assertFileExists($envFile);
        self::assertSame("CT_TOKEN='token-secret'\n", file_get_contents($envFile));
        foreach (['token-secret', 'password-secret', 'user-secret', 'session-secret'] as $secret) {
            self::assertStringNotContainsString($secret, $command->getDisplay());
        }
        self::assertSame(4, $http->getRequestsCount());
    }

    public function testSetupEnvFileAppendsToExistingFileWithoutTrailingNewline(): void
    {
        $envFile = $this->directory.'/.env';
        file_put_contents($envFile, "# existing comment\r\nAPP_ENV=dev");
        $http = $this->responses(42);
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user-secret', 'password-secret'), $this->directory));
        self::assertSame(0, $command->execute(['--env-file' => '.env', '--env-var' => 'CHURCH_TOOLS_TOKEN']));
        self::assertSame("# existing comment\r\nAPP_ENV=dev\r\nCHURCH_TOOLS_TOKEN='token-secret'\r\n", file_get_contents($envFile));
        self::assertSame(4, $http->getRequestsCount());
    }

    public function testSetupEnvFileRefusesOverwriteWithoutForceBeforeNetwork(): void
    {
        $envFile = $this->directory.'/.env.local';
        file_put_contents($envFile, "APP_ENV=dev\nCT_TOKEN='old-token'\n");
        $http = new MockHttpClient();
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user-secret', 'password-secret'), $this->directory));
        self::assertSame(1, $command->execute(['--env-file' => null]));
        self::assertSame("APP_ENV=dev\nCT_TOKEN='old-token'\n", file_get_contents($envFile));
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testSetupEnvFileOverwritesExistingVariableWithForce(): void
    {
        $envFile = $this->directory.'/.env.local';
        file_put_contents($envFile, "# header\r\nexport CT_TOKEN='old-token'\r\nOTHER=1\r\n");
        chmod($envFile, 0640);
        $inode = fileinode($envFile);
        $http = $this->responses(42);
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user-secret', 'password-secret'), $this->directory));
        self::assertSame(0, $command->execute(['--env-file' => null, '--force' => true]));
        self::assertSame("# header\r\nexport CT_TOKEN='token-secret'\r\nOTHER=1\r\n", file_get_contents($envFile));
        self::assertSame(0640, fileperms($envFile) & 0777);
        self::assertSame($inode, fileinode($envFile));
        self::assertSame(4, $http->getRequestsCount());
    }

    public function testSetupEnvFileQuotesSpecialTokenSafelyAndRoundTripsWithDotenv(): void
    {
        $envFile = $this->directory.'/.env.local';
        file_put_contents($envFile, "CT_TOKEN='old'\n");
        $specialToken = 'tok"\\n\\r$1`#end=1';
        $http = $this->responses(42, $specialToken);
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user-secret', 'password-secret'), $this->directory));
        self::assertSame(0, $command->execute(['--env-file' => null, '--force' => true]));
        $written = file_get_contents($envFile);
        self::assertSame("CT_TOKEN='".$specialToken."'\n", $written);
        if (class_exists(Dotenv::class)) {
            $parsed = (new Dotenv())->parse($written, $envFile);
            self::assertSame($specialToken, $parsed['CT_TOKEN'] ?? null);
        }
        self::assertSame(4, $http->getRequestsCount());
    }

    public function testSetupEnvFileRejectsSingleQuoteInTokenWithoutModifyingFile(): void
    {
        $envFile = $this->directory.'/.env.local';
        file_put_contents($envFile, "CT_TOKEN='old'\n");
        $http = $this->responses(42, "tok'bad");
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user-secret', 'password-secret'), $this->directory));
        self::assertSame(1, $command->execute(['--env-file' => null, '--force' => true]));
        self::assertSame("CT_TOKEN='old'\n", file_get_contents($envFile));
    }

    public function testSetupEnvFileRejectsEmptyValuesAndMisplacedOptionsBeforeNetwork(): void
    {
        $http = new MockHttpClient();
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user', 'password'), $this->directory));
        self::assertSame(2, $command->execute(['--token-file' => '']));
        self::assertSame(2, $command->execute(['--env-file' => '']));
        self::assertSame(2, $command->execute(['--env-file' => null, '--env-var' => '']));
        self::assertSame(2, $command->execute(['--print' => true, '--env-var' => 'CUSTOM']));
        self::assertSame(2, $command->execute(['--token-file' => $this->directory.'/token', '--env-var' => 'CUSTOM']));

        $noProjectDir = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user', 'password')));
        self::assertSame(2, $noProjectDir->execute(['--env-file' => null]));
        self::assertFileDoesNotExist($this->directory.'/.env.local');
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testSetupEnvFileRejectsInvalidVariableNameBeforeNetwork(): void
    {
        $http = new MockHttpClient();
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user', 'password'), $this->directory));
        foreach (['invalid-name', '_', '__X', '_1'] as $invalidName) {
            self::assertSame(2, $command->execute(['--env-file' => null, '--env-var' => $invalidName]));
        }
        self::assertFileDoesNotExist($this->directory.'/.env.local');
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testSetupEnvFileRejectsSymlinkBeforeNetwork(): void
    {
        symlink($this->directory.'/absent', $this->directory.'/.env.local');
        $http = new MockHttpClient();
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user', 'password'), $this->directory));
        self::assertSame(1, $command->execute(['--env-file' => null]));
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testFailedVerificationNeverWrites(): void
    {
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($this->responses(99), 'https://example.org'), 'user-secret', 'password-secret')));
        self::assertSame(1, $command->execute(['--token-file' => $this->directory.'/token']));
        self::assertFileDoesNotExist($this->directory.'/token');
        self::assertStringNotContainsString('token-secret', $command->getDisplay());
    }

    public function testExplicitOutputRequiredBeforeNetwork(): void
    {
        $http = new MockHttpClient();
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user', 'password')));
        self::assertSame(2, $command->execute([]));
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testMultipleOutputModesRejectedBeforeNetwork(): void
    {
        $http = new MockHttpClient();
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user', 'password'), $this->directory));
        self::assertSame(2, $command->execute(['--token-file' => $this->directory.'/token', '--print' => true]));
        self::assertSame(2, $command->execute(['--env-file' => null, '--print' => true]));
        self::assertSame(2, $command->execute(['--token-file' => $this->directory.'/token', '--env-file' => null]));
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testForceWithoutEnvFileRejectedBeforeNetwork(): void
    {
        $http = new MockHttpClient();
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user', 'password')));
        self::assertSame(2, $command->execute(['--print' => true, '--force' => true]));
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testExistingSecretCannotBeOverwritten(): void
    {
        file_put_contents($this->directory.'/token', 'existing');
        $http = new MockHttpClient();
        try {
            (new TokenSetup(new Transport($http, 'https://example.org'), 'user', 'password'))->save($this->directory.'/token');
            self::fail('Expected refusal');
        } catch (ApiException) {
            self::assertSame('existing', file_get_contents($this->directory.'/token'));
            self::assertSame(0, $http->getRequestsCount());
        }
    }

    public function testSymlinkCannotBeUsedAsOutput(): void
    {
        symlink($this->directory.'/absent', $this->directory.'/token');
        $this->expectException(ApiException::class);
        (new TokenSetup(new Transport(new MockHttpClient(), 'https://example.org'), 'user', 'password'))->save($this->directory.'/token');
    }

    public static function invalidSetupResponses(): iterable
    {
        yield 'unauthorized' => [[new MockResponse('password-secret', ['http_code' => 401])]];
        yield 'anonymous login' => [[new MockResponse('{"data":{"personId":0}}')]];
        yield 'missing cookie' => [[new MockResponse('{"data":{"personId":42}}')]];
        $login = static fn () => new MockResponse('{"data":{"personId":42}}', ['response_headers' => ['set-cookie: session=session-secret']]);
        yield 'account mismatch' => [[$login(), new MockResponse('{"data":{"id":99}}')]];
        yield 'invalid token' => [[$login(), new MockResponse('{"data":{"id":42}}'), new MockResponse('{"data":null}')]];
        yield 'rejected verification' => [[$login(), new MockResponse('{"data":{"id":42}}'), new MockResponse('{"data":"token-secret"}'), new MockResponse('private token-secret', ['http_code' => 403])]];
    }

    #[DataProvider('invalidSetupResponses')]
    public function testSetupFailureDoesNotPersistOrExposeSecrets(array $responses): void
    {
        $http = new MockHttpClient($responses);
        $command = new CommandTester(new SetupTokenCommand(new TokenSetup(new Transport($http, 'https://example.org'), 'user-secret', 'password-secret')));
        self::assertSame(1, $command->execute(['--token-file' => $this->directory.'/token']));
        self::assertFileDoesNotExist($this->directory.'/token');
        foreach (['token-secret', 'password-secret', 'session-secret'] as $secret) {
            self::assertStringNotContainsString($secret, $command->getDisplay());
        }
    }

    private function responses(int $verifiedId, string $token = 'token-secret'): MockHttpClient
    {
        $step = 0;

        return new MockHttpClient(function ($method, $url, $options) use (&$step, $verifiedId, $token) {
            ++$step;
            if ($step === 1) {
                self::assertSame('POST', $method);
                self::assertSame('https://example.org/api/login', $url);
                self::assertSame(['username' => 'user-secret', 'password' => 'password-secret'], json_decode($options['body'], true));

                return new MockResponse('{"data":{"personId":42}}', ['response_headers' => ['set-cookie: session=session-secret; Secure; HttpOnly']]);
            }
            if ($step < 4) {
                self::assertContains('Cookie: session=session-secret', $options['headers']);
                self::assertArrayNotHasKey('authorization', $options['normalized_headers']);
            }
            if ($step === 2) {
                self::assertStringContainsString('/api/whoami?only_allow_authenticated=true', $url);

                return new MockResponse('{"data":{"id":42}}');
            }
            if ($step === 3) {
                self::assertSame('https://example.org/api/persons/42/logintoken', $url);

                return new MockResponse(json_encode(['data' => $token], JSON_THROW_ON_ERROR));
            }
            self::assertArrayNotHasKey('cookie', $options['normalized_headers']);
            self::assertContains('Authorization: Login '.$token, $options['headers']);

            return new MockResponse(json_encode(['data' => ['id' => $verifiedId]], JSON_THROW_ON_ERROR));
        });
    }
}
