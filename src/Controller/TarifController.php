<?php

namespace App\Controller;

use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\GrilleTarifaireHelper;
use App\Security\Exception\ApiException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/*
    - LA SAISIE DES TARIFS, sortie des fiches. Ce qu'un planteur touche au kilo se décide à trois
      étages — son tarif propre, celui de sa catégorie, le prix du produit — et les deux premiers
      se saisissaient au bas d'une fiche, l'une au milieu de la description d'une catégorie,
      l'autre entre l'épargne d'un planteur et ses dernières pesées.

    - CE QUE ÇA COÛTAIT : pour tarifer trois catégories, il fallait savoir qu'il y avait une grille
      au bas de chacune, et les ouvrir une à une. Rien dans le menu ne disait que les tarifs
      existaient, et un gestionnaire qui cherchait « où règle-t-on les prix » tombait sur la fiche
      produit, c'est-à-dire sur le troisième étage, le seul qui ne distingue personne.

    - LES TROIS VERBES VIVENT ICI, et nulle part ailleurs : créer une ligne, en changer le prix, la
      retirer. Une case vidée retire la ligne — elle ne la met pas à zéro, et c'est la seule façon
      de revenir au saut suivant.

    - LE CHEMIN D'ÉCRITURE N'A PAS BOUGÉ D'UN POUCE : aperçu en GET, confirmation, puis POST. Une
      pesée revalorisée qui acquiert une valeur est ARBITRÉE, sa retenue d'épargne figée pour
      toujours ; c'est l'API qui compte ce que l'enregistrement toucherait, et l'écran qui le fait
      lire avant d'écrire.
*/
#[Route('/tarifs', name: 'tarif.')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class TarifController extends GestionController
{
    public function __construct(
        private readonly ApiHelper $api,
        private readonly GrilleTarifaireHelper $grille
    )
    {
    }

    /*
        - L'ENTRÉE : les trois étages côte à côte, et un chemin vers chacun. Le prix des produits
          est en lecture seule ici — il se change sur la fiche du produit, qui porte le reste de ce
          qu'on en sait.
    */
    #[Route('', name: 'index', methods: ['GET'])]
    #[IsGranted('PRODUIT_VOIR')]
    public function index(Request $request): Response
    {
        /* La liste déroulante des planteurs n'est qu'un chemin : on ouvre sa grille et on oublie le paramètre. */
        $planteur = (int) $request->query->get('planteur', 0);

        if($planteur > 0) {
            return $this->redirectToRoute('tarif.planteur', ['id' => $planteur]);
        }

        return $this->render('tarif/index.html.twig', [
            /*
                - 'all()' et non 'collection()' : l'API plafonne une page à cent lignes et tronque
                  en SILENCE. La cent unième catégorie manquerait à cet écran sans qu'une erreur ne
                  le dise, et elle resterait non tarifée sans que personne ne la cherche.
            */
            'produits' => $this->api->all('/api/produits'),
            /* La liste porte désormais la grille de chaque catégorie : on lit les trois étages sans ouvrir une fiche. */
            'categories' => $this->api->all('/api/categorie_fournisseurs'),
            'planteurs' => $this->options($this->api->all('/api/fournisseurs'), 'nomAvecCode'),
            /*
                - LES PLANTEURS TARIFÉS À PART, et eux seuls. Une opération dédiée, parce que la
                  grille d'un planteur se lit à travers une relation : la publier sur la collection
                  ordinaire ferait une requête par ligne sur toutes les listes de planteurs, listes
                  déroulantes comprises, qui les chargent tous.

                - 'avecTarifPropre' écarte aussi les tarifs RETIRÉS. Le filtre natif 'exists' ne
                  regarde que l'existence d'une ligne, pas son état, et la liste se serait remplie
                  de planteurs dont plus aucun tarif n'est en vigueur.
            */
            'tarifes' => $this->api->all('/api/fournisseurs/tarifes', ['avecTarifPropre' => 'true']),
            /* Les deux droits ne vont pas ensemble : tarifer une catégorie et tarifer un planteur sont deux décisions. */
            'categorieModifiable' => $this->isGranted('CATEGORIEFOURNISSEUR_MODIFIER'),
            'planteurModifiable' => $this->isGranted('FOURNISSEUR_PRELEVER'),
            'produitModifiable' => $this->isGranted('PRODUIT_MODIFIER'),
        ]);
    }

    /* ---- La grille d'une CATÉGORIE ---------------------------------------------------------- */

    /*
        - Les produits viennent de l'API et non de la grille, pour que les cases VIDES apparaissent
          aussi : une grille à trous ne se voit pas autrement, elle paie simplement au prix du
          produit sans que personne ne l'ait décidé.
    */
    #[Route('/categories/{id<\d+>}', name: 'categorie', methods: ['GET'])]
    #[IsGranted('CATEGORIEFOURNISSEUR_VOIR')]
    public function categorie(int $id): Response
    {
        $categorie = $this->api->item('/api/categorie_fournisseurs/' . $id);

        return $this->render('tarif/categorie.html.twig', [
            'categorie' => $categorie,
            'lignes' => $this->grille->lignesCategorie($categorie['tarifs'] ?? []),
            'modifiable' => $this->isGranted('CATEGORIEFOURNISSEUR_MODIFIER'),
        ]);
    }

    /*
        - L'APERÇU EST UN GET, et pas par commodité : il ne modifie rien. L'API recalcule le bilan
          sans écrire une ligne, la page se recharge et se partage, et il n'y a ni jeton à poser ni
          état à garder entre deux requêtes. C'est aussi ce que Turbo impose — une réponse 200
          rendue en travers d'un POST est avalée.

        - Les cases voyagent en clair dans l'URL plutôt qu'en session : un aperçu oublié dans un
          onglet ne peut pas s'appliquer en croyant décrire la grille d'aujourd'hui. C'est le POST
          qui écrit, et l'API le juge sur les valeurs qu'il porte.
    */
    #[Route('/categories/{id<\d+>}/confirmation', name: 'categorie_apercu', methods: ['GET'])]
    #[IsGranted('CATEGORIEFOURNISSEUR_MODIFIER')]
    public function apercuCategorie(int $id, Request $request): Response
    {
        $saisie = $this->grille->saisie($request->query->all('prix'));
        $retour = $this->generateUrl('tarif.categorie', ['id' => $id]);

        if($saisie['charge'] === []) {
            return $this->redirect($retour);
        }

        try {
            $bilan = $this->api->post('/api/categorie_fournisseurs/' . $id . '/tarifs', [
                'confirmer' => false,
                'lignes' => $saisie['charge'],
            ]);
        } catch(ApiException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $this->redirect($retour);
        }

        /* Rien à confirmer : on le dit et on renvoie à la grille, plutôt qu'un écran vide à valider. */
        if($this->grille->sansEffet($bilan)) {
            $this->addFlash('info', 'Rien n\'a changé dans cette grille.');

            return $this->redirect($retour);
        }

        return $this->render('partials/_grille_confirmation.html.twig', [
            'titre' => (string) $this->api->item('/api/categorie_fournisseurs/' . $id)['libelle'],
            'retour' => $retour,
            'action' => $this->generateUrl('tarif.categorie_enregistrer', ['id' => $id]),
            'bilan' => $bilan,
            'saisie' => $saisie['brute'],
        ]);
    }


    /* L'ÉCRITURE, et elle seule. Elle vient toujours de l'écran de confirmation, jamais de la grille. */
    #[Route('/categories/{id<\d+>}', name: 'categorie_enregistrer', methods: ['POST'])]
    #[IsGranted('CATEGORIEFOURNISSEUR_MODIFIER')]
    public function enregistrerCategorie(int $id, Request $request): Response
    {
        $this->enregistrer('/api/categorie_fournisseurs/' . $id . '/tarifs', $request);

        return $this->redirectToRoute('tarif.categorie', ['id' => $id]);
    }

    /* ---- La grille d'un PLANTEUR ------------------------------------------------------------ */

    /*
        - Elle se lit sur l'API et non sur la fiche : seule l'API connaît la grille de sa CATÉGORIE,
          donc ce qu'il toucherait si l'on vidait une case. Afficher le prix du produit à la place
          disait au gestionnaire qu'il ramènerait un « Gros livreur » à 400 F quand il le laisserait
          à 450.
    */
    #[Route('/planteurs/{id<\d+>}', name: 'planteur', methods: ['GET'])]
    #[IsGranted('FOURNISSEUR_VOIR')]
    public function planteur(int $id): Response
    {
        return $this->render('tarif/planteur.html.twig', [
            'fournisseur' => $this->api->item('/api/fournisseurs/' . $id),
            'lignes' => $this->grille->lignesPlanteur($id),
            'modifiable' => $this->isGranted('FOURNISSEUR_PRELEVER'),
        ]);
    }

    /*
        - Même chemin exactement que pour une catégorie : les deux grilles portent la même chose et
          doivent s'annoncer pareil. La portée est plus étroite — un seul planteur — mais
          l'arbitrage d'épargne y est tout aussi irréversible.
    */
    #[Route('/planteurs/{id<\d+>}/confirmation', name: 'planteur_apercu', methods: ['GET'])]
    #[IsGranted('FOURNISSEUR_PRELEVER')]
    public function apercuPlanteur(int $id, Request $request): Response
    {
        $saisie = $this->grille->saisie($request->query->all('prix'));
        $retour = $this->generateUrl('tarif.planteur', ['id' => $id]);

        if($saisie['charge'] === []) {
            return $this->redirect($retour);
        }

        try {
            $bilan = $this->api->post('/api/fournisseurs/' . $id . '/tarifs', [
                'confirmer' => false,
                'lignes' => $saisie['charge'],
            ]);
        } catch(ApiException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $this->redirect($retour);
        }

        if($this->grille->sansEffet($bilan)) {
            $this->addFlash('info', 'Rien n\'a changé dans ses tarifs.');

            return $this->redirect($retour);
        }

        return $this->render('partials/_grille_confirmation.html.twig', [
            'titre' => (string) ($this->api->item('/api/fournisseurs/' . $id)['nomComplet'] ?? ''),
            'retour' => $retour,
            'action' => $this->generateUrl('tarif.planteur_enregistrer', ['id' => $id]),
            'bilan' => $bilan,
            'saisie' => $saisie['brute'],
        ]);
    }

    #[Route('/planteurs/{id<\d+>}', name: 'planteur_enregistrer', methods: ['POST'])]
    #[IsGranted('FOURNISSEUR_PRELEVER')]
    public function enregistrerPlanteur(int $id, Request $request): Response
    {
        $this->enregistrer('/api/fournisseurs/' . $id . '/tarifs', $request);

        return $this->redirectToRoute('tarif.planteur', ['id' => $id]);
    }

    /*
        - L'écriture des deux grilles, au mot près : elles portent la même chose, et une divergence
          entre les deux ne se verrait pas à l'œil. Le jeton est vérifié ici, une fois.
    */
    private function enregistrer(string $endpoint, Request $request): void
    {
        if(!$this->jetonValide($request)) {
            $this->addFlash('danger', self::JETON_INVALIDE);

            return;
        }

        try {
            $this->addFlash('success', $this->grille->resume($this->api->post($endpoint, [
                'confirmer' => true,
                'lignes' => $this->grille->saisie($request->request->all('prix'))['charge'],
            ])));
        } catch(ApiException $e) {
            $this->addFlash('danger', $e->getMessage());
        }
    }
}
