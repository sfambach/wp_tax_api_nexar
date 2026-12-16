<?php declare(strict_types=1);

namespace TaxApiNexar\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxApiNexar\Core\NexarApiError;
use TaxApiNexar\Core\NexarSearch;

/** The fixture follows the supSearch schema of Nexar's supply API (synthetic, cut to the fields the module reads). */
final class NexarSearchTest extends TestCase
{
    public function testTheRequestAsksFewPartsForGermanyInEuro(): void
    {
        $request = NexarSearch::request('  LM317 TO-220 ');

        self::assertSame(['q' => 'LM317 TO-220', 'country' => 'DE', 'currency' => 'EUR', 'limit' => 3], $request['variables']);
        self::assertStringContainsString('supSearch(q: $q', $request['query']);
        self::assertStringContainsString('sellers(authorizedOnly: true)', $request['query']);

        $this->expectException(NexarApiError::class);
        NexarSearch::request(' ');
    }

    public function testTheTokenFormAsksForTheSupplyScope(): void
    {
        self::assertSame(['grant_type' => 'client_credentials', 'client_id' => 'id', 'client_secret' => 's', 'scope' => 'supply.domain'], NexarSearch::tokenForm('id', 's'));
    }

    public function testEveryDistributorOfferIsAnOfferUnderTheDistributorsName(): void
    {
        $offers = NexarSearch::offers($this->fixture());

        self::assertSame(['Mouser', 'DigiKey', 'Farnell'], array_column($offers, 'merchant'));
        self::assertSame(['512-BC547CTA', 'onsemi', 'BC547CTA', 15230, 'EUR', 1, 1, 'Nexar'], [$offers[0]['number'], $offers[0]['maker'], $offers[0]['maker_number'], $offers[0]['stock'], $offers[0]['currency'], $offers[0]['min'], $offers[0]['mult'], $offers[0]['via']]);
        self::assertSame('Trans GP BJT NPN 45V 0.1A TO-92 (Ammo Pack)', $offers[0]['description']);
    }

    public function testTheBreaksGoOutRawSortedInTheAskedCurrencyElseTheQuotedOne(): void
    {
        $offers = NexarSearch::offers($this->fixture());

        // Mouser quotes EUR and USD: the euro breaks, sorted by quantity, untouched.
        self::assertSame([[1, 0.17], [10, 0.081], [100, 0.042]], $offers[0]['breaks']);
        // DigiKey quotes only USD: the dollar breaks, the modeller converts.
        self::assertSame([[[1, 0.21], [10, 0.137]], 'USD', 1], [$offers[1]['breaks'], $offers[1]['currency'], $offers[1]['mult']]);
        self::assertSame([[[5, '0.196']], 5, 5, 0], [$offers[2]['breaks'], $offers[2]['min'], $offers[2]['mult'], $offers[2]['stock']]);
    }

    public function testAnOfferIsNotRepeatedAndASwitchedOffDistributorIsLeftOut(): void
    {
        self::assertCount(1, array_filter(NexarSearch::offers($this->fixture()), static fn (array $o): bool => $o['number'] === 'BC547CTACT-ND'));
        self::assertSame(['DigiKey', 'Farnell'], array_column(NexarSearch::offers($this->fixture(), NexarSearch::OFF), 'merchant'));
        self::assertSame(['Farnell'], array_column(NexarSearch::offers($this->fixture(), ['mouser', ' DigiKey ']), 'merchant'));
    }

    public function testMouserIsOffFromTheStart(): void
    {
        self::assertSame(['Mouser'], NexarSearch::OFF);
        self::assertContains('Mouser', NexarSearch::KNOWN);
    }

    public function testTheChecklistHoldsTheKnownAndTheSeenDistributorsOnce(): void
    {
        $seen = NexarSearch::sellers($this->fixture());

        self::assertSame(['Mouser', 'DigiKey', 'Farnell'], $seen);

        $list = NexarSearch::checklist([...$seen, 'Rochester', 'digikey', ' ']);

        self::assertSame(count(NexarSearch::KNOWN) + 1, count($list));
        self::assertContains('Rochester', $list);
        self::assertSame($list, NexarSearch::checklist($list));
    }

    public function testNexarsSpellingBecomesTheRegisterName(): void
    {
        self::assertSame(['DigiKey', 'Mouser', 'TME', 'Rutronik'], [NexarSearch::merchant('Digi-Key'), NexarSearch::merchant('Mouser Electronics'), NexarSearch::merchant('TME'), NexarSearch::merchant(' Rutronik ')]);
    }

    public function testAGraphqlErrorIsARefusal(): void
    {
        $this->expectExceptionMessage('refused: Monthly part limit reached');
        NexarSearch::offers(['data' => null, 'errors' => [['message' => 'Monthly part limit reached']]]);
    }

    public function testABomMatchAsksEachNumberOnceUnderItsOwnReference(): void
    {
        $request = NexarSearch::matchRequest([' BC547C ', 'LM317T', 'BC547C', '', ...array_map(static fn (int $i): string => 'R' . $i, range(1, 30))]);

        self::assertSame('TaxmodMatch', $request['operationName']);
        self::assertStringContainsString('supMultiMatch(queries: $queries', $request['query']);
        self::assertStringContainsString('fragment TaxmodPart on SupPart', $request['query']);
        self::assertCount(NexarSearch::BATCH, $request['variables']['queries']);
        self::assertSame(['mpnOrSku' => 'BC547C', 'limit' => 3, 'reference' => 'BC547C'], $request['variables']['queries'][0]);
        self::assertSame('LM317T', $request['variables']['queries'][1]['mpnOrSku']);

        $this->expectException(NexarApiError::class);
        NexarSearch::matchRequest([' ']);
    }

    public function testABomAnswerSplitsIntoSingleSearchAnswers(): void
    {
        $part    = $this->fixture()['data']['supSearch']['results'][0]['part'];
        $answers = NexarSearch::matchAnswers(['data' => ['supMultiMatch' => [
            ['reference' => 'BC547C', 'error' => null, 'parts' => [$part]],
            ['reference' => 'XYZ123', 'error' => null, 'parts' => []],
            ['reference' => 'BAD', 'error' => 'invalid query', 'parts' => []],
        ]]]);

        self::assertSame(['BC547C', 'XYZ123'], array_keys($answers));
        self::assertSame(['Mouser', 'DigiKey', 'Farnell'], array_column(NexarSearch::offers($answers['BC547C']), 'merchant'));
        self::assertSame([], NexarSearch::offers($answers['XYZ123']));

        $this->expectExceptionMessage('refused: Monthly part limit reached');
        NexarSearch::matchAnswers(['data' => null, 'errors' => [['message' => 'Monthly part limit reached']]]);
    }

    public function testTheTokenAndItsLifetime(): void
    {
        self::assertSame(['abc', 86400], NexarSearch::token(['access_token' => 'abc', 'expires_in' => 86400, 'token_type' => 'Bearer']));

        $this->expectExceptionMessage('refused: invalid_client');
        NexarSearch::token(['error' => 'invalid_client']);
    }

    /** @return array<string, mixed> */
    private function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/search-bc547c.json'), true);
    }
}
