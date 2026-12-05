<?php declare(strict_types=1);

namespace TaxApiTme\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxApiTme\Core\TmeApiError;
use TaxApiTme\Core\TmeSearch;

/** The fixtures follow TME's documented JSON (synthetic, cut to the fields the module reads). */
final class TmeSearchTest extends TestCase
{
    public function testTheSignatureIsHmacSha1OverMethodAddressAndSortedParameters(): void
    {
        $call     = TmeSearch::signed(TmeSearch::SEARCH, ['SearchPlain' => 'BC 547', 'Country' => 'DE', 'Language' => 'DE'], 'tok', 'sec');
        $base     = 'POST&' . rawurlencode('https://api.tme.eu/Products/Search.json') . '&' . rawurlencode('Country=DE&Language=DE&SearchPlain=BC%20547&Token=tok');

        self::assertSame('https://api.tme.eu/Products/Search.json', $call['url']);
        self::assertSame(base64_encode(hash_hmac('sha1', $base, 'sec', true)), $call['body']['ApiSignature']);
        self::assertSame('tok', $call['body']['Token']);
    }

    public function testSymbolsArePricedAsAList(): void
    {
        self::assertSame(['Country' => 'DE', 'Language' => 'DE', 'Currency' => 'EUR', 'GrossPrices' => 'false', 'SymbolList[0]' => 'A', 'SymbolList[1]' => 'B'], TmeSearch::priceParameters(['A', 'B']));

        $this->expectException(TmeApiError::class);
        TmeSearch::searchParameters('  ');
    }

    public function testSearchAndPricesBecomeOffers(): void
    {
        $products = TmeSearch::products(json_decode((string) file_get_contents(__DIR__ . '/fixtures/search-bc547c.json'), true));
        $prices   = json_decode((string) file_get_contents(__DIR__ . '/fixtures/prices-bc547c.json'), true);
        $offers   = TmeSearch::offers($products, $prices, 25);

        self::assertSame(['BC547C', 'BC547C-CDI'], array_keys($products));
        self::assertSame(['TME', 'BC547C', 'DIOTEC SEMICONDUCTOR', 'BC547C', 48000, '0.0458', 'EUR', 10, 10], [$offers[0]['merchant'], $offers[0]['number'], $offers[0]['maker'], $offers[0]['maker_number'], $offers[0]['stock'], $offers[0]['price'], $offers[0]['currency'], $offers[0]['min'], $offers[0]['mult']]);
        self::assertSame('https://www.tme.eu/de/details/bc547c/tht-npn-transistoren/diotec-semiconductor/', $offers[0]['url']);
        self::assertSame('0.0273', TmeSearch::offers($products, $prices, 250)[0]['price']);
        self::assertSame([null, '', 'https://www.tme.eu/de/details/bc547c-cdi/'], [$offers[1]['price'], $offers[1]['currency'], $offers[1]['url']]);
    }

    public function testAnErrorStatusIsARefusal(): void
    {
        $this->expectExceptionMessage('refused: E_AUTHORIZATION_FAILED Invalid signature');
        TmeSearch::products(['Status' => 'E_AUTHORIZATION_FAILED', 'ErrorMessage' => 'Invalid signature']);
    }
}
