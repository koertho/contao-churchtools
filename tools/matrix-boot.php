<?php

declare(strict_types=1);

use Contao\ManagerBundle\HttpKernel\ContaoKernel;
use Koertho\ContaoChurchTools\ChurchToolsBundle;
use Koertho\ContaoChurchTools\Controller\OAuthController;
use Koertho\ContaoChurchTools\Login\Security\FrontendAuthenticator;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

require __DIR__.'/vendor/autoload.php';
$kernel = ContaoKernel::fromInput(__DIR__, new ArrayInput(['--env' => 'prod', '--no-debug' => true]));
$kernel->boot();
if (!$kernel->getBundle('ChurchToolsBundle') instanceof ChurchToolsBundle) {
    throw new RuntimeException('Manager did not register ChurchToolsBundle.');
}
$container = $kernel->getContainer();
if ($container->getParameter('church_tools.sync.future_months') !== 6 || $container->getParameter('church_tools.sync.past_months') !== 1) {
    throw new RuntimeException('Bundle configuration was not loaded.');
}
$application = new \Symfony\Bundle\FrameworkBundle\Console\Application($kernel);
$command = $application->find('church-tools:setup-token');
$output = new \Symfony\Component\Console\Output\BufferedOutput();
if ($command->run(new ArrayInput([]), $output) !== 2) {
    throw new RuntimeException('Missing explicit output should fail before any network request.');
}
$sync = $application->find('koertho:churchtools:calendar:sync');
if ($application->find('church-tools:sync') !== $sync) {
    throw new RuntimeException('Legacy sync command alias is not registered.');
}
if ($sync->run(new ArrayInput(['--archive' => '0']), $output) !== 2) {
    throw new RuntimeException('Invalid archive should fail before any network or database request.');
}
$routes = $container->get('router')->getRouteCollection();
$startRoute = $routes->get(OAuthController::ROUTE_START);
$callbackRoute = $routes->get(OAuthController::ROUTE_CALLBACK);
if (
    !$startRoute instanceof Route
    || $startRoute->getPath() !== '/_churchtools/oauth/start'
    || $startRoute->getDefault('_scope') !== 'frontend'
    || !$callbackRoute instanceof Route
    || $callbackRoute->getPath() !== '/_churchtools/oauth/callback'
    || $callbackRoute->getDefault('_scope') !== 'frontend'
) {
    throw new RuntimeException('ChurchTools OAuth routes were not registered with frontend scope.');
}
$callbackRequest = Request::create('https://example.org/_churchtools/oauth/callback');
$callbackRequest->attributes->set('_scope', 'frontend');
$firewallConfig = $container->get('security.firewall.map')->getFirewallConfig($callbackRequest);
if (
    $firewallConfig === null
    || $firewallConfig->getName() !== 'contao_frontend'
    || !in_array(FrontendAuthenticator::class, $firewallConfig->getAuthenticators(), true)
) {
    throw new RuntimeException('FrontendAuthenticator is not registered on contao_frontend firewall.');
}
if ($container->get('contao.fragment.registry')->get('contao.content_element.churchtools_login') === null) {
    throw new RuntimeException('Content element churchtools_login is not registered in fragment registry.');
}
if (!str_contains($container->get('assets.packages')->getUrl('icons/churchtools-mark.svg', 'church_tools'), 'bundles/churchtools/icons/churchtools-mark.svg')) {
    throw new RuntimeException('Asset package church_tools did not resolve icons/churchtools-mark.svg.');
}
$translator = $container->get('translator');
if (
    $translator->trans('CTE.churchtools_login.0', [], 'contao_default', 'de') !== 'ChurchTools-Login'
    || $translator->trans('CTE.churchtools_login.0', [], 'contao_default', 'en') !== 'ChurchTools login'
    || $translator->trans('churchtools_login.button', [], 'church_tools_login', 'de') !== 'Mit ChurchTools anmelden'
    || $translator->trans('churchtools_login.button', [], 'church_tools_login', 'en') !== 'Sign in with ChurchTools'
) {
    throw new RuntimeException('ChurchTools login translations did not resolve via container translator.');
}
printf("Boot/manager/config/command: PASS; PHP %s; Contao %s; Symfony %s\n", PHP_VERSION, \Composer\InstalledVersions::getPrettyVersion('contao/core-bundle'), \Composer\InstalledVersions::getPrettyVersion('symfony/framework-bundle'));
$kernel->shutdown();
