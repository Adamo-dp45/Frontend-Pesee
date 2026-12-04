<?php

namespace App\Tests\Domain;

use App\Domain\Helper\ApiHelper;
use App\Domain\Service\ApiClientService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/*
    - 'allUpTo()' lit tout le résultat comme 'all()', mais s'arrête à un plafond — et SURTOUT il dit
      qu'il s'est arrêté. C'est ce 'tronque' qui est testé ici : une liste coupée en silence est
      exactement le défaut qu'on corrige, et un écran qui totalise un morceau en croyant tenir le
      tout affiche un chiffre faux que rien ne signale.
*/
final class ApiHelperBorneTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $requetes = [];

    private function helper(int $total): ApiHelper
    {
        $api = $this->createStub(ApiClientService::class);
        $http = new MockHttpClient(function(string $methode, string $url) use ($total) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $this->requetes[] = $query;

            $taille = min((int) $query['itemsPerPage'], ApiHelper::PAGE_MAX); // Ce que fait l'API
            $debut = ((int) $query['page'] - 1) * $taille;
            $fin = min($debut + $taille, $total);

            return new JsonMockResponse([
                'member' => $fin > $debut ? array_map(static fn(int $i) => ['id' => $i], range($debut + 1, $fin)) : [],
                'totalItems' => $total,
            ]);
        });

        $api->method('request')->willReturnCallback(
            static fn(string $methode, string $endpoint, array $options) => $http->request($methode, 'http://api.test' . $endpoint, $options)
        );

        return new ApiHelper($api, $http, new ParameterBag());
    }

    public function testRendToutQuandLePlafondNEstPasAtteint(): void
    {
        $resultat = $this->helper(230)->allUpTo('/api/operations', 3000, ['site' => 3]);

        self::assertCount(230, $resultat['items']);
        self::assertSame(230, $resultat['total']);
        self::assertFalse($resultat['tronque']);
        self::assertCount(3, $this->requetes);
        self::assertSame('3', $this->requetes[2]['site']); // Les filtres suivent chaque page
    }

    public function testSArreteAuPlafondEtLeDit(): void
    {
        $resultat = $this->helper(230)->allUpTo('/api/operations', 150);

        self::assertCount(150, $resultat['items']);
        /* Le total reste celui de l'API : c'est l'écart avec ce qu'on a lu qui fait l'avertissement. */
        self::assertSame(230, $resultat['total']);
        self::assertTrue($resultat['tronque']);
        self::assertCount(2, $this->requetes); // On ne redemande pas une page de plus pour la jeter
    }

    public function testUnPlafondAtteintPileNeSeDitPasTronque(): void
    {
        $resultat = $this->helper(200)->allUpTo('/api/operations', 200);

        self::assertCount(200, $resultat['items']);
        self::assertFalse($resultat['tronque']);
    }

    public function testUneCollectionVideNeBouclePas(): void
    {
        $resultat = $this->helper(0)->allUpTo('/api/operations', 3000);

        self::assertSame([], $resultat['items']);
        self::assertFalse($resultat['tronque']);
        self::assertCount(1, $this->requetes);
    }
}
