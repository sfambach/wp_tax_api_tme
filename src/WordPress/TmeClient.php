<?php declare(strict_types=1);

namespace TaxApiTme\WordPress;

use TaxApiTme\Core\TmeApiError;
use TaxApiTme\Core\TmeSearch;

/**
 * The calls to TME over WordPress HTTP: search, then prices and stock of the symbols found. Both answers are kept for an
 * hour per query, so the purchasing page does not ask TME again on every reload.
 */
final class TmeClient
{
    private const CACHE = 3600;

    public function __construct(private readonly StoredKeys $keys = new StoredKeys())
    {
    }

    /**
     * @return list<array<string, mixed>> offers, see {@see TmeSearch::offers()}
     */
    public function search(string $query, int $quantity): array
    {
        $parameters = TmeSearch::searchParameters($query);
        $cache      = 'taxtme_s_' . md5((string) wp_json_encode($parameters));
        $kept       = get_transient($cache);

        if (is_array($kept) && isset($kept['products'], $kept['prices'])) {
            return TmeSearch::offers($kept['products'], $kept['prices'], max(1, $quantity));
        }

        $products = TmeSearch::products($this->call(TmeSearch::SEARCH, $parameters));
        $prices   = $products === [] ? ['Status' => 'OK', 'Data' => ['ProductList' => []]] : $this->call(TmeSearch::PRICES, TmeSearch::priceParameters(array_keys($products)));
        $offers   = TmeSearch::offers($products, $prices, max(1, $quantity));
        set_transient($cache, ['products' => $products, 'prices' => $prices], self::CACHE);

        return $offers;
    }

    /**
     * @param array<string, string> $parameters
     * @return array<string, mixed>
     */
    private function call(string $action, array $parameters): array
    {
        [$token, $secret] = $this->keys->pair() ?? throw TmeApiError::noKey();
        $call             = TmeSearch::signed($action, $parameters, $token, $secret);
        Throttle::before();
        $response         = wp_remote_post($call['url'], ['timeout' => 15, 'body' => $call['body']]);

        if (is_wp_error($response)) {
            throw TmeApiError::unreachable($response->get_error_message());
        }

        $answer = json_decode((string) wp_remote_retrieve_body($response), true);

        if (! is_array($answer)) {
            throw TmeApiError::unreachable('HTTP ' . wp_remote_retrieve_response_code($response));
        }

        return $answer;
    }
}
