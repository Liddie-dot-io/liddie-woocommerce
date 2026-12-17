<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Api;

use LiddieWooCommerce\Vendor\Liddie\Http\CurlTransport;
use LiddieWooCommerce\Vendor\Liddie\Http\Transport;
use LiddieWooCommerce\Vendor\Liddie\LiddieClient;
use LiddieWooCommerce\Vendor\Liddie\LiddieException;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\Clock;

/**
 * Builds a LiddieApi from settings. The transport factory exists for tests; production
 * uses the SDK's cURL transport (HTTPS only, TLS verified, no redirects).
 */
final class ApiFactory
{
    /** @var \Closure(): Transport */
    private readonly \Closure $transportFactory;

    /**
     * @param (\Closure(): Transport)|null $transportFactory
     */
    public function __construct(
        private readonly Clock $clock,
        ?\Closure $transportFactory = null,
        private readonly float $timeoutSeconds = 15.0,
        private readonly int $maxRetries = 2,
    ) {
        $this->transportFactory = $transportFactory ?? static fn (): Transport => new CurlTransport();
    }

    /**
     * @throws ApiFailure MissingKey, WrongEnvironment or MalformedKey.
     */
    public function create(Settings $settings): LiddieApi
    {
        return $this->createFor($settings->environment, $settings->apiKey());
    }

    /**
     * @throws ApiFailure MissingKey, WrongEnvironment or MalformedKey.
     */
    public function createFor(Environment $environment, #[\SensitiveParameter] string $apiKey): LiddieApi
    {
        self::assertKeyShape($environment, $apiKey);
        $transport = new ObservingTransport(($this->transportFactory)());
        try {
            $client = new LiddieClient($apiKey, $environment->value, $this->timeoutSeconds, $this->maxRetries, $transport);
        } catch (LiddieException $e) {
            throw new ApiFailure(ApiFailureKind::MalformedKey, 'The API key is malformed (check for spaces or hidden characters)', null, null, $e);
        }

        return new SdkLiddieApi($client, $transport, $this->clock, $environment, $this->timeoutSeconds);
    }

    /** A fresh transport for an unauthenticated public read (the published minimums). */
    public function transport(): Transport
    {
        return ($this->transportFactory)();
    }

    /**
     * @throws ApiFailure
     */
    public static function assertKeyShape(Environment $environment, #[\SensitiveParameter] string $apiKey): void
    {
        if ($apiKey === '') {
            throw new ApiFailure(ApiFailureKind::MissingKey, 'No API key is configured');
        }
        if (str_starts_with($apiKey, $environment->other()->keyPrefix())) {
            throw new ApiFailure(ApiFailureKind::WrongEnvironment, sprintf(
                'This is a %s key but the plugin is set to %s: use a %s... key or switch the environment',
                $environment->other()->value,
                $environment->value,
                $environment->keyPrefix(),
            ));
        }
        if (!str_starts_with($apiKey, $environment->keyPrefix()) || preg_match('/^[A-Za-z0-9_-]{8,256}$/D', substr($apiKey, \strlen($environment->keyPrefix()))) !== 1) {
            throw new ApiFailure(ApiFailureKind::MalformedKey, sprintf('The API key is malformed: it must start with %s and contain no spaces or hidden characters', $environment->keyPrefix()));
        }
    }
}
