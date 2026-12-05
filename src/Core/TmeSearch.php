<?php declare(strict_types=1);

namespace TaxApiTme\Core;

/**
 * TME's API: a search for words or a TME symbol (Products/Search), then prices and stock of the symbols found
 * (Products/GetPricesAndStocks), read together into offers for the purchasing page of Taxmod Stock (filter
 * `taxmod_supplier_offers`, D-1027 E6). Every call is signed: HMAC-SHA1 with the app secret over method, address and the
 * sorted parameters (OAuth style), sent as `ApiSignature`.
 *
 * ```mermaid
 * flowchart LR
 *   Q["Bezeichnung / TME-Symbol"] --> S["POST Products/Search"] --> Y["Symbole"] --> P["POST Products/GetPricesAndStocks (EUR)"] --> O["Angebote: Nr., Preis für Menge, Lager"]
 * ```
 *
 * @see https://developers.tme.eu/documentation/
 */
final class TmeSearch
{
    public const MERCHANT = 'TME';
    public const BASE     = 'https://api.tme.eu/';
    public const SEARCH   = 'Products/Search';
    public const PRICES   = 'Products/GetPricesAndStocks';

    /** Symbols priced per search; TME answers 20 per page and prices up to 50 symbols in one call. */
    private const RECORDS = 10;

    /**
     * The address and form body of a signed call.
     *
     * @param array<string, string|int> $parameters flat, arrays already as `SymbolList[0]` …
     * @return array{url: string, body: array<string, string>}
     */
    public static function signed(string $action, array $parameters, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $secret): array
    {
        $url                      = self::BASE . $action . '.json';
        $parameters['Token']      = $token;
        $parameters               = array_map('strval', $parameters);
        ksort($parameters, SORT_STRING);
        $base                     = 'POST&' . rawurlencode($url) . '&' . rawurlencode(http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
        $parameters['ApiSignature'] = base64_encode(hash_hmac('sha1', $base, $secret, true));

        return ['url' => $url, 'body' => $parameters];
    }

    /** @return array<string, string> the parameters of a search */
    public static function searchParameters(string $query): array
    {
        $query = trim($query);

        if ($query === '') {
            throw TmeApiError::emptyQuery();
        }

        return ['SearchPlain' => $query, 'Country' => 'DE', 'Language' => 'DE'];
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

        foreach ((array) ($answer['Data']['ProductList'] ?? []) as $product) {
            $symbol = is_array($product) ? trim((string) ($product['Symbol'] ?? '')) : '';

            if ($symbol !== '' && count($out) < self::RECORDS) {
                $out[$symbol] = $product;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $symbols
     * @return array<string, string>
     */
    public static function priceParameters(array $symbols, string $currency = 'EUR'): array
    {
        $parameters = ['Country' => 'DE', 'Language' => 'DE', 'Currency' => $currency, 'GrossPrices' => 'false'];

        foreach (array_values($symbols) as $i => $symbol) {
            $parameters['SymbolList[' . $i . ']'] = $symbol;
        }

        return $parameters;
    }

    /**
     * The search's products with prices and stock from the price answer.
     *
     * @param array<string, array<string, mixed>> $products from {@see products()}
     * @param array<string, mixed>                $prices   the answer of Products/GetPricesAndStocks
     * @return list<array{merchant: string, number: string, maker: string, maker_number: string, description: string, stock: int, price: string|null, currency: string, min: int, mult: int, url: string}>
     */
    public static function offers(array $products, array $prices, int $quantity): array
    {
        self::check($prices);
        $currency = (string) ($prices['Data']['Currency'] ?? 'EUR');
        $priced   = [];

        foreach ((array) ($prices['Data']['ProductList'] ?? []) as $row) {
            if (is_array($row) && trim((string) ($row['Symbol'] ?? '')) !== '') {
                $priced[trim((string) $row['Symbol'])] = $row;
            }
        }

        $out = [];

        foreach ($products as $symbol => $product) {
            $row    = $priced[$symbol] ?? [];
            $breaks = [];

            foreach ((array) ($row['PriceList'] ?? []) as $break) {
                if (is_array($break) && is_numeric($break['PriceValue'] ?? null)) {
                    $breaks[] = [(int) ($break['Amount'] ?? 1), $break['PriceValue']];
                }
            }

            $page  = trim((string) ($product['ProductInformationPage'] ?? ''));
            $out[] = [
                'merchant'     => self::MERCHANT,
                'number'       => (string) $symbol,
                'maker'        => trim((string) ($product['Producer'] ?? '')),
                'maker_number' => trim((string) ($product['OriginalSymbol'] ?? '')),
                'description'  => trim((string) ($product['Description'] ?? '')),
                'stock'        => (int) ($row['Amount'] ?? 0),
                'price'        => PriceBreaks::pick($breaks, $quantity),
                'currency'     => $breaks === [] ? '' : $currency,
                'min'          => max(1, (int) ($product['MinAmount'] ?? 1)),
                'mult'         => max(1, (int) ($product['Multiples'] ?? 1)),
                'url'          => $page === '' ? 'https://www.tme.eu/de/details/' . rawurlencode(strtolower((string) $symbol)) . '/' : (str_starts_with($page, '//') ? 'https:' . $page : $page),
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $answer */
    private static function check(array $answer): void
    {
        $status = (string) ($answer['Status'] ?? '');

        if ($status !== 'OK') {
            throw TmeApiError::refused(trim($status . ' ' . (string) ($answer['ErrorMessage'] ?? '')) ?: 'no status');
        }
    }
}
