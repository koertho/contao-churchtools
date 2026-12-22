<?php

declare(strict_types=1);

use Contao\ManagerBundle\HttpKernel\ContaoKernel;
use Koertho\ContaoChurchTools\Tests\Login\LoginFrontendHttpAcceptance;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;

$project = $argv[1] ?? '';
$url = getenv('CHURCHTOOLS_TEST_DATABASE_URL') ?: '';
if (!is_file($project.'/vendor/autoload.php') || (!str_starts_with($project, '/') || (!preg_match('/^churchtools-v2-[a-zA-Z0-9_-]+$/D', basename($project)) && basename($project) !== 'churchtools-matrix')) || !preg_match('~/churchtools_v2_[a-z0-9_]+(?:\?|$)~D', $url)) {
    throw new RuntimeException('Explicit isolated V2 matrix project and database required.');
}

require $project.'/vendor/autoload.php';
require_once dirname(__DIR__).'/tests/Login/LoginFrontendHttpAcceptance.php';

$config = $project.'/config/config_login_http.yaml';
if (file_exists($config)) {
    throw new RuntimeException('Refusing to replace an existing login HTTP test configuration.');
}

$prefix = 'ct_oauth_'.bin2hex(random_bytes(5));
$fs = new Filesystem();
file_put_contents(
    $config,
    <<<YAML
imports:
  - { resource: config.yaml }
contao:
  localconfig: { timeZone: Europe/Berlin }
  cron: { web_listener: false }
  messenger:
    web_worker: { transports: [] }
  search:
    listener: { index: false, delete: false }
framework:
  session:
    storage_factory_id: session.storage.factory.mock_file
church_tools:
  instance_url: 'https://churchtools.example.invalid'
  login:
    enabled: true
    client_id: 'matrix-client-id'
    client_secret: 'matrix-client-secret'
    sync_profile: true
    sync_groups: true
    remember_me: false
services:
  church_tools.http_client:
    class: Symfony\Component\HttpClient\MockHttpClient
    public: true
YAML
    ."\n",
);

$fs->remove($project.'/var/cache/login_http');
ContaoKernel::setProjectDir($project);
$kernel = new ContaoKernel('login_http', false);
$count = 0;
$failed = false;

$check = static function (bool $condition, string $message) use (&$count): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$count;
};

try {
    $kernel->boot();
    $container = $kernel->getContainer();
    $db = $container->get('database_connection');
    if (!str_starts_with((string) $db->fetchOne('SELECT DATABASE()'), 'churchtools_v2_')) {
        throw new RuntimeException('Refusing a non-test database.');
    }

    $mockHttpClient = $container->get('church_tools.http_client');
    if (!$mockHttpClient instanceof MockHttpClient) {
        throw new RuntimeException('Expected church_tools.http_client to be overridden with MockHttpClient.');
    }

    LoginFrontendHttpAcceptance::run($kernel, $db, $mockHttpClient, $check, $prefix);
} catch (Throwable $error) {
    fwrite(STDERR, 'Login frontend HTTP acceptance FAIL after '.$count.' checks: '.$error->getMessage().PHP_EOL);
    $failed = true;
} finally {
    $kernel->shutdown();
    $fs->remove([$config, $project.'/var/cache/login_http']);
}

if ($failed) {
    exit(1);
}

printf(
    "Login frontend HTTP acceptance PASS: %d checks; Contao %s; PHP %s; fixtures removed.\n",
    $count,
    Composer\InstalledVersions::getPrettyVersion('contao/core-bundle'),
    PHP_VERSION,
);
