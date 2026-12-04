<?php

namespace App\Tests\Domain;

use App\Domain\Bilan\GroupementPesees;
use PHPUnit\Framework\TestCase;

/*
    - CE QUI EST TESTÉ ICI, ce sont les CHIFFRES DES EN-TÊTES. Un accordéon mal rangé se voit à
      l'œil ; un total de mois faux, non — il a l'air d'un total. Et c'est précisément le piège que
      cette vue devait éviter : un agrégat ne se recompose jamais depuis les pages d'une collection.

    - Le second sujet est 'tronque'. Une liste coupée qui se tait est pire qu'une liste vide : ses
      totaux paraissent complets.
*/
final class GroupementPeseesTest extends TestCase
{
    /**
     * @param array<string, mixed> $champs
     *
     * @return array<string, mixed>
     */
    private function pesee(array $champs): array
    {
        return $champs + [
            'id' => 1,
            'url' => '/pesee/1',
            'peseeAt1' => '2026-11-10 08:00:00',
            'peseeAt2' => '2026-11-10 09:00:00',
            'numticket' => 'T-1',
            'codepesee' => 'P-1',
            'statut' => 'TERMINEE',
            'site' => ['libellesite' => 'Pont de Soubré'],
            'produit' => ['libelle' => 'Cacao'],
            'fournisseur' => ['id' => 7, 'nomComplet' => 'Kouamé Yao'],
            'poidsnet' => 1000,
            'montantdu' => 500000,
            'montanttransport' => 10000,
            'resteapayerproduit' => 0,
            'resteapayertransport' => 0,
        ];
    }

    public function testLesTotauxDUnMoisSommentTousSesPlanteurs(): void
    {
        $arbre = GroupementPesees::depuis([
            $this->pesee(['id' => 1, 'poidsnet' => 1000, 'montantdu' => 500000, 'montanttransport' => 10000, 'resteapayerproduit' => 500000]),
            $this->pesee(['id' => 2, 'poidsnet' => 2000, 'montantdu' => 900000, 'montanttransport' => 0, 'resteapayertransport' => 0,
                'fournisseur' => ['id' => 9, 'nomComplet' => 'Bamba Sekou']]),
        ], 2);

        self::assertCount(1, $arbre['mois']);

        $mois = $arbre['mois'][0];
        self::assertSame('Novembre 2026', $mois['libelle']);
        self::assertSame(2, $mois['nb']);
        self::assertSame(3000, $mois['net']);
        self::assertSame(1400000, $mois['recolte']);
        self::assertSame(10000, $mois['transport']);
        self::assertSame(500000, $mois['reste']);

        /* Rangés par NOM : c'est lui qu'on cherche des yeux dans une liste pliée. */
        self::assertSame(['Bamba Sekou', 'Kouamé Yao'], array_column($mois['planteurs'], 'nom'));
    }

    public function testLeMoisLePlusRecentVientEnPremier(): void
    {
        $arbre = GroupementPesees::depuis([
            $this->pesee(['id' => 1, 'peseeAt2' => '2026-10-02 09:00:00']),
            $this->pesee(['id' => 2, 'peseeAt2' => '2026-12-02 09:00:00']),
            $this->pesee(['id' => 3, 'peseeAt2' => '2026-11-02 09:00:00']),
        ], 3);

        self::assertSame(
            ['Décembre 2026', 'Novembre 2026', 'Octobre 2026'],
            array_column($arbre['mois'], 'libelle')
        );
    }

    public function testChezUnPlanteurLesPeseesVontDeLaPlusAncienneALaPlusRecente(): void
    {
        $arbre = GroupementPesees::depuis([
            $this->pesee(['id' => 3, 'peseeAt2' => '2026-11-20 09:00:00']),
            $this->pesee(['id' => 1, 'peseeAt2' => '2026-11-02 09:00:00']),
            $this->pesee(['id' => 2, 'peseeAt2' => '2026-11-11 09:00:00']),
        ], 3);

        self::assertSame([1, 2, 3], array_column($arbre['mois'][0]['planteurs'][0]['pesees'], 'id'));
    }

    /*
        - UN CAMION ENCORE SUR LE PONT n'a pas de date de sortie. Rangé dessus, il tomberait dans un
          mois qui n'existe pas — et depuis que le bilan n'impose plus de période, il y figure.
    */
    public function testUnePeseeEnCoursEstRangeeSurSaDateDEntree(): void
    {
        $arbre = GroupementPesees::depuis([
            $this->pesee(['id' => 1, 'statut' => 'EN_COURS', 'peseeAt1' => '2026-12-04 07:30:00', 'peseeAt2' => null,
                'poidsnet' => null, 'montantdu' => null, 'montanttransport' => null]),
        ], 1);

        self::assertSame('Décembre 2026', $arbre['mois'][0]['libelle']);
        self::assertTrue($arbre['mois'][0]['planteurs'][0]['pesees'][0]['encours']);
        self::assertSame(0, $arbre['mois'][0]['net']);
    }

    public function testUnePeseeSansPlanteurGardeSonPropreGroupe(): void
    {
        $arbre = GroupementPesees::depuis([
            $this->pesee(['id' => 1, 'fournisseur' => null]),
        ], 1);

        self::assertSame('Planteur non renseigné', $arbre['mois'][0]['planteurs'][0]['nom']);
    }

    public function testLaCoupureSeDit(): void
    {
        $complet = GroupementPesees::depuis([$this->pesee(['id' => 1])], 1);
        $coupe = GroupementPesees::depuis([$this->pesee(['id' => 1])], 4821);

        self::assertFalse($complet['tronque']);

        self::assertTrue($coupe['tronque']);
        self::assertSame(4821, $coupe['total']);   // Ce que le filtre ramène vraiment
        self::assertSame(1, $coupe['groupees']);   // Ce qu'on a pu lire
    }

    public function testUnResultatVideNeFabriquePasDeMois(): void
    {
        self::assertSame([], GroupementPesees::depuis([], 0)['mois']);
    }
}
