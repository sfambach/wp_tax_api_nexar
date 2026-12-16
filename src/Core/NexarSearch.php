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

    /**
     * The distributors the settings list from the start (Stefan 16.12.: a checklist); any other one Nexar brings is added
     * once seen. All are on but those in {@see OFF}.
     */
    public const KNOWN = ['Arrow', 'Avnet', 'Conrad', 'DigiKey', 'Farnell', 'LCSC', 'Mouser', 'Newark', 'RS', 'Rutronik', 'TME', 'Würth Elektronik'];

    /** Off from the start: Mouser has a module of its own (Stefan 16.12. «mouser aus»). */
    public const OFF = ['Mouser'];

    /** Nexar's spelling → the name the shop has in the register, so the offer lands in that shop's column. */
    private const NAMES = ['digi-key' => 'DigiKey', 'digi-key electronics' => 'DigiKey', 'mouser electronics' => 'Mouser', 'tme' => 'TME', 'transfer multisort elektronik' => 'TME'];

    /** What is read of a part, the same for the single search and the BOM match. */
    private const PART = <<<'GQL'
fragment TaxmodPart on SupPart {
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
GQL;

    private const QUERY = <<<'GQL'
query TaxmodOffers($q: String!, $country: String!, $currency: String!, $limit: Int!) {
  supSearch(q: $q, country: $country, currency: $currency, limit: $limit) {
    results { part { ...TaxmodPart } }
  }
}
GQL;

    /** Stefan 16.12. «längere BOM»: many numbers in one call; Nexar still counts every part matched. */
    private const MATCH = <<<'GQL'
query TaxmodMatch($queries: [SupPartMatchQuery!]!, $country: String!, $currency: String!) {
  supMultiMatch(queries: $queries, country: $country, currency: $currency) {
    reference
    error
    parts { ...TaxmodPart }
  }
}
GQL;

    /** Numbers per BOM call; a longer BOM takes several. */
    public const BATCH = 20;
    /** @return array{query: string, variables: array<string, mixed>, operationName: string} the GraphQL body of a search */
    public static function request(string $query, string $country = 'DE', string $currency = 'EUR'): array
    {
        $query = trim($query);

        if ($query === '') {
            throw NexarApiError::emptyQuery();
        }

        return ['query' => self::QUERY . "\n" . self::PART, 'variables' => ['q' => $query, 'country' => $country, 'currency' => $currency, 'limit' => self::PARTS], 'operationName' => 'TaxmodOffers'];
    }

    /**
     * The GraphQL body of a BOM match: each number by maker or distributor number, at most {@see BATCH}; the number itself
     * is the reference its answer comes back under.
     *
     * @param list<string> $queries
     * @return array{query: string, variables: array<string, mixed>, operationName: string}
     */
    public static function matchRequest(array $queries, string $country = 'DE', string $currency = 'EUR'): array
    {
        $queries = array_slice(array_values(array_unique(array_filter(array_map('trim', $queries), static fn (string $q): bool => $q !== ''))), 0, self::BATCH);

        if ($queries === []) {
            throw NexarApiError::emptyQuery();
        }

        return ['query' => self::MATCH . "\n" . self::PART, 'variables' => [
            'queries'  => array_map(static fn (string $q): array => ['mpnOrSku' => $q, 'limit' => self::PARTS, 'reference' => $q], $queries),
            'country'  => $country,
            'currency' => $currency,
        ], 'operationName' => 'TaxmodMatch'];
    }

    /**
     * A BOM match split back into one answer per number, shaped like a single search's, so it is kept and read as one.
     * A number Nexar matched nothing for gets an empty answer: asked, nothing found.
     *
     * @param array<string, mixed> $answer
     * @return array<string, array<string, mixed>> number => answer
     */
    public static function matchAnswers(array $answer): array
    {
        $matches = $answer['data']['supMultiMatch'] ?? null;

        if (! is_array($matches)) {
            throw NexarApiError::refused(self::errorText($answer) ?? 'no results');
        }

        $out = [];

        foreach ($matches as $match) {
            $reference = is_array($match) ? trim((string) ($match['reference'] ?? '')) : '';

            if ($reference === '' || (is_string($match['error'] ?? null) && trim($match['error']) !== '')) {
                continue;
            }

            $out[$reference] = ['data' => ['supSearch' => ['results' => array_map(static fn (mixed $part): array => ['part' => $part], array_values(array_filter((array) ($match['parts'] ?? []), 'is_array')))]]];
        }

        return $out;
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
     * @param list<string>         $off    distributors to leave out (register names, case ignored)
     * @return list<array{merchant: string, number: string, maker: string, maker_number: string, description: string, stock: int, breaks: list<array{0: int, 1: float|int|string}>, currency: string, min: int, mult: int, url: string, via: string}>
     */
    public static function offers(array $answer, array $off = [], string $currency = 'EUR'): array
    {
        $results = $answer['data']['supSearch']['results'] ?? null;

        if (! is_array($results)) {
            throw NexarApiError::refused(self::errorText($answer) ?? 'no results');
        }

        $skip = array_map(static fn (string $name): string => mb_strtolower(trim($name)), $off);
        $out  = [];
        $seen = [];

        foreach ($results as $result) {
            $part = is_array($result) && is_array($result['part'] ?? null) ? $result['part'] : null;

            if ($part === null) {
                continue;
            }

            foreach ((array) ($part['sellers'] ?? []) as $seller) {
                $merchant = is_array($seller) ? self::merchant((string) ($seller['company']['name'] ?? '')) : '';

                if ($merchant === '' || in_array(mb_strtolower($merchant), $skip, true)) {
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

    /**
     * The distributors an answer names, as the register knows them — whether their offers are kept or not.
     *
     * @param array<string, mixed> $answer
     * @return list<string>
     */
    public static function sellers(array $answer): array
    {
        $names = [];

        foreach ((array) ($answer['data']['supSearch']['results'] ?? []) as $result) {
            foreach (is_array($result) ? (array) ($result['part']['sellers'] ?? []) : [] as $seller) {
                $name = is_array($seller) ? self::merchant((string) ($seller['company']['name'] ?? '')) : '';

                if ($name !== '') {
                    $names[$name] = true;
                }
            }
        }

        return array_keys($names);
    }

    /**
     * The checklist: the known distributors and those seen, each once (case ignored), sorted.
     *
     * @param list<string> $seen
     * @return list<string>
     */
    public static function checklist(array $seen): array
    {
        $names = [];

        foreach ([...self::KNOWN, ...$seen] as $name) {
            $name = trim($name);
            $names[mb_strtolower($name)] ??= $name;
        }

        unset($names['']);
        ksort($names);

        return array_values($names);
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
