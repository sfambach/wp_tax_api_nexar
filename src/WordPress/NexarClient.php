<?php declare(strict_types=1);

namespace TaxApiNexar\WordPress;

use Taxmod\Core\Http\CallLimit;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpResponse;
use Taxmod\Core\Http\HttpTransport;
use Taxmod\WordPress\Http\WpHttpTransport;
use Taxmod\WordPress\Import\StoredSecrets;
use TaxApiNexar\Core\NexarApiError;
use TaxApiNexar\Core\NexarSearch;

/**
 * The calls to Nexar over the modeller's limited port (D-1713). The access token is kept until shortly before it runs out
 * (a day), a search for a day per query: Nexar's plans count matched parts a month (Standard 2000), so the purchasing page
 * must not ask again on every reload.
 */
final class NexarClient
{
    private const CACHE = DAY_IN_SECONDS;

    /**
     * Calls a day: the daily token plus 20 searches of {@see NexarSearch::PARTS} parts each — 60 parts, under the
     * 2000 a month of the Standard plan.
     */
    public const PER_DAY = 21;

    private readonly HttpTransport $transport;

    /** The distributors met in answers, for the settings' checklist. Not secret. */
    public const SEEN = 'taxmod_nexar_seen';

    /** @param list<string> $off distributors to leave out */
    public function __construct(private readonly StoredSecrets $keys, private readonly array $off = [], ?HttpTransport $transport = null)
    {
        // D-1713: the supplier's limits on the modeller's port; no brake of the module's own.
        $this->transport = $transport ?? WpHttpTransport::limited(
            static fn (string $reason): \Throwable => NexarApiError::unreachable($reason),
            CallLimit::perSecond('nexar', 1, self::PER_DAY),
            static fn (string $why, CallLimit $limit): \Throwable => $why === 'day' ? NexarApiError::dayUsed($limit->perDay) : NexarApiError::busy(),
            timeout: 20,
        );
    }

    /**
     * @return list<array<string, mixed>> offers, see {@see NexarSearch::offers()}
     */
    public function search(string $query): array
    {
        $body   = NexarSearch::request($query);
        $cache  = self::cacheKey($query);
        $answer = get_transient($cache);

        if (! is_array($answer)) {
            $answer = $this->ask($body);
            $offers = NexarSearch::offers($answer, $this->off);
            set_transient($cache, $answer, self::CACHE);
            self::remember(NexarSearch::sellers($answer));

            return $offers;
        }

        return NexarSearch::offers($answer, $this->off);
    }

    /**
     * Stefan 16.12. «längere BOM»: the numbers not kept yet asked in BOM calls of {@see NexarSearch::BATCH}, each answer kept
     * as if searched alone — the searches per position that follow are then answered from the cache.
     *
     * @param list<string> $queries
     * @return int numbers asked
     */
    public function prefetch(array $queries): int
    {
        $open = [];

        foreach ($queries as $query) {
            $query = trim((string) $query);

            if ($query !== '' && ! is_array(get_transient(self::cacheKey($query)))) {
                $open[mb_strtolower($query)] = $query;
            }
        }

        $asked = 0;

        foreach (array_chunk(array_values($open), NexarSearch::BATCH) as $chunk) {
            $answers = NexarSearch::matchAnswers($this->ask(NexarSearch::matchRequest($chunk)));

            foreach ($chunk as $query) {
                $answer = $answers[$query] ?? null;

                if ($answer !== null) {
                    set_transient(self::cacheKey($query), $answer, self::CACHE);
                    self::remember(NexarSearch::sellers($answer));
                }
            }

            $asked += count($chunk);
        }

        return $asked;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function ask(array $body): array
    {
        return self::decoded($this->transport->send(new HttpRequest('POST', NexarSearch::GRAPHQL, [
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
            'Authorization' => 'Bearer ' . $this->token(),
        ], (string) wp_json_encode($body))));
    }

    private static function cacheKey(string $query): string
    {
        return 'taxnexar_s_' . md5((string) wp_json_encode(NexarSearch::request($query)['variables']));
    }

    /** @return list<string> the distributors met so far */
    public static function seen(): array
    {
        $seen = get_option(self::SEEN, []);

        return is_array($seen) ? array_values(array_filter($seen, 'is_string')) : [];
    }

    /** @param list<string> $names */
    private static function remember(array $names): void
    {
        $seen = self::seen();
        $next = NexarSearch::checklist([...$seen, ...$names]);

        if (count($next) !== count(NexarSearch::checklist($seen))) {
            update_option(self::SEEN, array_values(array_diff($next, NexarSearch::KNOWN)), false);
        }
    }

    private function token(): string
    {
        $pair  = $this->keys->values() ?? throw NexarApiError::noKey();
        $cache = 'taxnexar_t_' . md5($pair[0]);
        $token = get_transient($cache);

        if (is_string($token) && $token !== '') {
            return $token;
        }

        $form            = http_build_query(NexarSearch::tokenForm($pair[0], $pair[1]), '', '&');
        [$token, $lasts] = NexarSearch::token(self::decoded($this->transport->send(new HttpRequest('POST', NexarSearch::TOKEN, ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'], $form))));
        set_transient($cache, $token, $lasts - 60);

        return $token;
    }

    /** @return array<string, mixed> */
    private static function decoded(HttpResponse $response): array
    {
        $answer = $response->json();

        if ($answer === []) {
            throw NexarApiError::unreachable('HTTP ' . $response->status);
        }

        if ($response->status >= 400) {
            throw NexarApiError::refused(NexarSearch::errorText($answer) ?? 'HTTP ' . $response->status);
        }

        return $answer;
    }
}
