<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Calendar\Image;

use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use Koertho\ContaoChurchTools\Calendar\Image\CachedImageStore;
use Koertho\ContaoChurchTools\Calendar\Image\ImageImportException;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CachedImageStoreTest extends TestCase
{
    private string $project;
    private string $png;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir().'/ct-image-test-'.bin2hex(random_bytes(8));
        mkdir($this->project.'/files', 0755, true);
        mkdir($this->project.'/public/files', 0755, true);
        $this->png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->project, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->project);
    }

    public function testCopiesAndDeduplicatesPublicImageWithoutCredentials(): void
    {
        $requests = 0;
        $queries = [];
        $userAgents = [];
        $http = new MockHttpClient(function ($method, $url, $options) use (&$requests, &$queries, &$userAgents) {
            ++$requests;
            self::assertSame('GET', $method);
            parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
            $queries[] = $query;
            $userAgents[] = $options['normalized_headers']['user-agent'] ?? [];
            self::assertSame(0, $options['max_redirects']);
            self::assertArrayNotHasKey('authorization', array_change_key_case($options['headers']));
            return new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]);
        });
        $store = $this->store($http);
        $image = ['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678'];
        self::assertSame(str_repeat('a', 16), $store->obtain($image));
        self::assertSame(str_repeat('a', 16), $store->obtain($image));
        self::assertSame(1, $requests);
        self::assertSame(['w' => '1920', 'h' => '1920', 'fit' => 'max', 'q' => '85'], $queries[0]);
        self::assertSame(['User-Agent: Contao-ChurchTools/1.0'], $userAgents[0]);
        self::assertSame(str_repeat('a', 16), $this->store($http)->obtain($image));
        self::assertSame(1, $requests);
        self::assertFileExists($this->project.'/files/churchtools-import/.public');
        self::assertTrue(is_link($this->project.'/public/files/churchtools-import'));
        self::assertSame(realpath($this->project.'/files/churchtools-import'), realpath($this->project.'/public/files/churchtools-import'));
        $files = glob($this->project.'/files/churchtools-import/*.png');
        self::assertCount(1, $files);
        self::assertSame($this->png, file_get_contents($files[0]));
        self::assertSame(0644, fileperms($files[0]) & 0777);
    }

    public function testDeduplicatesDownloadAcrossDifferentTargetDirectoriesWithinOneRun(): void
    {
        $requests = 0;
        $http = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]);
        });
        $store = $this->store($http, 'images/{year}/{month}/{day}/{alias}');
        $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-09', 'alias' => 'first-event']);
        $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-16', 'alias' => 'second-event']);
        self::assertSame(1, $requests);
        $first = glob($this->project.'/files/images/2026/03/09/first-event/*.png');
        $second = glob($this->project.'/files/images/2026/03/16/second-event/*.png');
        self::assertCount(1, $first);
        self::assertCount(1, $second);
        self::assertSame($this->png, file_get_contents($first[0]));
        self::assertSame($this->png, file_get_contents($second[0]));
    }

    public function testRedownloadsWhenCachedFileIsRemoved(): void
    {
        $requests = 0;
        $http = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]);
        });
        $image = ['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678'];
        $this->store($http)->obtain($image);
        self::assertSame(1, $requests);
        foreach (glob($this->project.'/files/churchtools-import/*.png') as $file) {
            unlink($file);
        }
        $this->store($http)->obtain($image);
        self::assertSame(2, $requests);
    }

    public function testDownloadsAgainWhenImageUrlChanges(): void
    {
        $requests = 0;
        $http = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]);
        });
        $store = $this->store($http);
        $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678']);
        $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/zzzzzzzz87654321']);
        $store->obtain(['id' => 43, 'url' => 'https://ct.example/images/43/zzzzzzzz87654321']);
        self::assertSame(3, $requests);
        self::assertCount(3, glob($this->project.'/files/churchtools-import/*.png'));
    }

    public function testCachesRemoteFailurePerSourceWithinRunAndRetriesAfterReset(): void
    {
        $requests = 0;
        $http = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new MockResponse('', ['http_code' => 404, 'response_headers' => ['content-type: text/plain']]);
        });
        $store = $this->store($http, 'images/{year}/{alias}');
        try {
            $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-09', 'alias' => 'first']);
            self::fail('Expected download failure.');
        } catch (ImageImportException $e) {
            self::assertSame('ChurchTools image is not publicly accessible.', $e->getMessage());
        }
        try {
            $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-16', 'alias' => 'second']);
            self::fail('Expected cached download failure.');
        } catch (ImageImportException $e) {
            self::assertSame('ChurchTools image is not publicly accessible.', $e->getMessage());
        }
        self::assertSame(1, $requests);

        $store->reset();
        try {
            $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-16', 'alias' => 'second']);
            self::fail('Expected retried download failure.');
        } catch (ImageImportException $e) {
            self::assertSame('ChurchTools image is not publicly accessible.', $e->getMessage());
        }
        self::assertSame(2, $requests);
    }

    public function testTargetPathErrorDoesNotPoisonSubsequentValidTargetForSameImage(): void
    {
        $requests = 0;
        $http = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]);
        });
        $store = $this->store($http, 'images/{alias}');
        try {
            $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-09', 'alias' => '!!!']);
            self::fail('Expected invalid alias error.');
        } catch (ImageImportException $e) {
            self::assertSame('Invalid event alias for ChurchTools image path.', $e->getMessage());
        }
        self::assertSame(str_repeat('a', 16), $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-09', 'alias' => 'valid-event']));
        self::assertSame(1, $requests);
        self::assertCount(1, glob($this->project.'/files/images/valid-event/*.png'));
    }

    public function testRejectsSymlinkedCachedImageFile(): void
    {
        mkdir($this->project.'/files/churchtools-import', 0755);
        touch($this->project.'/files/churchtools-import/.ct-managed');
        touch($this->project.'/files/churchtools-import/.public');
        $target = $this->project.'/outside.png';
        file_put_contents($target, $this->png);
        $sourceKey = hash('sha256', "42\nhttps://ct.example/images/42/abcdefgh12345678");
        symlink($target, $this->project.'/files/churchtools-import/'.$sourceKey.'.jpg');
        $http = new MockHttpClient(fn () => self::fail('Unexpected HTTP request'));
        $this->expectException(ImageImportException::class);
        $this->expectExceptionMessage('Invalid ChurchTools image file.');
        $this->store($http)->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678']);
    }

    public function testRejectsCorruptedCachedImageFile(): void
    {
        mkdir($this->project.'/files/churchtools-import', 0755);
        touch($this->project.'/files/churchtools-import/.ct-managed');
        touch($this->project.'/files/churchtools-import/.public');
        $sourceKey = hash('sha256', "42\nhttps://ct.example/images/42/abcdefgh12345678");
        file_put_contents($this->project.'/files/churchtools-import/'.$sourceKey.'.png', '');
        $http = new MockHttpClient(fn () => self::fail('Unexpected HTTP request'));
        $this->expectException(ImageImportException::class);
        $this->expectExceptionMessage('Invalid existing ChurchTools image file.');
        $this->store($http)->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678']);
    }

    public function testRetainsDownloadedBytesWhenFirstTargetStoreFails(): void
    {
        $requests = 0;
        $http = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]);
        });
        mkdir($this->project.'/public/files/2026', 0755);
        file_put_contents($this->project.'/public/files/2026/conflict.txt', 'keep');
        $store = $this->store($http, '{year}/{alias}');
        try {
            $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-09', 'alias' => 'blocked']);
            self::fail('Expected public directory conflict.');
        } catch (ImageImportException $e) {
            self::assertSame('Conflicting public image directory.', $e->getMessage());
        }
        self::assertSame(str_repeat('a', 16), $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2027-03-09', 'alias' => 'valid']));
        self::assertSame(1, $requests);
        self::assertCount(1, glob($this->project.'/files/2027/valid/*.png'));
    }

    public function testRecordsVerifiedCachedFileBeforePublishFailure(): void
    {
        mkdir($this->project.'/files/2026/first', 0755, true);
        touch($this->project.'/files/2026/.ct-managed');
        touch($this->project.'/files/2026/.public');
        $sourceKey = hash('sha256', "42\nhttps://ct.example/images/42/abcdefgh12345678");
        file_put_contents($this->project.'/files/2026/first/'.$sourceKey.'.png', $this->png);
        mkdir($this->project.'/public/files/2026', 0755);
        file_put_contents($this->project.'/public/files/2026/conflict.txt', 'keep');
        $http = new MockHttpClient(fn () => self::fail('Unexpected HTTP request'));
        $store = $this->store($http, '{year}/{alias}');
        try {
            $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-09', 'alias' => 'first']);
            self::fail('Expected public directory conflict.');
        } catch (ImageImportException $e) {
            self::assertSame('Conflicting public image directory.', $e->getMessage());
        }
        self::assertSame(str_repeat('a', 16), $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2027-03-09', 'alias' => 'second']));
        $copied = glob($this->project.'/files/2027/second/*.png');
        self::assertCount(1, $copied);
        self::assertSame($this->png, file_get_contents($copied[0]));
    }

    public function testConfigurablePathUsesEventDateAndAlias(): void
    {
        $http = new MockHttpClient(new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]));
        $store = $this->store($http, 'images/{year}/{month}/{day}/{alias}');
        $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-09', 'alias' => 'abend-gottesdienst']);
        self::assertCount(1, glob($this->project.'/files/images/2026/03/09/abend-gottesdienst/*.png'));
        self::assertFileExists($this->project.'/files/images/.public');
        self::assertTrue(is_link($this->project.'/public/files/images'));
    }

    public function testConfiguredPathRejectsSymlinkedNestedDirectory(): void
    {
        mkdir($this->project.'/files/images', 0755);
        touch($this->project.'/files/images/.ct-managed');
        touch($this->project.'/files/images/.public');
        symlink(sys_get_temp_dir(), $this->project.'/files/images/2026');
        $http = new MockHttpClient(new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]));
        $this->expectException(ImageImportException::class);
        $this->store($http, 'images/{year}')->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-09', 'alias' => 'event']);
    }

    public function testUsesAnExistingPublicContaoDirectoryWithoutChangingItsContents(): void
    {
        mkdir($this->project.'/files/images', 0755);
        touch($this->project.'/files/images/.public');
        file_put_contents($this->project.'/files/images/editor.txt', 'keep');
        $http = new MockHttpClient(new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]));
        $this->store($http, 'images/events/{year}')->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-09', 'alias' => 'event']);
        self::assertCount(1, glob($this->project.'/files/images/events/2026/*.png'));
        self::assertSame('keep', file_get_contents($this->project.'/files/images/editor.txt'));
        self::assertFileDoesNotExist($this->project.'/files/images/.ct-managed');
    }

    public function testAliasCannotEscapeTheConfiguredDirectory(): void
    {
        $http = new MockHttpClient(new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]));
        $this->store($http, 'images/{alias}')->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-09', 'alias' => '../../outside']);
        self::assertCount(1, glob($this->project.'/files/images/outside/*.png'));
        self::assertDirectoryDoesNotExist($this->project.'/outside');
    }

    #[DataProvider('invalidUrls')]
    public function testRejectsUntrustedUrls(string $url): void
    {
        $http = new MockHttpClient(fn () => self::fail('Unexpected HTTP request'));
        $this->expectException(ImageImportException::class);
        $this->store($http)->obtain(['id' => 42, 'url' => $url]);
    }

    public static function invalidUrls(): iterable
    {
        yield ['https://evil.example/images/42/abcdefgh12345678'];
        yield ['http://ct.example/images/42/abcdefgh12345678'];
        yield ['https://user@ct.example/images/42/abcdefgh12345678'];
        yield ['https://ct.example/images/42/abcdefgh12345678?x=1'];
        yield ['https://ct.example/images/43/abcdefgh12345678'];
        yield ['https://ct.example/images/42/../private'];
    }

    #[DataProvider('invalidResponses')]
    public function testRejectsInvalidResponses(string $body, string $mime, int $status): void
    {
        $http = new MockHttpClient(new MockResponse($body, ['http_code' => $status, 'response_headers' => ['content-type: '.$mime]]));
        $this->expectException(ImageImportException::class);
        $this->store($http)->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678']);
    }

    public static function invalidResponses(): iterable
    {
        yield ['not an image', 'image/png', 200];
        yield [base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='), 'image/jpeg', 200];
        yield [str_repeat('a', 10 * 1024 * 1024 + 1), 'image/png', 200];
        yield ['', 'image/png', 302];
    }

    public function testRefusesToMakeAnExistingUnmanagedDirectoryPublic(): void
    {
        mkdir($this->project.'/files/churchtools-import');
        file_put_contents($this->project.'/files/churchtools-import/editor.txt', 'private');
        $http = new MockHttpClient(new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]));
        try {
            $this->store($http)->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678']);
            self::fail('The unmanaged directory must be rejected.');
        } catch (ImageImportException) {
            self::assertFileDoesNotExist($this->project.'/files/churchtools-import/.public');
            self::assertSame('private', file_get_contents($this->project.'/files/churchtools-import/editor.txt'));
        }
    }

    public function testReusesPublicUploadDirectorySymlink(): void
    {
        rmdir($this->project.'/public/files');
        symlink($this->project.'/files', $this->project.'/public/files');
        $http = new MockHttpClient(new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]));
        self::assertSame(str_repeat('a', 16), $this->store($http)->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678']));
        self::assertTrue(is_link($this->project.'/public/files'));
        self::assertSame(realpath($this->project.'/files/churchtools-import'), realpath($this->project.'/public/files/churchtools-import'));
    }

    public function testDoesNotReplaceAnExistingPublicSymlink(): void
    {
        symlink($this->project.'/files', $this->project.'/public/files/churchtools-import');
        $http = new MockHttpClient(new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]));
        try {
            $this->store($http)->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678']);
            self::fail('A conflicting symlink must be rejected.');
        } catch (ImageImportException) {
            self::assertSame($this->project.'/files', readlink($this->project.'/public/files/churchtools-import'));
        }
    }

    public function testDoesNotReplaceAnExistingPublicDirectory(): void
    {
        mkdir($this->project.'/public/files/churchtools-import');
        file_put_contents($this->project.'/public/files/churchtools-import/editor.txt', 'keep');
        $http = new MockHttpClient(new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]));
        try {
            $this->store($http)->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678']);
            self::fail('A conflicting directory must be rejected.');
        } catch (ImageImportException) {
            self::assertSame('keep', file_get_contents($this->project.'/public/files/churchtools-import/editor.txt'));
        }
    }

    public function testRejectsSymlinkedDestination(): void
    {
        symlink(sys_get_temp_dir(), $this->project.'/files/churchtools-import');
        $http = new MockHttpClient(new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]));
        $this->expectException(ImageImportException::class);
        $this->store($http)->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678']);
    }

    public function testCachesFailedDownloadBeforeDatabaseLookupAndQueriesOnlyOncePerSource(): void
    {
        $queries = 0;
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(static function () use (&$queries): array {
            ++$queries;

            return [];
        });
        $requests = 0;
        $http = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new MockResponse('', ['http_code' => 404, 'response_headers' => ['content-type: text/plain']]);
        });
        $store = $this->store($http, 'images/{year}/{alias}', $connection);
        foreach (['first', 'second'] as $alias) {
            try {
                $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-09', 'alias' => $alias]);
                self::fail('Expected download failure.');
            } catch (ImageImportException $e) {
                self::assertSame('ChurchTools image is not publicly accessible.', $e->getMessage());
            }
        }
        self::assertSame(1, $requests);
        self::assertSame(1, $queries);

        $store->reset();
        try {
            $store->obtain(['id' => 42, 'url' => 'https://ct.example/images/42/abcdefgh12345678', 'date' => '2026-03-09', 'alias' => 'third']);
            self::fail('Expected retried download failure.');
        } catch (ImageImportException $e) {
            self::assertSame('ChurchTools image is not publicly accessible.', $e->getMessage());
        }
        self::assertSame(2, $requests);
        self::assertSame(2, $queries);
    }

    public function testCapsRetainedDownloadedBytesWhenSavesFail(): void
    {
        $largePng = $this->png.str_repeat("\0", 8 * 1024 * 1024);
        $requests = 0;
        $http = new MockHttpClient(function () use (&$requests, $largePng) {
            ++$requests;

            return new MockResponse($largePng, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]);
        });
        mkdir($this->project.'/public/files/2026', 0755);
        file_put_contents($this->project.'/public/files/2026/conflict.txt', 'keep');
        $store = $this->store($http, '{year}/{alias}');

        $images = [
            ['id' => 1, 'url' => 'https://ct.example/images/1/aaaaaaaaaaaaaaaa'],
            ['id' => 2, 'url' => 'https://ct.example/images/2/bbbbbbbbbbbbbbbb'],
            ['id' => 3, 'url' => 'https://ct.example/images/3/cccccccccccccccc'],
        ];
        foreach ($images as $index => $image) {
            try {
                $store->obtain($image + ['date' => '2026-03-09', 'alias' => 'blocked-'.$index]);
                self::fail('Expected public directory conflict.');
            } catch (ImageImportException $e) {
                self::assertSame('Conflicting public image directory.', $e->getMessage());
            }
        }
        self::assertSame(3, $requests);

        // Most recent image (8 MiB) stays retained; oldest image was evicted by the 20 MiB cap.
        self::assertSame(str_repeat('a', 16), $store->obtain($images[2] + ['date' => '2027-03-09', 'alias' => 'valid-2']));
        self::assertSame(3, $requests);
        self::assertSame(str_repeat('a', 16), $store->obtain($images[0] + ['date' => '2027-03-09', 'alias' => 'valid-0']));
        self::assertSame(4, $requests);
    }

    public function testExistingImportedFileLookupRejectsUnsafeCandidates(): void
    {
        $sourceKey = hash('sha256', "42\nhttps://ct.example/images/42/abcdefgh12345678");
        mkdir($this->project.'/files/private/2026', 0755, true);
        file_put_contents($this->project.'/files/private/2026/'.$sourceKey.'.png', $this->png);
        mkdir($this->project.'/files/public-sym', 0755, true);
        touch($this->project.'/files/public-sym/.public');
        symlink($this->project.'/files/private/2026', $this->project.'/files/public-sym/linked');
        file_put_contents($this->project.'/outside.png', $this->png);

        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([
            '../outside.png',
            'files/private/2026/'.$sourceKey.'.png',
            'files/public-sym/linked/'.$sourceKey.'.png',
            'files/public-sym/../private/2026/'.$sourceKey.'.png',
        ]);
        $requests = 0;
        $http = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new MockResponse($this->png, ['http_code' => 200, 'response_headers' => ['content-type: image/png']]);
        });
        $this->store($http, 'images/{year}/{alias}', $connection)->obtain([
            'id' => 42,
            'url' => 'https://ct.example/images/42/abcdefgh12345678',
            'date' => '2026-03-09',
            'alias' => 'event',
        ]);
        self::assertSame(1, $requests);
    }

    private function store(MockHttpClient $http, string $path = 'churchtools-import', ?Connection $connection = null): CachedImageStore
    {
        $adapter = $this->createStub(Adapter::class);
        $adapter->method('__call')->willReturnCallback(static fn ($method, $args) => (object) ['uuid' => str_repeat('a', 16)]);
        $framework = $this->createStub(ContaoFramework::class);
        $framework->method('getAdapter')->willReturn($adapter);
        return new CachedImageStore($http, 'https://ct.example', $framework, $this->project, 'files', $this->project.'/public', $path, $connection);
    }
}
