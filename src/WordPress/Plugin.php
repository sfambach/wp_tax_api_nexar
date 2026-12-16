<?php declare(strict_types=1);

namespace TaxApiNexar\WordPress;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Import\StoredSecret;
use Taxmod\WordPress\Import\StoredSecrets;
use TaxApiNexar\Core\NexarApiError;
use TaxApiNexar\Core\NexarSearch;

/**
 * The boundary: a settings tab with client ID, client secret, the distributors to keep and a test search, and the search
 * as offers for the purchasing page of Taxmod Stock (filter `taxmod_supplier_offers`, D-1027 E6). Nexar brings the
 * offers of many distributors at once; each goes out under the distributor's name, beside those of the own supplier
 * modules (Mouser, DigiKey, Farnell, TME, LCSC).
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
    public const TAB     = 'nexar';
    /** The distributors switched off in the checklist; absent until first saved, then {@see NexarSearch::OFF}. Not secret. */
    public const OFF = 'taxmod_nexar_off';
    /** Taxmod Stock names the numbers of a whole demand before asking per position (Stefan 16.12. «längere BOM»). */
    public const PREFETCH = 'taxmod_supplier_offers_prefetch';

    public static function boot(): void
    {
        add_action('plugins_loaded', static function (): void {
            load_plugin_textdomain('taxapinexar', false, dirname(plugin_basename(dirname(__DIR__, 2) . '/wp-tax-api-nexar.php')) . '/languages');

            // D-1501: ListPage::field from 0.2.174; D-1661: ListPage::button with `action` from 0.2.304; D-1713 limits + StoredSecrets from 0.2.343.
            if (! class_exists(\Taxmod\WordPress\Plugin::class, false) || version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER, '<')) {
                add_action('admin_notices', static fn () => print '<div class="notice notice-warning"><p><strong>Taxmod Nexar:</strong> '
                    . esc_html(sprintf(
                        /* translators: %s: the oldest Taxonomy Modeller version this module runs with */
                        __('needs the Taxonomy Modeller %s or later.', 'taxapinexar'),
                        self::MIN_MODELLER
                    )) . '</p></div>');

                return;
            }

            add_filter('taxmod_supplier_offers', [self::class, 'offers'], 20, 2);
            add_action(self::PREFETCH, [self::class, 'prefetch'], 10, 1);
            add_filter('taxmod_config_tabs', static fn (array $tabs): array => $tabs + [self::TAB => [
                'title'   => 'Nexar',
                'version' => self::VERSION,
                'guide'   => self::guide(...),
                'render'  => static fn (): string => self::render(),
                'save'    => static fn (array $post): bool => self::save($post),
            ]], 30);
        });
    }

    /**
     * Nexar's offers appended to those of other suppliers; without keys there are none, on a refusal the reason goes
     * along under `errors` so the page can say it.
     *
     * @param array<string, mixed> $offers `list` of offers plus optional `errors` (merchant => text)
     * @return array<string, mixed>
     */
    public static function offers(mixed $offers, string $query): array
    {
        $offers = is_array($offers) ? $offers : [];

        if (self::keys()->values() === null) {
            return $offers;
        }

        try {
            $offers['list'] = [...(array) ($offers['list'] ?? []), ...self::client()->search($query)];
        } catch (NexarApiError $e) {
            $offers['errors'][NexarSearch::SOURCE] = self::message($e);
        }

        return $offers;
    }

    /**
     * The numbers of a whole demand asked in few BOM calls; a refusal is left to the searches per position, which say it.
     *
     * @param mixed $queries list of numbers; `mixed` as a hook passes what its caller gives
     */
    public static function prefetch(mixed $queries): void
    {
        if (! is_array($queries) || self::keys()->values() === null) {
            return;
        }

        try {
            self::client()->prefetch(array_values(array_filter($queries, 'is_string')));
        } catch (NexarApiError) {
            return;
        }
    }

    /** The keys (never shown again once stored), the distributors and a test search, which writes nothing. */
    private static function render(): string
    {
        $keys = self::keys();
        $html = '<h3>' . esc_html__('API', 'taxapinexar') . '</h3>';

        if ($keys->broken()) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html__('The stored keys no longer open — the salts in wp-config.php changed. Enter them again.', 'taxapinexar') . '</p></div>';
        }

        $placeholder = $keys->isStored() ? __('stored — leave empty to keep it', 'taxapinexar') : '';
        $html       .= '<table class="form-table" role="presentation"><tbody>';
        $html       .= $keys->fromConstant()
            ? '<tr><td colspan="2">' . esc_html__('The keys come from TAXNEXAR_CLIENT_ID and TAXNEXAR_CLIENT_SECRET in wp-config.php.', 'taxapinexar') . '</td></tr>'
            : '<tr><th scope="row"><label for="taxapinexar_id">' . esc_html__('Client ID', 'taxapinexar') . '</label></th><td>'
                . ListPage::field(InputKind::Secret, 'taxapinexar_id', '', ['id' => 'taxapinexar_id', 'size' => 40, 'placeholder' => $placeholder]) . '</td></tr>'
                . '<tr><th scope="row"><label for="taxapinexar_secret">' . esc_html__('Client secret', 'taxapinexar') . '</label></th><td>'
                . ListPage::field(InputKind::Secret, 'taxapinexar_secret', '', ['id' => 'taxapinexar_secret', 'size' => 40, 'placeholder' => $placeholder])
                . '<p class="description">' . esc_html__('From portal.nexar.com › the app › Authorization: client ID and client secret of an app with the «Supply» scope. Both are stored encrypted.', 'taxapinexar') . '</p>'
                . ($keys->isStored() ? '<p><label>' . ListPage::field(InputKind::Flag, 'taxapinexar_forget') . ' ' . esc_html__('Delete the stored keys', 'taxapinexar') . '</label></p>' : '')
                . '</td></tr>';
        $off   = array_map('mb_strtolower', self::off());
        $ticks = '';

        foreach (NexarSearch::checklist(NexarClient::seen()) as $name) {
            $ticks .= '<label>' . ListPage::field(InputKind::Flag, 'taxapinexar_on[' . self::slug($name) . ']', in_array(mb_strtolower($name), $off, true) ? '0' : '1')
                . ' ' . esc_html($name) . '</label><br>';
        }

        $html .= '<tr><th scope="row">' . esc_html__('Distributors', 'taxapinexar') . '</th><td><fieldset>' . $ticks . '</fieldset>'
            . '<p class="description">' . esc_html__('Offers of the ticked distributors only. A distributor Nexar brings that is not listed yet is shown and added here.', 'taxapinexar') . '</p></td></tr>';
        $html .= '</tbody></table>';

        $query = isset($_GET['taxapinexar_test']) ? sanitize_text_field(wp_unslash((string) $_GET['taxapinexar_test'])) : '';
        $html .= '<h3>' . esc_html__('Test search', 'taxapinexar') . '</h3><p>' . ListPage::field(InputKind::Line, '', $query === '' ? 'BC547' : $query, ['id' => 'taxapinexar_test', 'placeholder' => 'BC547C']) . ' '
            . ListPage::button(__('Search', 'taxapinexar'), action: 'taxapinexar-test') . '</p>'
            . '<p class="description">' . esc_html(sprintf(
                /* translators: 1: parts per search, 2: searches per day */
                __('Every search counts %1$d parts against the Nexar plan; at most %2$d searches a day, each kept for a day.', 'taxapinexar'),
                NexarSearch::PARTS,
                NexarClient::PER_DAY - 1
            )) . '</p>';
        // D-1661: the button's act is the page again with the part number (assets/test-search.js), not the settings form.
        wp_enqueue_script('taxapinexar-test-search', plugins_url('assets/test-search.js', dirname(__DIR__, 2) . '/wp-tax-api-nexar.php'), [], self::VERSION, true);

        if ($query === '' || $keys->values() === null) {
            return $html;
        }

        try {
            $offers = self::client()->search($query);
        } catch (NexarApiError $e) {
            return $html . '<div class="notice notice-error inline"><p>' . esc_html(self::message($e)) . '</p></div>';
        }

        $rows = [];

        foreach (array_slice($offers, 0, 15) as $offer) {
            $rows[] = [esc_html($offer['merchant']), $offer['url'] === '' ? esc_html($offer['number']) : \Taxmod\WordPress\Admin\Link::to($offer['url'], $offer['number']),
                esc_html(trim($offer['maker'] . ' ' . $offer['maker_number'])), esc_html($offer['description']),
                esc_html((string) $offer['stock']), esc_html(self::breaks($offer))];
        }

        return $html . ListPage::grid([[__('Distributor', 'taxapinexar')], [__('Order no.', 'taxapinexar')], [__('Maker', 'taxapinexar')], [__('Description', 'taxapinexar')],
            [__('In stock', 'taxapinexar')], [__('Price breaks', 'taxapinexar')]], $rows, __('Nothing found.', 'taxapinexar'));
    }

    /**
     * The modeller has checked capability and nonce (D-945); the keys are sanitized here.
     *
     * @param array<string, mixed> $post already unslashed
     */
    private static function save(array $post): bool
    {
        $text = static fn (string $name): string => is_string($post[$name] ?? null) ? trim(sanitize_text_field($post[$name])) : '';

        if (is_array($post['taxapinexar_on'] ?? null)) {
            $on = $post['taxapinexar_on'];
            update_option(self::OFF, array_values(array_filter(NexarSearch::checklist(NexarClient::seen()), static fn (string $name): bool => ($on[self::slug($name)] ?? '0') !== '1')), false);
        }

        $keys = self::keys();

        if ($keys->fromConstant()) {
            return true;
        }

        if (! empty($post['taxapinexar_forget'])) {
            $keys->forget();

            return true;
        }

        $keys->save([$text('taxapinexar_id'), $text('taxapinexar_secret')]);

        return $keys->values() !== null;
    }

    private static function client(): NexarClient
    {
        return new NexarClient(self::keys(), self::off());
    }

    /** @return list<string> the distributors switched off */
    private static function off(): array
    {
        $off = get_option(self::OFF, null);

        return is_array($off) ? array_values(array_filter($off, 'is_string')) : NexarSearch::OFF;
    }

    /** The key of a distributor in the posted checklist. */
    private static function slug(string $name): string
    {
        return substr(md5(mb_strtolower($name)), 0, 12);
    }

    private static function message(NexarApiError $e): string
    {
        return match ($e->reason) {
            'no_key'      => __('No Nexar keys stored.', 'taxapinexar'),
            'empty_query' => __('Nothing to search for.', 'taxapinexar'),
            'busy'        => __('Too many calls just now; the supplier is left alone for a minute.', 'taxapinexar'),
            /* translators: %s: the calls allowed per day */
            'day_used'    => sprintf(__('The %s calls of today are used up; searches made before still show.', 'taxapinexar'), $e->detail),
            /* translators: %s: Nexar's message */
            'refused'     => sprintf(__('Nexar refused: %s', 'taxapinexar'), $e->detail),
            /* translators: %s: the transport error */
            default       => sprintf(__('Nexar not reachable: %s', 'taxapinexar'), $e->detail),
        };
    }

    /** The box «How to connect» beside the tab (D-963). */
    public static function guide(): string
    {
        return '<ol><li>' . esc_html__('Sign in at portal.nexar.com and create an app with access to the supply data (Octopart).', 'taxapinexar') . '</li><li>'
            . esc_html__('Enter its client ID and client secret under «API», tick the distributors to ask, and try the test search.', 'taxapinexar') . '</li></ol><p>'
            . esc_html__('The purchasing page of Taxmod Stock then shows the offers of the authorized distributors per position, each in its shop column, priced for Germany. A search is kept for a day, as the plan counts parts.', 'taxapinexar') . '</p>';
    }

    /** The connection's keys, sealed in the modeller's vault (D-951), a constant in wp-config.php first (D-944). */
    public static function keys(): StoredSecrets
    {
        return new StoredSecrets(
            new StoredSecret('taxmod_nexar_client_id', 'nexar', 'TAXNEXAR_CLIENT_ID'),
            new StoredSecret('taxmod_nexar_client_secret', 'nexar', 'TAXNEXAR_CLIENT_SECRET'),
        );
    }

    /**
     * The breaks as read, «from quantity: price» — which one applies the purchasing page decides for the quantity bought.
     *
     * @param array<string, mixed> $offer
     */
    private static function breaks(array $offer): string
    {
        $breaks = array_map(static fn (array $b): string => $b[0] . ': ' . $b[1], (array) ($offer['breaks'] ?? []));

        return $breaks === [] ? '—' : implode(' · ', $breaks) . ' ' . $offer['currency'];
    }
}
