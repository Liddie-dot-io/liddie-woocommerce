<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Service;

/**
 * Result codes of the admin "Test connection" action. Adapters translate them.
 */
enum ConnectionStatus: string
{
    case Ok = 'ok';
    case MissingKey = 'missing_key';
    case MalformedKey = 'malformed_key';
    case WrongEnvironment = 'wrong_environment';
    case BadKey = 'bad_key';
    case InsufficientPermissions = 'insufficient_permissions';
    case EdgeChallenge = 'edge_challenge';
    case RateLimited = 'rate_limited';
    case Network = 'network';
    case ServiceUnavailable = 'service_unavailable';
    case Unexpected = 'unexpected';
}
