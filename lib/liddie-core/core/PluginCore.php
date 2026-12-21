<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore;

use LiddieWooCommerce\Vendor\Liddie\PluginCore\Api\ApiFactory;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Api\LiddieApi;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\PaymentSnapshot;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Log\RedactingLogger;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\Cache;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\OrderStore;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\ProcessedEvents;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\SettingsStore;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ConnectionTester;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\MinimumAmountChecker;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\OrderSynchronizer;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentCreator;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentSnapshots;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PublishedMinimums;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\Reconciler;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ReturnHandler;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\SettlementApplier;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\WebhookHandler;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Support\InMemoryCache;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Support\SystemClock;

/**
 * Composition root. An adapter builds one instance from its four ports and uses the
 * services it needs:
 *
 *     $core = PluginCore::create($settingsStore, $orderStore, $processedEvents, $logger, 'woocommerce');
 *     $result = $core->paymentCreator()->start($orderId, $urls);
 */
final class PluginCore
{
    public const VERSION = '0.3.1';

    /** @var \Closure(Settings): LiddieApi */
    private readonly \Closure $apiFor;
    private readonly Logger $logger;
    private readonly SettlementApplier $applier;

    private function __construct(
        private readonly SettingsStore $settings,
        private readonly OrderStore $orders,
        private readonly ProcessedEvents $events,
        Logger $logger,
        private readonly Clock $clock,
        private readonly ApiFactory $apiFactory,
        private readonly string $platform,
    ) {
        $this->logger = RedactingLogger::wrap($logger);
        $factory = $this->apiFactory;
        $this->apiFor = static fn (Settings $s): LiddieApi => $factory->create($s);
        $this->applier = new SettlementApplier($orders, $events, $this->logger, new PaymentSnapshots($orders, $this->logger, $clock));
    }

    public static function create(
        SettingsStore $settings,
        OrderStore $orders,
        ProcessedEvents $events,
        Logger $logger,
        string $platform,
        ?Clock $clock = null,
        ?ApiFactory $apiFactory = null,
    ): self {
        $clock ??= new SystemClock();

        return new self($settings, $orders, $events, $logger, $clock, $apiFactory ?? new ApiFactory($clock), $platform);
    }

    public function paymentCreator(): PaymentCreator
    {
        return new PaymentCreator($this->settings, $this->orders, $this->apiFor, $this->applier, $this->logger, $this->clock, $this->platform, $this->minimumChecker());
    }

    public function minimumChecker(): MinimumAmountChecker
    {
        return new MinimumAmountChecker($this->settings, $this->apiFor, $this->logger);
    }

    /**
     * The checkout prefetch of the published minimums (see PublishedMinimums). Pass the
     * platform cache so one read serves every checkout for a few minutes; without one, the
     * list is read at most once per request. The environment and store id come from the
     * saved settings (sandbox and an empty store id before the plugin is configured).
     */
    public function publishedMinimums(?Cache $cache = null, float $timeoutSeconds = PublishedMinimums::DEFAULT_TIMEOUT_SECONDS): PublishedMinimums
    {
        $settings = $this->settings->load();

        return new PublishedMinimums(
            $this->apiFactory->transport(),
            $cache ?? new InMemoryCache(),
            $this->clock,
            $this->logger,
            $settings->environment ?? Environment::Sandbox,
            $settings->storeId ?? '',
            $timeoutSeconds,
        );
    }

    public function webhookHandler(): WebhookHandler
    {
        return new WebhookHandler($this->settings, $this->orders, $this->apiFor, $this->applier, $this->logger, $this->clock, $this->events);
    }

    public function returnHandler(): ReturnHandler
    {
        return new ReturnHandler($this->settings, $this->orders, $this->apiFor, new OrderSynchronizer($this->applier), $this->logger);
    }

    public function reconciler(): Reconciler
    {
        return new Reconciler($this->settings, $this->orders, $this->apiFor, new OrderSynchronizer($this->applier), $this->logger, $this->clock);
    }

    /**
     * The last confirmed state of the order's latest payment (status and Requested/Received/
     * Remaining with the coin), for an admin panel or a payer page while Liddie cannot be read.
     * Null when the order store does not implement Port\StoresPaymentSnapshots, nothing was
     * stored, or the stored text is unusable. Display only: never decides money. Never throws.
     */
    public function lastConfirmedPayment(string $orderId): ?PaymentSnapshot
    {
        return $this->applier->snapshots()->load($orderId);
    }

    public function connectionTester(): ConnectionTester
    {
        return new ConnectionTester($this->apiFactory, $this->logger);
    }

    public function logger(): Logger
    {
        return $this->logger;
    }
}
