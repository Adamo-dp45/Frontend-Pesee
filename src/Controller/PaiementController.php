<?php

namespace App\Controller;

use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\ApiExceptionHandlerHelper;
use App\Domain\Service\ExportService;
use App\Domain\Service\PieceJointeService;
use App\Form\PaiementFormType;
use App\Security\Exception\ApiException;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/*
    - Les versements aux planteurs, par mobile money.

    - Un versement porte toujours sur une pesée précise, et une pesée peut être payée en plusieurs
      fois : c'est ce qui fait passer son règlement de « non payée » à « partielle » puis « soldée ».

    - Rien n'est automatique : même quand le numéro du planteur arrive avec la pesée, c'est un
      opérateur qui déclenche le versement, le planteur devant lui.
*/
#[Route('/paiements', name: 'paiement.')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PaiementController extends GestionController
{
    public function __construct(
        private readonly ApiHelper $api,
        private readonly ApiExceptionHandlerHelper $apiExceptionHandler,
        private readonly ExportService $export,
        private readonly PieceJointeService $pieces
    )
    {
    }

    /*
        - IL N'Y A PLUS DE LISTE DES VERSEMENTS ICI, et plus d'adresse non plus : elle vit au bilan,
          avec sa période, ses totaux et ses exports. Les deux écrans affichaient la même table sur
          la même ressource, et deux écrans qui répondent à la même question se contredisent tôt
          ou tard : on ajoute un filtre d'un côté, on l'oublie de l'autre, et l'utilisateur conclut
          que le filtre ne marche pas.

        - Ce qui reste ici est ce qui n'est pas une liste : ENGAGER un versement, et le REÇU qu'on
          remet au planteur.
    */

    /*
        - Verser sur une pesée. L'écran affiche ce qui reste réellement dû : le montant déjà versé,
          mais aussi celui des versements en cours, sinon on peut engager deux fois la même somme
          en attendant la confirmation du premier.
    */
    #[Route('/nouveau/{operation<\d+>}', name: 'new', methods: ['GET', 'POST'])]
    #[IsGranted('PAIEMENT_PAYER')]
    public function new(int $operation, Request $request): Response
    {
        $pesee = $this->api->item('/api/operations/' . $operation);

        /*
            - Le numéro et le réseau sont pré-remplis avec ceux du planteur : c'est le cas courant, et
              les retaper devant lui est le meilleur moyen de se tromper d'un chiffre. Ils restent
              modifiables — un planteur peut donner un autre numéro le jour même.
        */
        $form = $this->createForm(PaiementFormType::class, [
            /*
                - UN CHAMP PAR PART, chacun pré-rempli de SON reste. On règle désormais la récolte, le transport, ou les deux : effacer un champ, c'est dire « on n'y touche pas ».
                - 'resteaengager…' et non « dû moins versé » : l'API décompte aussi ce qui est en vol chez la passerelle, et refuse au-delà. Pré-remplir avec la créance entière proposait un montant qu'elle allait rejeter dès qu'un versement était en cours — l'opérateur validait, et découvrait le plafond dans un message d'erreur.
                - AUCUN REPLI CALCULÉ ICI : ces deux chiffres n'existent que dans l'API, qui seule connaît la retenue, le déjà versé et le déjà engagé. Un repli maison aurait proposé un autre montant que celui qu'elle accepte.
            */
            'montantProduit' => (int) ($pesee['resteaengagerproduit'] ?? 0),
            'montantTransport' => (int) ($pesee['resteaengagertransport'] ?? 0),
            /*
                - Le mode proposé est celui que le planteur permet : s'il n'a pas de numéro exploitable, le mobile money lui est fermé et c'est l'espèce qui s'offre d'emblée. Proposer un mode qui va être refusé fait perdre un aller-retour, planteur devant soi.
            */
            'modeReglement' => ($pesee['fournisseur']['motifNonPayable'] ?? null) === null ? 'MOBILE_MONEY' : 'ESPECES',
            'numeroDestinataire' => $pesee['fournisseur']['contact1'] ?? null,
            'reseau' => $pesee['fournisseur']['reseau'] ?? null,
        ], ['reseaux' => self::RESEAUX, 'modes' => self::MODES_REGLEMENT]);
        $form->handleRequest($request);

        $modeChoisi = $form->getData()['modeReglement'] ?? null;
        $mobile = $modeChoisi === 'MOBILE_MONEY';
        $cheque = $modeChoisi === 'CHEQUE';

        /*
            - Les deux champs mobiles ne sont obligatoires QUE pour le mobile money : le formulaire ne sait pas l'exprimer seul, et l'exiger de tous aurait rendu les espèces inutilisables. L'erreur se pose sous le champ concerné plutôt que dans un bandeau — c'est là que l'opérateur regarde.
            - Posées AVANT le test de validité, sinon un formulaire déjà jugé valide partirait quand même à l'API.
        */
        if($form->isSubmitted() && $mobile) {
            if(($form->getData()['numeroDestinataire'] ?? '') === '') {
                $form->get('numeroDestinataire')->addError(new FormError('Le numéro du destinataire est obligatoire pour un versement mobile money'));
            }

            if(($form->getData()['reseau'] ?? null) === null) {
                $form->get('reseau')->addError(new FormError('Le réseau est obligatoire : sans lui, la passerelle ne sait pas où envoyer l\'argent'));
            }
        }

        /*
            - Le numéro du chèque, dans le même esprit : obligatoire pour ce mode seulement. Sans
              lui, le règlement est introuvable sur le relevé bancaire — deux chèques du même
              montant au même planteur deviennent indiscernables.
        */
        if($form->isSubmitted() && $cheque && trim((string) ($form->getData()['numeroCheque'] ?? '')) === '') {
            $form->get('numeroCheque')->addError(new FormError('Le numéro du chèque est obligatoire : c\'est lui qui permettra de le retrouver sur le relevé bancaire'));
        }

        if($form->isSubmitted() && $form->isValid()) {
            try {
                $versement = $this->api->post('/api/paiements', $form->getData() + ['operationId' => $operation]);

                /*
                    - LE JUSTIFICATIF SUIT LE VERSEMENT, en second appel : l'argent est sorti par le
                      chemin qui tient les règles, et la pièce se pose sur la ligne qui existe.
                    - L'échec du dépôt NE FAIT PAS ÉCHOUER LE VERSEMENT, et le message le dit : la
                      caisse a bougé, il ne manque qu'un papier.
                */
                $echec = $this->pieces->joindre($form, 'PAIEMENT', (int) ($versement['id'] ?? 0));

                $this->addFlash(
                    $echec === null ? 'success' : 'warning',
                    $this->pieces->message($this->messageVersement($modeChoisi), $echec)
                );

                return $this->redirectToRoute('bilan.versements');
            } catch(ApiException $e) {
                // Remet les violations de l'API sous les champs concernés, et renvoie une Response ou null
                if($reponse = $this->apiExceptionHandler->handle($e, $form, 'bilan.versements')) {
                    return $reponse;
                }
            }
        }

        return $this->render('paiement/new.html.twig', [
            'pesee' => $pesee,
            'form' => $form,
            'caisse' => $this->caisseDuPoste($pesee['site']['id'] ?? null),
        ], new Response(status: $form->isSubmitted() && !$form->isValid() ? self::EN_ERREUR : Response::HTTP_OK));
    }


    /*
        - L'état de la caisse du poste d'où partira le versement. C'est le chiffre qui manque le plus
          sur cet écran : sans lui, l'opérateur saisit un montant, valide, et découvre seulement
          alors que le poste n'a pas de quoi payer.

        - On prend la ligne de '/api/stats/caisse' plutôt que la fiche du site, parce qu'elle porte
          aussi le montant IMMOBILISÉ — ce qui est déjà sorti pour des versements en vol. Le solde
          brut, seul, promettrait un argent déjà engagé.

        - L'appel est gardé : tous les rôles qui peuvent payer voient la caisse, mais une 403 non
          gardée serait traitée comme une session perdue et renverrait à l'écran de connexion.

        @return array{siteId: int, site: string, solde: int, immobilise: int, operateur: string|null}|null
    */
    private function caisseDuPoste(?int $siteId): ?array
    {
        if($siteId === null || !$this->isGranted('MOUVEMENTCAISSE_VOIR')) {
            return null;
        }

        foreach($this->api->item('/api/stats/caisse')['parSite'] ?? [] as $ligne) {
            if(($ligne['siteId'] ?? null) === $siteId) {
                return $ligne;
            }
        }

        return null; // Poste hors du périmètre de la trésorerie : l'écran s'en passe plutôt que de mentir
    }

    /*
        - LA FICHE D'UN VERSEMENT. Elle existe pour une raison précise : le justificatif. Une pièce
          se joint au guichet, le reçu en main, et JAMAIS après coup — un argent déjà sorti ne se
          justifie pas rétroactivement. Mais il faut bien pouvoir la RELIRE, et une liste n'est pas
          l'endroit : on y cherche une ligne, on ne consulte pas un dossier.

        - Ce n'est donc pas une seconde liste déguisée. Elle répond à « que s'est-il passé sur ce
          versement-là » : les deux parts, la caisse d'où l'argent est sorti, ce que la passerelle a
          répondu, et le document qui l'accompagne.

        - 'PAIEMENT_VOIR' suffit : le cloisonnement est celui de l'API, qui rend 404 sur une ligne
          hors périmètre — indiscernable d'une ligne inexistante, comme partout ailleurs.
    */
    #[Route('/{id<\d+>}', name: 'show', methods: ['GET'])]
    #[IsGranted('PAIEMENT_VOIR')]
    public function show(int $id): Response
    {
        $versement = $this->api->item('/api/paiements/' . $id);

        return $this->render('paiement/show.html.twig', [
            'versement' => $versement,
            /* Nul quand il n'y en a pas : le gabarit n'a pas à savoir sous quelle adresse un justificatif se sert. */
            'urlJustificatif' => $this->urlJustificatif($versement),
        ]);
    }

    /*
        - Le reçu remis au planteur. Généré à la demande et jamais stocké : il ne fait que remettre en
          forme ce que porte l'API, et le régénérer donne le même document.
        - Ouvert dans un onglet ('INLINE') plutôt que téléchargé : sur un poste de terrain, on imprime
          directement depuis le lecteur.
    */
    #[Route('/{id<\d+>}/recu.pdf', name: 'recu', methods: ['GET'])]
    #[IsGranted('PAIEMENT_VOIR')]
    public function recu(int $id): Response
    {
        return $this->export->recu($this->api->item('/api/paiements/' . $id));
    }
}
