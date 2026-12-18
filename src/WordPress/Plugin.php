<?php declare(strict_types=1);

namespace TaxApiTme\WordPress;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Import\StoredSecret;
use Taxmod\WordPress\Import\StoredSecrets;
use TaxApiTme\Core\TmeApiError;

/**
 * The boundary: a tab on the modeller's Configuration page with private key, application secret and a test search, and the
 * search as offers for the purchasing page of Taxmod Stock (filter `taxmod_supplier_offers`, D-1027 E6), beside those of
 * Mouser, DigiKey, Farnell and LCSC.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md
 */
final class Plugin
{
    public const VERSION = '0.0.3';
    /**
     * The oldest modeller this release stands on (U3, W1-07): the gate asks it and the notice names it, so the two cannot
     * drift. A plain string — read before the modeller is loaded, it must name none of its classes (outage of 26.11.2026).
     */
    public const MIN_MODELLER = '0.2.343';
    public const TAB     = 'tme';

    public static function boot(): void
    {
        add_action('plugins_loaded', static function (): void {
            load_plugin_textdomain('taxapitme', false, dirname(plugin_basename(dirname(__DIR__, 2) . '/wp-tax-api-tme.php')) . '/languages');

            // D-1501: ListPage::field from 0.2.174; D-1661: ListPage::button with `action` from 0.2.304; D-1713 limits + StoredSecrets from 0.2.343.
            if (! class_exists(\Taxmod\WordPress\Plugin::class, false) || version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER, '<')) {
                add_action('admin_notices', static fn () => print '<div class="notice notice-warning"><p><strong>Taxmod TME:</strong> '
                    . esc_html(sprintf(
                        /* translators: %s: the oldest Taxonomy Modeller version this module runs with */
                        __('needs the Taxonomy Modeller %s or later.', 'taxapitme'),
                        self::MIN_MODELLER
                    )) . '</p></div>');

                return;
            }

            add_filter('taxmod_supplier_offers', [self::class, 'offers'], 10, 2);
            add_filter('taxmod_config_tabs', static fn (array $tabs): array => $tabs + [self::TAB => [
                'title'   => 'TME',
                'version' => self::VERSION,
                'guide'   => self::guide(...),
                'render'  => static fn (): string => self::render(),
                'save'    => static fn (array $post): bool => self::save($post),
            ]], 30);
        });
    }

    /**
     * TME's offers appended to those of other suppliers; without keys there are none, on a refusal the reason goes
     * along under `errors` so the page can say it.
     *
     * @param array<string, mixed> $offers `list` of offers plus optional `errors` (merchant => text)
     * @return array<string, mixed>
     */
    public static function offers(mixed $offers, string $query): array
    {
        $offers = is_array($offers) ? $offers : [];

        if ((self::keys())->values() === null) {
            return $offers;
        }

        try {
            $offers['list'] = [...(array) ($offers['list'] ?? []), ...(new TmeClient(self::keys()))->search($query)];
        } catch (TmeApiError $e) {
            $offers['errors']['TME'] = self::message($e);
        }

        return $offers;
    }

    /** The keys (never shown again once stored) and a test search, which writes nothing. */
    private static function render(): string
    {
        $keys = self::keys();
        $html = '<h3>' . esc_html__('API', 'taxapitme') . '</h3>';

        if ($keys->broken()) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html__('The stored keys no longer open — the salts in wp-config.php changed. Enter them again.', 'taxapitme') . '</p></div>';
        }

        $placeholder = $keys->isStored() ? __('stored — leave empty to keep it', 'taxapitme') : '';
        $html       .= $keys->fromConstant()
            ? '<p>' . esc_html__('The keys come from TAXTME_TOKEN and TAXTME_SECRET in wp-config.php.', 'taxapitme') . '</p>'
            : ListPage::settings([
                ['label' => __('Private key', 'taxapitme'), 'control' => ListPage::field(InputKind::Secret, 'taxapitme_token', '', ['id' => 'taxapitme_token', 'size' => 40, 'placeholder' => $placeholder]), 'for' => 'taxapitme_token'],
                ['label' => __('App secret', 'taxapitme'), 'control' => ListPage::field(InputKind::Secret, 'taxapitme_secret', '', ['id' => 'taxapitme_secret', 'size' => 40, 'placeholder' => $placeholder]), 'for' => 'taxapitme_secret', 'hint' => __('From developers.tme.eu › My applications (API v2): the private key and the application secret. Both are stored encrypted.', 'taxapitme')],
                ...($keys->isStored() ? [['label' => __('Delete the stored keys', 'taxapitme'), 'control' => ListPage::field(InputKind::Flag, 'taxapitme_forget')]] : []),
            ]);

        $query = isset($_GET['taxapitme_test']) ? sanitize_text_field(wp_unslash((string) $_GET['taxapitme_test'])) : '';
        $html .= '<h3>' . esc_html__('Test search', 'taxapitme') . '</h3><p>' . ListPage::field(InputKind::Line, '', $query === '' ? 'BC547' : $query, ['id' => 'taxapitme_test', 'placeholder' => 'BC547C']) . ' '
            . ListPage::button(__('Search', 'taxapitme'), action: 'taxapitme-test') . '</p>';
        // D-1661: the button's act is the page again with the part number (assets/test-search.js), not the settings form.
        wp_enqueue_script('taxapitme-test-search', plugins_url('assets/test-search.js', dirname(__DIR__, 2) . '/wp-tax-api-tme.php'), [], self::VERSION, true);

        if ($query === '' || $keys->values() === null) {
            return $html;
        }

        try {
            $offers = (new TmeClient($keys))->search($query);
        } catch (TmeApiError $e) {
            return $html . '<div class="notice notice-error inline"><p>' . esc_html(self::message($e)) . '</p></div>';
        }

        $rows = [];

        foreach (array_slice($offers, 0, 5) as $offer) {
            $rows[] = [$offer['url'] === '' ? esc_html($offer['number']) : \Taxmod\WordPress\Admin\Link::to($offer['url'], $offer['number']),
                esc_html(trim($offer['maker'] . ' ' . $offer['maker_number'])), esc_html($offer['description']),
                esc_html((string) $offer['stock']), self::breaks($offer)];
        }

        return $html . \Taxmod\WordPress\Admin\Table::plain([[__('TME symbol', 'taxapitme')], [__('Maker', 'taxapitme')], [__('Description', 'taxapitme')],
            [__('In stock', 'taxapitme')], [__('Price breaks', 'taxapitme')]], $rows, __('Nothing found.', 'taxapitme'));
    }

    /**
     * The modeller has checked capability and nonce (D-945); the keys are sanitized here.
     *
     * @param array<string, mixed> $post already unslashed
     */
    private static function save(array $post): bool
    {
        $keys = self::keys();

        if ($keys->fromConstant()) {
            return true;
        }

        if (! empty($post['taxapitme_forget'])) {
            $keys->forget();

            return true;
        }

        $text = static fn (string $name): string => is_string($post[$name] ?? null) ? trim(sanitize_text_field($post[$name])) : '';
        $keys->save([$text('taxapitme_token'), $text('taxapitme_secret')]);

        return $keys->values() !== null;
    }

    private static function message(TmeApiError $e): string
    {
        return match ($e->reason) {
            'no_key'      => __('No TME private key stored.', 'taxapitme'),
            'empty_query' => __('Nothing to search for.', 'taxapitme'),
            /* translators: %s: the calls allowed per day */
            'busy'        => __('Too many calls just now; the supplier is left alone for a minute.', 'taxapitme'),
            'day_used'    => sprintf(__('The %s calls of today are used up; searches made before still show.', 'taxapitme'), $e->detail),
            /* translators: %s: TME's message */
            'refused'     => sprintf(__('TME refused: %s', 'taxapitme'), $e->detail),
            /* translators: %s: the transport error */
            default       => sprintf(__('TME not reachable: %s', 'taxapitme'), $e->detail),
        };
    }

    /** The box «How to connect» beside the tab (D-963). */
    public static function guide(): string
    {
        return '<ol><li>' . esc_html__('Sign in at developers.tme.eu with the TME account and register an application; TME unlocks it after a short check.', 'taxapitme') . '</li><li>'
            . esc_html__('Enter its private key and application secret under «API» and try the test search, with words or a TME symbol.', 'taxapitme') . '</li></ol><p>'
            . esc_html__('The purchasing page of Taxmod Stock then shows TME offers per position, net prices in euro for Germany. A search is kept for an hour.', 'taxapitme') . '</p>';
    }

    /** The connection's keys, sealed in the modeller's vault (D-951), a constant in wp-config.php first (D-944). */
    public static function keys(): StoredSecrets
    {
        return new StoredSecrets(
            new StoredSecret('taxmod_tme_token', 'tme', 'TAXTME_TOKEN'),
            new StoredSecret('taxmod_tme_secret', 'tme', 'TAXTME_SECRET'),
        );
    }

    /**
     * The breaks as read, one per line «from 10: 0,094 EUR» in the site's decimal sign (Stefan 18.12.: one long line was hard to
     * read) — which one applies the purchasing page decides for the quantity bought. Escaped here.
     *
     * @param array<string, mixed> $offer
     */
    private static function breaks(array $offer): string
    {
        $currency = (string) ($offer['currency'] ?? '');
        $lines    = array_map(static fn (array $b): string => esc_html(sprintf(
            /* translators: 1: the quantity from which the price holds, 2: the unit price, 3: the currency code */
            __('from %1$s: %2$s %3$s', 'taxapitme'),
            number_format_i18n((int) $b[0]),
            ListPage::number((float) $b[1], 4),
            $currency
        )), (array) ($offer['breaks'] ?? []));

        return $lines === [] ? '—' : implode('<br>', $lines);
    }
}
