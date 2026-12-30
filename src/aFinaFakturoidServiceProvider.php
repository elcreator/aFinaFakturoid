<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid;

use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\OrderStatusHistoryInterface;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\OAuth\OAuthConnectionSource;
use Elcreator\aFina\Console\Schedules;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalOrigins;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFinaFakturoid\Advances\AdvanceDeadlines;
use Elcreator\aFinaFakturoid\Advances\Advances;
use Elcreator\aFinaFakturoid\Advances\CaptureRecorder;
use Elcreator\aFinaFakturoid\Advances\FinalInvoiceJob;
use Elcreator\aFinaFakturoid\Advances\FinalInvoices;
use Elcreator\aFinaFakturoid\Advances\MoneyDecisions;
use Elcreator\aFinaFakturoid\Console\FinalInvoiceCommand;
use Elcreator\aFinaFakturoid\Advances\RemovedImports;
use Elcreator\aFinaFakturoid\Advances\TaxDocumentJob;
use Elcreator\aFinaFakturoid\Console\AdvancesCommand;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Operations\OperationQueries;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnectionSource;
use Elcreator\aFinaFakturoid\Console\AccountsCommand;
use Elcreator\aFinaFakturoid\Console\DoctorCommand;
use Elcreator\aFinaFakturoid\Console\InvoiceCommand;
use Elcreator\aFinaFakturoid\Console\MappingsCheckCommand;
use Elcreator\aFinaFakturoid\Console\MappingsExportCommand;
use Elcreator\aFinaFakturoid\Console\MappingsImportCommand;
use Elcreator\aFinaFakturoid\Console\PollCommand;
use Elcreator\aFinaFakturoid\Console\ProformaCommand;
use Elcreator\aFinaFakturoid\Console\WebhooksInstallCommand;
use Elcreator\aFinaFakturoid\Console\WebhooksRotateCommand;
use Elcreator\aFinaFakturoid\Delivery\Consumers;
use Elcreator\aFinaFakturoid\Delivery\InvoiceDelivery;
use Elcreator\aFinaFakturoid\Refunds\CancellationOrigins;
use Elcreator\aFinaFakturoid\Refunds\Cancellations;
use Elcreator\aFinaFakturoid\Refunds\CancellationWaits;
use Elcreator\aFinaFakturoid\Refunds\CorrectionAdoptions;
use Elcreator\aFinaFakturoid\Refunds\Corrections;
use Elcreator\aFinaFakturoid\Refunds\LedgerCorrections;
use Elcreator\aFinaFakturoid\Refunds\Refunds;
use Elcreator\aFinaFakturoid\Refunds\RefundDeadlines;
use Elcreator\aFinaFakturoid\Refunds\RefundAllocations;
use Elcreator\aFinaFakturoid\Refunds\RefundLog;
use Elcreator\aFinaFakturoid\Console\RefundCommand;
use Elcreator\aFinaFakturoid\Console\ReviewsCommand;
use Elcreator\aFinaFakturoid\Documents\DocumentRecorder;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\BuyerMail\BuyerMailSenders;
use Elcreator\aFina\BuyerMail\BuyerMailSetting;
use Elcreator\aFinaFakturoid\Documents\BuyerMailGate;
use Elcreator\aFinaFakturoid\Documents\BuyerMailReports;
use Elcreator\aFinaFakturoid\Documents\EmailJob;
use Elcreator\aFinaFakturoid\Documents\EmailPolicy;
use Elcreator\aFinaFakturoid\Documents\EmailProofJob;
use Elcreator\aFinaFakturoid\Documents\FakturoidMailSender;
use Elcreator\aFinaFakturoid\Documents\PdfFetchJob;
use Elcreator\aFinaFakturoid\Export\InvoiceExporter;
use Elcreator\aFinaFakturoid\Export\OrderPayments;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Http\OutcomeMapper;
use Elcreator\aFinaFakturoid\Inbound\DocumentStates;
use Elcreator\aFinaFakturoid\Inbound\DocumentSync;
use Elcreator\aFinaFakturoid\Inbound\InvoiceLocker;
use Elcreator\aFinaFakturoid\Inbound\FollowupJob;
use Elcreator\aFinaFakturoid\Inbound\InboundJob;
use Elcreator\aFinaFakturoid\Inbound\InboundTarget;
use Elcreator\aFinaFakturoid\Inbound\InboundQueue;
use Elcreator\aFinaFakturoid\Inbound\InboundTargets;
use Elcreator\aFinaFakturoid\Inbound\Poller;
use Elcreator\aFinaFakturoid\Inbound\PollRequests;
use Elcreator\aFinaFakturoid\Invoice\InvoiceActions;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
use Elcreator\aFinaFakturoid\Proforma\ProformaActions;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Inbound\PollJob;
use Elcreator\aFinaFakturoid\Inbound\WebhookProcessor;
use Elcreator\aFinaFakturoid\Inbound\Webhooks;
use Elcreator\aFinaFakturoid\Inbound\WebhookVerifier;
use Elcreator\aFinaFakturoid\Invoice\InvoiceBuilder;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Issuers\FakturoidIssuer;
use Elcreator\aFinaFakturoid\Issuers\OrderClaims;
use Elcreator\aFinaFakturoid\Issuers\RoutingChanges;
use Elcreator\aFinaFakturoid\Items\LineItems;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappings;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappingValidator;
use Elcreator\aFinaFakturoid\Mappings\MappingTransfer;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Payments\PaymentIntents;
use Elcreator\aFinaFakturoid\Payments\ExportOrigins;
use Elcreator\aFinaFakturoid\Payments\PaymentPoster;
use Elcreator\aFinaFakturoid\Payments\PaymentThanks;
use Elcreator\aFinaFakturoid\Review\FakturoidReviewInputs;
use Elcreator\aFinaFakturoid\Review\FakturoidReviewNotices;
use Elcreator\aFinaFakturoid\Review\FakturoidReviewSource;
use Elcreator\aFinaFakturoid\Review\ReviewActions;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ResolvesWithNotice;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupChecks;
use Elcreator\aFinaFakturoid\Routing\Router;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Quota\QuotaBudget;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\Settings;
use Elcreator\aFinaFakturoid\Tax\TaxResolver;
use Illuminate\Http\Client\Factory;
use EvolutionCMS\ServiceProvider;
use Illuminate\Contracts\Container\Container;

/**
 * Registers aFinaFakturoid with Evolution CMS. The package works only through the aFina kernel: it boots without
 * Finance, without eMCP and without an order source, and does no network or database work while registering.
 * The connection kind is added to the kernel's sources when they are built, the consumers of every connection
 * when the subscription registry is, the PDF, inbound and poll jobs when the job registry is, and the webhook
 * verifier when the webhook registry is. `fakturoid:poll` runs every minute from the CMS scheduler.
 */
class aFinaFakturoidServiceProvider extends ServiceProvider
{
    /**
     * Manager icon: a Tabler name for 3.6 (check the installed blade-tabler-icons has it: `svg()` throws on one it
     * lacks) and Font Awesome 5 for 3.5. No menu entry uses it yet.
     */
    public const MODULE_ICON = 'tabler-file-invoice';
    public const MODULE_ICON_FALLBACK = 'fa fa-file-invoice';

    /** Translation namespace, and the config key under `cms.settings`. */
    public const NAME = 'aFinaFakturoid';
    public const VERSION = '0.1.0';

    /** Connector, connection provider and Finance internal source id. */
    public const PROVIDER = 'fakturoid';

    public function register(): void
    {
        $this->mergePackageConfig();

        // Built lazily: nothing here touches the network or the database while the site boots.
        $this->app->singleton(Settings::class, static fn ($app) => Settings::fromConfig($app));
        $this->app->singleton(QuotaBudget::class, static fn ($app) => new QuotaBudget($app->make(Settings::class)));
        $this->app->singleton(AccountSnapshots::class, static fn ($app) => new AccountSnapshots($app->make(ConnectionRepository::class), $app->make(QuotaBudget::class)));
        $this->app->singleton(FakturoidConnections::class, static fn ($app) => new FakturoidConnections($app->make(ConnectionRepository::class)));
        $this->app->singleton(FakturoidClients::class, static fn ($app) => new FakturoidClients(
            $app->make(ConnectionRepository::class),
            $app->make(Factory::class),
            $app->make(Settings::class),
            $app->make(QuotaBudget::class),
            $app->make(AccountSnapshots::class),
            $app->bound('log') ? $app->make('log') : null,
        ));
        $this->app->singleton(ReviewQueue::class, static fn () => new ReviewQueue());
        $this->app->singleton(ReviewActions::class, static fn ($app) => new ReviewActions($app->make(ReviewQueue::class), $app->make(RefundLog::class),
            $app->make(RefundAllocations::class), $app->make(CorrectionAdoptions::class)));
        $this->app->singleton(FakturoidMappings::class, static fn ($app) => new FakturoidMappings($app->make(MappingRepository::class), $app->make(Settings::class)));
        $this->app->singleton(FakturoidMappingValidator::class, static fn ($app) => new FakturoidMappingValidator($app->make(FakturoidClients::class)));
        $this->app->singleton(MappingTransfer::class, static fn ($app) => new MappingTransfer($app->make(MappingRepository::class), $app->make(FakturoidMappingValidator::class)));
        $this->app->singleton(Router::class, static fn ($app) => new Router($app->make(FakturoidConnections::class), $app->make(ExternalReferenceRepository::class), $app->make(Settings::class)));
        $this->app->singleton(SubjectResolver::class, static fn ($app) => new SubjectResolver(
            $app->make(ExternalReferenceRepository::class),
            $app->make(OperationRunner::class),
            $app->make(FakturoidMappings::class),
            $app->make(Settings::class),
            $app->make(QuotaBudget::class)->clock(),
        ));
        $this->app->singleton(LineItems::class, static fn ($app) => new LineItems($app->make(FakturoidMappings::class), $app->make(Settings::class)));
        $this->app->singleton(TaxResolver::class, static fn ($app) => new TaxResolver($app->make(FakturoidMappings::class), $app->make(Settings::class)));
        $this->app->singleton(InvoiceBuilder::class, static fn ($app) => new InvoiceBuilder(
            $app->make(TaxResolver::class),
            $app->make(FakturoidMappings::class),
            $app->make(Settings::class),
            $app->bound('events') ? $app->make('events') : null,
        ));

        $this->registerExport();
        $this->registerInbound();

        // Disabled: nothing is registered in the kernel. The package keeps no subject-data listener, so there is none to keep.
        if (!self::enabled($this->app)) {
            return;
        }

        // The Fakturoid kind in aFina's Connections tab, `afina:connection:*` commands and agent tools; connecting it
        // with OAuth is the kernel's (Connect on the connection's card).
        $this->whenResolved(ConnectionSources::class, static function (ConnectionSources $sources, Container $app): void {
            // Loading the source on an older kernel would be a fatal error in aFina's Connections tab.
            if (!static::kernelSupported()) {
                self::warn($app, 'aFinaFakturoid: the Fakturoid connection kind needs aFina 0.1.7 or later (OAuth connect); it is not registered.');

                return;
            }

            $sources->add(new FakturoidConnectionSource(static fn () => $app->make(FakturoidClients::class), static fn () => $app->make(BuyerMailGate::class)));
        });
        // aFina compares the zone the invoices are dated in with the time zone of the business (TZ15b, aFina TZ16a+).
        if (property_exists(PackageSetup::class, 'booksZone')) {
            $this->whenResolved(SetupChecks::class, static function (SetupChecks $checks, Container $app): void {
                // A second describe() throws.
                if (!in_array(self::PROVIDER, $checks->describedProviders(), true)) {
                    $checks->describe(self::PROVIDER, static fn (Connection $connection): PackageSetup => new PackageSetup(
                        booksZone: $app->make(Settings::class)->timeZone($connection)->getName()));
                }
            });
        }
        // By name: an older aFina has no such class, and the callback never runs.
        $this->whenResolved(BuyerMailSenders::class, static fn (BuyerMailSenders $senders, Container $app) => $senders->register($app->make(FakturoidMailSender::class)));
        $this->whenResolved(SubscriptionRegistry::class, fn (SubscriptionRegistry $registry, Container $app) => $this->subscribe($registry, $app));
        $this->whenResolved(JobHandlerRegistry::class, static function (JobHandlerRegistry $jobs): void {
            foreach ([DocumentRecorder::JOB => PdfFetchJob::class, EmailJob::TYPE => EmailJob::class, EmailProofJob::TYPE => EmailProofJob::class, InboundJob::TYPE => InboundJob::class, PollJob::TYPE => PollJob::class, FollowupJob::TYPE => FollowupJob::class,
                TaxDocumentJob::TYPE => TaxDocumentJob::class, FinalInvoiceJob::TYPE => FinalInvoiceJob::class] as $type => $handler) {
                if (!$jobs->has($type)) {
                    $jobs->register($type, $handler);
                }
            }
        });
        // Bank payments met in Fakturoid are captured into Finance as this internal source (FK08, CaptureRecorder).
        $this->whenResolved(ProviderRegistry::class, static function (ProviderRegistry $providers): void {
            if (!$providers->hasInternalSource(CaptureRecorder::SOURCE)) {
                $providers->registerInternalSource(CaptureRecorder::SOURCE);
            }
        });
        // One of the shop's invoicing services: aFina gives each order to one of them.
        $this->whenResolved(IssuerRegistry::class, static fn (IssuerRegistry $issuers, Container $app) => $issuers->register($app->make(FakturoidIssuer::class)));
        $this->whenResolved(WebhookRegistry::class, static function (WebhookRegistry $webhooks, Container $app): void {
            $webhooks->register(self::PROVIDER, new WebhookVerifier($app->make(ConnectionRepository::class)),
                new WebhookProcessor($app->make(InboundTargets::class), $app->make(InboundQueue::class)));
        });
    }

    /** Webhooks, polling and status sync (FK06): all lazy. */
    private function registerInbound(): void
    {
        $this->app->singleton(InboundTargets::class, static fn ($app) => new InboundTargets($app->make(ExternalReferenceRepository::class)));
        $this->app->singleton(InboundQueue::class, static fn ($app) => new InboundQueue($app->make(TaskQueue::class)));
        $this->app->singleton(DocumentStates::class, static fn () => new DocumentStates());
        $this->app->singleton(DocumentSync::class, static fn ($app) => new DocumentSync(
            $app->make(DocumentRegistry::class),
            $app->make(DocumentQueries::class),
            $app->make(PaymentIntents::class),
            $app->make(ReviewQueue::class),
            $app->make(DocumentStates::class),
            $app->make(Clock::class),
            $app->make(Settings::class),
            static function (InboundTarget $proforma, array $ids) use ($app): void {
                foreach ($ids as $id) {
                    $app->make(TaskQueue::class)->enqueue(FollowupJob::request($proforma, $id));
                }
            },
            $app->make(InboundTargets::class),
            static fn (Connection $connection, int $id, string $change) => $app->make(DocumentRecorder::class)->proformaPaid($connection, $id, 'sync-' . $change),
        ));
        $this->app->singleton(FollowupJob::class, static fn ($app) => new FollowupJob(
            $app->make(ConnectionRepository::class),
            $app->make(FakturoidClients::class),
            $app->make(InboundTargets::class),
            $app->make(OrderReferences::class),
            $app->make(DocumentRecorder::class),
            static fn (Connection $connection, int $id) => $app->make(Poller::class)->openDocumentCreated($connection, $id),
            $app->make(EmailPolicy::class),
        ));
        $this->app->singleton(Advances::class, static fn () => new Advances());
        $this->app->singleton(CaptureRecorder::class, static fn ($app) => new CaptureRecorder(
            $app->make(Advances::class),
            $app->make(PaymentIntents::class),
            $app->make(ReviewQueue::class),
            $app->make(ProformaExporter::class),
            $app->make(OrderReader::class),
            $app->make(ExternalReferenceRepository::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            // Finance is optional: without it bank payments are held as FINANCE_MISSING.
            static fn (): ?InternalPayments => $app->bound(InternalPayments::class) ? $app->make(InternalPayments::class) : null,
            self::financePayments($app),
            static fn (Connection $connection, int $proformaId, int $paymentId) => $app->make(TaskQueue::class)->enqueue(TaxDocumentJob::request($connection, $proformaId, $paymentId)),
            static fn (Connection $connection, string $source, string $localId, string $suppliedOn) => $app->make(TaskQueue::class)
                ->enqueue(FinalInvoiceJob::request($connection, $source, $localId, $suppliedOn)),
            // aFina 0.1.82+: bank payments go through the external money ledger; an older kernel has none.
            self::ledger($app),
        ));
        $this->app->singleton(FinalInvoiceJob::class, static fn ($app) => new FinalInvoiceJob(
            $app->make(ConnectionRepository::class),
            $app->make(FakturoidClients::class),
            $app->make(OrderReader::class),
            $app->make(FinalInvoices::class),
            new OutcomeMapper(),
            $app->make(ReviewQueue::class),
            $app->make(EmailPolicy::class),
        ));
        $this->app->singleton(TaxDocumentJob::class, static fn ($app) => new TaxDocumentJob(
            $app->make(ConnectionRepository::class),
            $app->make(FakturoidClients::class),
            $app->make(InboundTargets::class),
            $app->make(Advances::class),
            $app->make(OperationRunner::class),
            $app->make(ProformaExporter::class),
            $app->make(ReviewQueue::class),
            $app->make(InboundQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            $app->make(OrderClaims::class),
            $app->make(OrderReader::class),
        ));
        $this->app->singleton(AdvanceDeadlines::class, static fn ($app) => new AdvanceDeadlines(
            $app->make(Advances::class),
            $app->make(ConnectionRepository::class),
            $app->make(ReviewQueue::class),
            $app->make(InboundQueue::class),
            $app->make(TaskQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            $app->make(IssueIntents::class),
        ));
        $this->app->singleton(MoneyDecisions::class, static fn ($app) => new MoneyDecisions(
            $app->make(Advances::class),
            $app->make(ConnectionRepository::class),
            $app->make(InboundQueue::class),
            self::ledger($app),
        ));
        $this->app->singleton(RemovedImports::class, static fn ($app) => new RemovedImports(
            $app->make(Advances::class),
            $app->make(ConnectionRepository::class),
            $app->make(CaptureRecorder::class),
        ));
        $this->app->singleton(InboundJob::class, static fn ($app) => new InboundJob(
            $app->make(ConnectionRepository::class),
            $app->make(FakturoidClients::class),
            $app->make(InboundTargets::class),
            $app->make(DocumentSync::class),
            $app->make(CaptureRecorder::class),
            new InvoiceLocker($app->make(OperationRunner::class), $app->make(Settings::class)),
        ));
        $this->app->singleton(Poller::class, static fn ($app) => new Poller(
            $app->make(FakturoidClients::class),
            $app->make(CheckpointRepository::class),
            $app->make(InboundTargets::class),
            $app->make(InboundQueue::class),
            $app->make(DocumentSync::class),
            $app->make(DocumentStates::class),
            $app->make(Clock::class),
            $app->make(Advances::class),
        ));
        $this->app->singleton(PollRequests::class, static fn ($app) => new PollRequests($app->make(FakturoidConnections::class), $app->make(Poller::class), $app->make(TaskQueue::class)));
        $this->app->singleton(PollJob::class, static fn ($app) => new PollJob($app->make(ConnectionRepository::class), $app->make(Poller::class)));
        $this->app->singleton(Webhooks::class, static fn ($app) => new Webhooks($app->make(ConnectionRepository::class), $app->make(FakturoidClients::class), $app->make(Clock::class)));
    }

    /** Issuing invoices and posting payments (FK05): all lazy, nothing runs while the site boots. */
    private function registerExport(): void
    {
        // Not bound by an older aFina: then every order is Fakturoid's, as before.
        $issuers = static fn (Container $app): \Closure => static fn (): ?DocumentIssuers => $app->bound(DocumentIssuers::class) ? $app->make(DocumentIssuers::class) : null;
        $this->app->singleton(OrderClaims::class, static fn ($app) => new OrderClaims($issuers($app)));
        $this->app->singleton(RoutingChanges::class, static fn ($app) => new RoutingChanges($app->make(FakturoidConnections::class), $app->make(Settings::class),
            $app->make(CheckpointRepository::class), $issuers($app)));
        $this->app->singleton(FakturoidIssuer::class, static fn ($app) => new FakturoidIssuer(
            $app->make(FakturoidConnections::class),
            $app->make(Router::class),
            $app->make(OrderReader::class),
            $app->make(OrderReferences::class),
            $app->make(IssueIntents::class),
            $app->make(Advances::class),
            $app->make(DocumentStates::class),
            $app->make(DocumentQueries::class),
            $app->make(OperationQueries::class),
        ));
        $this->app->singleton(Clock::class, static fn ($app) => $app->make(QuotaBudget::class)->clock());
        $this->app->singleton(OrderReader::class, static fn ($app) => new OrderReader(
            static fn (): ?OrderProviderInterface => $app->bound(OrderProviderInterface::class) ? $app->make(OrderProviderInterface::class) : null,
            $app->make(Settings::class),
        ));
        $this->app->singleton(OrderReferences::class, static fn ($app) => new OrderReferences($app->make(ExternalReferenceRepository::class)));
        $this->app->singleton(PaymentIntents::class, static fn () => new PaymentIntents());
        $this->app->singleton(IssueIntents::class, static fn () => new IssueIntents());
        $this->app->singleton(InvoiceIssuer::class, static fn ($app) => new InvoiceIssuer($app->make(OperationRunner::class), $app->make(Settings::class), $app->make(Clock::class), $app->make(IssueIntents::class),
            $app->make(EmailPolicy::class)));
        $this->app->singleton(EmailPolicy::class, static fn ($app) => new EmailPolicy($app->make(Settings::class), $app->make(Clock::class)));
        $this->app->singleton(EmailJob::class, static fn ($app) => new EmailJob(
            $app->make(ConnectionRepository::class),
            $app->make(FakturoidClients::class),
            $app->make(OperationRunner::class),
            $app->make(EmailPolicy::class),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            $app->make(BuyerMailReports::class),
        ));
        $this->app->singleton(BuyerMailGate::class, static fn ($app) => new BuyerMailGate(
            static fn (): ?BuyerMails => $app->bound(BuyerMails::class) ? $app->make(BuyerMails::class) : null,
            static fn (): BuyerMailSetting => $app->make(BuyerMailSetting::class),
        ));
        $this->app->singleton(BuyerMailReports::class, static fn ($app) => new BuyerMailReports(
            $app->make(BuyerMailGate::class),
            $app->make(DocumentQueries::class),
            $app->make(OrderReader::class),
            $app->make(FakturoidClients::class),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
        ));
        $this->app->singleton(EmailProofJob::class, static fn ($app) => new EmailProofJob($app->make(ConnectionRepository::class), $app->make(FakturoidClients::class), $app->make(BuyerMailGate::class)));
        // Resolved by aFina's list of senders only.
        $this->app->singleton(FakturoidMailSender::class, static fn ($app) => new FakturoidMailSender(
            $app->make(ConnectionRepository::class),
            $app->make(FakturoidClients::class),
            $app->make(DocumentQueries::class),
            $app->make(TaskQueue::class),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
        ));
        $this->app->singleton(PaymentThanks::class, static fn ($app) => new PaymentThanks($app->make(BuyerMailGate::class), $app->make(EmailPolicy::class)));
        $this->app->singleton(PaymentPoster::class, static fn ($app) => new PaymentPoster(
            $app->make(OperationRunner::class),
            $app->make(PaymentIntents::class),
            $app->make(ExternalReferenceRepository::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            static fn (string $connectionId, string $paymentId): bool => !class_exists(ExternalOrigins::class) || $app->make(ExternalOrigins::class)->mayExport($connectionId, $paymentId),
            $app->make(ExportOrigins::class),
            $app->make(PaymentThanks::class),
        ));
        $this->app->singleton(ExportOrigins::class, static fn ($app) => new ExportOrigins(
            static fn (): ?object => class_exists(ExternalOrigins::class) ? $app->make(ExternalOrigins::class) : null,
            $app->make(PaymentIntents::class),
            $app->make(InboundTargets::class),
        ));
        $this->app->singleton(DocumentRecorder::class, static fn ($app) => new DocumentRecorder(
            $app->make(DocumentRegistry::class),
            $app->make(DocumentQueries::class),
            $app->make(DocumentFiles::class),
            $app->make(TaskQueue::class),
            $app->make(OrderReferences::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            $app->make(ReviewQueue::class),
            $app->make(BuyerMailGate::class),
            $app->make(EmailPolicy::class),
        ));
        $this->app->singleton(PdfFetchJob::class, static fn ($app) => new PdfFetchJob(
            $app->make(ConnectionRepository::class),
            $app->make(FakturoidClients::class),
            $app->make(DocumentQueries::class),
            $app->make(DocumentRecorder::class),
            $app->make(ReviewQueue::class),
        ));
        $this->app->singleton(InvoiceExporter::class, static fn ($app) => new InvoiceExporter(
            $app->make(Router::class),
            $app->make(SubjectResolver::class),
            $app->make(LineItems::class),
            $app->make(InvoiceBuilder::class),
            $app->make(InvoiceIssuer::class),
            $app->make(OrderReferences::class),
            $app->make(DocumentRecorder::class),
            $app->make(PaymentPoster::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            self::financePayments($app),
            $app->make(IssueIntents::class),
            $app->make(OrderClaims::class),
        ));
        $this->app->singleton(ProformaExporter::class, static fn ($app) => new ProformaExporter(
            $app->make(Router::class),
            $app->make(SubjectResolver::class),
            $app->make(LineItems::class),
            $app->make(InvoiceBuilder::class),
            $app->make(InvoiceIssuer::class),
            $app->make(IssueIntents::class),
            $app->make(OrderReferences::class),
            $app->make(DocumentRecorder::class),
            $app->make(ReviewQueue::class),
            $app->make(DocumentStates::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            self::financePayments($app),
            // A new proforma is watched for its payment at once (FK06).
            static fn (Connection $connection, int $id) => $app->make(Poller::class)->openDocumentCreated($connection, $id),
            $app->make(PaymentPoster::class),
            $app->make(OrderClaims::class),
        ));
        $this->app->singleton(ProformaActions::class, static fn ($app) => new ProformaActions(
            $app->make(OrderReader::class),
            $app->make(Router::class),
            $app->make(ConnectionRepository::class),
            $app->make(FakturoidClients::class),
            $app->make(ProformaExporter::class),
            $app->make(ReviewQueue::class),
            $app->make(IssueIntents::class),
            $app->bound('log') ? $app->make('log') : null,
            $app->make(OrderClaims::class),
        ));
        $this->app->singleton(InvoiceActions::class, static fn ($app) => new InvoiceActions(
            $app->make(OrderReader::class),
            $app->make(Router::class),
            $app->make(ConnectionRepository::class),
            $app->make(FakturoidClients::class),
            $app->make(InvoiceExporter::class),
            $app->make(ReviewQueue::class),
            $app->make(Clock::class),
            $app->bound('log') ? $app->make('log') : null,
            $app->make(OrderClaims::class),
        ));
        $this->app->singleton(InvoiceDelivery::class, static fn ($app) => new InvoiceDelivery(
            $app->make(ConnectionRepository::class),
            $app->make(FakturoidClients::class),
            $app->make(OrderReader::class),
            $app->make(InvoiceExporter::class),
            new OutcomeMapper(),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(ProformaExporter::class),
            $app->make(FinalInvoices::class),
            $app->make(Refunds::class),
            $app->make(Cancellations::class),
            $app->make(DeliveryQueries::class),
            $app->make(Parking::class),
            $app->make(CancellationWaits::class),
            $app->make(CancellationOrigins::class),
            $app->make(OrderClaims::class),
            $app->make(EmailPolicy::class),
        ));
        // Refunds and cancellations (FK09, spec §13).
        $this->app->singleton(Corrections::class, static fn ($app) => new Corrections(
            $app->make(InvoiceIssuer::class),
            $app->make(IssueIntents::class),
            $app->make(OrderReferences::class),
            $app->make(DocumentRecorder::class),
            $app->make(DocumentQueries::class),
            $app->make(DocumentRegistry::class),
            $app->make(OperationRunner::class),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            // ACC-12: aFina's correction ledger, when this aFina has one.
            LedgerCorrections::make(),
        ));
        $this->app->singleton(CancellationWaits::class, static fn ($app) => new CancellationWaits($app->make(Settings::class)));
        $this->app->singleton(CancellationOrigins::class, static fn ($app) => new CancellationOrigins(
            $app->make(OrderReader::class),
            $app->make(CancellationWaits::class),
            $app->make(CheckpointRepository::class),
            $app->make(DeliveryQueries::class),
            // Not bound by an older aFina: then no cancellation is known to be fresh, and a person is asked.
            $app->bound(OrderStatusHistoryInterface::class) ? $app->make(OrderStatusHistoryInterface::class) : null,
        ));
        $this->app->singleton(Cancellations::class, static fn ($app) => new Cancellations(
            $app->make(OperationRunner::class),
            $app->make(OrderReferences::class),
            $app->make(Corrections::class),
            $app->make(DocumentQueries::class),
            $app->make(DocumentRegistry::class),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            $app->make(IssueIntents::class),
            self::financePayments($app),
        ));
        $this->app->singleton(Refunds::class, static fn ($app) => new Refunds(
            $app->make(OrderReader::class),
            $app->make(OrderReferences::class),
            $app->make(Corrections::class),
            $app->make(Cancellations::class),
            $app->make(IssueIntents::class),
            $app->make(Router::class),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            self::financePayments($app),
            $app->make(RefundLog::class),
            $app->make(RefundDeadlines::class),
            $app->make(OrderClaims::class),
            $app->make(RefundAllocations::class),
            $app->make(Advances::class),
        ));
        // ACC-13: a person splits a refund over the invoice's lines.
        $this->app->singleton(RefundAllocations::class, static fn ($app) => new RefundAllocations(
            $app->make(FakturoidConnections::class),
            $app->make(FakturoidClients::class),
            $app->make(OrderReferences::class),
            $app->make(Corrections::class),
            $app->make(ReviewQueue::class),
            $app->make(RefundLog::class),
            $app->make(Settings::class),
        ));
        $this->app->singleton(CorrectionAdoptions::class, static fn ($app) => new CorrectionAdoptions(
            $app->make(FakturoidConnections::class),
            $app->make(FakturoidClients::class),
            $app->make(OrderReferences::class),
            $app->make(Corrections::class),
            $app->make(ReviewQueue::class),
            $app->make(RefundLog::class),
            $app->make(Settings::class),
            $app->make(RefundDeadlines::class),
        ));
        $this->app->singleton(RefundLog::class);
        $this->app->singleton(RefundDeadlines::class, static fn ($app) => new RefundDeadlines(
            $app->make(RefundLog::class),
            $app->make(ConnectionRepository::class),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
        ));
        $this->app->singleton(FinalInvoices::class, static fn ($app) => new FinalInvoices(
            $app->make(OrderReferences::class),
            $app->make(ProformaExporter::class),
            $app->make(InvoiceIssuer::class),
            $app->make(IssueIntents::class),
            $app->make(Advances::class),
            $app->make(DocumentRecorder::class),
            $app->make(ReviewQueue::class),
            $app->make(OrderReader::class),
            $app->make(Settings::class),
            $app->make(OrderClaims::class),
            // Resolved when asked: the recorder is built with the queue of final invoices.
            static fn (Connection $connection, object $row, array $payment, string $currency): ?bool => $app->make(CaptureRecorder::class)
                ->dayWaits($connection, $row, $payment, $currency),
        ));
    }

    /** @return \Closure(OrderSnapshot): ?list<\Elcreator\aFina\Finance\Payments\PaymentRecord> the order's Finance payments, read lazily */
    private static function financePayments(Container $app): \Closure
    {
        return (new OrderPayments(static fn (OrderSnapshot $order, int $limit, int $offset): array => $app->make(PaymentQueries::class)
            ->forOrder($order->localId, $order->environment, $order->source, null, $limit, $offset)))(...);
    }

    /** @return \Closure(): ?object aFina's external money ledger; null without it or without Finance */
    private static function ledger(Container $app): \Closure
    {
        return static fn (): ?object => class_exists(ExternalMoneyLedger::class) && $app->bound(InternalPayments::class) ? $app->make(ExternalMoneyLedger::class) : null;
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        if (!self::enabled($this->app)) {
            return;
        }

        $this->commands([AccountsCommand::class, DoctorCommand::class, MappingsExportCommand::class, MappingsImportCommand::class, MappingsCheckCommand::class, InvoiceCommand::class,
            ProformaCommand::class, WebhooksInstallCommand::class, WebhooksRotateCommand::class, PollCommand::class, AdvancesCommand::class,
            FinalInvoiceCommand::class, RefundCommand::class, ReviewsCommand::class]);
        // The review queue in aFina's Reviews tab (aFina 0.1.19), built only when aFina lists its sources.
        // An aFina whose review actions take values gets the source that takes a refund's split (ACC-13), one that shows
        // notices the source that gives them (ACC-13fk-match).
        $this->whenResolved(ReviewSources::class, static fn (ReviewSources $sources, $app) => $sources->get('fakturoid') ?? $sources->add(
            new (match (true) {
                interface_exists(ResolvesWithNotice::class) => FakturoidReviewNotices::class,
                interface_exists(ResolvesWithActionInputs::class) => FakturoidReviewInputs::class,
                default => FakturoidReviewSource::class,
            })(static fn () => $app->make(ReviewQueue::class), static fn () => $app->make(ReviewActions::class)),
        ));
        Schedules::everyMinute($this->app, 'fakturoid:poll');
        Schedules::every($this->app, 'fakturoid:advances', 60);
        $this->listenToMoneyDecisions();
        $this->registerMcpTools();
    }

    /** aFina 0.1.86+ tells when a person decided on Fakturoid money; an older one leaves it to the hourly pass. */
    private function listenToMoneyDecisions(): void
    {
        if (!defined(SoftEvents::class . '::EXTERNAL_MONEY_DECIDED') || !$this->app->bound('events')) {
            return;
        }

        $app = $this->app;
        $app->make('events')->listen(SoftEvents::EXTERNAL_MONEY_DECIDED . '.' . CaptureRecorder::SOURCE, static function (array $decided) use ($app): void {
            try {
                $app->make(MoneyDecisions::class)->handle($decided);
            } catch (\Throwable $e) {
                // The decision stands and the hourly pass picks it up; aFina would drop the error without a trace.
                self::warn($app, 'aFinaFakturoid: a decision on external money waits for the hourly pass: ' . get_class($e));
            }
        });
    }

    /**
     * Offers the `fakturoid.*` tools to AI agents when eMCP (evolution-cms/emcp) is installed, on aFina's shared admin
     * and MCP layer. A soft dependency: the tool classes extend Laravel MCP's Tool, which exists only alongside eMCP, so
     * without it nothing under Mcp is loaded. Switched off by `enabled` or `mcp.enabled`.
     */
    private function registerMcpTools(): void
    {
        $registry = 'EvolutionCMS\\eMCP\\Services\\ToolRegistry';

        if (!(bool) $this->app['config']->get('cms.settings.' . self::NAME . '.mcp.enabled', true)
            || !interface_exists('EvolutionCMS\\eMCP\\Contracts\\ToolProvider') || !class_exists($registry)
            || !class_exists('Elcreator\\aFina\\Mcp\\CompatWriteGate')) {
            return;
        }

        \Elcreator\aFina\Mcp\Compat::ensure();
        $this->app->make($registry)->register(new Mcp\ToolProvider());
    }

    private static function enabled(Container $app): bool
    {
        return (bool) $app['config']->get('cms.settings.' . self::NAME . '.enabled', true);
    }

    /** Runs $callback on the kernel singleton now if it exists, else as soon as it is first built. */
    private function whenResolved(string $abstract, callable $callback): void
    {
        if ($this->app->resolved($abstract)) {
            $callback($this->app->make($abstract), $this->app);
        } else {
            $this->app->afterResolving($abstract, $callback);
        }
    }

    /**
     * The consumers of every Fakturoid connection (Consumers). Safe on a fresh install and on any kernel error: the
     * site keeps working without the integration and the error goes to the log.
     */
    private function subscribe(SubscriptionRegistry $registry, Container $app): void
    {
        try {
            if (!ConnectionRepository::installed()) {
                return;
            }

            $consumers = new Consumers($app->make(Settings::class), static fn (): InvoiceDelivery => $app->make(InvoiceDelivery::class));
            $consumers->register($registry, $app['config'], $app->make(FakturoidConnections::class)->all());
        } catch (\Throwable $e) {
            self::report($app, $e);
        }
    }

    /** Whether the kernel has what the package needs: the OAuth connect of aFina 0.1.7. */
    protected static function kernelSupported(): bool
    {
        return interface_exists(OAuthConnectionSource::class);
    }

    private static function warn(Container $app, string $message): void
    {
        try {
            if ($app->bound('log')) {
                $app->make('log')->warning($message);
            }
        } catch (\Throwable) {
            // Reporting must not take the site down either.
        }
    }

    private static function report(Container $app, \Throwable $e): void
    {
        try {
            if ($app->bound('log')) {
                $app->make('log')->error('aFinaFakturoid: registration skipped: ' . get_class($e), ['exception' => $e]);
            } elseif (function_exists('report')) {
                report($e);
            }
        } catch (\Throwable) {
            // Reporting must not take the site down either.
        }
    }

    /**
     * Site overrides win key by key at every depth (overriding `http.timeout` keeps `http.reserve`); lists and
     * scalars from the site replace the default whole.
     */
    private function mergePackageConfig(): void
    {
        $config = $this->app->make('config');
        $key = 'cms.settings.' . self::NAME;
        $site = $config->get($key, []);

        $config->set($key, self::mergeConfig(require dirname(__DIR__) . '/config/aFinaFakturoid.php', is_array($site) ? $site : []));
    }

    /**
     * @param array<array-key, mixed> $defaults
     * @param array<array-key, mixed> $site
     * @return array<array-key, mixed>
     */
    public static function mergeConfig(array $defaults, array $site): array
    {
        foreach ($site as $name => $value) {
            $default = $defaults[$name] ?? null;
            $defaults[$name] = is_array($value) && is_array($default) && $value !== [] && !array_is_list($value) && !array_is_list($default)
                ? self::mergeConfig($default, $value)
                : $value;
        }

        return $defaults;
    }
}
