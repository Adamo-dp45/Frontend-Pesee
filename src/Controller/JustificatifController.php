<?php

namespace App\Controller;

use App\Domain\Helper\ApiHelper;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/*
    - POURQUOI CET ÉCRAN EXISTE : un lien ne porte pas de jeton. La pièce est servie par l'API,
      derrière un `Bearer`, et un `<a href>` vers elle arriverait sans rien — 401, ou l'écran de
      connexion de l'API dans un nouvel onglet. Le web va donc la chercher avec SON jeton et la
      remet au navigateur.

    - IL NE DÉCIDE DE RIEN, et c'est la règle de toute l'application : aucun contrôle de périmètre
      ici, aucune liste de ressources autorisées. L'API répond 403 si la ligne n'est pas visible,
      404 si elle n'existe pas, et 'ApiExceptionSubscriber' traduit les deux. Refaire le test ici
      en ferait un second endroit à tenir d'accord avec le premier.

    - UN SEUL CHEMIN POUR LES CINQ CIBLES. Une pièce est une pièce, qu'elle justifie un versement,
      une dotation ou une demande : c'est la LIGNE qui décide de qui la voit, pas l'écran d'où l'on
      vient. Cinq routes auraient fini par diverger sur exactement cette question.

    - 'INLINE' et non en téléchargement : un bordereau se regarde, et le plus souvent sur un
      téléphone. Le nom d'origine suit quand même, pour la fois où on l'enregistre.
*/
#[Route('/justificatifs', name: 'justificatif.')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class JustificatifController extends AbstractController
{
    public function __construct(private readonly ApiHelper $api)
    {
    }

    #[Route('/{id<\d+>}', name: 'voir', methods: ['GET'])]
    public function voir(int $id): Response
    {
        $fichier = $this->api->raw('/api/piece_jointes/' . $id . '/fichier');

        $reponse = new Response($fichier['body'], Response::HTTP_OK, [
            'Content-Type' => $fichier['content_type'],
            /* Celui de l'API, qui porte le nom d'origine ; un repli au cas où elle ne le mettrait plus */
            'Content-Disposition' => $fichier['disposition'] ?? 'inline',
        ]);

        /*
            - 'nosniff' : le type vient de l'API, qui l'a elle-même reçu au dépôt. Sans cet en-tête,
              un navigateur qui renifle le contenu pourrait exécuter en HTML ce qui a été déposé
              comme une image.
            - 'no-store' : un justificatif est une pièce comptable d'un client. Elle n'a rien à
              faire dans le cache d'un poste partagé, ni dans celui d'un relais.
        */
        $reponse->headers->set('X-Content-Type-Options', 'nosniff');
        $reponse->headers->set('Cache-Control', 'private, no-store');

        return $reponse;
    }
}
