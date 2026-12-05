<?php declare(strict_types=1);

namespace TaxApiTme\WordPress;

use Taxmod\Core\Http\CallLimit;
use Taxmod\Core\Http\HttpTransport;
use Taxmod\WordPress\Http\WpHttpTransport;
use TaxApiTme\Core\TmeApiError;

/**
 * The modeller's HTTP port with the supplier's limits (D-1409, D-1713): 2 a second.
 * Modules build no brake of their own.
 */
final class Transport
{
    public static function make(): HttpTransport
    {
        return WpHttpTransport::limited(
            static fn (string $reason): \Throwable => TmeApiError::unreachable($reason),
            CallLimit::perSecond('tme', 2),
            static fn (string $why, CallLimit $limit): \Throwable => $why === 'day' ? TmeApiError::dayUsed($limit->perDay) : TmeApiError::busy(),
            timeout: 15,
        );
    }

    /** Whether the modeller has the limited port (D-1713); without it the module offers nothing rather than calling unbraked. */
    public static function available(): bool
    {
        return class_exists(WpHttpTransport::class) && method_exists(WpHttpTransport::class, 'limited');
    }
}
