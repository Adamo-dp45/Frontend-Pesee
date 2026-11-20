<?php

namespace App\Tests\Domain;

use App\Domain\Helper\ApiHelper;
use App\Domain\Service\ApiClientService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/*
    - L'API plafonne une page à 100 lignes et TRONQUE en silence au-delà : les listes déroulantes
      demandaient 200 planteurs et n'en recevaient que 100, sans la moindre erreur. 'all()' doit donc
      rendre la collection ENTIÈRE, et demander chaque page au plus à la taille autorisée.
*/
final class ApiHelperAllTest extends TestCase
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
                'member' => $fin > $debut ? array_map(static fn(int $i) => ['id' => $i], range($debut + 1, $fin)) : [], // range(1, 0) rendrait [1, 0]
                'totalItems' => $total,
            ]);
        });

        $api->method('request')->willReturnCallback(
            static fn(string $methode, string $endpoint, array $options) => $http->request($methode, 'http://api.test' . $endpoint, $options)
        );

        return new ApiHelper($api, $http, new ParameterBag());
    }

    public function testRendLaCollectionEntiereAuDelaDUnePage(): void
    {
        $items = $this->helper(230)->all('/api/fournisseurs', ['site' => 3]);

        self::assertCount(230, $items);
        self::assertSame(230, $items[229]['id']);
        self::assertCount(3, $this->requetes);
        self::assertSame('3', $this->requetes[2]['site']); // Les filtres suivent chaque page
    }

    public function testUneCollectionVideNeBouclePas(): void
    {
        self::assertSame([], $this->helper(0)->all('/api/fournisseurs'));
        self::assertCount(1, $this->requetes);
    }

    public function testUnTotalMultipleDeLaPageSArreteAuDernierElement(): void
    {
        self::assertCount(200, $this->helper(200)->all('/api/fournisseurs'));
        self::assertCount(2, $this->requetes);
    }
}
