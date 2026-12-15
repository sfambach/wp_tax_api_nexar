<?php declare(strict_types=1);

namespace TaxApiNexar\Core;

/**
 * Nexar's supply API (Octopart data, GraphQL): one search and its answer read into offers for the purchasing page of
 * Taxmod Stock (filter `taxmod_supplier_offers`, D-1027 E6). Nexar is an aggregator — one search brings the offers of
 * many authorized distributors (Mouser, DigiKey, Farnell, TME …); every offer goes out under its distributor's name, so
 * the purchasing page puts it in that shop's column and keeps one row per shop and number.
 *
 * The plan counts matched parts, not calls: a search asks for few parts ({@see PARTS}).
 *
 * ```mermaid
 * flowchart LR
 *   T["POST identity.nexar.com/connect/token (client credentials, scope supply.domain)"] --> Q["POST api.nexar.com/graphql supSearch"] --> P["results · part · sellers · offers"] --> O["Angebote je Händler: Nr., Staffeln roh, Lager"]
 * ```
 *
 * @see https://support.nexar.com/support/solutions/articles/101000434416-migration-from-octopart-v3-api
 */
final class NexarSearch
{
    public const SOURCE  = 'Nexar';
    public const TOKEN   = 'https://identity.nexar.com/connect/token';
    public const GRAPHQL = 'https://api.nexar.com/graphql';
    public const SCOPE   = 'supply.domain';

    /** Parts asked per search; each brings the offers of every distributor. */
    public const PARTS = 3;

    /** Nexar's spelling → the name the shop has in the register, so the offer lands in that shop's column. */
    private const NAMES = ['digi-key' => 'DigiKey', 'digi-key electronics' => 'DigiKey', 'mouser electronics' => 'Mouser', 'tme' => 'TME', 'transfer multisort elektronik' => 'TME'];

    private const QUERY = <<<'GQL'
query TaxmodOffers($q: String!, $country: String!, $currency: String!, $limit: Int!) {
  supSearch(q: $q, country: $country, currency: $currency, limit: $limit) {
    results {
      part {
        mpn
        shortDescription
        manufacturer { name }
        sellers(authorizedOnly: true) {
          company { name }
          offers {
            sku
            inventoryLevel
            moq
            multipackQuantity
            packaging
            clickUrl
            prices { quantity price currency }
          }
        }
      }
    }
  }
}
GQL;

    /** @return array{query: string, variables: array<string, mixed>, operationName: string} the GraphQL body of a search */
    public static function request(string $query, string $country = 'DE', string $currency = 'EUR'): array
    {
        $query = trim($query);

        if ($query === '') {
            throw NexarApiError::emptyQuery();
        }

        return ['query' => self::QUERY, 'variables' => ['q' => $query, 'country' => $country, 'currency' => $currency, 'limit' => self::PARTS], 'operationName' => 'TaxmodOffers'];
    }

    /** @return array<string, string> the form of the token call */
    public static function tokenForm(string $clientId, string $secret): array
    {
        return ['grant_type' => 'client_credentials', 'client_id' => $clientId, 'client_secret' => $secret, 'scope' => self::SCOPE];
    }

    /**
     * The access token from the token answer, with its lifetime in seconds (Nexar: a day).
     *
     * @param array<string, mixed> $answer
     * @return array{0: string, 1: int}
     */
    public static function token(array $answer): array
    {
        $token = trim((string) ($answer['access_token'] ?? ''));

        if ($token === '') {
            throw NexarApiError::refused(self::errorText($answer) ?? 'no access token');
        }

        return [$token, max(60, (int) ($answer['expires_in'] ?? 3600))];
    }

    /**
     * @param array<string, mixed> $answer the decoded JSON
     * @param list<string>         $only   distributors to keep (register names, case ignored); empty keeps all
     * @return list<array{merchant: string, number: string, maker: string, maker_number: string, description: string, stock: int, breaks: list<array{0: int, 1: float|int|string}>, currency: string, min: int, mult: int, url: string, via: string}>
     */
    public static function offers(array $answer, array $only = [], string $currency = 'EUR'): array
    {
        $results = $answer['data']['supSearch']['results'] ?? null;

        if (! is_array($results)) {
            throw NexarApiError::refused(self::errorText($answer) ?? 'no results');
        }

        $keep = array_map(static fn (string $name): string => mb_strtolower(trim($name)), array_filter($only, static fn (string $name): bool => trim($name) !== ''));
        $out  = [];
        $seen = [];

        foreach ($results as $result) {
            $part = is_array($result) && is_array($result['part'] ?? null) ? $result['part'] : null;

            if ($part === null) {
                continue;
            }

            foreach ((array) ($part['sellers'] ?? []) as $seller) {
                $merchant = is_array($seller) ? self::merchant((string) ($seller['company']['name'] ?? '')) : '';

                if ($merchant === '' || ($keep !== [] && ! in_array(mb_strtolower($merchant), $keep, true))) {
                    continue;
                }

                foreach ((array) ($seller['offers'] ?? []) as $offer) {
                    $number = is_array($offer) ? trim((string) ($offer['sku'] ?? '')) : '';
                    $key    = mb_strtolower($merchant . '|' . $number);

                    if ($number === '' || isset($seen[$key])) {
                        continue;
                    }

                    $seen[$key]          = true;
                    [$breaks, $original] = self::breaks((array) ($offer['prices'] ?? []), $currency);
                    $packaging           = trim((string) ($offer['packaging'] ?? ''));
                    $description         = trim((string) ($part['shortDescription'] ?? ''));
                    $out[]               = [
                        'merchant'     => $merchant,
                        'number'       => $number,
                        'maker'        => trim((string) ($part['manufacturer']['name'] ?? '')),
                        'maker_number' => trim((string) ($part['mpn'] ?? '')),
                        'description'  => $description . ($packaging === '' ? '' : ($description === '' ? '' : ' ') . '(' . $packaging . ')'),
                        'stock'        => max(0, (int) ($offer['inventoryLevel'] ?? 0)),
                        'breaks'       => $breaks,
                        'currency'     => $original,
                        'min'          => max(1, (int) ($offer['moq'] ?? 1)),
                        'mult'         => max(1, (int) ($offer['multipackQuantity'] ?? 1)),
                        'url'          => (string) ($offer['clickUrl'] ?? ''),
                        'via'          => self::SOURCE,
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * The breaks as the distributor quotes them, in one currency: the one asked for when quoted, else the first one
     * quoted. Prices stay in their original currency; the modeller converts (D-1027).
     *
     * @param array<int, mixed> $prices
     * @return array{0: list<array{0: int, 1: float|int|string}>, 1: string}
     */
    private static function breaks(array $prices, string $wanted): array
    {
        $by = [];

        foreach ($prices as $price) {
            if (is_array($price) && is_numeric($price['price'] ?? null) && trim((string) ($price['currency'] ?? '')) !== '') {
                $by[strtoupper(trim((string) $price['currency']))][(int) ($price['quantity'] ?? 1)] = $price['price'];
            }
        }

        if ($by === []) {
            return [[], ''];
        }

        $currency = isset($by[$wanted]) ? $wanted : (string) array_key_first($by);
        ksort($by[$currency]);
        $breaks = [];

        foreach ($by[$currency] as $quantity => $price) {
            $breaks[] = [max(1, $quantity), $price];
        }

        return [$breaks, $currency];
    }

    /** A distributor's name as the register knows it. */
    public static function merchant(string $name): string
    {
        $name = trim($name);

        return self::NAMES[mb_strtolower($name)] ?? $name;
    }

    /** @param array<string, mixed> $answer */
    public static function errorText(array $answer): ?string
    {
        foreach ((array) ($answer['errors'] ?? []) as $error) {
            if (is_array($error) && is_string($error['message'] ?? null) && trim($error['message']) !== '') {
                return trim($error['message']);
            }
        }

        foreach (['error_description', 'error', 'message', 'title'] as $key) {
            if (is_string($answer[$key] ?? null) && trim($answer[$key]) !== '') {
                return trim($answer[$key]);
            }
        }

        return null;
    }
}
