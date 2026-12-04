<?php

namespace App\Controller;

use App\Domain\Bilan\GroupementPesees;
use App\Domain\Builder\TableQueryBuilder;
use App\Domain\Export\Etat;
use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\Periode;
use App\Domain\Helper\TableHelper;
use App\Domain\Service\ExportService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/*
    - La page Bilan : la liste filtrable des pesées, et ses exports.

    - Les filtres reprennent ceux de l'écran « BILAN STANDARD » du logiciel de pesée, pour que les
      utilisateurs retrouvent ce qu'ils connaissent. S'y ajoutent le pont bascule, le produit et le
      planteur, qui n'existent pas comme filtres côté poste — chacun n'y voit que sa barrière.

    - L'état de la page vit dans l'URL, pas dans du JavaScript : un filtre appliqué se partage par
      copier-coller, se met en favori, et le bouton retour du navigateur fonctionne.
*/
#[Route('/bilan', name: 'bilan.')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class BilanController extends GestionController
{
    /*
        - Liste blanche des tris, calquée sur l'`OrderFilter` de la ressource. Laisser passer un tri inconnu ferait répondre l'API en erreur, ou pire, l'ignorerait en laissant croire au classement demandé.
    */
    private const TRIS = ['peseeAt2', 'poidsnet', 'montantdu', 'numticket'];

    /*
        - 'clé du formulaire' => 'filtre de l'API'. Les sept premiers sont les champs libres de l'écran « BILAN STANDARD », dans l'ordre où ils y figurent.
        - 'vehicule' s'appelle 'immatriculation' côté API : c'est le nom de la colonne. La table de correspondance porte la traduction, il n'y a nulle part ailleurs à y penser.
    */
    private const FILTRES = [
        'recherche' => 'numticket', // Le geste le plus courant : l'opérateur a le ticket papier en main et tape son numéro
        'mouvement' => 'mouvement',
        'destination' => 'destination',
        'provenance' => 'provenance',
        'client' => 'client',
        'transporteur' => 'transporteur',
        'chauffeur' => 'chauffeur',
        'vehicule' => 'immatriculation',
        'site' => 'site',
        'produit' => 'produit',
        'fournisseur' => 'fournisseur',
        'statutReglement' => 'statutReglement',
    ];

    /*
        - LES DEUX BILANS D'ARGENT ont leurs propres listes, et c'est voulu : un versement n'a ni
          ticket ni pont de pesée, un mouvement de caisse n'a même pas de planteur. Partager les
          constantes des pesées aurait envoyé à l'API des filtres qu'elle ignore en silence — et un
          filtre ignoré rend une liste entière là où l'écran promet une sélection.
    */
    private const TRIS_VERSEMENTS = ['createdAt', 'montant'];

    private const FILTRES_VERSEMENTS = [
        'recherche' => 'reference', // C'est elle qu'on relit sur un reçu
        'statut' => 'statut',
        'mode' => 'modeReglement',
        'site' => 'site',
        'fournisseur' => 'fournisseur',
    ];

    private const TRIS_CAISSES = ['createdAt', 'montant'];

    /* 'mouvement' et non 'sens' : ce dernier porte déjà le sens du TRI, et les confondre vide la liste. */
    private const FILTRES_CAISSES = [
        'compte' => 'compte',
        'caisse' => 'caisse',
        'mouvement' => 'sens',
        'type' => 'type',
        'site' => 'site',
    ];

    public function __construct(
        private readonly ApiHelper $api,
        private readonly TableHelper $table,
        private readonly TableQueryBuilder $tableQuery,
        private readonly ExportService $export
    )
    {
    }

    /*
        - DEUX DISPOSITIONS POUR LA MÊME LISTE : à plat, ou pliée par mois puis par planteur. Le
          choix vit dans l'URL comme les filtres — un écran groupé se partage tel quel, et le
          bouton retour le défait.
    */
    private const VUE_GROUPEE = 'groupe';

    #[Route('', name: 'index', methods: ['GET'])]
    #[IsGranted('OPERATION_VOIR')]
    public function index(Request $request): Response
    {
        /*
            - AUCUNE PÉRIODE N'EST POSÉE D'OFFICE SUR CET ÉCRAN, et c'est la correction du
              04/12/2026. Le mois en cours s'y imposait tout seul : une pesée d'un autre mois
              devenait introuvable, et l'écran n'était pas vide, il était INCOMPLET — ce qui ne se
              voit pas. Les deux champs de dates de l'en-tête restent là pour qui veut resserrer.
            - Les trois autres bilans gardent le mois en cours : on y regarde de l'ARGENT qui a
              bougé, et « tout depuis le début » n'y est la question de personne.
        */
        $periode = Periode::libre($request);
        $vue = $request->query->get('vue') === self::VUE_GROUPEE ? self::VUE_GROUPEE : 'liste';

        $commun = [
            'periode' => $periode,
            'vue' => $vue,
            // Les totaux ne portent QUE la période : un agrégat filtré ligne à ligne ne serait plus un total
            'production' => $this->api->item('/api/stats/production', $periode->versParametres()),
            'referentiels' => $this->api->item('/api/stats/referentiels'),
            'sites' => $this->options($this->api->all('/api/sites'), 'libellesite'),
            /*
                - Les deux référentiels qui manquaient aux listes déroulantes. Le contrôleur relayait
                  déjà 'produit' et 'fournisseur' à l'API, mais aucun écran ne les proposait : le
                  filtre existait et restait inatteignable.

                - 'all()' et non 'collection()' : l'API plafonne une page à cent lignes et tronque en
                  SILENCE au-delà. Le cent unième planteur manquerait à la liste sans qu'aucune
                  erreur ne le dise, et le filtrer deviendrait impossible depuis cet écran.
            */
            'produits' => $this->options($this->api->all('/api/produits'), 'libelle'),
            'planteurs' => $this->options($this->api->all('/api/fournisseurs'), 'nomAvecCode'),
            'payable' => $this->isGranted('PAIEMENT_PAYER'),
        ];

        /*
            - LA VUE GROUPÉE NE PAGINE PAS : ce sont ses mois qui tiennent ce rôle, et ses en-têtes
              portent des totaux qu'une page ne saurait pas calculer. Elle ne reçoit donc ni
              'items', ni 'meta', ni 'sortMeta' — les lui envoyer vides laisserait croire à une
              liste de zéro ligne.
        */
        if($vue === self::VUE_GROUPEE) {
            return $this->render('bilan/index.html.twig', $commun + [
                'queryParams' => $request->query->all(),
                'groupe' => $this->arbre($request, $periode),
            ]);
        }

        /*
            - La période passe en filtre FIXE : elle est calculée par le contrôleur, pas relayée depuis l'URL, et elle ne doit pas pouvoir être écrasée par un paramètre inattendu.
        */
        $donnees = $this->table->handleRelated(
            '/api/operations',
            $request->query->all(),
            $this->bornes($periode),
            self::FILTRES,
            self::TRIS
        );

        $donnees['items'] = array_map($this->avecUrls(...), $donnees['items']);

        return $this->render('bilan/index.html.twig', $donnees + $commun + ['groupe' => null]);
    }

    /*
        - L'ARBRE MOIS → PLANTEUR, LU SUR TOUT LE RÉSULTAT FILTRÉ. Ses en-têtes portent des totaux :
          « Décembre 2026 — 128 pesées » calculé sur les vingt-cinq lignes d'une page serait faux, et
          un planteur se retrouverait coupé en deux d'une page à l'autre. C'est la repagination que
          font déjà les exports, bornée et qui DIT où elle s'arrête.

        - L'ORDRE EST IMPOSÉ ET REMPLACE CELUI DE L'URL : les plus récentes d'abord, pour qu'une
          coupure, s'il y en a une, tombe sur les plus anciennes. Un tri par colonne n'a plus de
          sens une fois l'arbre rangé par mois puis par planteur — l'écran groupé n'affiche donc
          aucune flèche, plutôt que d'en afficher une qui ne trierait qu'à l'intérieur d'un groupe.

        @return array<string, mixed>
    */
    private function arbre(Request $request, Periode $periode): array
    {
        $parametres = $this->requete($request, $periode);
        unset($parametres['page'], $parametres['itemsPerPage']);
        $parametres['order'] = ['peseeAt2' => 'desc'];

        $resultat = $this->api->allUpTo('/api/operations', GroupementPesees::LIGNES_MAX, $parametres);

        return GroupementPesees::depuis(array_map($this->avecUrls(...), $resultat['items']), $resultat['total']);
    }

    /*
        - Chaque ligne porte ses URL, composées ici. React n'en fabrique aucune, et c'est le
          contrôleur qui décide si une pesée est payable : terminée et non soldée. Une pesée en
          cours n'a rien à régler, elle n'a pas encore de poids net.

        - 'resteapayer' vient de l'API, et c'est tout l'intérêt : il tient compte du transport, de
          la retenue et de ce qui est déjà versé sur CHAQUE part. La formule d'avant — « dû moins
          payé » — ignorait les trois : une pesée dont la seule récolte était soldée perdait son
          lien « Verser » alors que son transport restait dû.

        @param array<string, mixed> $pesee

        @return array<string, mixed>
    */
    private function avecUrls(array $pesee): array
    {
        $reste = (int) ($pesee['resteapayer'] ?? 0);

        return $pesee + [
            'url' => $this->generateUrl('pesee.voir', ['id' => $pesee['id']]),
            'urlPaiement' => ($pesee['statut'] ?? '') === 'TERMINEE' && $reste > 0
                ? $this->generateUrl('paiement.new', ['operation' => $pesee['id']])
                : null,
        ];
    }

    /*
        - Exports SERVEUR, et c'est le point important : ils repaginent l'API pour sortir l'intégralité du résultat filtré. L'ancien code exportait en lisant le tableau HTML affiché, donc uniquement la page en cours — un bilan de trois mille pesées produisait un fichier de vingt-cinq lignes.
        - Ils reçoivent les MÊMES paramètres que la liste, construits par le même code : un export ne peut pas diverger de ce qui est à l'écran.
    */
    #[Route('/export.xlsx', name: 'export_excel', methods: ['GET'])]
    #[IsGranted('OPERATION_VOIR')]
    public function exportExcel(Request $request): Response
    {
        /* 'libre()' comme la liste : un export qui imposerait le mois en cours ne sortirait pas ce qui est à l'écran. */
        $periode = Periode::libre($request);

        return $this->export->excel(Etat::pesees(), $this->requete($request, $periode), $periode);
    }

    /*
        - UN SEUL ÉTAT IMPRIMÉ, et il est valorisé. Le poste en propose deux — « Imprimer » et
          « Imprimer avec gain » — et le web les avait repris tels quels, avec un paramètre 'gain'
          dans l'URL. Deux boutons côte à côte dont l'un est un sous-ensemble de l'autre posent une
          question à laquelle personne n'a de raison de répondre, et le document sans montants ne
          servait aucun usage que l'export Excel ne couvre déjà.
    */
    #[Route('/export.pdf', name: 'export_pdf', methods: ['GET'])]
    #[IsGranted('OPERATION_VOIR')]
    public function exportPdf(Request $request): Response
    {
        $periode = Periode::libre($request);

        return $this->export->pdf(Etat::pesees(), $this->requete($request, $periode), $periode);
    }

    /** Les paramètres d'API du résultat filtré, identiques à ceux de la liste. */
    private function requete(Request $request, Periode $periode): array
    {
        return $this->tableQuery->buildParams($request->query->all(), self::FILTRES, self::TRIS) + $this->bornes($periode);
    }

    /*
        - Les bornes couvrent la journée entière, comme le fait l'écran « Bilan standard » du poste.
        - UNE BORNE ABSENTE NE S'ENVOIE PAS. Depuis que cet écran n'impose plus de période, elle
          peut manquer — et une date vide ne serait pas lue comme « pas de limite » mais comme une
          borne à part entière, qui viderait la liste.

        @return array<string, string>
    */
    private function bornes(Periode $periode): array
    {
        return array_filter([
            'peseeAt2[after]' => $periode->du,
            'peseeAt2[before]' => $periode->au !== null ? $periode->au . ' 23:59:59' : null,
        ], static fn(?string $borne): bool => $borne !== null);
    }

    /*
        - LE BILAN DES VERSEMENTS. Ce que le bilan des pesées ne dit pas : il montre ce qu'on DOIT,
          pas ce qui est SORTI. Les deux ne se recoupent pas — un retrait d'épargne sort de la
          caisse sans qu'aucune pesée ne le porte.

        - Les totaux viennent de l'API, agrégés par la base. Les recomposer en additionnant les
          lignes affichées donnerait un chiffre faux dès la cent-unième : une page est plafonnée,
          et la troncature est muette.
    */
    #[Route('/versements', name: 'versements', methods: ['GET'])]
    #[IsGranted('PAIEMENT_VOIR')]
    public function versements(Request $request): Response
    {
        $periode = Periode::depuis($request);

        $donnees = $this->table->handleRelated(
            '/api/paiements',
            $request->query->all(),
            $this->bornesCreation($periode),
            self::FILTRES_VERSEMENTS,
            self::TRIS_VERSEMENTS
        );

        /* Chaque ligne porte ses URL, composées ici : React n'en fabrique aucune, le routeur reste la seule source des chemins. */
        $donnees['items'] = array_map(fn(array $paiement): array => $paiement + [
            'urlVersement' => $this->generateUrl('paiement.show', ['id' => $paiement['id']]),
            'urlPesee' => isset($paiement['operation']['id'])
                ? $this->generateUrl('pesee.voir', ['id' => $paiement['operation']['id']])
                : null,
            'urlRecu' => $this->generateUrl('paiement.recu', ['id' => $paiement['id']]),
            /*
                - LE JUSTIFICATIF SE LIT D'ICI, il ne s'y dépose pas. Une pièce de versement se
                  joint au guichet, le reçu en main, et nulle part ailleurs : rouvrir le dépôt sur
                  la liste reviendrait à dire qu'on peut justifier après coup un argent déjà sorti.
            */
            'urlJustificatif' => $this->urlJustificatif($paiement),
        ], $donnees['items']);

        return $this->render('bilan/versements.html.twig', $donnees + [
            'periode' => $periode,
            'bilan' => $this->api->item('/api/stats/paiements', $periode->versParametres()),
            'sites' => $this->options($this->api->all('/api/sites'), 'libellesite'),
            /*
                - LE PLANTEUR, le filtre qui manquait le plus : « combien a-t-on versé à celui-ci
                  ce mois-ci » est la question qu'on pose au guichet, et il fallait jusqu'ici lire
                  la liste entière à l'œil. Le contrôleur relayait déjà 'fournisseur' à l'API.

                - 'all()' et non 'collection()' : l'API plafonne une page à cent lignes et tronque
                  en SILENCE. Le cent unième planteur manquerait à la liste sans qu'une erreur ne
                  le dise, et le filtrer deviendrait impossible depuis cet écran.
            */
            'planteurs' => $this->options($this->api->all('/api/fournisseurs'), 'nomAvecCode'),
        ]);
    }

    /*
        - LE BILAN DES CAISSES : des FLUX, pas des soldes. Ce que la caisse contient aujourd'hui se
          lit sur l'écran Caisse ; ici on regarde ce qui est entré et sorti sur une période, et par
          quoi.

        - Une dotation y apparaît deux fois, une par compte : elle sort de l'entreprise et entre
          dans le poste. C'est exact — rien ne traverse d'une caisse à l'autre sans deux écritures.
    */
    #[Route('/caisses', name: 'caisses', methods: ['GET'])]
    #[IsGranted('MOUVEMENTCAISSE_VOIR')]
    public function caisses(Request $request): Response
    {
        $periode = Periode::depuis($request);

        $donnees = $this->table->handleRelated(
            '/api/mouvement_caisses',
            $request->query->all(),
            $this->bornesCreation($periode),
            self::FILTRES_CAISSES,
            self::TRIS_CAISSES
        );

        /*
            - SEULES DEUX NATURES D'ÉCRITURE portent une pièce : la recharge et la dotation, les
              deux seuls gestes de caisse qui partent d'un formulaire. Les autres naissent d'un
              versement ou d'une demande, et c'est celle-là qui porte le papier — le grand livre
              affichera donc surtout des tirets, et c'est exact.
        */
        $donnees['items'] = array_map(fn(array $ecriture): array => $ecriture + [
            'urlJustificatif' => $this->urlJustificatif($ecriture),
        ], $donnees['items']);

        return $this->render('bilan/caisses.html.twig', $donnees + [
            'periode' => $periode,
            'bilan' => $this->api->item('/api/stats/caisses', $periode->versParametres()),
            'sites' => $this->options($this->api->all('/api/sites'), 'libellesite'),
        ]);
    }


    /*
        - Les mêmes bornes, mais sur la date de CRÉATION : un versement et un mouvement de caisse
          n'ont pas de date de pesée. La période d'un bilan d'argent est celle où l'argent a bougé.

        @return array<string, string>
     */
    private function bornesCreation(Periode $periode): array
    {
        return array_filter([
            'createdAt[after]' => $periode->du,
            'createdAt[before]' => $periode->au !== null ? $periode->au . ' 23:59:59' : null,
        ], static fn(?string $borne): bool => $borne !== null);
    }

    /*
        - LES EXPORTS DES DEUX BILANS D'ARGENT. Même mécanique que celui des pesées : ils
          repaginent l'API et sortent tout le résultat filtré, pas la page affichée, et ils
          reçoivent EXACTEMENT les paramètres de la liste — un export ne peut pas diverger de ce
          qui est à l'écran.
    */
    #[Route('/versements/export.xlsx', name: 'versements_excel', methods: ['GET'])]
    #[IsGranted('PAIEMENT_VOIR')]
    public function versementsExcel(Request $request): Response
    {
        $periode = Periode::depuis($request);

        return $this->export->excel(Etat::versements(), $this->requeteVersements($request, $periode), $periode);
    }

    #[Route('/versements/export.pdf', name: 'versements_pdf', methods: ['GET'])]
    #[IsGranted('PAIEMENT_VOIR')]
    public function versementsPdf(Request $request): Response
    {
        $periode = Periode::depuis($request);

        return $this->export->pdf(Etat::versements(), $this->requeteVersements($request, $periode), $periode);
    }

    #[Route('/caisses/export.xlsx', name: 'caisses_excel', methods: ['GET'])]
    #[IsGranted('MOUVEMENTCAISSE_VOIR')]
    public function caissesExcel(Request $request): Response
    {
        $periode = Periode::depuis($request);

        return $this->export->excel(Etat::caisses(), $this->requeteCaisses($request, $periode), $periode);
    }

    #[Route('/caisses/export.pdf', name: 'caisses_pdf', methods: ['GET'])]
    #[IsGranted('MOUVEMENTCAISSE_VOIR')]
    public function caissesPdf(Request $request): Response
    {
        $periode = Periode::depuis($request);

        return $this->export->pdf(Etat::caisses(), $this->requeteCaisses($request, $periode), $periode);
    }

    /** @return array<string, mixed> */
    private function requeteVersements(Request $request, Periode $periode): array
    {
        return $this->tableQuery->buildParams($request->query->all(), self::FILTRES_VERSEMENTS, self::TRIS_VERSEMENTS)
            + $this->bornesCreation($periode);
    }

    /** @return array<string, mixed> */
    private function requeteCaisses(Request $request, Periode $periode): array
    {
        return $this->tableQuery->buildParams($request->query->all(), self::FILTRES_CAISSES, self::TRIS_CAISSES)
            + $this->bornesCreation($periode);
    }
}
