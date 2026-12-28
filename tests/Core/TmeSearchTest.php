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
        self::assertSame('https://api.tme.eu/products/search?country=DE&scope%5B%5D=products&phrase=BC%20547&limit=20', TmeSearch::searchUrl(' BC 547 '));
        self::assertSame('https://api.tme.eu/products/data?country=DE&currency=EUR&scope%5B%5D=prices&scope%5B%5D=stock&symbols%5B%5D=A&symbols%5B%5D=B', TmeSearch::dataUrl(['A', 'B']));

        $this->expectException(TmeApiError::class);
        TmeSearch::searchUrl(' x ');
    }

    public function testSearchAndPricesBecomeOffers(): void
    {
        $products = TmeSearch::products(json_decode((string) file_get_contents(__DIR__ . '/fixtures/search-bc547c.json'), true));
        $data     = json_decode((string) file_get_contents(__DIR__ . '/fixtures/prices-bc547c.json'), true);
        $offers   = TmeSearch::offers($products, $data);

        self::assertSame(['BC547C', 'BC547C-CDI'], array_keys($products));
        self::assertSame(['TME', 'BC547C', 'DIOTEC SEMICONDUCTOR', 'BC547C', 48000, [[10, 0.0458], [100, 0.0273], [1000, 0.0168]], 'EUR', 10, 10], [$offers[0]['merchant'], $offers[0]['number'], $offers[0]['maker'], $offers[0]['maker_number'], $offers[0]['stock'], $offers[0]['breaks'], $offers[0]['currency'], $offers[0]['min'], $offers[0]['mult']]);
        // Lager 28.12.: the price comes without VAT, the comparison puts it on.
        self::assertTrue($offers[0]['net']);
        self::assertSame('https://www.tme.eu/de/details/bc547c/', $offers[0]['url']);
        self::assertSame([[], '', ''], [$offers[1]['breaks'], $offers[1]['currency'], $offers[1]['maker_number']]);
        self::assertArrayNotHasKey('found', $offers[0]);
    }

    public function testMoreFoundThanShownIsTold(): void
    {
        $answer   = ['status' => 'OK', 'data' => ['products' => ['total' => 137, 'elements' => [['symbol' => 'CF1/4W-2R7', 'minimal_amount' => 100, 'multiples' => 100]]]]];
        $products = TmeSearch::products($answer);
        $offers   = TmeSearch::offers($products, ['status' => 'OK', 'data' => ['elements' => []]], TmeSearch::total($answer));

        self::assertSame(137, TmeSearch::total($answer));
        self::assertSame(137, $offers[0]['found']);
        self::assertSame([100, 100], [$offers[0]['min'], $offers[0]['mult']]);
        self::assertNull(TmeSearch::total(['status' => 'OK', 'data' => ['products' => ['elements' => []]]]));
    }

    public function testAnErrorAnswerIsARefusal(): void
    {
        $this->expectExceptionMessage('refused: ERROR Unauthorized');
        TmeSearch::products(['status' => 'ERROR', 'message' => 'Unauthorized']);
    }
}
