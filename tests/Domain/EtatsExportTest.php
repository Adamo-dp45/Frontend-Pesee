<?php

namespace App\Tests\Domain;

use App\Domain\Export\Etat;
use PHPUnit\Framework\TestCase;

/*
    - CE QUE LES TROIS ÉTATS IMPRIMENT, et surtout ce qu'ils n'additionnent pas. Un pied de
      document qui tombe faux ne lève rien : il affiche un nombre plausible, signé par
      l'entreprise, et personne ne peut le recouper depuis le document lui-même.

    - Les cas retenus sont ceux où une ligne ressemble à une autre sans en être une : le retrait
      d'épargne qui n'a pas de pesée, l'écriture de l'entreprise qui n'a pas de poste, le
      versement en vol qui a quitté la caisse sans être acquis.
*/
final class EtatsExportTest extends TestCase
{
    /* ---- Les versements -------------------------------------------------------------------- */

    /*
        - TROIS FAMILLES, TROIS TOTAUX. Les confondre ferait annoncer comme versé un argent
          revenu en caisse, ou manquer celui qui est parti sans réponse de la passerelle.
    */
    public function testLesTroisFamillesDeVersementsNeSAdditionnentPas(): void
    {
        $etat = Etat::versements();

        $totaux = $this->parLibelle(($etat->totaux)([
            ['montant' => 1000, 'montantproduit' => 1000, 'montanttransport' => 0, 'statut' => 'REUSSI'],
            ['montant' => 500, 'montantproduit' => 300, 'montanttransport' => 200, 'statut' => 'REUSSI'],
            ['montant' => 400, 'montantproduit' => 400, 'montanttransport' => 0, 'statut' => 'ENVOYE'],
            ['montant' => 300, 'montantproduit' => 300, 'montanttransport' => 0, 'statut' => 'EN_ATTENTE'],
            ['montant' => 200, 'montantproduit' => 200, 'montanttransport' => 0, 'statut' => 'ECHOUE'],
            ['montant' => 100, 'montantproduit' => 100, 'montanttransport' => 0, 'statut' => 'ANNULE'],
        ]));

        self::assertSame('1 500 F', $totaux['Versé (confirmé)'], 'Seul le confirmé a changé de main');
        self::assertSame('700 F', $totaux['Transfert en cours'], 'Parti de la caisse, sans réponse de la passerelle');
        self::assertSame('300 F', $totaux['Remboursé'], 'Échoué ET annulé : la caisse a retrouvé son argent');
        self::assertSame('6', $totaux['Versements'], 'Le compte porte sur toutes les lignes du document');
    }

    /*
        - UN RETRAIT D'ÉPARGNE N'A PAS DE PESÉE. La case du ticket reste vide — c'est ce qui le
          distingue d'un versement sur récolte — mais il sort bien de la caisse.
    */
    public function testUnRetraitDEpargneSortSansNumeroDeTicket(): void
    {
        $etat = Etat::versements();
        $retrait = ['montant' => 800, 'montantproduit' => 800, 'montanttransport' => 0, 'statut' => 'REUSSI'];

        self::assertNull(($etat->valeur)($retrait, 'numticket'));
        self::assertSame('800 F', $this->parLibelle(($etat->totaux)([$retrait]))['Versé (confirmé)']);
    }

    public function testLesDeuxPartsDUnVersementSontLuesSeparement(): void
    {
        $etat = Etat::versements();
        $totaux = $this->parLibelle(($etat->totaux)([
            ['montant' => 500, 'montantproduit' => 300, 'montanttransport' => 200, 'statut' => 'REUSSI'],
        ]));

        self::assertSame('300 F', $totaux['Dont récolte']);
        self::assertSame('200 F', $totaux['Dont transport']);
    }

    /* ---- Les caisses ----------------------------------------------------------------------- */

    /*
        - LE MONTANT D'UN MOUVEMENT EST TOUJOURS POSITIF : c'est le sens qui porte la direction.
          Les sommer sans distinguer donnerait un nombre qui n'est ni un flux ni un solde.
    */
    public function testEntreesEtSortiesNeSeMelangentPas(): void
    {
        $etat = Etat::caisses();

        $totaux = $this->parLibelle(($etat->totaux)([
            ['montant' => 1000, 'sens' => 'CREDIT'],
            ['montant' => 500, 'sens' => 'CREDIT'],
            ['montant' => 300, 'sens' => 'DEBIT'],
        ]));

        self::assertSame('1 500 F', $totaux['Entrées']);
        self::assertSame('300 F', $totaux['Sorties']);
        self::assertSame('1 200 F', $totaux['Variation']);
    }

    /*
        - UNE ÉCRITURE DE L'ENTREPRISE N'A PAS DE POSTE. La case reste vide : y lire un tiret est
          exact, y lire un nom de poste serait faux.
    */
    public function testUneEcritureDeLEntrepriseNaPasDePonBascule(): void
    {
        $etat = Etat::caisses();
        $ecriture = ['compte' => 'ENTREPRISE', 'site' => null, 'sens' => 'DEBIT', 'montant' => 100];

        self::assertNull(($etat->valeur)($ecriture, 'site'));
        self::assertSame('Entreprise', ($etat->valeur)($ecriture, 'compte'));

        /*
            - LE SENS SE LIT DANS LA COLONNE REMPLIE, depuis que le grand livre en porte deux. Une
              seule des deux l'est, et l'autre reste NULLE — un zéro se lirait « on a fait entrer
              zéro franc ». C'est donc la paire qu'on affirme, et non un libellé de sens.
        */
        self::assertNull(($etat->valeur)($ecriture, 'entree'));
        self::assertSame(100, ($etat->valeur)($ecriture, 'sortie'));
    }

    /* ---- Les pesées ------------------------------------------------------------------------ */

    /*
        - LE RESTE À PAYER AJOUTE LE TRANSPORT ET RETRANCHE LA RETENUE. Les deux ont manqué, chacun
          son tour : le document annonçait alors autre chose que ce que le guichet allait sortir.
    */
    public function testLeResteAPayerTientLeTransportEtLaRetenue(): void
    {
        $etat = Etat::pesees();

        $totaux = $this->parLibelle(($etat->totaux)([
            ['poidsnet' => 1000, 'montantdu' => 10000, 'montanttransport' => 2000, 'retenue' => 3000, 'montantpaye' => 1000],
        ]));

        self::assertSame('8 000 F', $totaux['Reste à payer'], '10 000 + 2 000 − 3 000 − 1 000');
        self::assertSame('10 000 F', $totaux['Montant dû'], 'La récolte seule, jamais gonflée du transport');
    }

    /* Un trop-perçu ne devient pas une dette du planteur : le reste se borne à zéro. */
    public function testUnTropPercuNeDevientPasUneDette(): void
    {
        $etat = Etat::pesees();

        $totaux = $this->parLibelle(($etat->totaux)([
            ['poidsnet' => 100, 'montantdu' => 1000, 'montanttransport' => 0, 'retenue' => 0, 'montantpaye' => 1500],
        ]));

        self::assertSame('0 F', $totaux['Reste à payer']);
    }

    /**
     * @param list<array{libelle: string, valeur: string}> $totaux
     *
     * @return array<string, string>
     */
    private function parLibelle(array $totaux): array
    {
        return array_column($totaux, 'valeur', 'libelle');
    }
}
