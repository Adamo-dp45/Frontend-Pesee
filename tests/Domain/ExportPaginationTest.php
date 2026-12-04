<?php

namespace App\Tests\Domain;

use App\Domain\Export\Etat;
use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\Periode;
use App\Domain\Service\ApiClientService;
use App\Domain\Service\ExportService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;

/*
    - MÊME PIÈGE QUE POUR LES LISTES DÉROULANTES, un cran plus grave. L'API plafonne une page à
      'PAGE_MAX' lignes et tronque en silence au-delà. L'export demandait 500 lignes par page, en
      recevait 100, et sortait de sa boucle sur « la page n'était pas pleine » — une comparaison de
      100 à 500, jamais vraie. Il s'arrêtait donc après la PREMIÈRE page.

    - Ce que ça donnait : un export filtré sur mille pesées rendait un fichier de cent lignes, sans
      un mot d'avertissement, et rien sur le fichier lui-même ne permettait de s'en apercevoir. Les
      colonnes de montants y sont : quelqu'un qui rapproche des chiffres travaillait sur un extrait
      en croyant tenir le tout.

    - Le cas ne regarde pas le PDF produit mais LES LIGNES RASSEMBLÉES, qui sont la seule chose en
      cause. Le gabarit est doublé pour les capturer sans faire tourner le rendu.
*/
final class ExportPaginationTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $requetes = [];

    /** @var list<array<string, mixed>> */
    private array $lignesRendues = [];

    public function testUnExportRassembleToutesLesPagesEtPasSeulementLaPremiere(): void
    {
        $this->exporter(total: 238);

        self::assertCount(238, $this->lignesRendues, 'L\'export doit porter toutes les pesées filtrées');
        self::assertCount(3, $this->requetes, '238 lignes à 100 par page : trois appels');
    }

    /*
        - LA TAILLE DEMANDÉE NE DÉPASSE JAMAIS CE QUE L'API ACCORDE. C'est la racine du défaut :
          demander davantage ne rend pas davantage, ça rend seulement une condition d'arrêt fausse.
    */
    public function testChaquePageEstDemandeeAuPlusALaTailleAutorisee(): void
    {
        $this->exporter(total: 238);

        foreach($this->requetes as $requete) {
            self::assertLessThanOrEqual(ApiHelper::PAGE_MAX, (int) $requete['itemsPerPage']);
        }
    }

    /*
        - UN TOTAL MULTIPLE EXACT DE LA PAGE NE REDEMANDE PAS UNE PAGE DE TROP. Sans le contrôle sur
          le total, la dernière page pleine ferait croire qu'il en reste une.
    */
    public function testUnTotalMultipleDeLaPageSArreteAuDernierElement(): void
    {
        $this->exporter(total: 200);

        self::assertCount(200, $this->lignesRendues);
        self::assertCount(2, $this->requetes);
    }

    public function testUnResultatVideNeBouclePas(): void
    {
        $this->exporter(total: 0);

        self::assertSame([], $this->lignesRendues);
        self::assertCount(1, $this->requetes);
    }

    /* ---- Le montage ----------------------------------------------------------------------- */

    private function exporter(int $total): void
    {
        $service = new ExportService($this->helper($total), $this->gabarit());

        /* 'Periode' ne se construit que depuis une requête : c'est son seul point d'entrée. */
        $service->pdf(Etat::pesees(), ['statut' => 'TERMINEE'], Periode::depuis(new Request(['du' => '2026-11-01', 'au' => '2026-11-30'])));
    }

    /* Le gabarit ne rend rien d'utile : il sert à CAPTURER les lignes que l'export lui passe. */
    private function gabarit(): Environment
    {
        $twig = $this->createStub(Environment::class);

        $twig->method('render')->willReturnCallback(function(string $nom, array $contexte = []): string {
            /*
                - LES LIGNES VIVENT DANS LES SECTIONS depuis que l'impression sait grouper : un
                  document sans groupeur en a UNE, sans titre. On les remet à plat ici, parce que
                  ce cas ne regarde pas le groupage mais le NOMBRE de lignes rassemblées.
            */
            $this->lignesRendues = array_merge(...array_map(
                static fn(array $section): array => $section['lignes'],
                $contexte['sections'] ?? [['lignes' => []]]
            ));

            return '<p>sans importance</p>';
        });

        return $twig;
    }

    /* Une API qui se comporte comme la vraie : elle PLAFONNE la taille de page sans le dire. */
    private function helper(int $total): ApiHelper
    {
        $api = $this->createStub(ApiClientService::class);

        $http = new MockHttpClient(function(string $methode, string $url) use ($total) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $this->requetes[] = $query;

            $taille = min((int) $query['itemsPerPage'], ApiHelper::PAGE_MAX);
            $debut = ((int) $query['page'] - 1) * $taille;
            $fin = min($debut + $taille, $total);

            return new JsonMockResponse([
                'member' => $fin > $debut
                    ? array_map(static fn(int $i) => ['id' => $i, 'numticket' => 'T-' . $i], range($debut + 1, $fin))
                    : [],
                'totalItems' => $total,
            ]);
        });

        $api->method('request')->willReturnCallback(
            static fn(string $methode, string $endpoint, array $options) => $http->request($methode, 'http://api.test' . $endpoint, $options)
        );

        return new ApiHelper($api, $http, new ParameterBag());
    }
}
