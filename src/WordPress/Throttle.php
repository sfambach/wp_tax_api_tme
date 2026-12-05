<?php declare(strict_types=1);

namespace TaxApiTme\WordPress;

use TaxApiTme\Core\CallBudget;
use TaxApiTme\Core\TmeApiError;

/**
 * Keeps the supplier's limits before every call (his wish 2026-12-05): at most two calls a second.
 * The state lives in one option; the day counts in UTC.
 */
final class Throttle
{
    private const OPTION = 'taxmod_tme_calls';

    public static function before(): void
    {
        $budget = new CallBudget(0.5, 0);
        $step   = $budget->next((array) get_option(self::OPTION, []), gmdate('Y-m-d'), microtime(true));

        if (! $step['allowed']) {
            throw TmeApiError::dayUsed($budget->perDay);
        }

        update_option(self::OPTION, $step['state'], false);

        if ($step['wait'] > 0.0) {
            usleep((int) ceil($step['wait'] * 1_000_000));
        }
    }
}
