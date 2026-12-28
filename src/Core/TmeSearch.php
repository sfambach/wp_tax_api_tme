<?php declare(strict_types=1);

namespace TaxApiTme\Core;

/**
 * TME's API v2 (applications created after 14.05.2026 only work with it): an access token by OAuth 2.0 client
 * credentials (HTTP Basic with the private key and the application secret), a search for words or a TME symbol
 * (GET products/search), then prices and stock of the symbols found (GET products/data), read together into offers for
 * the purchasing page of Taxmod Stock (filter `taxmod_supplier_offers`, D-1027 E6).
 *
 * ```mermaid
 * flowchart LR
 *   T["POST auth/token (Basic)"] --> S["GET products/search"] --> Y["Symbole"] --> P["GET products/data (prices, stock, EUR)"] --> O["Angebote"]
 * ```
 *
 * @see https://developers.tme.eu/en/api-doc/v2
 * @see https://developers.tme.eu/openapi.json
 */
final class TmeSearch
{
    public const MERCHANT = 'TME';
    public const BASE     = 'https://api.tme.eu';
    public const TOKEN    = '/auth/token';
    public const SEARCH   = '/products/search';
    public const DATA     = '/products/data';

    /**
     * Symbols priced per search; TME prices up to 50 symbols in one call. Live 28.12. (Stefan: CF1/4W-2R7 missing for «2R7»):
     * 10 left the THT resistors out behind SMD parts; 20 is TME's page of a search (API manual: 20 products a page).
     */
    private const RECORDS = 20;

    /**
     * The headers and form body of the token request.
     *
     * @return array{headers: array<string, string>, body: string}
     */
    public static function tokenRequest(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $secret): array
    {
        return [
            'headers' => ['Authorization' => 'Basic ' . base64_encode($key . ':' . $secret), 'Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'],
            'body'    => 'grant_type=client_credentials',
        ];
    }

    /**
     * @param array<string, mixed> $answer
     * @return array{0: string, 1: int} access token and its lifetime in seconds
     */
    public static function token(array $answer): array
    {
        $token = trim((string) ($answer['access_token'] ?? ''));

        if ($token === '') {
            throw TmeApiError::refused(self::errorText($answer) ?? 'no access token');
        }

        return [$token, max(60, (int) ($answer['expires_in'] ?? 600))];
    }

    /** @return array<string, string> headers of a data call */
    public static function headers(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
    }

    /** The address of a search for words or a TME symbol. */
    public static function searchUrl(string $query): string
    {
        $query = trim($query);

        if (mb_strlen($query) < 2) {
            throw TmeApiError::emptyQuery();
        }

        return self::BASE . self::SEARCH . '?' . self::query(['country' => 'DE', 'scope' => ['products'], 'phrase' => mb_substr($query, 0, 40), 'limit' => self::RECORDS]);
    }

    /**
     * The address of prices and stock for symbols, in euro.
     *
     * @param list<string> $symbols
     */
    public static function dataUrl(array $symbols, string $currency = 'EUR'): string
    {
        return self::BASE . self::DATA . '?' . self::query(['country' => 'DE', 'currency' => $currency, 'scope' => ['prices', 'stock'], 'symbols' => array_values(array_slice($symbols, 0, 50))]);
    }

    /**
     * The products of a search answer, at most RECORDS, by symbol.
     *
     * @param array<string, mixed> $answer
     * @return array<string, array<string, mixed>>
     */
    public static function products(array $answer): array
    {
        self::check($answer);
        $out = [];

        foreach ((array) ($answer['data']['products']['elements'] ?? []) as $product) {
            $symbol = is_array($product) ? trim((string) ($product['symbol'] ?? '')) : '';

            if ($symbol !== '' && count($out) < self::RECORDS) {
                $out[$symbol] = $product;
            }
        }

        return $out;
    }

    /**
     * The search's products with prices and stock from the data answer.
     *
     * @param array<string, array<string, mixed>> $products from {@see products()}
     * @param array<string, mixed>                $data     the answer of products/data
     * @param int|null                            $total    products found at TME in all ({@see total()}); `found` on each offer when more than shown
     * @return list<array{merchant: string, number: string, maker: string, maker_number: string, description: string, stock: int, breaks: list<array{0: int, 1: float|int|string}>, currency: string, min: int, mult: int, url: string}>
     */
    public static function offers(array $products, array $data, ?int $total = null): array
    {
        self::check($data);
        $priced = [];

        foreach ((array) ($data['data']['elements'] ?? []) as $row) {
            if (is_array($row) && trim((string) ($row['symbol'] ?? '')) !== '') {
                $priced[trim((string) $row['symbol'])] = $row;
            }
        }

        $out = [];

        foreach ($products as $symbol => $product) {
            $row    = $priced[$symbol] ?? [];
            $breaks = [];

            foreach ((array) ($row['prices']['elements'] ?? []) as $break) {
                if (is_array($break) && is_numeric($break['price'] ?? null)) {
                    $breaks[] = [(int) ($break['amount'] ?? 1), $break['price']];
                }
            }

            $makers = array_values(array_filter(array_map('strval', (array) ($product['manufacturer_symbols'] ?? [])), static fn (string $s): bool => trim($s) !== ''));
            $out[]  = [
                'merchant'     => self::MERCHANT,
                'number'       => (string) $symbol,
                'maker'        => trim((string) ($product['manufacturer']['name'] ?? '')),
                'maker_number' => trim($makers[0] ?? ''),
                'description'  => trim((string) ($product['description'] ?? '')),
                'stock'        => (int) ($row['stock_quantity'] ?? 0),
                'breaks'       => $breaks,
                'currency'     => $breaks === [] ? '' : (string) ($row['prices']['currency'] ?? 'EUR'),
                // Lager 28.12. (cost price with tax): TME says itself whether its prices are net (`prices.type` NET) or gross.
                'net'          => strtoupper((string) ($row['prices']['type'] ?? 'NET')) !== 'GROSS',
                'min'          => max(1, (int) ($product['minimal_amount'] ?? 1)),
                'mult'         => max(1, (int) ($product['multiples'] ?? 1)),
                'url'          => 'https://www.tme.eu/de/details/' . rawurlencode(strtolower((string) $symbol)) . '/',
            ] + ($total !== null && $total > count($products) ? ['found' => $total] : []);
        }

        return $out;
    }

    /**
     * Live 28.12.: how many products the search found at TME in all, when the answer says so — more than shown is told on the
     * purchasing page. The field's name is read from the v2 answer and its v1 forerunner («Amount»).
     *
     * @param array<string, mixed> $answer
     */
    public static function total(array $answer): ?int
    {
        $products = is_array($answer['data']['products'] ?? null) ? $answer['data']['products'] : [];

        foreach ([$products['total'] ?? null, $products['amount'] ?? null, $products['count'] ?? null, $answer['data']['total'] ?? null, $answer['data']['amount'] ?? null, $answer['data']['Amount'] ?? null] as $value) {
            if (is_numeric($value)) {
                return (int) $value;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $answer */
    public static function errorText(array $answer): ?string
    {
        foreach (['error_description', 'message', 'error', 'detail', 'title'] as $key) {
            if (is_string($answer[$key] ?? null) && trim($answer[$key]) !== '') {
                return trim($answer[$key]);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $answer */
    private static function check(array $answer): void
    {
        $status = strtoupper((string) ($answer['status'] ?? 'OK'));

        if ($status !== 'OK' || ! isset($answer['data'])) {
            throw TmeApiError::refused(trim($status . ' ' . (self::errorText($answer) ?? '')) ?: 'no data');
        }
    }

    /**
     * Lists as `name[]=a&name[]=b`, as the API asks.
     *
     * @param array<string, string|int|list<string>> $parameters
     */
    private static function query(array $parameters): string
    {
        $parts = [];

        foreach ($parameters as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $one) {
                $parts[] = rawurlencode($name . (is_array($value) ? '[]' : '')) . '=' . rawurlencode((string) $one);
            }
        }

        return implode('&', $parts);
    }
}
