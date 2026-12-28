<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\EventListener\Cron;

use Contao\CoreBundle\Cron\Cron;
use Contao\CoreBundle\Cron\CronJob;
use Contao\CoreBundle\DependencyInjection\Attribute\AsCronJob;
use Contao\CoreBundle\DependencyInjection\Compiler\AddCronJobsPass;
use Cron\CronExpression;
use Koertho\ContaoChurchTools\ChurchToolsBundle;
use Koertho\ContaoChurchTools\EventListener\Cron\SyncListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\AttributeAutoconfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class SyncListenerTest extends TestCase
{
    public function testRegistersDistinctDayAndNightCronJobs(): void
    {
        self::assertFalse(\is_callable(new \ReflectionClass(SyncListener::class)->newInstanceWithoutConstructor()));

        $container = new ContainerBuilder(new ParameterBag([
            'kernel.environment' => 'prod',
            'kernel.build_dir' => sys_get_temp_dir(),
        ]));
        $container->registerAttributeForAutoconfiguration(
            AsCronJob::class,
            static function (ChildDefinition $definition, AsCronJob $attribute, \Reflector $reflector): void {
                $tagAttributes = get_object_vars($attribute);
                if ($reflector instanceof \ReflectionMethod) {
                    $tagAttributes['method'] = $reflector->getName();
                }
                $definition->addTag('contao.cronjob', $tagAttributes);
            },
        );
        $container->setDefinition('contao.cron', new Definition(Cron::class));
        (new ChurchToolsBundle())->getContainerExtension()->load([[]], $container);

        (new ResolveClassPass())->process($container);
        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);
        (new AddCronJobsPass())->process($container);

        $calls = $container->getDefinition('contao.cron')->getMethodCalls();
        $jobs = [];
        foreach ($calls as [$method, $arguments]) {
            if ($method !== 'addCronJob') {
                continue;
            }
            $jobDefinition = $arguments[0];
            self::assertInstanceOf(Definition::class, $jobDefinition);
            self::assertSame(CronJob::class, $jobDefinition->getClass());
            [$serviceRef, $interval, $jobMethod, $name] = $jobDefinition->getArguments();
            self::assertSame(SyncListener::class, (string) $serviceRef);
            self::assertSame(SyncListener::class, $name);
            $jobs[$jobMethod] = $interval;
        }

        self::assertSame([
            'syncDay' => '*/30 6-21 * * *',
            'syncNight' => '0 22,0,2,4 * * *',
        ], $jobs);

        $service = (new \ReflectionClass(SyncListener::class))->newInstanceWithoutConstructor();
        $dayJob = new CronJob($service, $jobs['syncDay'], 'syncDay', SyncListener::class);
        $nightJob = new CronJob($service, $jobs['syncNight'], 'syncNight', SyncListener::class);

        self::assertSame(SyncListener::class.'::syncDay', $dayJob->getName());
        self::assertSame(SyncListener::class.'::syncNight', $nightJob->getName());
    }

    public function testScheduleRunsEvery30MinutesByDayAndEvery2HoursAtNight(): void
    {
        $day = new CronExpression('*/30 6-21 * * *');
        $night = new CronExpression('0 22,0,2,4 * * *');

        $start = new \DateTimeImmutable('2026-12-28T00:00:00+01:00');
        $times = [];
        for ($minute = 0; $minute < 1440; ++$minute) {
            $at = $start->modify('+'.$minute.' minutes');
            $dayDue = $day->isDue($at);
            $nightDue = $night->isDue($at);
            self::assertFalse($dayDue && $nightDue, 'Day and night cron schedules must not overlap at '.$at->format('H:i'));
            if ($dayDue || $nightDue) {
                $times[] = $at->format('H:i');
            }
        }

        $expected = ['00:00', '02:00', '04:00'];
        for ($hour = 6; $hour <= 21; ++$hour) {
            $expected[] = sprintf('%02d:00', $hour);
            $expected[] = sprintf('%02d:30', $hour);
        }
        $expected[] = '22:00';

        self::assertSame($expected, $times);
        self::assertCount(36, $times);
    }

    public function testBothCronMethodsInvokeSynchronizerAndLogOutcomes(): void
    {
        $logs = [];
        $logger = new class($logs) extends \Psr\Log\AbstractLogger {
            public function __construct(private array &$logs)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logs[] = [$level, (string) $message, $context];
            }
        };

        $framework = $this->createStub(\Contao\CoreBundle\Framework\ContaoFramework::class);
        $db = $this->createStub(\Doctrine\DBAL\Connection::class);
        $db->method('fetchFirstColumn')->willReturn([1]);
        $db->method('getDatabase')->willReturn('test');
        $db->method('fetchOne')->willReturn(1);
        $db->method('fetchAssociative')->willReturn(false);

        $sync = new \Koertho\ContaoChurchTools\Calendar\Sync\CalendarEventSynchronizer(
            new \Koertho\ContaoChurchTools\Calendar\Sync\SnapshotFetcher(
                new \Koertho\ContaoChurchTools\Api\ChurchToolsClient(
                    new \Koertho\ContaoChurchTools\Api\Transport(new \Symfony\Component\HttpClient\MockHttpClient(), 'https://ct.example'),
                    'token',
                ),
            ),
            new \Koertho\ContaoChurchTools\Calendar\Sync\CalendarEventMapper(),
            new \Koertho\ContaoChurchTools\Calendar\Sync\SeriesTemplateManager($db),
            $db,
            $framework,
            $this->createStub(\Contao\CoreBundle\Cache\CacheTagManager::class),
            new \Psr\Log\NullLogger(),
            $this->createStub(\Contao\CoreBundle\Slug\Slug::class),
            $this->createStub(\Koertho\ContaoChurchTools\Calendar\Image\CachedImageStoreInterface::class),
        );

        $listener = new SyncListener($sync, $logger);
        $listener->syncDay();
        $listener->syncNight();

        self::assertCount(2, $logs);
        self::assertSame('warning', $logs[0][0]);
        self::assertSame('ChurchTools synchronization', $logs[0][1]);
        self::assertSame(['archive' => 1, 'status' => 'missing'], $logs[0][2]);
        self::assertSame($logs[0], $logs[1]);

        $failingDb = $this->createStub(\Doctrine\DBAL\Connection::class);
        $failingDb->method('fetchFirstColumn')->willThrowException(new \RuntimeException('db down'));
        $failingSync = new \Koertho\ContaoChurchTools\Calendar\Sync\CalendarEventSynchronizer(
            new \Koertho\ContaoChurchTools\Calendar\Sync\SnapshotFetcher(
                new \Koertho\ContaoChurchTools\Api\ChurchToolsClient(
                    new \Koertho\ContaoChurchTools\Api\Transport(new \Symfony\Component\HttpClient\MockHttpClient(), 'https://ct.example'),
                    'token',
                ),
            ),
            new \Koertho\ContaoChurchTools\Calendar\Sync\CalendarEventMapper(),
            new \Koertho\ContaoChurchTools\Calendar\Sync\SeriesTemplateManager($failingDb),
            $failingDb,
            $framework,
            $this->createStub(\Contao\CoreBundle\Cache\CacheTagManager::class),
            new \Psr\Log\NullLogger(),
            $this->createStub(\Contao\CoreBundle\Slug\Slug::class),
            $this->createStub(\Koertho\ContaoChurchTools\Calendar\Image\CachedImageStoreInterface::class),
        );

        $logs = [];
        $failingListener = new SyncListener($failingSync, $logger);
        $failingListener->syncDay();
        $failingListener->syncNight();
        self::assertCount(2, $logs);
        self::assertSame('error', $logs[0][0]);
        self::assertSame('error', $logs[1][0]);
        self::assertSame('ChurchTools synchronization could not start. Check local configuration and database access.', $logs[0][1]);
        self::assertSame('ChurchTools synchronization could not start. Check local configuration and database access.', $logs[1][1]);
    }
}
