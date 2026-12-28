<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Calendar\Image;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Util\SymlinkUtil;
use Contao\Dbafs;
use Doctrine\DBAL\Connection;
use Koertho\ContaoChurchTools\ChurchToolsBundle;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

final class CachedImageStore implements CachedImageStoreInterface, ResetInterface
{
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const MAX_RETAINED_BYTES = 20 * 1024 * 1024;
    private const MAX_PIXELS = 40_000_000;
    private const IMAGE_MAX_WIDTH = 1920;
    private const IMAGE_MAX_HEIGHT = 1920;
    private const IMAGE_QUALITY = 85;
    private const IMAGE_TYPES = [
        IMAGETYPE_PNG => ['image/png', 'png'],
        IMAGETYPE_JPEG => ['image/jpeg', 'jpg'],
        IMAGETYPE_GIF => ['image/gif', 'gif'],
        IMAGETYPE_WEBP => ['image/webp', 'webp'],
    ];

    /** @var array<string, array{path: string, extension: string}> */
    private array $localFiles = [];

    /** @var array<string, array{bytes: string, extension: string}> */
    private array $downloadedBytes = [];

    private int $retainedBytes = 0;

    /** @var array<string, true> */
    private array $lookedUpExisting = [];

    /** @var array<string, string> */
    private array $failedDownloads = [];

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $baseUrl,
        private readonly ContaoFramework $framework,
        private readonly string $projectDir,
        private readonly string $uploadPath,
        private readonly string $webDir,
        private readonly string $imagePath = 'churchtools-import',
        private readonly ?Connection $connection = null,
    ) {
    }

    public function reset(): void
    {
        $this->localFiles = [];
        $this->downloadedBytes = [];
        $this->retainedBytes = 0;
        $this->lookedUpExisting = [];
        $this->failedDownloads = [];
    }

    public function obtain(array $image): string
    {
        $url = $image['url'] ?? null;
        $id = $image['id'] ?? null;
        $base = parse_url($this->baseUrl);
        $parts = is_string($url) ? parse_url($url) : false;
        if (!is_int($id) || $id < 1 || !is_array($base) || !is_array($parts)
            || strtolower($base['scheme'] ?? '') !== 'https' || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($base['host']) || strtolower($base['host']) !== strtolower($parts['host'] ?? '')
            || ($base['port'] ?? 443) !== ($parts['port'] ?? 443)
            || isset($base['user']) || isset($base['pass']) || isset($base['query']) || isset($base['fragment']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || !preg_match('~^/images/([1-9][0-9]*)/[A-Za-z0-9_-]{16,128}$~D', $parts['path'] ?? '', $matches)
            || $matches[1] !== (string) $id
        ) {
            throw new ImageImportException('Invalid ChurchTools image reference.');
        }

        $sourceKey = hash('sha256', $id."\n".$url);
        $target = $this->resolveTarget($image);

        $cachedPath = $this->findCachedFile($target, $sourceKey);
        if ($cachedPath !== null) {
            return $this->registerResource($cachedPath);
        }

        if (isset($this->localFiles[$sourceKey])) {
            $cached = $this->localFiles[$sourceKey];
            if (!is_link($cached['path']) && is_file($cached['path'])) {
                $bytes = @file_get_contents($cached['path']);
                if (is_string($bytes) && $bytes !== '') {
                    return $this->storeAndRegister($target, $sourceKey, $cached['extension'], $bytes);
                }
            }
            unset($this->localFiles[$sourceKey]);
        }

        if (isset($this->downloadedBytes[$sourceKey])) {
            $downloaded = $this->downloadedBytes[$sourceKey];

            return $this->storeAndRegister($target, $sourceKey, $downloaded['extension'], $downloaded['bytes'], true);
        }

        if (isset($this->failedDownloads[$sourceKey])) {
            throw new ImageImportException($this->failedDownloads[$sourceKey]);
        }

        if (!isset($this->lookedUpExisting[$sourceKey])) {
            $this->lookedUpExisting[$sourceKey] = true;
            $existing = $this->findExistingImportedFile($target, $sourceKey);
            if ($existing !== null && !is_link($existing['path']) && is_file($existing['path'])) {
                $bytes = @file_get_contents($existing['path']);
                if (is_string($bytes) && $bytes !== '') {
                    return $this->storeAndRegister($target, $sourceKey, $existing['extension'], $bytes);
                }
                unset($this->localFiles[$sourceKey]);
            }
        }

        try {
            [$bytes, $extension] = $this->download($url);
        } catch (ImageImportException $e) {
            $this->failedDownloads[$sourceKey] = $e->getMessage();
            throw $e;
        }

        $this->retainDownloadedBytes($sourceKey, $extension, $bytes);

        return $this->storeAndRegister($target, $sourceKey, $extension, $bytes, true);
    }

    private function retainDownloadedBytes(string $sourceKey, string $extension, string $bytes): void
    {
        $this->releaseDownloadedBytes($sourceKey);
        $length = strlen($bytes);
        if ($length > self::MAX_RETAINED_BYTES) {
            return;
        }
        while ($this->downloadedBytes !== [] && $this->retainedBytes + $length > self::MAX_RETAINED_BYTES) {
            $oldest = array_key_first($this->downloadedBytes);
            $this->releaseDownloadedBytes($oldest);
        }
        $this->downloadedBytes[$sourceKey] = ['bytes' => $bytes, 'extension' => $extension];
        $this->retainedBytes += $length;
    }

    private function releaseDownloadedBytes(string $sourceKey): void
    {
        if (!isset($this->downloadedBytes[$sourceKey])) {
            return;
        }
        $this->retainedBytes -= strlen($this->downloadedBytes[$sourceKey]['bytes']);
        unset($this->downloadedBytes[$sourceKey]);
    }

    /** @param array{project: string, upload: string, root: string, segments: list<string>, relative: string, directory: string} $target */
    private function storeAndRegister(array $target, string $sourceKey, string $extension, string $bytes, bool $clearDownloaded = false): string
    {
        try {
            $path = $this->storeBytes($target, $sourceKey, $extension, $bytes);
            if ($clearDownloaded) {
                $this->releaseDownloadedBytes($sourceKey);
            }

            return $this->registerResource($path);
        } catch (ImageImportException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ImageImportException('Unable to store ChurchTools image.');
        }
    }

    /** @return array{0: string, 1: string} */
    private function download(string $url): array
    {
        try {
            $response = $this->http->request('GET', $url, [
                'max_redirects' => 0,
                // ChurchTools otherwise returns its 150×150 thumbnail by default.
                'query' => ['w' => self::IMAGE_MAX_WIDTH, 'h' => self::IMAGE_MAX_HEIGHT, 'fit' => 'max', 'q' => self::IMAGE_QUALITY],
                'timeout' => 20,
                'max_duration' => 60,
                'headers' => [
                    'Accept' => 'image/png, image/jpeg, image/gif, image/webp',
                    'User-Agent' => ChurchToolsBundle::USER_AGENT,
                ],
            ]);
            if (200 !== $response->getStatusCode()) {
                throw new ImageImportException('ChurchTools image is not publicly accessible.');
            }
            $headers = $response->getHeaders(false);
            $mime = strtolower(trim(explode(';', $headers['content-type'][0] ?? '')[0]));
            if (isset($headers['content-length'][0]) && (int) $headers['content-length'][0] > self::MAX_BYTES) {
                throw new ImageImportException('ChurchTools image is too large.');
            }
            $bytes = '';
            foreach ($this->http->stream($response) as $chunk) {
                $content = $chunk->getContent();
                if (strlen($content) > self::MAX_BYTES - strlen($bytes)) {
                    $response->cancel();
                    throw new ImageImportException('ChurchTools image is too large.');
                }
                $bytes .= $content;
            }
        } catch (ImageImportException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ImageImportException('Unable to download ChurchTools image.');
        }

        $info = @getimagesizefromstring($bytes);
        if (false === $info || !isset(self::IMAGE_TYPES[$info[2]]) || $mime !== self::IMAGE_TYPES[$info[2]][0]
            || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS
        ) {
            throw new ImageImportException('Invalid ChurchTools image data.');
        }

        return [$bytes, self::IMAGE_TYPES[$info[2]][1]];
    }

    /** @return array{project: string, upload: string, root: string, segments: list<string>, relative: string, directory: string} */
    private function resolveTarget(array $image): array
    {
        if (!preg_match('~^[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$~D', $this->uploadPath)
            || in_array('..', explode('/', $this->uploadPath), true)
            || in_array('.', explode('/', $this->uploadPath), true)
        ) {
            throw new ImageImportException('Invalid Contao upload path.');
        }
        $project = realpath($this->projectDir);
        $upload = realpath($this->projectDir.'/'.$this->uploadPath);
        if (false === $project || false === $upload || !is_dir($upload) || !str_starts_with($upload.'/', $project.'/')) {
            throw new ImageImportException('Invalid Contao upload directory.');
        }
        $date = $image['date'] ?? '';
        $alias = $image['alias'] ?? '';
        if (strpbrk($this->imagePath, '{}') !== false && (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || !is_string($alias))) {
            throw new ImageImportException('Missing event context for ChurchTools image path.');
        }
        $safeAlias = trim(preg_replace('/[^\pL\pN_-]+/u', '-', $alias) ?? '', '-');
        if (str_contains($this->imagePath, '{alias}') && ($safeAlias === '' || strlen($safeAlias) > 180)) {
            throw new ImageImportException('Invalid event alias for ChurchTools image path.');
        }
        $relative = strtr($this->imagePath, ['{year}' => substr($date, 0, 4), '{month}' => substr($date, 5, 2), '{day}' => substr($date, 8, 2), '{alias}' => $safeAlias]);
        if (strlen($relative) > 512 || !preg_match('~^[\pL\pN_-]+(?:/[\pL\pN_-]+)*$~uD', $relative)) {
            throw new ImageImportException('Invalid ChurchTools image path.');
        }
        $segments = explode('/', $relative);
        $root = array_shift($segments);

        return [
            'project' => $project,
            'upload' => $upload,
            'root' => $root,
            'segments' => $segments,
            'relative' => $relative,
            'directory' => $upload.'/'.$relative,
        ];
    }

    /** @param array{project: string, upload: string, root: string, segments: list<string>, relative: string, directory: string} $target */
    private function findCachedFile(array $target, string $sourceKey): ?string
    {
        $rootDir = $target['upload'].'/'.$target['root'];
        if (is_link($rootDir)) {
            throw new ImageImportException('Invalid ChurchTools image directory.');
        }
        if (!file_exists($rootDir)) {
            return null;
        }
        if (!is_dir($rootDir) || realpath($rootDir) !== $rootDir || is_link($rootDir.'/.ct-managed') || is_link($rootDir.'/.public') || !is_file($rootDir.'/.public')) {
            throw new ImageImportException('ChurchTools image directory is not public.');
        }
        $directory = $rootDir;
        foreach ($target['segments'] as $segment) {
            $directory .= '/'.$segment;
            if (is_link($directory)) {
                throw new ImageImportException('Invalid ChurchTools image directory.');
            }
            if (!file_exists($directory)) {
                return null;
            }
            if (!is_dir($directory) || realpath($directory) !== $directory) {
                throw new ImageImportException('Invalid ChurchTools image directory.');
            }
        }

        $found = null;
        foreach (self::IMAGE_TYPES as $imageType => [, $extension]) {
            $candidate = $directory.'/'.$sourceKey.'.'.$extension;
            if (is_link($candidate)) {
                throw new ImageImportException('Invalid ChurchTools image file.');
            }
            if ($found === null && file_exists($candidate)) {
                $found = [$candidate, $extension, $imageType];
            }
        }

        if ($found === null) {
            return null;
        }

        [$candidate, $extension, $imageType] = $found;
        $size = @filesize($candidate);
        $info = @getimagesize($candidate);
        if (is_link($candidate) || !is_file($candidate) || !is_int($size) || $size < 1 || $size > self::MAX_BYTES
            || false === $info || $info[2] !== $imageType
            || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS
        ) {
            throw new ImageImportException('Invalid existing ChurchTools image file.');
        }

        $this->localFiles[$sourceKey] = ['path' => $candidate, 'extension' => $extension];
        $this->publishDirectory($target['project'], $rootDir, $target['root']);

        return $this->uploadPath.'/'.$target['relative'].'/'.$sourceKey.'.'.$extension;
    }

    /**
     * @param array{project: string, upload: string, root: string, segments: list<string>, relative: string, directory: string} $target
     *
     * @return array{path: string, extension: string}|null
     */
    private function findExistingImportedFile(array $target, string $sourceKey): ?array
    {
        if ($this->connection === null || strpbrk($this->imagePath, '{}') === false) {
            return null;
        }

        $extensionTypes = [];
        $names = [];
        foreach (self::IMAGE_TYPES as $imageType => [, $extension]) {
            $extensionTypes[$extension] = $imageType;
            $names[] = $sourceKey.'.'.$extension;
        }

        $paths = $this->connection->fetchFirstColumn(
            "SELECT DISTINCT f.path FROM tl_calendar_events e INNER JOIN tl_files f ON f.uuid = e.ct_image_src WHERE e.ct_image_src IS NOT NULL AND f.type = 'file' AND (f.name = ? OR f.name = ? OR f.name = ? OR f.name = ?)",
            $names,
        );

        foreach ($paths as $relativeFilePath) {
            if (!is_string($relativeFilePath) || !str_starts_with($relativeFilePath, $this->uploadPath.'/')) {
                continue;
            }
            $subpath = substr($relativeFilePath, strlen($this->uploadPath) + 1);
            $parts = explode('/', $subpath);
            if (count($parts) < 2 || in_array('', $parts, true) || in_array('.', $parts, true) || in_array('..', $parts, true)) {
                continue;
            }
            $fileName = array_pop($parts);
            $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            if (!isset($extensionTypes[$extension]) || $fileName !== $sourceKey.'.'.$extension) {
                continue;
            }

            $rootDir = $target['upload'].'/'.array_shift($parts);
            if (is_link($rootDir) || !is_dir($rootDir) || realpath($rootDir) !== $rootDir
                || is_link($rootDir.'/.ct-managed') || is_link($rootDir.'/.public') || !is_file($rootDir.'/.public')
            ) {
                continue;
            }

            $directory = $rootDir;
            $validDirectory = true;
            foreach ($parts as $segment) {
                $directory .= '/'.$segment;
                if (is_link($directory) || !is_dir($directory) || realpath($directory) !== $directory) {
                    $validDirectory = false;
                    break;
                }
            }
            if (!$validDirectory) {
                continue;
            }

            $candidate = $directory.'/'.$fileName;
            if (is_link($candidate) || !is_file($candidate) || realpath($candidate) !== $candidate
                || !str_starts_with($candidate, $target['upload'].'/')
            ) {
                continue;
            }

            $size = @filesize($candidate);
            $info = @getimagesize($candidate);
            if (!is_int($size) || $size < 1 || $size > self::MAX_BYTES
                || false === $info || $info[2] !== $extensionTypes[$extension]
                || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS
            ) {
                continue;
            }

            $this->localFiles[$sourceKey] = ['path' => $candidate, 'extension' => $extension];

            return $this->localFiles[$sourceKey];
        }

        return null;
    }

    /** @param array{project: string, upload: string, root: string, segments: list<string>, relative: string, directory: string} $target */
    private function storeBytes(array $target, string $sourceKey, string $extension, string $bytes): string
    {
        $directory = $target['upload'].'/'.$target['root'];
        if (is_link($directory)) {
            throw new ImageImportException('Invalid ChurchTools image directory.');
        }
        if (!file_exists($directory)) {
            if (!@mkdir($directory, 0755) || false === @file_put_contents($directory.'/.ct-managed', '') || false === @file_put_contents($directory.'/.public', '')) {
                throw new ImageImportException('Unable to create ChurchTools image directory.');
            }
        }
        if (!is_dir($directory) || realpath($directory) !== $directory || is_link($directory.'/.ct-managed') || is_link($directory.'/.public') || !is_file($directory.'/.public')) {
            throw new ImageImportException('ChurchTools image directory is not public.');
        }
        $this->publishDirectory($target['project'], $directory, $target['root']);
        foreach ($target['segments'] as $segment) {
            $directory .= '/'.$segment;
            if (is_link($directory) || (!is_dir($directory) && (file_exists($directory) || !@mkdir($directory, 0755))) || realpath($directory) !== $directory) {
                throw new ImageImportException('Invalid ChurchTools image directory.');
            }
        }
        $name = $sourceKey.'.'.$extension;
        $file = $directory.'/'.$name;
        if (is_link($file)) {
            throw new ImageImportException('Invalid ChurchTools image file.');
        }
        if (!file_exists($file)) {
            $tmp = tempnam($directory, '.ct-');
            if (false === $tmp) {
                throw new ImageImportException('Unable to create ChurchTools image file.');
            }
            try {
                if (strlen($bytes) !== file_put_contents($tmp, $bytes) || !chmod($tmp, 0644) || (!@link($tmp, $file) && !is_file($file))) {
                    throw new ImageImportException('Unable to save ChurchTools image file.');
                }
            } finally {
                @unlink($tmp);
            }
        }
        if (is_link($file) || !is_file($file) || hash_file('sha256', $file) !== hash('sha256', $bytes)) {
            throw new ImageImportException('Invalid existing ChurchTools image file.');
        }
        $this->localFiles[$sourceKey] = ['path' => $file, 'extension' => $extension];

        return $this->uploadPath.'/'.$target['relative'].'/'.$name;
    }

    private function registerResource(string $path): string
    {
        try {
            $this->framework->initialize();
            $file = $this->framework->getAdapter(Dbafs::class)->addResource($path);
            $uuid = $file->uuid ?? null;
            if (!is_string($uuid) || strlen($uuid) !== 16) {
                throw new ImageImportException('Unable to register ChurchTools image.');
            }

            return $uuid;
        } catch (ImageImportException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ImageImportException('Unable to store ChurchTools image.');
        }
    }

    private function publishDirectory(string $project, string $directory, string $root): void
    {
        $web = realpath($this->webDir);
        if (false === $web || !is_dir($web)) {
            throw new ImageImportException('Invalid Contao web directory.');
        }

        $parent = $web;
        $source = $project;
        foreach (explode('/', $this->uploadPath) as $segment) {
            $parent .= '/'.$segment;
            $source .= '/'.$segment;
            if (is_link($parent)) {
                if (realpath($parent) !== realpath($source)) {
                    throw new ImageImportException('Conflicting public image directory.');
                }
            } elseif (!is_dir($parent) && (file_exists($parent) || !@mkdir($parent, 0755))) {
                throw new ImageImportException('Unable to create public image directory.');
            }
        }

        $link = $parent.'/'.$root;
        if (is_link($link) || file_exists($link)) {
            if (realpath($link) !== $directory) {
                throw new ImageImportException('Conflicting public image directory.');
            }

            return;
        }

        SymlinkUtil::symlink($directory, $link, $project);
        if (realpath($link) !== $directory) {
            throw new ImageImportException('Unable to publish ChurchTools image directory.');
        }
    }
}
