<?php declare(strict_types=1);

namespace TaxApiTme\WordPress;

use Taxmod\Core\Http\CallLimit;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpResponse;
use Taxmod\Core\Http\HttpTransport;
use Taxmod\WordPress\Http\WpHttpTransport;
use Taxmod\WordPress\Import\StoredSecrets;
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

    public function __construct(private readonly StoredSecrets $keys, ?HttpTransport $transport = null)
    {
        // D-1713: the supplier's limits on the modeller's port; no brake of the module's own.
        $this->transport = $transport ?? WpHttpTransport::limited(
            static fn (string $reason): \Throwable => TmeApiError::unreachable($reason),
            CallLimit::perSecond('tme', 2),
            static fn (string $why, CallLimit $limit): \Throwable => $why === 'day' ? TmeApiError::dayUsed($limit->perDay) : TmeApiError::busy(),
            timeout: 15,
        );
    }

    /**
     * @return list<array<string, mixed>> offers, see {@see TmeSearch::offers()}
     */
    public function search(string $query): array
    {
        $url   = TmeSearch::searchUrl($query);
        $cache = 'taxtme_s_' . md5($url);
        $kept  = get_transient($cache);

        if (is_array($kept) && isset($kept['products'], $kept['data'])) {
            return TmeSearch::offers($kept['products'], $kept['data'], isset($kept['total']) ? (int) $kept['total'] : null);
        }

        $token    = $this->token();
        $answer   = $this->get($url, $token);
        $products = TmeSearch::products($answer);
        $total    = TmeSearch::total($answer);
        $data     = $products === [] ? ['status' => 'OK', 'data' => ['elements' => []]] : $this->get(TmeSearch::dataUrl(array_keys($products)), $token);
        $offers   = TmeSearch::offers($products, $data, $total);
        set_transient($cache, ['products' => $products, 'data' => $data, 'total' => $total], self::CACHE);

        return $offers;
    }

    private function token(): string
    {
        [$key, $secret] = $this->keys->values() ?? throw TmeApiError::noKey();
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
