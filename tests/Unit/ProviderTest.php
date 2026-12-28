<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFinaFakturoid\aFinaFakturoidServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

beforeEach(function () {
    $this->app = new Container();
    Container::setInstance($this->app);
    $this->app->instance('config', new Repository());
});

it('merges the §21 defaults under cms.settings.aFinaFakturoid in register()', function () {
    (new aFinaFakturoidServiceProvider($this->app))->register();

    expect($this->app['config']->get('cms.settings.aFinaFakturoid'))->toBe(require fakturoidPath('config/aFinaFakturoid.php'));
});

it('keeps nested defaults next to a nested site override and replaces lists whole', function () {
    $this->app['config']->set('cms.settings.aFinaFakturoid', [
        'enabled' => false,
        'http' => ['timeout' => 5],
        'tax' => ['allowed_rates' => ['CZ' => ['21']]],
        'orders' => ['cancelled_statuses' => [5, 6]],
    ]);

    (new aFinaFakturoidServiceProvider($this->app))->register();
    $config = $this->app['config'];

    expect($config->get('cms.settings.aFinaFakturoid.enabled'))->toBeFalse()
        ->and($config->get('cms.settings.aFinaFakturoid.http'))->toBe([
            'timeout' => 5, 'connect_timeout' => 10, 'reserve' => 5, 'base_url' => null,
            'allow_custom_base_url' => false, 'app_name' => 'aFinaFakturoid',
        ])
        ->and($config->get('cms.settings.aFinaFakturoid.tax.allowed_rates'))->toBe(['CZ' => ['21'], 'SK' => ['0', '5', '19', '23']])
        ->and($config->get('cms.settings.aFinaFakturoid.orders.cancelled_statuses'))->toBe([5, 6]);
});

it('registers its translations and migrations on boot', function () {
    $paths = [];
    $this->app->instance('translator', new Translator(new FileLoader(new Filesystem(), fakturoidPath('lang')), 'en'));
    $this->app->bind('migrator', function () use (&$paths) {
        return new class ($paths) {
            public function __construct(private array &$paths)
            {
            }

            public function path(string $path): void
            {
                $this->paths[] = str_replace('\\', '/', $path);
            }
        };
    });

    $provider = new aFinaFakturoidServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    $this->app->make('migrator');

    expect($this->app['translator']->get('aFinaFakturoid::global.module_name'))->toBe('aFinaFakturoid')
        ->and($paths)->toBe([str_replace('\\', '/', fakturoidPath('database/migrations'))]);
});

it('hooks into an already resolved subscription registry as well as a later one', function () {
    $app = fakturoidBoot(migrate: false);
    $app->instance('config', new Repository());
    $app->singleton(SubscriptionRegistry::class);
    $early = $app->make(SubscriptionRegistry::class);

    (new aFinaFakturoidServiceProvider($app))->register();

    expect($app->make(SubscriptionRegistry::class))->toBe($early);
});

it('adds the Fakturoid kind to the kernel connection sources, early or late, without building the client', function () {
    $app = fakturoidBoot(migrate: false);
    $app->instance('config', new Repository());
    $app->singleton(\Elcreator\aFina\Connections\ConnectionSources::class);
    $built = false;
    $app->bind(\Illuminate\Http\Client\Factory::class, function () use (&$built) {
        $built = true;

        return new \Illuminate\Http\Client\Factory();
    });

    (new aFinaFakturoidServiceProvider($app))->register();
    $schema = $app->make(\Elcreator\aFina\Connections\ConnectionSources::class)->schema('fakturoid');

    $late = fakturoidBoot(migrate: false);
    $late->instance('config', new Repository());
    $late->singleton(\Elcreator\aFina\Connections\ConnectionSources::class);
    $early = $late->make(\Elcreator\aFina\Connections\ConnectionSources::class);
    (new aFinaFakturoidServiceProvider($late))->register();

    expect($schema?->type)->toBe('invoicing')
        ->and($built)->toBeFalse()
        ->and($early->schema('fakturoid')?->provider)->toBe('fakturoid')
        ->and($app->make(\Elcreator\aFinaFakturoid\Http\FakturoidClients::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Http\FakturoidClients::class)
        ->and($built)->toBeTrue();
});

it('registers the console commands on boot', function () {
    $provider = new class ($this->app) extends aFinaFakturoidServiceProvider {
        public array $registered = [];

        public function commands($commands)
        {
            $this->registered = is_array($commands) ? $commands : func_get_args();
        }
    };

    $provider->boot();

    expect($provider->registered)->toBe([
        \Elcreator\aFinaFakturoid\Console\AccountsCommand::class,
        \Elcreator\aFinaFakturoid\Console\DoctorCommand::class,
        \Elcreator\aFinaFakturoid\Console\MappingsExportCommand::class,
        \Elcreator\aFinaFakturoid\Console\MappingsImportCommand::class,
        \Elcreator\aFinaFakturoid\Console\MappingsCheckCommand::class,
        \Elcreator\aFinaFakturoid\Console\InvoiceCommand::class,
        \Elcreator\aFinaFakturoid\Console\ProformaCommand::class,
        \Elcreator\aFinaFakturoid\Console\WebhooksInstallCommand::class,
        \Elcreator\aFinaFakturoid\Console\WebhooksRotateCommand::class,
        \Elcreator\aFinaFakturoid\Console\PollCommand::class,
        \Elcreator\aFinaFakturoid\Console\AdvancesCommand::class,
        \Elcreator\aFinaFakturoid\Console\FinalInvoiceCommand::class,
        \Elcreator\aFinaFakturoid\Console\RefundCommand::class,
        \Elcreator\aFinaFakturoid\Console\ReviewsCommand::class,
    ]);
});

it('registers the review queue as aFina\'s review source `fakturoid`, built only when aFina lists its sources', function () {
    $provider = new class ($this->app) extends aFinaFakturoidServiceProvider {
        public function commands($commands)
        {
        }
    };
    $this->app->singleton(\Elcreator\aFina\Review\ReviewSources::class);

    $provider->register();
    $provider->boot();
    $built = $this->app->resolved(\Elcreator\aFinaFakturoid\Review\ReviewQueue::class);
    $source = $this->app->make(\Elcreator\aFina\Review\ReviewSources::class)->get('fakturoid');

    expect($source)->toBeInstanceOf(\Elcreator\aFinaFakturoid\Review\FakturoidReviewSource::class)
        ->and($built)->toBeFalse()
        ->and($source instanceof \Elcreator\aFinaFakturoid\Review\FakturoidReviewInputs)->toBe(interface_exists(\Elcreator\aFina\Review\ResolvesWithActionInputs::class))
        // Named as text: an aFina without notices cannot load the class.
        ->and($source::class === 'Elcreator\\aFinaFakturoid\\Review\\FakturoidReviewNotices')->toBe(interface_exists(\Elcreator\aFina\Review\ResolvesWithNotice::class))
        ->and($source->label())->toBe('aFinaFakturoid::global.reviews_label');
});

it('schedules the poll tick every minute and the advances pass every hour, once per schedule', function () {
    // The Schedule builds its mutexes from the container; no-op ones do here.
    $this->app->instance(\Illuminate\Console\Scheduling\EventMutex::class, new class () implements \Illuminate\Console\Scheduling\EventMutex {
        public function create(\Illuminate\Console\Scheduling\Event $event): bool
        {
            return true;
        }

        public function exists(\Illuminate\Console\Scheduling\Event $event): bool
        {
            return false;
        }

        public function forget(\Illuminate\Console\Scheduling\Event $event): void
        {
        }
    });
    $this->app->instance(\Illuminate\Console\Scheduling\SchedulingMutex::class, new class () implements \Illuminate\Console\Scheduling\SchedulingMutex {
        public function create(\Illuminate\Console\Scheduling\Event $event, \DateTimeInterface $time): bool
        {
            return true;
        }

        public function exists(\Illuminate\Console\Scheduling\Event $event, \DateTimeInterface $time): bool
        {
            return false;
        }
    });
    $this->app->singleton(\Illuminate\Console\Scheduling\Schedule::class, static fn () => new \Illuminate\Console\Scheduling\Schedule('UTC'));
    $provider = new class ($this->app) extends aFinaFakturoidServiceProvider {
        public function commands($commands)
        {
        }
    };

    $provider->boot();
    $provider->boot();
    $events = array_values(array_filter($this->app->make(\Illuminate\Console\Scheduling\Schedule::class)->events(),
        static fn ($e) => $e->description === 'fakturoid:poll'));

    $hourly = array_values(array_filter($this->app->make(\Illuminate\Console\Scheduling\Schedule::class)->events(),
        static fn ($e) => $e->description === 'fakturoid:advances'));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('* * * * *')
        ->and($hourly)->toHaveCount(1)
        ->and($hourly[0]->expression)->toBe('0 * * * *');
});

it('registers the internal payment source fakturoid with Finance and builds the capture of bank payments from the container', function () {
    fakturoidBoot();
    $app = \Illuminate\Container\Container::getInstance();
    $app['config']->set('cms.settings', []);
    $app->singleton(\Elcreator\aFina\Mappings\MappingRepository::class);
    $app->singleton(\Elcreator\aFina\References\ExternalReferenceRepository::class);
    $app->singleton(\Elcreator\aFina\Operations\OperationRunner::class, static fn () => new \Elcreator\aFina\Operations\DatabaseOperationRunner());
    $app->instance(\Illuminate\Http\Client\Factory::class, new \Illuminate\Http\Client\Factory());
    $app->singleton(\Elcreator\aFina\Finance\ProviderRegistry::class);
    $app->instance(\Elcreator\aFina\Events\EventPublisher::class, new \Elcreator\aFina\Outbox\OutboxPublisher(new \Elcreator\aFina\Events\SubscriptionRegistry(), 'local'));
    $app->instance(\Elcreator\aFina\Documents\DocumentFiles::class, \Elcreator\aFina\Documents\DocumentFiles::fromSettings((require FAKTUROID_AFINA_PATH . '/config/aFina.php')['documents']));
    $app->singleton(\Elcreator\aFina\Jobs\TaskQueue::class, static fn () => new \Elcreator\aFina\Jobs\DatabaseTaskQueue(new \Elcreator\aFina\Jobs\JobHandlerRegistry()));
    $early = $app->make(\Elcreator\aFina\Finance\ProviderRegistry::class);
    (new aFinaFakturoidServiceProvider($app))->register();

    expect($early->hasInternalSource('fakturoid'))->toBeTrue()
        ->and($app->make(\Elcreator\aFinaFakturoid\Advances\CaptureRecorder::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Advances\CaptureRecorder::class)
        ->and($app->make(\Elcreator\aFinaFakturoid\Advances\TaxDocumentJob::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Advances\TaxDocumentJob::class)
        ->and($app->make(\Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines::class)
        ->and($app->make(\Elcreator\aFinaFakturoid\Advances\RemovedImports::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Advances\RemovedImports::class)
        ->and($app->make(\Elcreator\aFinaFakturoid\Refunds\RefundDeadlines::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Refunds\RefundDeadlines::class)
        ->and($app->make(\Elcreator\aFinaFakturoid\Advances\FinalInvoiceJob::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Advances\FinalInvoiceJob::class)
        ->and($app->make(\Elcreator\aFinaFakturoid\Delivery\InvoiceDelivery::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Delivery\InvoiceDelivery::class);

    // ACC-07fk-g: the final invoice asks the recorder about a changed day; without a ledger there is no answer.
    $dayWaits = (new \ReflectionProperty(\Elcreator\aFinaFakturoid\Advances\FinalInvoices::class, 'dayWaits'))
        ->getValue($app->make(\Elcreator\aFinaFakturoid\Advances\FinalInvoices::class));
    expect($dayWaits((new \ReflectionClass(\Elcreator\aFina\Connections\Connection::class))->newInstanceWithoutConstructor(),
        (object) ['payment_id' => 1, 'ledger_movement' => null], ['id' => 1], 'CZK'))->toBeNull();

    // ACC-07: the capture reports bank payments to the external money ledger once Finance is there (aFina 0.1.82+).
    if (!class_exists(\Elcreator\aFina\Finance\External\ExternalMoneyLedger::class)) {
        return;
    }

    $ledger = fn () => (new \ReflectionProperty(\Elcreator\aFinaFakturoid\Advances\CaptureRecorder::class, 'ledger'))
        ->getValue($app->make(\Elcreator\aFinaFakturoid\Advances\CaptureRecorder::class))();
    $without = $ledger();
    $app->singleton(\Elcreator\aFina\Finance\Internal\InternalPayments::class);

    expect($without)->toBeNull()
        ->and($ledger())->toBeInstanceOf(\Elcreator\aFina\Finance\External\ExternalMoneyLedger::class);
});

it('builds the routing, subject, line, mapping and review services from the kernel bindings', function () {
    fakturoidBoot();
    $app = \Illuminate\Container\Container::getInstance();
    $app['config']->set('cms.settings', []);
    $app->singleton(\Elcreator\aFina\Mappings\MappingRepository::class);
    $app->singleton(\Elcreator\aFina\References\ExternalReferenceRepository::class);
    $app->singleton(\Elcreator\aFina\Operations\OperationRunner::class, static fn () => new \Elcreator\aFina\Operations\DatabaseOperationRunner());
    $app->instance(\Illuminate\Http\Client\Factory::class, new \Illuminate\Http\Client\Factory());
    (new aFinaFakturoidServiceProvider($app))->register();

    foreach ([
        \Elcreator\aFinaFakturoid\Routing\Router::class,
        \Elcreator\aFinaFakturoid\Subjects\SubjectResolver::class,
        \Elcreator\aFinaFakturoid\Items\LineItems::class,
        \Elcreator\aFinaFakturoid\Mappings\FakturoidMappings::class,
        \Elcreator\aFinaFakturoid\Mappings\MappingTransfer::class,
        \Elcreator\aFinaFakturoid\Review\ReviewQueue::class,
    ] as $class) {
        expect($app->make($class))->toBeInstanceOf($class);
    }
});

it('mounts no manager module or OAuth callback of its own: connecting is the kernel\'s', function () {
    $app = new class () extends Container {
        public array $modules = [];

        public function registerRoutingModule($name, $file, $icon = 'fa fa-cube', $hidden = false)
        {
            $this->modules[] = [$name, basename($file), $icon];

            return md5($name);
        }
    };
    $app->instance('config', new Repository());
    $provider = new class ($app) extends aFinaFakturoidServiceProvider {
        public function commands($commands)
        {
        }
    };

    $provider->boot();

    expect($app->modules)->toBe([])
        ->and(is_dir(fakturoidPath('routes')))->toBeFalse()
        ->and(is_dir(fakturoidPath('src/Manager')))->toBeFalse();
});

it('declares the Fakturoid kind as an OAuth connection source to the kernel', function () {
    fakturoidBoot();
    $app = \Illuminate\Container\Container::getInstance();
    $app['config']->set('cms.settings', []);
    $app->instance(\Illuminate\Http\Client\Factory::class, new \Illuminate\Http\Client\Factory());
    $app->singleton(\Elcreator\aFina\Connections\ConnectionSources::class, static fn () => new \Elcreator\aFina\Connections\ConnectionSources());
    (new aFinaFakturoidServiceProvider($app))->register();

    $sources = $app->make(\Elcreator\aFina\Connections\ConnectionSources::class);
    $connection = new \Elcreator\aFina\Connections\Connection('0192a4f0-7c1e-7d3a-9b1e-000000000001', 'fakturoid', 'invoicing', 'live', 'demo-shop', 'pending_auth',
        ['account_slug' => 'demo-shop', 'contact_email' => FAKTUROID_TEST_CONTACT], 1, 1, null, false);

    expect($sources->oauthProfile($connection)?->tokenUrl)->toBe('https://app.fakturoid.cz/api/v3/oauth/token');
});

it('registers nothing and logs nothing before the kernel tables exist', function () {
    $app = fakturoidBoot(migrate: false);
    $logger = fakturoidLogger();
    $app->instance('log', $logger);
    $app->singleton(SubscriptionRegistry::class);

    (new aFinaFakturoidServiceProvider($app))->register();
    $app->make(SubscriptionRegistry::class);

    expect($logger->records)->toBe([]);
});

it('logs a kernel failure during registration instead of taking the site down', function () {
    $app = new Container();
    Container::setInstance($app);
    \Illuminate\Support\Facades\Facade::clearResolvedInstances();
    \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    $app->instance('config', new Repository());
    $logger = fakturoidLogger();
    $app->instance('log', $logger);
    $app->singleton(SubscriptionRegistry::class);

    (new aFinaFakturoidServiceProvider($app))->register();
    $app->make(SubscriptionRegistry::class);

    expect($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['level'])->toBe('error')
        ->and($logger->records[0]['message'])->toStartWith('aFinaFakturoid: registration skipped');
});

it('does not touch the kernel when the package is disabled', function () {
    $app = new Container();
    Container::setInstance($app);
    \Illuminate\Support\Facades\Facade::clearResolvedInstances();
    \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    $app->instance('config', new Repository(['cms' => ['settings' => ['aFinaFakturoid' => ['enabled' => false]]]]));
    $logger = fakturoidLogger();
    $app->instance('log', $logger);
    $app->singleton(SubscriptionRegistry::class);

    (new aFinaFakturoidServiceProvider($app))->register();
    $app->make(SubscriptionRegistry::class);

    expect($logger->records)->toBe([]);
});

it('boots in a fresh process without a database, Finance, eMCP, an order source or kernel documents', function () {
    $process = proc_open([PHP_BINARY, fakturoidPath('tests/Support/boot-bare.php')], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $code = proc_close($process);
    $result = json_decode($out, true);

    expect($code)->toBe(0, $err)
        ->and($result)->toMatchArray(['enabled' => true, 'optional' => []])
        // No database at all: the hook caught the failure and logged it.
        ->and($result['logged'])->toHaveCount(1)
        ->and($result['logged'][0])->toStartWith('error aFinaFakturoid: registration skipped');
});

it('lints every PHP file of the package on this PHP version', function () {
    $failed = [];

    foreach (fakturoidFiles(['php']) as $file) {
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg(fakturoidPath($file)) . ' 2>&1', $output, $code);

        if ($code !== 0) {
            $failed[] = $file;
        }
    }

    expect($failed)->toBe([]);
});

it('leaves the Fakturoid kind out and logs once on a kernel without the OAuth connect, instead of a fatal error', function () {
    fakturoidBoot();
    $app = \Illuminate\Container\Container::getInstance();
    $app['config']->set('cms.settings', []);
    $logger = fakturoidLogger();
    $app->instance('log', $logger);
    $app->singleton(\Elcreator\aFina\Connections\ConnectionSources::class, static fn () => new \Elcreator\aFina\Connections\ConnectionSources());
    $provider = new class ($app) extends aFinaFakturoidServiceProvider {
        protected static function kernelSupported(): bool
        {
            return false;
        }
    };
    $provider->register();

    $schemas = $app->make(\Elcreator\aFina\Connections\ConnectionSources::class)->schemas();

    expect(array_map(fn ($s) => $s->provider, $schemas))->not->toContain('fakturoid')
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('aFina 0.1.7');
});

it('registers the consumers of each connection, the PDF job and the export services from the kernel bindings', function () {
    fakturoidBoot();
    $fake = \Elcreator\aFinaFakturoid\Testing\FakeFakturoid::seeded();
    $s = fakturoidExport($fake);
    $app = Container::getInstance();
    $app['config']->set('cms.settings', []);
    $app->instance(\Illuminate\Http\Client\Factory::class, $s['http']);
    $app->singleton(\Elcreator\aFina\Mappings\MappingRepository::class);
    $app->singleton(\Elcreator\aFina\References\ExternalReferenceRepository::class);
    $app->singleton(\Elcreator\aFina\Operations\OperationRunner::class, static fn () => new \Elcreator\aFina\Operations\DatabaseOperationRunner());
    $app->instance(\Elcreator\aFina\Documents\DocumentRegistry::class, $s['registry']);
    $app->instance(\Elcreator\aFina\Documents\DocumentQueries::class, $s['queries']);
    $app->instance(\Elcreator\aFina\Documents\DocumentFiles::class, $s['files']);
    $app->singleton(\Elcreator\aFina\Jobs\JobHandlerRegistry::class);
    $app->singleton(\Elcreator\aFina\Jobs\TaskQueue::class, static fn ($app) => new \Elcreator\aFina\Jobs\DatabaseTaskQueue($app->make(\Elcreator\aFina\Jobs\JobHandlerRegistry::class)));
    $app->singleton(SubscriptionRegistry::class);
    (new aFinaFakturoidServiceProvider($app))->register();

    $consumers = $app->make(SubscriptionRegistry::class)->handledConsumers();
    $jobs = $app->make(\Elcreator\aFina\Jobs\JobHandlerRegistry::class);

    expect($consumers)->toBe(['afinafakturoid/' . $s['connection']->id() . '/orders.v1', 'afinafakturoid/' . $s['connection']->id() . '/payments.v1',
        'afinafakturoid/' . $s['connection']->id() . '/refunds.v1'])
        ->and($app['config']->get('cms.settings.aFina.minimisation.recipients'))->toHaveKey($consumers[0])
        ->and($jobs->handler(\Elcreator\aFinaFakturoid\Documents\DocumentRecorder::JOB))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Documents\PdfFetchJob::class)
        ->and($jobs->handler(\Elcreator\aFinaFakturoid\Documents\EmailJob::TYPE))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Documents\EmailJob::class)
        ->and($jobs->handler(\Elcreator\aFinaFakturoid\Inbound\FollowupJob::TYPE))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Inbound\FollowupJob::class)
        ->and($app->make(\Elcreator\aFinaFakturoid\Delivery\InvoiceDelivery::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Delivery\InvoiceDelivery::class);
});

it('registers the inbound jobs, the webhook verifier and processor and the inbound services from the kernel bindings', function () {
    fakturoidBoot();
    $fake = \Elcreator\aFinaFakturoid\Testing\FakeFakturoid::seeded();
    $s = fakturoidExport($fake);
    $app = Container::getInstance();
    $app['config']->set('cms.settings', []);
    $app->instance(\Illuminate\Http\Client\Factory::class, $s['http']);
    $app->singleton(\Elcreator\aFina\References\ExternalReferenceRepository::class);
    $app->singleton(\Elcreator\aFina\Operations\OperationRunner::class, static fn () => new \Elcreator\aFina\Operations\DatabaseOperationRunner());
    $app->instance(\Elcreator\aFina\Documents\DocumentRegistry::class, $s['registry']);
    $app->instance(\Elcreator\aFina\Documents\DocumentQueries::class, $s['queries']);
    $app->instance(\Elcreator\aFina\Documents\DocumentFiles::class, $s['files']);
    $app->singleton(\Elcreator\aFina\Checkpoints\CheckpointRepository::class);
    $app->singleton(\Elcreator\aFina\Jobs\JobHandlerRegistry::class);
    $app->singleton(\Elcreator\aFina\Jobs\TaskQueue::class, static fn ($app) => new \Elcreator\aFina\Jobs\DatabaseTaskQueue($app->make(\Elcreator\aFina\Jobs\JobHandlerRegistry::class)));
    // Resolved before the provider registers: the verifier is added at once, with the singletons already bound.
    $app->singleton(\Elcreator\aFina\Webhooks\WebhookRegistry::class);
    $webhooks = $app->make(\Elcreator\aFina\Webhooks\WebhookRegistry::class);
    (new aFinaFakturoidServiceProvider($app))->register();

    $jobs = $app->make(\Elcreator\aFina\Jobs\JobHandlerRegistry::class);

    expect($webhooks->verifier('fakturoid'))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Inbound\WebhookVerifier::class)
        ->and($webhooks->processor('fakturoid'))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Inbound\WebhookProcessor::class)
        ->and($jobs->handler(\Elcreator\aFinaFakturoid\Inbound\InboundJob::TYPE))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Inbound\InboundJob::class)
        ->and($jobs->handler(\Elcreator\aFinaFakturoid\Inbound\PollJob::TYPE))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Inbound\PollJob::class);

    foreach ([
        \Elcreator\aFinaFakturoid\Inbound\DocumentSync::class,
        \Elcreator\aFinaFakturoid\Inbound\Poller::class,
        \Elcreator\aFinaFakturoid\Inbound\Webhooks::class,
        \Elcreator\aFinaFakturoid\Inbound\InboundQueue::class,
    ] as $class) {
        expect($app->make($class))->toBeInstanceOf($class);
    }
});

it('issues a proforma by hand through the container, records it in K44 and starts watching it with the real poller', function () {
    fakturoidBoot();
    $fake = \Elcreator\aFinaFakturoid\Testing\FakeFakturoid::seeded();
    fakturoidFreeze($fake, '2026-12-08T10:00:00Z');
    $s = fakturoidExport($fake);
    $s['orders']->put(fakturoidOrder(['total' => 12100]));
    $app = Container::getInstance();
    $app['config']->set('cms.settings', []);
    $app->instance(\Illuminate\Http\Client\Factory::class, $s['http']);
    $app->instance(\Elcreator\aFina\Commerce\OrderProviderInterface::class, $s['orders']);
    $app->singleton(\Elcreator\aFina\Mappings\MappingRepository::class);
    $app->singleton(\Elcreator\aFina\References\ExternalReferenceRepository::class);
    $app->singleton(\Elcreator\aFina\Operations\OperationRunner::class, static fn () => new \Elcreator\aFina\Operations\DatabaseOperationRunner());
    $app->instance(\Elcreator\aFina\Documents\DocumentRegistry::class, $s['registry']);
    $app->instance(\Elcreator\aFina\Documents\DocumentQueries::class, $s['queries']);
    $app->instance(\Elcreator\aFina\Documents\DocumentFiles::class, $s['files']);
    $app->singleton(\Elcreator\aFina\Checkpoints\CheckpointRepository::class);
    $app->singleton(\Elcreator\aFina\Jobs\JobHandlerRegistry::class);
    $app->singleton(\Elcreator\aFina\Jobs\TaskQueue::class, static fn ($app) => new \Elcreator\aFina\Jobs\DatabaseTaskQueue($app->make(\Elcreator\aFina\Jobs\JobHandlerRegistry::class)));
    (new aFinaFakturoidServiceProvider($app))->register();

    $receipt = $app->make(\Elcreator\aFinaFakturoid\Proforma\ProformaActions::class)->issue('1001', 'Customer asked for a payment request', 'console');
    $state = $app->make(\Elcreator\aFinaFakturoid\Inbound\DocumentStates::class)->find($s['connection']->id(), $receipt['proforma_id']);

    expect($receipt)->toMatchArray(['scenario' => 'tax_document', 'pdf' => 'stored', 'connection_id' => $s['connection']->id()])
        ->and($s['queries']->find($receipt['document_id'])->kind)->toBe(\Elcreator\aFina\Documents\LegalDocument::ADVANCE_INVOICE)
        ->and([$state['role'] ?? null, $state['status'] ?? null])->toBe(['proforma', 'open'])
        ->and($app->make(\Elcreator\aFinaFakturoid\Delivery\InvoiceDelivery::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Delivery\InvoiceDelivery::class);
});

it('neither accepts webhooks nor schedules polling while the package is disabled', function () {
    $app = fakturoidBoot(migrate: false);
    $app->instance('config', new Repository(['cms' => ['settings' => ['aFinaFakturoid' => ['enabled' => false]]]]));
    $app->singleton(\Elcreator\aFina\Webhooks\WebhookRegistry::class);
    $app->instance(\Illuminate\Console\Scheduling\EventMutex::class, new class () implements \Illuminate\Console\Scheduling\EventMutex {
        public function create(\Illuminate\Console\Scheduling\Event $event): bool
        {
            return true;
        }

        public function exists(\Illuminate\Console\Scheduling\Event $event): bool
        {
            return false;
        }

        public function forget(\Illuminate\Console\Scheduling\Event $event): void
        {
        }
    });
    $app->instance(\Illuminate\Console\Scheduling\SchedulingMutex::class, new class () implements \Illuminate\Console\Scheduling\SchedulingMutex {
        public function create(\Illuminate\Console\Scheduling\Event $event, \DateTimeInterface $time): bool
        {
            return true;
        }

        public function exists(\Illuminate\Console\Scheduling\Event $event, \DateTimeInterface $time): bool
        {
            return false;
        }
    });
    $app->singleton(\Illuminate\Console\Scheduling\Schedule::class, static fn () => new \Illuminate\Console\Scheduling\Schedule('UTC'));
    $provider = new class ($app) extends aFinaFakturoidServiceProvider {
        public function commands($commands)
        {
        }
    };

    $provider->register();
    $provider->boot();

    expect($app->make(\Elcreator\aFina\Webhooks\WebhookRegistry::class)->verifier('fakturoid'))->toBeNull()
        ->and($app->make(\Illuminate\Console\Scheduling\Schedule::class)->events())->toBe([]);
});

function fakturoidKernelRegistries(bool $enabled): array
{
    fakturoidBoot();
    $app = \Illuminate\Container\Container::getInstance();
    $app['config']->set('cms.settings', ['aFinaFakturoid' => ['enabled' => $enabled]]);
    $app->instance(\Illuminate\Http\Client\Factory::class, new \Illuminate\Http\Client\Factory());
    $app->singleton(\Elcreator\aFina\Mappings\MappingRepository::class);
    $app->singleton(\Elcreator\aFina\References\ExternalReferenceRepository::class);
    $app->singleton(\Elcreator\aFina\Jobs\TaskQueue::class, static fn ($app) => new \Elcreator\aFina\Jobs\DatabaseTaskQueue($app->make(\Elcreator\aFina\Jobs\JobHandlerRegistry::class)));
    foreach ([\Elcreator\aFina\Connections\ConnectionSources::class, \Elcreator\aFina\Jobs\JobHandlerRegistry::class,
        \Elcreator\aFina\Finance\ProviderRegistry::class, \Elcreator\aFina\Webhooks\WebhookRegistry::class,
        \Elcreator\aFina\Review\ReviewSources::class] as $class) {
        $app->singleton($class);
    }
    $provider = new class ($app) extends aFinaFakturoidServiceProvider {
        public array $commandList = [];

        public function commands($commands)
        {
            $this->commandList = is_array($commands) ? $commands : func_get_args();
        }
    };
    $provider->register();
    $provider->boot();
    $jobs = $app->make(\Elcreator\aFina\Jobs\JobHandlerRegistry::class);

    return [
        'sources' => $app->make(\Elcreator\aFina\Connections\ConnectionSources::class)->schema('fakturoid') !== null,
        'jobs' => $jobs->has(\Elcreator\aFinaFakturoid\Inbound\InboundJob::TYPE) || $jobs->has(\Elcreator\aFinaFakturoid\Inbound\PollJob::TYPE),
        'internal' => $app->make(\Elcreator\aFina\Finance\ProviderRegistry::class)->hasInternalSource('fakturoid'),
        'webhook' => $app->make(\Elcreator\aFina\Webhooks\WebhookRegistry::class)->verifier('fakturoid') !== null,
        'review' => $app->make(\Elcreator\aFina\Review\ReviewSources::class)->get('fakturoid') !== null,
        'commands' => $provider->commandList !== [],
    ];
}

it('registers nothing in the kernel when enabled is false', function () {
    expect(fakturoidKernelRegistries(false))->toBe([
        'sources' => false, 'jobs' => false, 'internal' => false, 'webhook' => false, 'review' => false, 'commands' => false,
    ]);
});

it('registers everything in the kernel when enabled is true', function () {
    expect(fakturoidKernelRegistries(true))->toBe([
        'sources' => true, 'jobs' => true, 'internal' => true, 'webhook' => true, 'review' => true, 'commands' => true,
    ]);
});

it('reads the enabled flag from AFINAFAKTUROID_ENABLED, on by default', function () {
    $file = fakturoidPath('config/aFinaFakturoid.php');
    $was = getenv('AFINAFAKTUROID_ENABLED');
    putenv('AFINAFAKTUROID_ENABLED=false');
    $_ENV['AFINAFAKTUROID_ENABLED'] = 'false';
    $off = (require $file)['enabled'];
    putenv('AFINAFAKTUROID_ENABLED');
    unset($_ENV['AFINAFAKTUROID_ENABLED']);
    $on = (require $file)['enabled'];
    if ($was !== false) {
        putenv('AFINAFAKTUROID_ENABLED=' . $was);
    }

    expect($off)->toBeFalse()->and($on)->toBeTrue();
});

it('gives the cancellations aFina\'s order status history, and none on an aFina that does not bind it', function (bool $bound) {
    fakturoidBoot();
    $s = fakturoidExport(\Elcreator\aFinaFakturoid\Testing\FakeFakturoid::seeded());
    $app = Container::getInstance();
    $app['config']->set('cms.settings', []);

    if ($bound) {
        $app->bind(\Elcreator\aFina\Commerce\OrderStatusHistoryInterface::class, static fn () => new \Elcreator\aFina\Commerce\JournalOrderStatusHistory());
    }

    (new aFinaFakturoidServiceProvider($app))->register();
    $origin = $app->make(\Elcreator\aFinaFakturoid\Refunds\CancellationOrigins::class)
        ->judge($s['connection'], fakturoidStatusChange(fakturoidOrder1001Updated(), 1, 9), fakturoidOrder(['status' => 9]));

    expect($origin->verdict)->toBe($bound ? 'run' : 'ask');
})->with(['bound' => [true], 'not bound' => [false]]);

it('registers Fakturoid with aFina\'s document issuers while it is enabled, and works on an aFina without them', function (bool $enabled, bool $bound) {
    fakturoidBoot();
    $s = fakturoidExport(\Elcreator\aFinaFakturoid\Testing\FakeFakturoid::seeded());
    $app = Container::getInstance();
    $app['config']->set('cms.settings', ['aFinaFakturoid' => ['enabled' => $enabled]]);
    $app->instance(\Elcreator\aFina\Documents\DocumentQueries::class, $s['queries']);
    $registry = new \Elcreator\aFina\Documents\Issuers\IssuerRegistry();

    if ($bound) {
        $app->singleton(\Elcreator\aFina\Documents\Issuers\IssuerRegistry::class, static fn () => $registry);
        $app->singleton(\Elcreator\aFina\Documents\Issuers\DocumentIssuers::class, static fn ($app) => new \Elcreator\aFina\Documents\Issuers\DocumentIssuers(
            $app->make(\Elcreator\aFina\Documents\Issuers\IssuerRegistry::class), static fn () => [], $s['queries'], new \Elcreator\aFina\Delivery\DeliveryOperations(), new \Elcreator\aFina\Checkpoints\CheckpointRepository()));
    }

    (new aFinaFakturoidServiceProvider($app))->register();

    if ($bound) {
        $app->make(\Elcreator\aFina\Documents\Issuers\IssuerRegistry::class);
    }

    expect($registry->get('fakturoid') !== null)->toBe($enabled && $bound);

    if ($enabled) {
        $claims = $app->make(\Elcreator\aFinaFakturoid\Issuers\OrderClaims::class);
        expect($claims->refusal(fakturoidOrder(), $s['connection']))->toBeNull()
            ->and($claims->wakeOn(fakturoidOrder()))->toHaveCount($bound ? 1 : 0);
    }
})->with(['enabled' => [true, true], 'switched off' => [false, true], 'an older aFina' => [true, false]]);

it('resolves what fakturoid:poll needs to end unended exports', function () {
    (new aFinaFakturoidServiceProvider($this->app))->register();
    $handle = new \ReflectionMethod(\Elcreator\aFinaFakturoid\Console\PollCommand::class, 'handle');

    expect(array_map(static fn (\ReflectionParameter $p) => [(string) $p->getType(), $p->isOptional()], array_slice($handle->getParameters(), 2)))->toBe([
        [\Elcreator\aFinaFakturoid\Payments\ExportOrigins::class, false],
        [\Elcreator\aFinaFakturoid\Connections\FakturoidConnections::class, false],
    ])
        ->and($this->app->make(\Elcreator\aFinaFakturoid\Payments\ExportOrigins::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Payments\ExportOrigins::class)
        ->and($this->app->bound(\Elcreator\aFinaFakturoid\Connections\FakturoidConnections::class))->toBeTrue();
});

it('registers its sender of e-mails and its jobs with aFina, and hands the documents to the ledger aFina bound', function () {
    if (!class_exists(\Elcreator\aFina\BuyerMail\BuyerMails::class)) {
        $this->markTestSkipped('This aFina has no ledger of e-mails to buyers.');
    }

    fakturoidBoot();
    $fake = \Elcreator\aFinaFakturoid\Testing\FakeFakturoid::seeded();
    fakturoidFreeze($fake, '2026-12-08T10:00:00Z');
    $s = fakturoidExport($fake);
    fakturoidLedger($s, ['proforma' => 'service']);
    $s['orders']->put(fakturoidOrder(['total' => 12100]));
    $app = Container::getInstance();
    $app['config']->set('cms.settings', []);
    $app->instance(\Illuminate\Http\Client\Factory::class, $s['http']);
    $app->instance(\Elcreator\aFina\Commerce\OrderProviderInterface::class, $s['orders']);
    $app->singleton(\Elcreator\aFina\Operations\OperationRunner::class, static fn () => new \Elcreator\aFina\Operations\DatabaseOperationRunner());
    $app->instance(\Elcreator\aFina\Documents\DocumentRegistry::class, $s['registry']);
    $app->instance(\Elcreator\aFina\Documents\DocumentQueries::class, $s['queries']);
    $app->instance(\Elcreator\aFina\Documents\DocumentFiles::class, $s['files']);
    $app->singleton(\Elcreator\aFina\Jobs\JobHandlerRegistry::class);
    $app->singleton(\Elcreator\aFina\Jobs\TaskQueue::class, static fn ($app) => new \Elcreator\aFina\Jobs\DatabaseTaskQueue($app->make(\Elcreator\aFina\Jobs\JobHandlerRegistry::class)));
    $app->singleton(\Elcreator\aFina\BuyerMail\BuyerMailSenders::class);
    $app->instance(\Elcreator\aFina\BuyerMail\BuyerMailSetting::class, $s['mailLedger']['settings']);
    $app->instance(\Elcreator\aFina\BuyerMail\BuyerMails::class, $s['mailLedger']['mails']);
    (new aFinaFakturoidServiceProvider($app))->register();
    $app->make(\Elcreator\aFinaFakturoid\Proforma\ProformaActions::class)->issue('1001', 'Customer asked', 'console');
    $payload = json_decode((string) \Illuminate\Support\Facades\DB::table('afina_jobs')->where('job_type', 'fakturoid.email')->value('payload'), true);

    expect($app->make(\Elcreator\aFina\BuyerMail\BuyerMailSenders::class)->get('fakturoid'))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Documents\FakturoidMailSender::class)
        ->and($app->make(\Elcreator\aFina\Jobs\JobHandlerRegistry::class)->has('fakturoid.email_proof'))->toBeTrue()
        ->and($app->make(\Elcreator\aFinaFakturoid\Payments\PaymentPoster::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Payments\PaymentPoster::class)
        ->and($app->make(\Elcreator\aFinaFakturoid\Documents\EmailJob::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Documents\EmailJob::class)
        ->and($app->make(\Elcreator\aFinaFakturoid\Documents\EmailProofJob::class))->toBeInstanceOf(\Elcreator\aFinaFakturoid\Documents\EmailProofJob::class)
        ->and($payload)->toMatchArray(['backfill' => false, 'by_person' => false]);
});
