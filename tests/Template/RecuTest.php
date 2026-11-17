<?php

namespace App\Tests\Template;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/*
    - Le reçu est le SEUL document que le planteur emporte. Il ne passe par aucun écran : on ne
      s'aperçoit de rien tant que personne ne regarde un PDF, et les polices sous-ensemblées de
      dompdf empêchent de relire le texte dans le fichier produit. D'où ces cas, qui rendent le
      gabarit hors dompdf et lisent ce qu'il écrit.

    - CE QU'ILS GARDENT, depuis le retrait de l'épargne : un versement n'est plus forcément adossé à
      une pesée. Le gabarit affichait « Pesée réglée : — » sur le papier remis à quelqu'un qui vient
      de reprendre son argent — une case vide à la place de ce qu'il a touché.

    - Et depuis le chèque : le numéro est la seule référence qui permette de rapprocher la ligne du
      relevé bancaire. Absent du reçu, le planteur et la banque n'ont plus de quoi désigner la même
      opération.

    - Mêmes réglages que l'application : 'strict_variables' à vrai, parce que c'est lui qui
      transforme une clé absente en erreur plutôt qu'en blanc.
*/
final class RecuTest extends TestCase
{
    private function rendre(array $paiement): string
    {
        $twig = new Environment(
            new FilesystemLoader(\dirname(__DIR__, 2) . '/templates'),
            ['strict_variables' => true, 'autoescape' => 'html']
        );

        $html = $twig->render('paiement/recu.html.twig', ['paiement' => $paiement]);

        /* La feuille de style part AVANT 'strip_tags', qui garderait son contenu : une règle CSS
           dans le texte ferait passer une assertion « ne contient pas » pour un échec, ou pire,
           une assertion « contient » pour un succès. */
        $corps = (string) preg_replace('#<(script|style)[^>]*>.*?</\1>#is', ' ', $html);

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($corps), ENT_QUOTES, 'UTF-8')));
    }

    /** La charge utile telle que l'API la rend, sur laquelle on greffe le cas à éprouver. */
    private function paiement(array $propre): array
    {
        return $propre + [
            'reference' => 'WP26111626031BB6',
            'montant' => 100_000,
            'montantproduit' => 100_000,
            'montanttransport' => 0,
            'statut' => 'REUSSI',
            'statutLibelle' => 'Réussi',
            'modeReglement' => 'ESPECES',
            'modeReglementLibelle' => 'Espèces',
            'numeroDestinataire' => null,
            'reseau' => null,
            'numeroCheque' => null,
            'operation' => null,
            'createdAt' => '2026-11-16T14:36:22+00:00',
            'confirmeAt' => '2026-11-16T14:36:22+00:00',
            'site' => ['libellesite' => 'Pont de Soubré', 'code' => 'SOF010'],
            'fournisseur' => ['nomComplet' => 'Kouame Yao'],
        ];
    }

    /*
        - Le cas du retrait : pas de pesée, et le reçu doit nommer ce qui a été servi. Un tiret
          laisserait le planteur avec un papier qui ne dit pas pourquoi on lui a remis 100 000 F.
    */
    public function testLeRecuDUnRetraitNommeSonObjetAuLieuDUnTiret(): void
    {
        $texte = $this->rendre($this->paiement(['operation' => null]));

        self::assertStringContainsString('Objet Retrait d\'épargne', $texte);
        self::assertStringNotContainsString('Pesée réglée', $texte, 'Un retrait n\'a aucune pesée à régler');
    }

    /* Le cas ordinaire ne doit pas avoir bougé : une pesée reste nommée par son ticket. */
    public function testLeRecuDUnVersementSurPeseePorteToujoursLeTicket(): void
    {
        $texte = $this->rendre($this->paiement(['operation' => ['id' => 19, 'numticket' => 'T-4505']]));

        self::assertStringContainsString('Pesée réglée T-4505', $texte);
        self::assertStringNotContainsString('Retrait d\'épargne', $texte);
    }

    /*
        - CE QUE LE VERSEMENT A RÉGLÉ, depuis que la récolte et le transport se règlent séparément.
          Un total seul ne dit plus au planteur ce qu'il vient de toucher : il lui faut la part
          qu'il a en main pour savoir ce qui lui reste dû sur l'autre.
    */
    public function testLeRecuDUnVersementSurPeseeVentileLesDeuxParts(): void
    {
        $texte = $this->rendre($this->paiement([
            'montant' => 107_500,
            'montantproduit' => 100_000,
            'montanttransport' => 7_500,
            'operation' => ['id' => 19, 'numticket' => 'T-4505'],
        ]));

        self::assertStringContainsString('Dont sur la récolte 100 000 F CFA', $texte);
        self::assertStringContainsString('Dont sur le transport 7 500 F CFA', $texte);
    }

    /* Une part à zéro ne s'imprime pas : ce zéro-là n'est pas un chiffre, c'est une absence. */
    public function testLeRecuNImprimePasUnePartAZero(): void
    {
        $texte = $this->rendre($this->paiement(['operation' => ['id' => 19, 'numticket' => 'T-4505']]));

        self::assertStringContainsString('Dont sur la récolte', $texte);
        self::assertStringNotContainsString('Dont sur le transport', $texte);
    }

    /* Sans le numéro, un chèque émis est indistinguable d'un autre sur le relevé de banque. */
    public function testLeRecuDUnChequePorteSonNumero(): void
    {
        $texte = $this->rendre($this->paiement([
            'modeReglement' => 'CHEQUE',
            'modeReglementLibelle' => 'Chèque',
            'numeroCheque' => 'CHQ-778899',
            'operation' => ['id' => 19, 'numticket' => 'T-4505'],
        ]));

        self::assertStringContainsString('Numéro du chèque CHQ-778899', $texte);
    }

    /*
        - La ligne ne s'invite pas quand il n'y a rien à montrer : « Numéro du chèque : — » sur un
          reçu d'espèces fait douter le planteur de ce qu'il vient de recevoir.
    */
    public function testUnRecuDEspecesNAnnonceNiNumeroNiCheque(): void
    {
        $texte = $this->rendre($this->paiement([]));

        self::assertStringNotContainsString('Numéro du chèque', $texte);
        self::assertStringNotContainsString('Numéro mobile money', $texte);
    }
}
