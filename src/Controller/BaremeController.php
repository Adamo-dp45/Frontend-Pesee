<?php

namespace App\Controller;

use App\Domain\Helper\ApiExceptionHandlerHelper;
use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\TableHelper;
use App\Form\BaremeFormType;
use App\Security\Exception\ApiException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/*
    - COMMENT ON PAIE UN TRAJET. Le transport se lisait sur la fiche du planteur, en francs par kilo.
      C'est juste pour qui livre dix tonnes, absurde pour qui en apporte deux cents kilos depuis le
      même village — le camion a fait la même route. Et un prix sur une fiche ne se partage pas :
      vingt planteurs du même village donnaient vingt saisies à tenir d'accord à la main.

    - DEUX MODES, ET UN SEUL S'APPLIQUE : au kilo, ou au forfait. L'écran ne montre que le champ
      du mode choisi ; c'est l'API qui refuse l'autre, et son message nomme le mode.

    - IL Y EN AVAIT UN TROISIÈME, « par tranches », qui tenait une suite d'intervalles et allait
      chercher la DISTANCE sur la fiche du planteur — une distance que personne ne saisissait,
      puisque le poste crée les planteurs avec un libellé et rien d'autre. Une tranche est
      maintenant un barème à elle seule : « de 10 à 20 km : 1 000 F » est un forfait qui porte ses
      bornes, on le rattache au planteur, et il n'y a plus rien à aller chercher ailleurs.
*/
/*
    - L'ÉCRAN S'APPELLE « TARIFS TRANSPORT », LE CODE S'APPELLE « barème ». L'écart est assumé :
      la route, l'entité 'BaremeTransport' et le droit 'BAREMETRANSPORT_*' voyagent jusqu'à la base
      et jusqu'au poste de pesage ; les renommer coûterait une migration et une rupture d'API pour
      un libellé. Ce que l'utilisateur lit, en revanche, ne dit plus « barème » nulle part : le mot
      ne lui apprenait rien, là où « tarif transport » se range tout seul à côté de « tarifs ».
*/
#[Route('/baremes', name: 'bareme.')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class BaremeController extends GestionController
{
    /* Liste blanche des tris : un tri hors de celle de l'API la ferait répondre en erreur, ou pire, l'ignorerait. */
    private const TRIS = ['libelle', 'createdAt'];

    /* 'clé du formulaire' => 'filtre de l'API'. */
    private const FILTRES = ['recherche' => 'recherche', 'mode' => 'mode'];

    public function __construct(
        private readonly ApiHelper $api,
        private readonly TableHelper $table,
        private readonly ApiExceptionHandlerHelper $apiExceptionHandler
    )
    {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    #[IsGranted('BAREMETRANSPORT_VOIR')]
    public function index(Request $request): Response
    {
        $donnees = $this->table->handleIndex('/api/bareme_transports', $request->query->all(), self::FILTRES, self::TRIS);

        /* Chaque ligne porte ses URL, composées ici : React n'en fabrique aucune. */
        $donnees['items'] = array_map(fn(array $bareme): array => $bareme + [
            'url' => $this->generateUrl('bareme.show', ['id' => $bareme['id']]),
            'urlEdit' => $this->generateUrl('bareme.edit', ['id' => $bareme['id']]),
            'urlDelete' => $this->generateUrl('bareme.delete', ['id' => $bareme['id']]),
        ], $donnees['items']);

        return $this->render('bareme/index.html.twig', $donnees + [
            'modifiable' => $this->isGranted('BAREMETRANSPORT_MODIFIER'),
            'supprimable' => $this->isGranted('BAREMETRANSPORT_SUPPRIMER'),
        ]);
    }

    #[IsGranted('BAREMETRANSPORT_CREER')]
    #[Route('/nouveau', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $form = $this->createForm(BaremeFormType::class);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            try {
                /* L'entreprise ne voyage pas : l'API la déduit du compte qui crée. */
                $bareme = $this->api->post('/api/bareme_transports', $this->charge($form->getData()));

                $this->addFlash('success', 'Tarif transport créé.');

                return $this->redirectToRoute('bareme.show', ['id' => $bareme['id']]);
            } catch(ApiException $e) {
                if($reponse = $this->apiExceptionHandler->handle($e, $form, 'bareme.index')) {
                    return $reponse;
                }
            }
        }

        return $this->render('bareme/new.html.twig', ['form' => $form], new Response(
            status: $form->isSubmitted() && !$form->isValid() ? self::EN_ERREUR : Response::HTTP_OK
        ));
    }

    #[Route('/{id<\d+>}', name: 'show', methods: ['GET'])]
    #[IsGranted('BAREMETRANSPORT_VOIR')]
    public function show(int $id): Response
    {
        return $this->render('bareme/show.html.twig', [
            'bareme' => $this->api->item('/api/bareme_transports/' . $id),
            'modifiable' => $this->isGranted('BAREMETRANSPORT_MODIFIER'),
        ]);
    }

    #[IsGranted('BAREMETRANSPORT_MODIFIER')]
    #[Route('/{id<\d+>}/modifier', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request): Response
    {
        $bareme = $this->api->item('/api/bareme_transports/' . $id);

        $form = $this->createForm(BaremeFormType::class, [
            'libelle' => $bareme['libelle'] ?? null,
            'mode' => $bareme['mode'] ?? null,
            'prixAuKilo' => $bareme['prixAuKilo'] ?? null,
            'montant' => $bareme['montant'] ?? null,
            'kmMin' => $bareme['kmMin'] ?? null,
            'kmMax' => $bareme['kmMax'] ?? null,
        ]);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            try {
                $this->api->patch('/api/bareme_transports/' . $id, $this->charge($form->getData()));

                $this->addFlash('success', 'Tarif transport enregistré. Les pesées non encore payées ont suivi.');

                return $this->redirectToRoute('bareme.show', ['id' => $id]);
            } catch(ApiException $e) {
                if($reponse = $this->apiExceptionHandler->handle($e, $form, 'bareme.index')) {
                    return $reponse;
                }
            }
        }

        return $this->render('bareme/edit.html.twig', [
            'bareme' => $bareme,
            'form' => $form,
        ], new Response(status: $form->isSubmitted() && !$form->isValid() ? self::EN_ERREUR : Response::HTTP_OK));
    }

    /*
        - Suppression logique, jamais de DELETE : des planteurs, des catégories et des pesées s'y
          réfèrent. L'API refuse tant que quelqu'un le suit, et son motif nomme le nombre.
    */
    #[IsGranted('BAREMETRANSPORT_SUPPRIMER')]
    #[Route('/{id<\d+>}/supprimer', name: 'delete', methods: ['POST'])]
    public function delete(int $id, Request $request): Response
    {
        if(!$this->jetonValide($request)) {
            $this->addFlash('danger', self::JETON_INVALIDE);

            return $this->redirectToRoute('bareme.index');
        }

        try {
            $this->api->patch('/api/bareme_transports/' . $id . '/suppression', []);
            $this->addFlash('success', 'Tarif transport supprimé. Les pesées déjà valorisées gardent leur montant.');
        } catch(ApiException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('bareme.index');
    }

    /**
     * LA CHARGE UTILE, avec les champs vidés plutôt qu'omis.
     *
     * Un champ absent n'est pas touché par l'API ; un champ à 'null' est effacé. Passer d'un barème
     * au kilo à un forfait doit VIDER le prix au kilo, sinon l'API refuse les deux champs ensemble —
     * et l'utilisateur ne comprendrait pas pourquoi, puisque l'écran ne lui montre plus l'ancien.
     *
     * @param array<string, mixed> $saisie
     *
     * @return array<string, mixed>
     */
    private function charge(array $saisie): array
    {
        $mode = (string) ($saisie['mode'] ?? '');

        return [
            'libelle' => $saisie['libelle'] ?? null,
            'mode' => $mode,
            /* Le champ de l'AUTRE mode part à null : sans ça, changer de mode traînerait l'ancien montant, et l'API refuserait un barème qui porte les deux. */
            'prixAuKilo' => $mode === 'AU_KILO' ? ($saisie['prixAuKilo'] ?? null) : null,
            'montant' => $mode === 'FORFAIT' ? ($saisie['montant'] ?? null) : null,
            /*
                - LES BORNES SUIVENT LE FORFAIT, comme son montant. Elles n'ont de sens que là :
                  deux forfaits de même valeur ne se distinguent que par le kilométrage couvert,
                  tandis qu'un prix au kilo se nomme déjà par son prix. Les vider en repassant au
                  kilo évite qu'un barème traîne des bornes que l'écran ne montre plus.
            */
            'kmMin' => $mode === 'FORFAIT' ? ($saisie['kmMin'] ?? null) : null,
            'kmMax' => $mode === 'FORFAIT' ? ($saisie['kmMax'] ?? null) : null,
        ];
    }
}
