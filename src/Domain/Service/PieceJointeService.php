<?php

namespace App\Domain\Service;

use App\Domain\Helper\ApiHelper;
use App\Form\Champ\Justificatif;
use App\Security\Exception\ApiException;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/*
    - LA LIGNE D'ABORD, SA PIÈCE ENSUITE. Deux appels, et c'est volontaire : l'API crée la ligne
      par son chemin habituel — celui qui tient les règles d'argent — et le justificatif se pose
      sur une ligne qui EXISTE. Faire voyager le fichier avec le versement aurait obligé à ouvrir
      le multipart jusque dans les processors de caisse, qu'on ne touche pas pour un besoin
      d'affichage.

    - UN SERVICE ET NON UNE MÉTHODE DE 'GestionController' : les contrôleurs injectent chacun leur
      propre 'ApiHelper' en privé, que le socle ne voit pas. Cinq écrans appellent ceci, et la
      recopie aurait fait cinq versions du message d'échec.

    - LE FORMULAIRE A DÉJÀ REFUSÉ ce qui était trop gros ou mal formé ('Form\Champ\Justificatif') :
      quand on arrive ici, le dépôt réussit, sauf panne. Mais si l'API refuse quand même, LA LIGNE
      EXISTE DÉJÀ et aucun écran ne permet encore de réessayer — d'où un motif rendu à l'appelant
      plutôt qu'un échec muet qui laisserait croire le document joint.

    - IL NE LÈVE JAMAIS. Un justificatif manquant ne doit pas faire croire que le versement a
      échoué : l'argent est sorti, c'est ça qu'il faut annoncer d'abord, et la pièce ensuite.
*/
final class PieceJointeService
{
    public function __construct(private readonly ApiHelper $api)
    {
    }

    /**
     * Dépose la pièce saisie dans ce formulaire sur la ligne qui vient d'être créée.
     *
     * @param 'PAIEMENT'|'MOUVEMENT_CAISSE'|'DEMANDE_SOLDE'|'DEMANDE_PRELEVEMENT'|'DEMANDE_RETRAIT' $ressource
     *
     * @return string|null Le motif de l'échec, ou null s'il n'y avait rien à joindre ou que tout s'est bien passé
     */
    public function joindre(FormInterface $formulaire, string $ressource, int $id): ?string
    {
        if(!$formulaire->has('justificatif')) {
            return null;
        }

        return $this->deposer(
            $formulaire->get('justificatif')->getData(),
            $ressource,
            $id,
            $this->texte($formulaire, 'justificatifReference'),
            $this->texte($formulaire, 'justificatifLibelle')
        );
    }

    /*
        - LE DÉPÔT SANS FORMULAIRE SYMFONY. Les deux écrans du guichet — la modale de versement et
          le versement groupé — sont rendus par React et postent un formulaire HTML nu : il n'y a
          ni 'FormInterface', ni contraintes de validation, donc rien n'aurait refusé un fichier
          avant de le téléverser.

        - D'OÙ LE CONTRÔLE ICI, sur les constantes de 'Form\Champ\Justificatif' — les mêmes que
          celles du formulaire, donc une seule borne à tenir. Il évite surtout d'envoyer vingt
          mégaoctets à l'API pour s'en faire refuser : 'ApiHelper::multipart()' charge le fichier
          ENTIER en mémoire, deux fois.

        @param 'PAIEMENT'|'MOUVEMENT_CAISSE'|'DEMANDE_SOLDE'|'DEMANDE_PRELEVEMENT'|'DEMANDE_RETRAIT' $ressource
        @return string|null Le motif de l'échec, ou null s'il n'y avait rien à joindre ou que tout s'est bien passé
    */
    public function deposer(mixed $fichier, string $ressource, int $id, string $reference = '', string $libelle = ''): ?string
    {
        /* Le champ est facultatif : ne rien joindre est le cas courant, et ce n'est pas un échec. */
        if(!$fichier instanceof UploadedFile) {
            return null;
        }

        if($refus = $this->refuser($fichier)) {
            return $refus;
        }

        try {
            $this->api->multipart('/api/piece_jointes', [
                'ressource' => $ressource,
                'ressourceId' => $id,
                'reference' => $reference,
                'libelle' => $libelle,
            ], ['fichier' => $fichier]);

            return null;
        } catch(ApiException $e) {
            return $e->getMessage();
        }
    }

    /*
        - LE MÊME PAPIER SUR PLUSIEURS LIGNES. Un versement groupé donne UNE décharge pour N
          pesées : le planteur en signe une seule. Le modèle, lui, tient une pièce PAR ligne
          d'argent, sans exception — c'est ce qui permet de dire d'une ligne qu'elle est justifiée
          sans avoir à remonter à un lot.

        - On dépose donc le même document N fois, et oui, cela fait N copies sur le disque. La
          solution d'en face — l'accrocher à la première seulement — ferait paraître les autres
          injustifiées, et c'est le genre de détail qui se découvre devant un contrôleur.

        - LE PREMIER ÉCHEC ARRÊTE TOUT et se rend tel quel : si le fichier est refusé, il le sera
          autant de fois, et répéter la panne n'apprend rien de plus.

        @param list<int> $ids
    */
    public function deposerSurPlusieurs(mixed $fichier, string $ressource, array $ids, string $reference = '', string $libelle = ''): ?string
    {
        /*
            - UNE LISTE VIDE AVEC UN FICHIER EN MAIN EST UNE ANOMALIE, et c'est le seul endroit où
              elle se verrait. Un lot qui n'écrit rien lève côté API ; arriver ici sans identifiant
              veut dire que la réponse ne les porte pas — un champ retiré de la sortie, un cache de
              sérialiseur resté froid. La boucle ne ferait alors rien, rendrait null, et l'écran
              annoncerait un versement réussi avec une décharge qui n'existe nulle part.
        */
        if($ids === [] && $fichier instanceof UploadedFile) {
            return 'les versements écrits n\'ont pas été nommés par l\'API.';
        }

        foreach($ids as $id) {
            if($echec = $this->deposer($fichier, $ressource, (int) $id, $reference, $libelle)) {
                return $echec;
            }
        }

        return null;
    }

    /*
        - Ce qu'on refuse sans appeler l'API, et avec le mot qui le dit. Les deux erreurs d'un
          opérateur pressé sont le mauvais format et le fichier trop gros ; un message générique
          le ferait réessayer trois fois le même scan.
    */
    private function refuser(UploadedFile $fichier): ?string
    {
        /* PHP a déjà rejeté le téléversement : quota du serveur, disque plein, envoi interrompu. Son propre message est plus précis que tout ce qu'on écrirait ici. */
        if(!$fichier->isValid()) {
            return $fichier->getErrorMessage();
        }

        if($fichier->getSize() > Justificatif::TAILLE_MAX_OCTETS) {
            return 'le fichier dépasse 5 Mo.';
        }

        /* Le type DEVINÉ d'après le contenu, jamais celui annoncé par le navigateur : l'extension d'un fichier ne prouve rien. */
        if(!in_array((string) $fichier->getMimeType(), Justificatif::FORMATS, true)) {
            return 'seuls les fichiers PDF, JPEG, PNG et WEBP sont acceptés.';
        }

        return null;
    }

    /**
     * Ce que l'écran doit dire après coup, en une phrase.
     *
     * La ligne est enregistrée dans les deux cas : le message ne parle que de la pièce, et il le
     * dit assez clairement pour qu'on sache qu'il reste quelque chose à faire.
     */
    public function message(string $succes, ?string $echec): string
    {
        return $echec === null
            ? $succes
            : sprintf('%s En revanche, le justificatif n\'a pas pu être joint : %s', $succes, $echec);
    }

    private function texte(FormInterface $formulaire, string $champ): string
    {
        return $formulaire->has($champ) ? trim((string) $formulaire->get($champ)->getData()) : '';
    }
}
