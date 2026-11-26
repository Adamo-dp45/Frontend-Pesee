<?php

namespace App\Controller;

use App\Domain\Helper\ApiExceptionHandlerHelper;
use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\TableHelper;
use App\Domain\Service\PieceJointeService;
use App\Form\DemandeRetraitFormType;
use App\Form\TraiterRetraitFormType;
use App\Form\VersementRetraitFormType;
use App\Security\Exception\ApiException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/*
    - Les demandes de retrait d'épargne : le planteur vient chercher ce qu'on lui gardait.

    - TROIS GESTES ET NON DEUX, contrairement aux autres demandes. L'opérateur demande,
      l'administrateur accorde, puis l'opérateur VERSE au guichet. L'accord n'a rien déplacé —
      l'administrateur n'a ni le planteur devant lui, ni son numéro, ni le choix du mode de
      règlement. C'est au versement, et là seulement, que l'épargne et la caisse baissent ensemble.

    - D'où la colonne « accordé, pas encore versé » de la liste : c'est la file de travail du
      guichet, et le seul endroit où elle se voit.
*/
#[Route('/retraits', name: 'retrait.')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class DemandeRetraitController extends GestionController
{
    /* Liste blanche des tris : un tri hors de celle de l'API la ferait répondre en erreur, ou pire, l'ignorerait en laissant croire au classement demandé. */
    private const TRIS = ['createdAt', 'montantDemande'];

    /* 'clé du formulaire' => 'filtre de l'API'. */
    private const FILTRES = ['statut' => 'statut', 'site' => 'site'];

    public function __construct(
        private readonly ApiHelper $api,
        private readonly TableHelper $table,
        private readonly ApiExceptionHandlerHelper $apiExceptionHandler,
        private readonly PieceJointeService $pieces
    )
    {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    #[IsGranted('DEMANDERETRAIT_VOIR')]
    public function index(Request $request): Response
    {
        $donnees = $this->table->handleIndex('/api/demande_retraits', $request->query->all(), self::FILTRES, self::TRIS);

        /*
            - Le droit et l'état sont deux conditions distinctes : le premier vient de la table de
              l'API, le second de la demande elle-même. Et « versable » en porte une troisième —
              accordée, pas encore servie — qui est celle du guichet.
        */
        $traiteur = $this->isGranted('DEMANDERETRAIT_TRAITER');
        $demandeur = $this->isGranted('DEMANDERETRAIT_MODIFIER');
        $payeur = $this->isGranted('PAIEMENT_PAYER');

        $donnees['items'] = array_map(function(array $demande) use ($traiteur, $demandeur, $payeur): array {
            $enAttente = ($demande['statut'] ?? '') === 'EN_ATTENTE';

            return $demande + [
                /* Le bordereau qui motive la demande, en lecture seule : il se joint à la création ou à la correction. */
                'urlJustificatif' => $this->urlJustificatif($demande),
                'urlTraitement' => $this->generateUrl('retrait.traiter', ['id' => $demande['id']]),
                'urlEdit' => $this->generateUrl('retrait.edit', ['id' => $demande['id']]),
                'urlAnnulation' => $this->generateUrl('retrait.annuler', ['id' => $demande['id']]),
                'urlVersement' => $this->generateUrl('retrait.verser', ['id' => $demande['id']]),
                'traitable' => $enAttente && $traiteur,
                'corrigeable' => $enAttente && $demandeur,
                'versable' => ($demande['attenteDeVersement'] ?? false) && $payeur,
            ];
        }, $donnees['items']);

        return $this->render('retrait/index.html.twig', $donnees + [
            'sites' => $this->options($this->api->all('/api/sites'), 'libellesite'),
            'peutDemander' => $this->isGranted('DEMANDERETRAIT_CREER'),
        ]);
    }

    /* Une seule demande en attente par planteur, et aucune si un accord dort déjà : l'API le refuse au-delà. */
    #[IsGranted('DEMANDERETRAIT_CREER')]
    #[Route('/nouvelle', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $form = $this->createForm(DemandeRetraitFormType::class, null, [
            'planteurs' => $this->planteurs(),
            'creation' => true,
        ]);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            $saisie = $form->getData();

            try {
                $demande = $this->api->post('/api/demande_retraits', [
                    'fournisseur' => '/api/fournisseurs/' . $saisie['fournisseur'], // Relation en IRI
                    'montantDemande' => $saisie['montantDemande'],
                    'motif' => $saisie['motif'],
                ]);

                $echec = $this->pieces->joindre($form, 'DEMANDE_RETRAIT', (int) ($demande['id'] ?? 0));

                $this->addFlash(
                    $echec === null ? 'success' : 'warning',
                    $this->pieces->message('Demande envoyée à votre administrateur.', $echec)
                );

                return $this->redirectToRoute('retrait.index');
            } catch(ApiException $e) {
                // Remet les violations de l'API sous les champs concernés, et renvoie une Response ou null
                if($reponse = $this->apiExceptionHandler->handle($e, $form, 'retrait.index')) {
                    return $reponse;
                }
            }
        }

        return $this->render('retrait/new.html.twig', ['form' => $form], new Response(
            status: $form->isSubmitted() && !$form->isValid() ? self::EN_ERREUR : Response::HTTP_OK
        ));
    }

    #[IsGranted('DEMANDERETRAIT_MODIFIER')]
    #[Route('/{id<\d+>}/modifier', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request): Response
    {
        $demande = $this->api->item('/api/demande_retraits/' . $id);

        $form = $this->createForm(DemandeRetraitFormType::class, [
            'montantDemande' => $demande['montantDemande'] ?? 0,
            'motif' => $demande['motif'] ?? null,
        ]);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            try {
                $this->api->patch('/api/demande_retraits/' . $id, $form->getData());

                /* La correction est aussi la SECONDE CHANCE pour la pièce : un nouveau dépôt remplace le précédent. */
                $echec = $this->pieces->joindre($form, 'DEMANDE_RETRAIT', $id);

                $this->addFlash(
                    $echec === null ? 'success' : 'warning',
                    $this->pieces->message('Demande corrigée.', $echec)
                );

                return $this->redirectToRoute('retrait.index');
            } catch(ApiException $e) {
                if($reponse = $this->apiExceptionHandler->handle($e, $form, 'retrait.index')) {
                    return $reponse;
                }
            }
        }

        return $this->render('retrait/edit.html.twig', [
            'demande' => $demande,
            /* La pièce déjà jointe, montrée au-dessus du champ qui la remplacerait : un nouveau dépôt écrase le précédent sans rien demander. */
            'urlJustificatif' => $this->urlJustificatif($demande),
            'form' => $form,
        ], new Response(status: $form->isSubmitted() && !$form->isValid() ? self::EN_ERREUR : Response::HTTP_OK));
    }

    #[IsGranted('DEMANDERETRAIT_MODIFIER')] // Annuler sa demande, c'est encore la modifier : l'API pose le même droit
    #[Route('/{id<\d+>}/annulation', name: 'annuler', methods: ['POST'])]
    public function annuler(int $id, Request $request): Response
    {
        if(!$this->jetonValide($request)) {
            $this->addFlash('danger', self::JETON_INVALIDE);
        } else {
            try {
                $this->api->patch('/api/demande_retraits/' . $id . '/annulation', []);
                $this->addFlash('success', 'Demande annulée. Le planteur peut en déposer une nouvelle.');
            } catch(ApiException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }

        return $this->redirectToRoute('retrait.index');
    }

    /*
        - La décision de l'administrateur. Elle n'écrit AUCUN mouvement : elle autorise un versement
          que l'opérateur fera au guichet. L'écran le dit, pour qu'on n'attende pas un mouvement qui
          ne viendra pas.
    */
    #[IsGranted('DEMANDERETRAIT_TRAITER')]
    #[Route('/{id<\d+>}/traitement', name: 'traiter', methods: ['GET', 'POST'])]
    public function traiter(int $id, Request $request): Response
    {
        $demande = $this->api->item('/api/demande_retraits/' . $id);

        $form = $this->createForm(TraiterRetraitFormType::class, [
            'montantAccorde' => $demande['montantDemande'] ?? null,
        ]);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            $saisie = $form->getData();

            try {
                if($saisie['decision'] === 'rejet') {
                    $this->api->patch('/api/demande_retraits/' . $id . '/rejet', ['motifRejet' => $saisie['motifRejet']]);
                    $this->addFlash('success', 'Demande rejetée.');
                } else {
                    $this->api->patch('/api/demande_retraits/' . $id . '/approbation', ['montantAccorde' => $saisie['montantAccorde']]);
                    $this->addFlash('success', 'Retrait accordé. L\'argent ne bougera qu\'au guichet, quand l\'opérateur le versera.');
                }

                return $this->redirectToRoute('retrait.index');
            } catch(ApiException $e) {
                if($reponse = $this->apiExceptionHandler->handle($e, $form, 'retrait.index')) {
                    return $reponse;
                }
            }
        }

        return $this->render('retrait/traiter.html.twig', [
            'demande' => $demande,
            /* Le papier sur lequel on tranche. En lecture seule : celui qui décide ne dépose pas la pièce de celui qui demande. */
            'urlJustificatif' => $this->urlJustificatif($demande),
            'form' => $form,
        ], new Response(status: $form->isSubmitted() && !$form->isValid() ? self::EN_ERREUR : Response::HTTP_OK));
    }

    /*
        - LE GUICHET. C'est le seul écran de cette famille où l'argent bouge : l'épargne du planteur
          et la caisse baissent ensemble, du montant accordé.
        - Le montant ne se saisit pas : il vient de l'accord. Le laisser modifier rendrait la
          décision de l'administrateur décorative.
    */
    #[IsGranted('PAIEMENT_PAYER')]
    #[Route('/{id<\d+>}/versement', name: 'verser', methods: ['GET', 'POST'])]
    public function verser(int $id, Request $request): Response
    {
        $demande = $this->api->item('/api/demande_retraits/' . $id);

        $form = $this->createForm(VersementRetraitFormType::class, [
            'modeReglement' => ($demande['fournisseur']['motifNonPayable'] ?? null) === null ? 'MOBILE_MONEY' : 'ESPECES',
            'numeroDestinataire' => $demande['fournisseur']['contact1'] ?? null,
            'reseau' => $demande['fournisseur']['reseau'] ?? null,
        ], ['reseaux' => self::RESEAUX, 'modes' => self::MODES_REGLEMENT]);
        $form->handleRequest($request);

        $mode = $form->getData()['modeReglement'] ?? null;

        // Mêmes exigences que sur un versement de pesée, et pour les mêmes raisons : l'erreur se pose sous le champ concerné
        if($form->isSubmitted() && $mode === 'MOBILE_MONEY' && ($form->getData()['numeroDestinataire'] ?? '') === '') {
            $form->get('numeroDestinataire')->addError(new \Symfony\Component\Form\FormError('Le numéro du destinataire est obligatoire pour un versement mobile money'));
        }

        if($form->isSubmitted() && $mode === 'CHEQUE' && trim((string) ($form->getData()['numeroCheque'] ?? '')) === '') {
            $form->get('numeroCheque')->addError(new \Symfony\Component\Form\FormError('Le numéro du chèque est obligatoire : c\'est lui qui permettra de le retrouver sur le relevé bancaire'));
        }

        if($form->isSubmitted() && $form->isValid()) {
            try {
                $this->api->patch('/api/demande_retraits/' . $id . '/versement', $form->getData());

                $this->addFlash('success', 'Retrait versé. L\'épargne du planteur et la caisse ont baissé du même montant.');

                return $this->redirectToRoute('retrait.index');
            } catch(ApiException $e) {
                if($reponse = $this->apiExceptionHandler->handle($e, $form, 'retrait.index')) {
                    return $reponse;
                }
            }
        }

        return $this->render('retrait/verser.html.twig', [
            'demande' => $demande,
            'form' => $form,
        ], new Response(status: $form->isSubmitted() && !$form->isValid() ? self::EN_ERREUR : Response::HTTP_OK));
    }

    /*
        - Tous les planteurs du périmètre : l'API refuse elle-même un second dépôt, ou un dépôt par
          dessus un accord qui dort, avec un message qui dit lequel. Pré-filtrer ici obligerait à
          recopier cette règle, et les deux divergeraient.
    */
    /** @return array<int, string> */
    private function planteurs(): array
    {
        return $this->options($this->api->all('/api/fournisseurs'), 'nomAvecCode');
    }
}
