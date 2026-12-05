<?php declare(strict_types=1);

namespace TaxApiTme\WordPress;

use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpResponse;
use Taxmod\Core\Http\HttpTransport;
use TaxApiTme\Core\TmeApiError;
use TaxApiTme\Core\TmeSearch;

/**
 * The calls to TME's API v2 over the modeller's limited port (D-1713): token, search, then prices and stock of the
 * symbols found. The token is kept until shortly before it runs out, both answers for an hour per query.
 */
final class TmeClient
{
    private const CACHE = 3600;

    private readonly HttpTransport $transport;

    public function __construct(private readonly StoredKeys $keys = new StoredKeys(), ?HttpTransport $transport = null)
    {
        $this->transport = $transport ?? Transport::make();
    }

    /**
     * @return list<array<string, mixed>> offers, see {@see TmeSearch::offers()}
     */
    public function search(string $query, int $quantity): array
    {
        $url   = TmeSearch::searchUrl($query);
        $cache = 'taxtme_s_' . md5($url);
        $kept  = get_transient($cache);

        if (is_array($kept) && isset($kept['products'], $kept['data'])) {
            return TmeSearch::offers($kept['products'], $kept['data'], max(1, $quantity));
        }

        $token    = $this->token();
        $products = TmeSearch::products($this->get($url, $token));
        $data     = $products === [] ? ['status' => 'OK', 'data' => ['elements' => []]] : $this->get(TmeSearch::dataUrl(array_keys($products)), $token);
        $offers   = TmeSearch::offers($products, $data, max(1, $quantity));
        set_transient($cache, ['products' => $products, 'data' => $data], self::CACHE);

        return $offers;
    }

    private function token(): string
    {
        [$key, $secret] = $this->keys->pair() ?? throw TmeApiError::noKey();
        $cache          = 'taxtme_t_' . md5($key);
        $token          = get_transient($cache);

        if (is_string($token) && $token !== '') {
            return $token;
        }

        $request         = TmeSearch::tokenRequest($key, $secret);
        [$token, $lasts] = TmeSearch::token(self::decoded($this->transport->send(new HttpRequest('POST', TmeSearch::BASE . TmeSearch::TOKEN, $request['headers'], $request['body']))));
        set_transient($cache, $token, $lasts - 30);

        return $token;
    }

    /** @return array<string, mixed> */
    private function get(string $url, string $token): array
    {
        return self::decoded($this->transport->send(new HttpRequest('GET', $url, TmeSearch::headers($token))));
    }

    /** @return array<string, mixed> */
    private static function decoded(HttpResponse $response): array
    {
        $answer = $response->json();

        if ($answer === []) {
            throw TmeApiError::unreachable('HTTP ' . $response->status);
        }

        if ($response->status >= 400) {
            throw TmeApiError::refused(TmeSearch::errorText($answer) ?? 'HTTP ' . $response->status);
        }

        return $answer;
    }
}
