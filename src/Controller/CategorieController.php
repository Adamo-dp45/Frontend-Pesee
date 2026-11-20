<?php

namespace App\Controller;

use App\Domain\Helper\ApiExceptionHandlerHelper;
use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\GrilleTarifaireHelper;
use App\Domain\Helper\TableHelper;
use App\Form\CategorieFormType;
use App\Security\Exception\ApiException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/*
    - LES CLASSES DE PLANTEURS, et le prix que chacune obtient. Tous les planteurs d'une entreprise
      étaient payés au même prix pour un même produit ; ceux qui livrent dix tonnes par passage et
      ceux qui en livrent deux cents kilos ne négocient pourtant pas la même chose.

    - LA GRILLE SE SAISIT EN DEUX TEMPS, et c'est tout l'intérêt de cet écran. Le premier envoi
      n'écrit rien : l'API rend le bilan — combien de cases créées, modifiées, inchangées — ET le
      nombre de pesées que l'enregistrement revaloriserait. Le second confirme.

      Pourquoi ce détour : une pesée revalorisée qui acquiert une valeur est ARBITRÉE, sa retenue
      d'épargne figée pour toujours. Un tarif saisi de travers sur une catégorie de deux cents
      planteurs n'a aucun chemin de retour, et rien à l'écran ne l'aurait annoncé.
*/
#[Route('/categories', name: 'categorie.')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CategorieController extends GestionController
{
    /* Liste blanche des tris : un tri hors de celle de l'API la ferait répondre en erreur, ou pire, l'ignorerait en laissant croire au classement demandé. */
    private const TRIS = ['libelle', 'createdAt'];

    /* 'clé du formulaire' => 'filtre de l'API'. */
    private const FILTRES = ['recherche' => 'recherche'];

    public function __construct(
        private readonly ApiHelper $api,
        private readonly TableHelper $table,
        private readonly GrilleTarifaireHelper $grille,
        private readonly ApiExceptionHandlerHelper $apiExceptionHandler
    )
    {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    #[IsGranted('CATEGORIEFOURNISSEUR_VOIR')]
    public function index(Request $request): Response
    {
        $donnees = $this->table->handleIndex('/api/categorie_fournisseurs', $request->query->all(), self::FILTRES, self::TRIS);

        /* Chaque ligne porte ses URL, composées ici : React n'en fabrique aucune, le routeur reste la seule source des chemins. */
        $donnees['items'] = array_map(fn(array $categorie): array => $categorie + [
            'url' => $this->generateUrl('categorie.show', ['id' => $categorie['id']]),
            'urlEdit' => $this->generateUrl('categorie.edit', ['id' => $categorie['id']]),
            'urlDelete' => $this->generateUrl('categorie.delete', ['id' => $categorie['id']]),
        ], $donnees['items']);

        return $this->render('categorie/index.html.twig', $donnees + [
            'modifiable' => $this->isGranted('CATEGORIEFOURNISSEUR_MODIFIER'),
            'supprimable' => $this->isGranted('CATEGORIEFOURNISSEUR_SUPPRIMER'),
        ]);
    }

    #[IsGranted('CATEGORIEFOURNISSEUR_CREER')]
    #[Route('/nouvelle', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $form = $this->createForm(CategorieFormType::class, null, [
            'baremes' => $this->options($this->api->all('/api/bareme_transports'), 'libelle'),
        ]);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            try {
                /* L'entreprise ne voyage pas : l'API la déduit du compte qui crée. */
                $categorie = $this->api->post('/api/categorie_fournisseurs', $this->charge($form->getData()));

                $this->addFlash('success', 'Catégorie créée. Saisissez maintenant sa grille de tarifs.');

                return $this->redirectToRoute('categorie.show', ['id' => $categorie['id']]);
            } catch(ApiException $e) {
                if($reponse = $this->apiExceptionHandler->handle($e, $form, 'categorie.index')) {
                    return $reponse;
                }
            }
        }

        return $this->render('categorie/new.html.twig', ['form' => $form], new Response(
            status: $form->isSubmitted() && !$form->isValid() ? self::EN_ERREUR : Response::HTTP_OK
        ));
    }

    /*
        - LA FICHE MONTRE LA GRILLE, elle ne la saisit plus : la saisie vit sur l'écran Tarifs, avec
          celle des autres catégories et celle des planteurs. Elle était ici au bas d'une page qui
          parle d'autre chose, et rien dans le menu ne disait qu'elle existait.

        - On la LIT quand même ici, parce que c'est la question qu'on se pose en ouvrant une
          catégorie : qu'est-ce qu'elle paie. Les produits viennent de l'API et non de la grille,
          pour que les cases VIDES apparaissent aussi — une grille à trous ne se voit pas autrement,
          elle paie simplement au prix du produit.
    */
    #[Route('/{id<\d+>}', name: 'show', methods: ['GET'])]
    #[IsGranted('CATEGORIEFOURNISSEUR_VOIR')]
    public function show(int $id): Response
    {
        $categorie = $this->api->item('/api/categorie_fournisseurs/' . $id);

        return $this->render('categorie/show.html.twig', [
            'categorie' => $categorie,
            'lignes' => $this->grille->lignesCategorie($categorie['tarifs'] ?? []),
            /* Pas de 'supprimable' : la mise à la corbeille vit dans le menu de la LIGNE, sur la liste */
            'modifiable' => $this->isGranted('CATEGORIEFOURNISSEUR_MODIFIER'),
            /* Mener à la saisie plutôt que la porter : un lien qui finirait sur un refus ne vaut rien */
            'tarifiable' => $this->isGranted('CATEGORIEFOURNISSEUR_MODIFIER'),
        ]);
    }

    #[IsGranted('CATEGORIEFOURNISSEUR_MODIFIER')]
    #[Route('/{id<\d+>}/modifier', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request): Response
    {
        $categorie = $this->api->item('/api/categorie_fournisseurs/' . $id);

        /* Le formulaire est pré-rempli avec l'item de l'API : les champs absents du formulaire ne sont jamais renvoyés, donc jamais écrasés. */
        $form = $this->createForm(CategorieFormType::class, [
            'libelle' => $categorie['libelle'] ?? null,
            'description' => $categorie['description'] ?? null,
            'baremeTransport' => $categorie['baremeTransport']['id'] ?? null,
        ], [
            'baremes' => $this->options($this->api->all('/api/bareme_transports'), 'libelle'),
        ]);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            try {
                $this->api->patch('/api/categorie_fournisseurs/' . $id, $this->charge($form->getData()));

                $this->addFlash('success', 'Catégorie enregistrée.');

                return $this->redirectToRoute('categorie.show', ['id' => $id]);
            } catch(ApiException $e) {
                if($reponse = $this->apiExceptionHandler->handle($e, $form, 'categorie.index')) {
                    return $reponse;
                }
            }
        }

        return $this->render('categorie/edit.html.twig', [
            'categorie' => $categorie,
            'form' => $form,
        ], new Response(status: $form->isSubmitted() && !$form->isValid() ? self::EN_ERREUR : Response::HTTP_OK));
    }


    /*
        - Suppression logique, jamais de DELETE : des planteurs et des pesées s'y réfèrent. L'API
          refuse tant que la catégorie compte un planteur, et son motif nomme le nombre.
    */
    #[IsGranted('CATEGORIEFOURNISSEUR_SUPPRIMER')]
    #[Route('/{id<\d+>}/supprimer', name: 'delete', methods: ['POST'])]
    public function delete(int $id, Request $request): Response
    {
        if(!$this->jetonValide($request)) {
            $this->addFlash('danger', self::JETON_INVALIDE);

            return $this->redirectToRoute('categorie.index');
        }

        try {
            $this->api->patch('/api/categorie_fournisseurs/' . $id . '/suppression', []);
            $this->addFlash('success', 'Catégorie supprimée. Les pesées déjà valorisées gardent leur montant.');
        } catch(ApiException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('categorie.index');
    }


    /**
     * L'identifiant choisi devient une IRI, une case vide devient 'null' — c'est ainsi qu'on retire
     * son barème à une catégorie. Le laisser à zéro ferait chercher le barème 0, et l'API
     * répondrait « introuvable » là où l'utilisateur a simplement vidé la case.
     *
     * @param array<string, mixed> $saisie
     *
     * @return array<string, mixed>
     */
    private function charge(array $saisie): array
    {
        $bareme = $saisie['baremeTransport'] ?? null;

        return array_diff_key($saisie, ['baremeTransport' => null]) + [
            'baremeTransport' => $bareme === null || $bareme === '' ? null : '/api/bareme_transports/' . (int) $bareme,
        ];
    }
}
