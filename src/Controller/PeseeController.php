<?php

namespace App\Controller;

use App\Domain\Builder\TableQueryBuilder;
use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\TableHelper;
use App\Domain\Service\PieceJointeService;
use App\Security\Exception\ApiException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/*
    - La fiche d'une pesée : ce que le poste a enregistré, ce qu'elle vaut, et où en est son
      règlement.

    - Elle porte son échéancier, parce qu'une pesée se règle en plusieurs fois : c'est le seul
      endroit où l'on voit d'un coup ce qui a été versé, ce qui est encore en vol chez la
      passerelle, et ce qui reste réellement dû.

    - Pas de liste ici : c'est le bilan, avec ses filtres calqués sur l'écran du poste.
*/
#[Route('/pesees', name: 'pesee.')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PeseeController extends GestionController
{
    /* Liste blanche des tris : un tri hors de celle de l'API la ferait répondre en erreur, ou pire, l'ignorerait en laissant croire au classement demandé. */
    private const TRIS = ['peseeAt2', 'poidsnet', 'montantdu', 'numticket'];

    /*
        - 'clé du formulaire' => 'filtre de l'API'. La période n'y figure pas : elle ne se relaie
          pas, elle se TRADUIT en deux bornes sur 'peseeAt2' — voir 'bornes()'.
    */
    private const FILTRES = [
        'recherche' => 'numticket',
        'site' => 'site',
        'fournisseur' => 'fournisseur',
        'produit' => 'produit',
    ];

    public function __construct(
        private readonly ApiHelper $api,
        private readonly TableHelper $table,
        private readonly TableQueryBuilder $tableQuery,
        private readonly PieceJointeService $pieces
    )
    {
    }

    /*
        - Ce qu'il reste à payer, et rien d'autre. L'opérateur a le planteur devant lui : il ne va pas
          dérouler les dix filtres du bilan, qui est un écran d'analyse. Ici la liste est bornée
          d'avance aux pesées TERMINÉES et NON SOLDÉES de son périmètre.

        - Les deux bornes sont des filtres FIXES : elles définissent l'écran, elles ne se décochent pas.
          Une pesée soldée ou encore sur le pont n'a rien à régler.
    */
    #[Route('/a-payer', name: 'a_payer', methods: ['GET'])]
    #[IsGranted('PAIEMENT_PAYER')] // L'écran n'existe que pour verser : le consulter sans pouvoir payer n'a pas de sens
    public function aPayer(Request $request): Response
    {
        /*
            - Un filtre à plusieurs valeurs se passe en TABLEAU sous la clé simple, jamais sous
              'statutReglement[]' : le client HTTP échappe les crochets de la clé puis ajoute ses
              propres indices, et l'API reçoit un paramètre qu'elle ne reconnaît pas. Elle
              l'ignore alors en silence — la liste rendait aussi les pesées déjà soldées.
        */
        $fixes = ['statut' => 'TERMINEE', 'statutReglement' => ['NON_PAYE', 'PARTIEL']] + $this->bornes($request);

        $donnees = $this->table->handleRelated('/api/operations', $request->query->all(), $fixes, self::FILTRES, self::TRIS);

        /* Chaque ligne porte ses URL, composées ici : React n'en fabrique aucune, le routeur reste la seule source des chemins. */
        $donnees['items'] = array_map(fn(array $pesee): array => $pesee + [
            'url' => $this->generateUrl('pesee.voir', ['id' => $pesee['id']]),
            'urlPaiement' => $this->generateUrl('paiement.new', ['operation' => $pesee['id']]),
            /*
                - L'URL DE LA MODALE EMPORTE LES FILTRES COURANTS : c'est par elle que le contrôleur
                  saura où revenir. Sans eux, verser renvoyait sur la file nue — période perdue,
                  planteur perdu, page perdue, le suivant devant soi.
            */
            'urlVersement' => $this->generateUrl('pesee.verser', ['id' => $pesee['id']] + $request->query->all()),
        ], $donnees['items']);

        return $this->render('pesee/a_payer.html.twig', $donnees + [
            /*
                - LES TOTAUX REÇOIVENT EXACTEMENT LES PARAMÈTRES DE LA LISTE, construits par le même
                  code et envoyés au même vocabulaire de filtres. C'est la seule façon de garantir
                  qu'ils décrivent la liste qu'on a sous les yeux : un total qui porterait sur une
                  autre sélection ne lèverait rien, il afficherait un chiffre faux.

                - Et surtout, ils ne se recomposent PAS en additionnant les lignes : une page est
                  plafonnée à cent lignes et tronquée en silence. C'est la base qui compte.
            */
            'totaux' => $this->api->item('/api/stats/a-payer', $this->criteres($request) + $fixes)['totaux'] ?? [],
            'sites' => $this->options($this->api->all('/api/sites'), 'libellesite'),
            /*
                - 'all()' et non 'collection()' : l'API plafonne une page à cent lignes et tronque en
                  silence. Le cent unième planteur manquerait à la liste déroulante sans qu'une
                  erreur ne le dise, et le filtrer deviendrait impossible depuis cet écran.
            */
            'planteurs' => $this->options($this->api->all('/api/fournisseurs'), 'nomAvecCode'),
            'produits' => $this->options($this->api->all('/api/produits'), 'libelle'),
        ]);
    }

    /*
        - VERSER SANS QUITTER LA FILE. La modale de l'écran poste ici ; le formulaire complet reste
          à 'paiement.new' pour les cas qui demandent du contexte — la caisse du poste, l'historique
          des versements de la pesée.

        - ELLE REDIRIGE TOUJOURS, succès comme refus, et revient sur la file AVEC SES FILTRES : dans
          cette application un POST ne rend jamais une vue, Turbo l'avalerait. Un refus de l'API
          revient donc en bandeau plutôt que sous le champ. C'est le prix de la simplicité, et il
          est tenable parce que la modale empêche d'avance les deux refus courants : elle borne
          chaque part à ce qui reste à engager, et ferme le mobile money quand le planteur n'a pas
          de numéro.

        - LE MONTANT N'EST PAS JUGÉ ICI. C'est l'API qui connaît la retenue, le déjà versé et le
          déjà engagé ; un contrôle maison accepterait ce qu'elle refuse, ou l'inverse.
    */
    #[Route('/{id<\d+>}/versement', name: 'verser', methods: ['POST'])]
    #[IsGranted('PAIEMENT_PAYER')]
    public function verser(int $id, Request $request): Response
    {
        /* On revient d'où l'on vient : la période, le planteur et la page voyagent dans l'URL du formulaire. */
        $retour = $this->redirectToRoute('pesee.a_payer', $request->query->all());

        if(!$this->jetonValide($request)) {
            $this->addFlash('danger', self::JETON_INVALIDE);

            return $retour;
        }

        $mode = (string) $request->request->get('modeReglement', 'ESPECES');

        try {
            $versement = $this->api->post('/api/paiements', [
                'operationId' => $id,
                'montantProduit' => (int) $request->request->get('montantProduit', 0),
                'montantTransport' => (int) $request->request->get('montantTransport', 0),
                'modeReglement' => $mode,
                /* Vides pour les espèces : des billets ne vont à aucun numéro, et l'API refuse un champ sans objet. */
                'numeroDestinataire' => $this->ouRien($request, 'numeroDestinataire'),
                'reseau' => $this->ouRien($request, 'reseau'),
                'numeroCheque' => $this->ouRien($request, 'numeroCheque'),
            ]);

            /*
                - LA PHOTO DU REÇU SIGNÉ, prise dans la foulée. C'est ici qu'elle a le plus de sens :
                  l'opérateur a le planteur, le papier et le téléphone en main au même instant, et
                  c'est la seule occasion — un versement ne se justifie pas après coup.
                - La modale n'a qu'UN champ, pas les trois du formulaire complet : le numéro de pièce
                  comptable est une notion de classeur, et personne ne l'a au guichet. L'intitulé
                  manquant, c'est le nom du fichier qui s'affichera.
            */
            $echec = $this->pieces->deposer(
                $request->files->get('justificatif'),
                'PAIEMENT',
                (int) ($versement['id'] ?? 0)
            );

            $this->addFlash(
                $echec === null ? 'success' : 'warning',
                $this->pieces->message($this->messageVersement($mode), $echec)
            );
        } catch(ApiException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $retour;
    }

    /*
        - LA PRIME, c'est-à-dire le prix au kilo écrit sur CETTE pesée. Elle passe avant les tarifs
          du planteur, de sa catégorie et du produit, et l'API recalcule le montant dû dans la
          foulée — ce qui peut faire reparaître la pesée dans la file du guichet.

        - RIEN N'EST JUGÉ ICI, pas même la fermeture au premier versement : c'est l'API qui connaît
          le déjà versé, le déjà engagé et la mise en compte. L'écran cache le formulaire quand
          elle dit que le prix est fermé, et c'est tout ce qu'il fait — un écran double une garde,
          il ne la remplace pas.
    */
    #[Route('/{id<\d+>}/prix', name: 'prix', methods: ['POST'])]
    #[IsGranted('OPERATION_MODIFIER')]
    public function prix(int $id, Request $request): Response
    {
        $retour = $this->redirectToRoute('pesee.voir', ['id' => $id]);

        if(!$this->jetonValide($request)) {
            $this->addFlash('danger', self::JETON_INVALIDE);

            return $retour;
        }

        try {
            $this->api->patch('/api/operations/' . $id . '/prix-unitaire', [
                'prixunitaire' => (int) $request->request->get('prixunitaire', 0),
                'motif' => $this->ouRien($request, 'motif'),
            ]);

            $this->addFlash('success', 'Le prix au kilo de cette pesée est enregistré.');
        } catch(ApiException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $retour;
    }

    /*
        - LE TRANSPORT ÉCRIT À LA MAIN, pendant exact de la prime sur l'autre part : un détour
          imprévu, une route coupée, un second voyage. Deux routes et non une, parce que les deux
          parts se ferment indépendamment — la récolte peut être réglée quand le trajet ne l'est
          pas encore.
    */
    #[Route('/{id<\d+>}/transport', name: 'transport', methods: ['POST'])]
    #[IsGranted('OPERATION_MODIFIER')]
    public function transport(int $id, Request $request): Response
    {
        $retour = $this->redirectToRoute('pesee.voir', ['id' => $id]);

        if(!$this->jetonValide($request)) {
            $this->addFlash('danger', self::JETON_INVALIDE);

            return $retour;
        }

        try {
            $this->api->patch('/api/operations/' . $id . '/montant-transport', [
                'montant' => (int) $request->request->get('montant', 0),
                'motif' => $this->ouRien($request, 'motif'),
            ]);

            $this->addFlash('success', 'Le transport de cette pesée est enregistré.');
        } catch(ApiException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $retour;
    }

    /*
        - VERSER PLUSIEURS PESÉES D'UN MÊME PLANTEUR, en un geste. Au guichet il se présente avec
          trois tickets ; les régler un par un, c'est trois fois l'écran et trois fois le risque
          d'en oublier un.

        - AUCUN MONTANT NE REMONTE D'ICI : cocher une part veut dire la régler en entier, et c'est
          l'API qui calcule ce qui lui reste à engager. Ce qui remonte, ce sont deux listes de
          pesées : celles dont on règle la récolte, celles dont on règle le transport.

        - ELLE REDIRIGE TOUJOURS, succès comme refus, et revient sur la file AVEC SES FILTRES : dans
          cette application un POST ne rend jamais une vue, Turbo l'avalerait.

        - LE COMPTE RENDU NOMME CE QUI EST SORTI, et non ce qui avait été demandé : une pesée
          réglée à l'autre guichet pendant qu'on cochait est écartée en silence par l'API, et
          l'opérateur doit lire ce qui a vraiment quitté la caisse.
    */
    #[Route('/versement-groupe', name: 'verser_groupe', methods: ['POST'])]
    #[IsGranted('PAIEMENT_PAYER')]
    public function verserGroupe(Request $request): Response
    {
        $retour = $this->redirectToRoute('pesee.a_payer', $request->query->all());

        if(!$this->jetonValide($request)) {
            $this->addFlash('danger', self::JETON_INVALIDE);

            return $retour;
        }

        try {
            $resultat = $this->api->post('/api/paiements/lot', [
                /*
                    - DEUX LISTES, et non une liste plus une part : au guichet, un planteur règle le
                      transport d'une pesée et la récolte d'une autre en un seul passage. Une pesée
                      dont les deux parts sont cochées figure dans les deux — l'API les fusionne.
                */
                'recolteIds' => array_map('intval', (array) $request->request->all('recolteIds')),
                'transportIds' => array_map('intval', (array) $request->request->all('transportIds')),
                'modeReglement' => (string) $request->request->get('modeReglement', 'ESPECES'),
                'numeroCheque' => $this->ouRien($request, 'numeroCheque'),
            ]);

            $nombre = (int) ($resultat['nombre'] ?? 0);

            /*
                - UNE DÉCHARGE POUR LE LOT, posée sur CHACUNE de ses lignes. Le planteur signe un
                  seul papier ; le modèle, lui, tient une pièce par ligne d'argent sans exception.
                  L'accrocher à la première seulement ferait paraître les autres injustifiées.
                - Les identifiants viennent de l'API ('ids'), et ce sont ceux des versements
                  RÉELLEMENT écrits : une pesée réglée à l'autre guichet pendant qu'on cochait est
                  écartée en silence, et sa ligne n'existe pas.
            */
            $echec = $this->pieces->deposerSurPlusieurs(
                $request->files->get('justificatif'),
                'PAIEMENT',
                (array) ($resultat['ids'] ?? [])
            );

            $this->addFlash(
                $echec === null ? 'success' : 'warning',
                $this->pieces->message(sprintf(
                    '%d pesée%s réglée%s : %s F CFA remis au planteur.',
                    $nombre,
                    $nombre > 1 ? 's' : '',
                    $nombre > 1 ? 's' : '',
                    number_format((int) ($resultat['montant'] ?? 0), 0, ',', ' ')
                ), $echec)
            );
        } catch(ApiException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $retour;
    }

    /* Une chaîne non vide, ou rien du tout : une chaîne vide n'est pas la même chose qu'un champ absent. */
    private function ouRien(Request $request, string $champ): ?string
    {
        $valeur = trim((string) $request->request->get($champ, ''));

        return $valeur === '' ? null : $valeur;
    }

    /**
     * Les paramètres d'API du résultat filtré, identiques à ceux de la liste.
     *
     * @return array<string, mixed>
     */
    private function criteres(Request $request): array
    {
        return $this->tableQuery->buildParams($request->query->all(), self::FILTRES, self::TRIS);
    }

    /**
     * La période, traduite en deux bornes sur la date de SORTIE du camion.
     *
     * La traduction elle-même vit sur 'GestionController' : trois écrans la font désormais, sur
     * trois champs différents. Ici on ne décide que du champ — ce qui date une pesée est le
     * second passage, pas sa création.
     *
     * @return array<string, string>
     */
    private function bornes(Request $request): array
    {
        return $this->bornesDePeriode($request, 'peseeAt2');
    }

    #[Route('/{id<\d+>}', name: 'voir', methods: ['GET'])]
    #[IsGranted('OPERATION_VOIR')]
    public function voir(int $id): Response
    {
        $pesee = $this->api->item('/api/operations/' . $id);

        // Les versements complets : la pesée n'en porte que les références
        $paiements = $this->api->collection('/api/paiements', [
            'operation' => $id,
            'itemsPerPage' => 50,
            'order[createdAt]' => 'desc',
        ]);

        return $this->render('pesee/voir.html.twig', [
            'pesee' => $pesee,
            'paiements' => $paiements,
            'enVol' => $this->enVol($paiements),
            'payable' => $this->isGranted('PAIEMENT_PAYER'),
        ]);
    }

    /*
        - Ce qui a quitté la caisse sans être confirmé par la passerelle. Sans ce chiffre, la fiche
          affiche « 0 F versé » alors qu'un versement est parti : on croit pouvoir engager la
          totalité, et l'API refuse.
    */
    /**
     * @param list<array<string, mixed>> $paiements
     */
    private function enVol(array $paiements): int
    {
        $total = 0;

        foreach ($paiements as $versement) {
            if (in_array($versement['statut'] ?? '', ['EN_ATTENTE', 'ENVOYE'], true)) {
                $total += (int) ($versement['montant'] ?? 0);
            }
        }

        return $total;
    }
}
