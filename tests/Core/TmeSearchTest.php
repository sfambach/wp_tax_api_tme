<?php declare(strict_types=1);

namespace TaxApiTme\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxApiTme\Core\TmeApiError;
use TaxApiTme\Core\TmeSearch;

/** The fixtures follow TME's OpenAPI v2 (synthetic, cut to the fields the module reads). */
final class TmeSearchTest extends TestCase
{
    public function testTheTokenIsAskedWithBasicAuthOfKeyAndSecret(): void
    {
        $request = TmeSearch::tokenRequest('key', 'sec');

        self::assertSame('Basic ' . base64_encode('key:sec'), $request['headers']['Authorization']);
        self::assertSame('grant_type=client_credentials', $request['body']);
        self::assertSame(['abc', 3600], TmeSearch::token(['access_token' => 'abc', 'token_type' => 'Bearer', 'expires_in' => 3600]));

        $this->expectException(TmeApiError::class);
        TmeSearch::token(['error' => 'invalid_client']);
    }

    public function testSearchAndDataAddresses(): void
    {
        self::assertSame('https://api.tme.eu/products/search?country=DE&scope%5B%5D=products&phrase=BC%20547&limit=10', TmeSearch::searchUrl(' BC 547 '));
        self::assertSame('https://api.tme.eu/products/data?country=DE&currency=EUR&scope%5B%5D=prices&scope%5B%5D=stock&symbols%5B%5D=A&symbols%5B%5D=B', TmeSearch::dataUrl(['A', 'B']));

        $this->expectException(TmeApiError::class);
        TmeSearch::searchUrl(' x ');
    }

    public function testSearchAndPricesBecomeOffers(): void
    {
        $products = TmeSearch::products(json_decode((string) file_get_contents(__DIR__ . '/fixtures/search-bc547c.json'), true));
        $data     = json_decode((string) file_get_contents(__DIR__ . '/fixtures/prices-bc547c.json'), true);
        $offers   = TmeSearch::offers($products, $data, 25);

        self::assertSame(['BC547C', 'BC547C-CDI'], array_keys($products));
        self::assertSame(['TME', 'BC547C', 'DIOTEC SEMICONDUCTOR', 'BC547C', 48000, '0.0458', 'EUR', 10, 10], [$offers[0]['merchant'], $offers[0]['number'], $offers[0]['maker'], $offers[0]['maker_number'], $offers[0]['stock'], $offers[0]['price'], $offers[0]['currency'], $offers[0]['min'], $offers[0]['mult']]);
        self::assertSame('https://www.tme.eu/de/details/bc547c/', $offers[0]['url']);
        self::assertSame('0.0273', TmeSearch::offers($products, $data, 250)[0]['price']);
        self::assertSame([null, '', ''], [$offers[1]['price'], $offers[1]['currency'], $offers[1]['maker_number']]);
    }

    public function testAnErrorAnswerIsARefusal(): void
    {
        $this->expectExceptionMessage('refused: ERROR Unauthorized');
        TmeSearch::products(['status' => 'ERROR', 'message' => 'Unauthorized']);
    }
}
