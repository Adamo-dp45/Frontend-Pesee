<?php

namespace App\Controller;

use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\ApiExceptionHandlerHelper;
use App\Domain\Service\PieceJointeService;
use App\Form\DotationFormType;
use App\Form\RechargeFormType;
use App\Security\Exception\ApiException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/*
    - DEUX caisses — les espèces et le flotte mobile money — à DEUX niveaux : l'entreprise les
      détient, elle en dote celles de ses ponts bascules, et chacune reste dans sa nature. L'argent
      ne passe pas d'une caisse à l'autre : cela se fait à la banque ou chez l'agrégateur.

    - La caisse à deux niveaux : l'entreprise détient ses soldes, elle en dote ses ponts
      bascules, et c'est depuis la caisse d'un site que les planteurs sont payés.

    - Le grand livre est la pièce maîtresse. Chaque écriture porte le solde avant et après :
      deux lignes qui se suivent doivent se chaîner. C'est ce qui rend une erreur détectable.

    - Le montant immobilisé explique l'écart entre ce qu'un opérateur croit avoir et ce qu'il peut
      réellement engager : des versements sont sortis de la caisse sans être encore confirmés.
*/
#[Route('/caisse', name: 'caisse.')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CaisseController extends GestionController
{
    public function __construct(
        private readonly ApiHelper $api,
        private readonly ApiExceptionHandlerHelper $apiExceptionHandler,
        private readonly PieceJointeService $pieces
    )
    {
    }

    /*
        - LA TRÉSORERIE : CE QU'ON A, et rien d'autre. Les soldes de l'entreprise, ceux de chaque
          poste, ce qui est immobilisé, ce qu'on doit aux planteurs — et les deux gestes qui
          déplacent ces soldes, recharger et doter.

        - LE GRAND LIVRE A QUITTÉ CET ÉCRAN pour le bilan des caisses. Il y était affiché une
          seconde fois, sans période et sans totaux, alors que le bilan le porte avec les deux.
          Deux listes de la même ressource côte à côte finissent par ne plus filtrer pareil, et
          celui qui lit la mauvaise n'a aucun moyen de s'en apercevoir.

        - Ce qu'il reste ici tient en une phrase : des SOLDES, pas des flux. Un poste peut n'avoir
          rien reçu du mois et avoir le tiroir plein ; la période ne veut rien dire sur cet écran,
          et c'est pour ça qu'il n'en a pas.
    */
    #[Route('', name: 'index', methods: ['GET'])]
    #[IsGranted('MOUVEMENTCAISSE_VOIR')]
    public function index(): Response
    {
        return $this->render('caisse/index.html.twig', [
            'caisse' => $this->api->item('/api/stats/caisse'),
            'rechargeable' => $this->isGranted('ENTREPRISE_RECHARGER'),
            // Doter a son propre écran : sans le droit, la colonne ne mène qu'à la fiche du poste
            'dotable' => $this->isGranted('SITE_ATTRIBUER'),
        ]);
    }

    /*
        - Recharge du solde de l'entreprise : une entrée d'argent venue de l'extérieur. Saisie à la
          main par l'administrateur, et historisée comme tout le reste.
        - Le super administrateur n'y a pas accès : il gère les clients, pas leur argent.
    */
    #[Route('/recharge', name: 'recharge', methods: ['GET', 'POST'])]
    #[IsGranted('ENTREPRISE_RECHARGER')]
    public function recharge(Request $request): Response
    {
        $form = $this->createForm(RechargeFormType::class, null, ['caisses' => self::CAISSES_ENTREPRISE]);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            try {
                /*
                    - L'API rend désormais L'ÉCRITURE et non l'entreprise : c'est elle qui porte le
                      bordereau. Le solde, lui, se relit à l'écran suivant.
                */
                $ecriture = $this->api->post('/api/me/entreprise/recharge', $this->sansJustificatif($form->getData()));

                $echec = $this->pieces->joindre($form, 'MOUVEMENT_CAISSE', (int) ($ecriture['id'] ?? 0));

                $this->addFlash(
                    $echec === null ? 'success' : 'warning',
                    $this->pieces->message('Caisse rechargée.', $echec)
                );

                return $this->redirectToRoute('caisse.index');
            } catch(ApiException $e) {
                // Remet les violations de l'API sous les champs concernés, et renvoie une Response ou null
                if($reponse = $this->apiExceptionHandler->handle($e, $form, 'caisse.index')) {
                    return $reponse;
                }
            }
        }

        return $this->render('caisse/recharge.html.twig', [
            'entreprise' => $this->api->item('/api/me/entreprise'),
            'form' => $form,
        ], new Response(status: $form->isSubmitted() && !$form->isValid() ? self::EN_ERREUR : Response::HTTP_OK));
    }

    /*
        - DOTER A SON PROPRE ÉCRAN, et ne vit plus sur la fiche d'un poste. Ce qui change :

          · le poste est un CHAMP — doter trois postes le matin ne demande plus trois fiches ;
          · les soldes de l'entreprise sont SOUS LES YEUX pendant la saisie, et c'est la question
            qu'on se pose en dotant ; la fiche d'un site ne les montrait pas ;
          · un échec revient DANS LE FORMULAIRE, sous le champ fautif. L'ancienne version postait
            sur une route sans vue : tout refus devenait un bandeau rouge sur la fiche, et la
            saisie était perdue.

        - LE POSTE RESTE DANS L'URL DE L'API : '/api/sites/{id}/dotation'. C'est son 'ATTRIBUER'
          qui est vérifié, sur l'objet — un poste d'une autre entreprise répond 403, et le champ
          ne le proposait de toute façon pas.
    */
    #[Route('/dotation', name: 'dotation', methods: ['GET', 'POST'])]
    #[IsGranted('SITE_ATTRIBUER')]
    public function dotation(Request $request): Response
    {
        $sites = $this->api->all('/api/sites');

        $form = $this->createForm(DotationFormType::class, [
            // Le bouton « Doter » de la trésorerie amène ici avec son poste déjà choisi
            'site' => $this->entierOuNull($request->query->get('site')),
            /* Les autres clés sont posées à vide : un formulaire à données tableau lit chacun de ses champs dans ce tableau */
            'caisse' => null,
            'montant' => null,
            'motif' => null,
        ], [
            'caisses' => self::CAISSES_SITE, // Pas la banque : un poste n'y tient pas de compte
            'sites' => $this->postesDotables($sites),
        ]);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            $saisie = $form->getData();
            $siteId = (int) $saisie['site'];

            try {
                $ecriture = $this->api->patch(
                    '/api/sites/' . $siteId . '/dotation',
                    $this->sansJustificatif(array_diff_key($saisie, ['site' => null]))
                );

                /*
                    - L'API met EN TÊTE l'écriture du poste, celle qui reçoit : c'est à elle que la
                      décharge se rattache, et c'est la seule des deux que l'opérateur peut lire.
                */
                $echec = $this->pieces->joindre($form, 'MOUVEMENT_CAISSE', (int) ($ecriture['id'] ?? 0));

                $this->addFlash(
                    $echec === null ? 'success' : 'warning',
                    $this->pieces->message(
                        sprintf('%s dotée. L\'argent a quitté la même caisse de l\'entreprise.', self::CAISSES_SITE[$saisie['caisse']] ?? 'Caisse'),
                        $echec
                    )
                );

                return $this->redirectToRoute('caisse.index');
            } catch(ApiException $e) {
                if($reponse = $this->apiExceptionHandler->handle($e, $form, 'caisse.index')) {
                    return $reponse;
                }
            }
        }

        return $this->render('caisse/dotation.html.twig', [
            'entreprise' => $this->api->item('/api/me/entreprise'),
            'form' => $form,
        ], new Response(status: $form->isSubmitted() && !$form->isValid() ? self::EN_ERREUR : Response::HTTP_OK));
    }

    /*
        - LES POSTES, BLOQUÉS COMPRIS, MAIS NOMMÉS COMME TELS. Les retirer de la liste aurait
          laissé l'administrateur chercher un poste absent sans savoir pourquoi ; les laisser nus
          lui aurait fait doter une caisse gelée sans s'en apercevoir.

        @param list<array<string, mixed>> $sites
        @return array<int, string>
    */
    private function postesDotables(array $sites): array
    {
        $options = [];

        foreach($sites as $site) {
            $options[(int) $site['id']] = ($site['statut'] ?? '') === 'BLOQUE'
                ? sprintf('%s — bloqué', (string) $site['libellesite'])
                : (string) $site['libellesite'];
        }

        return $options;
    }

    /*
        - LES TROIS CHAMPS DU JUSTIFICATIF NE PARTENT PAS AVEC LA LIGNE. Ils sont déclarés
          'mapped: false', donc absents de '$form->getData()' — mais la règle mérite d'être écrite
          ici plutôt que supposée : le jour où l'un d'eux serait mappé par mégarde, il partirait
          dans la charge utile d'un geste qui déplace de l'argent, et l'API refuserait la dotation
          pour un champ d'affichage.

        @param array<string, mixed> $saisie
        @return array<string, mixed>
    */
    private function sansJustificatif(array $saisie): array
    {
        return array_diff_key($saisie, [
            'justificatif' => null,
            'justificatifReference' => null,
            'justificatifLibelle' => null,
        ]);
    }
}
