<?php

namespace App\Controller;

use App\Entity\ApiUser;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/*
    - Le socle des écrans de gestion. Rien de métier ici : les trois gestes que chacun d'eux
      répète, et qu'il vaut mieux écrire une fois.
*/
abstract class GestionController extends AbstractController
{
    /* Tous les formulaires de gestion partagent un identifiant de jeton, déclaré dans csrf.yaml. */
    protected const JETON = 'gestion';
    protected const JETON_INVALIDE = 'Votre formulaire a expiré, veuillez réessayer.';

    /*
        - Les caisses, dans l'ordre où on les lit : les billets d'abord, le flotte ensuite, la banque
          en dernier. Une seule déclaration pour tous les écrans qui en parlent — recharge,
          dotation, demande de solde — sinon les libellés divergent d'un formulaire à l'autre et on
          finit par ne plus savoir laquelle est laquelle.
        - Les clés sont les valeurs que l'API attend ; seuls les libellés sont à nous.
    */
    /*
        - DEUX LISTES, ET NON PLUS UNE, depuis l'arrivée du chèque. Elles ne décrivent pas le même
          niveau : l'entreprise tient trois caisses, un pont bascule n'en tient que deux. Un carnet
          de chèques ne se dote pas à une barrière de pesage.
        - La liste unique d'avant était commode tant que les deux niveaux se ressemblaient. Laissée
          commune, elle aurait proposé « caisse bancaire » dans le menu déroulant d'un opérateur,
          qui aurait pu la réclamer pour son poste — l'API refuse, mais seulement une fois la
          demande déposée, et c'est l'administrateur qui l'aurait découvert.
    */
    public const CAISSES_SITE = [
        'PHYSIQUE' => 'Caisse physique — les espèces du tiroir',
        'NUMERIQUE' => 'Caisse numérique — le flotte mobile money',
    ];

    public const CAISSES_ENTREPRISE = self::CAISSES_SITE + [
        'BANCAIRE' => 'Caisse bancaire — le compte sur lequel les chèques sont tirés',
    ];

    /*
        - Les réseaux mobiles. Elle était recopiée à l'identique dans deux contrôleurs, et un
          troisième écran de versement en aurait fait trois exemplaires à tenir d'accord avec
          l'énumération de l'API. Une seule, ici, avec les caisses et les modes.
    */
    public const RESEAUX = ['ORANGE', 'MTN', 'MOOV', 'WAVE'];

    /** Les modes de règlement d'un versement, dans le même esprit. */
    /*
        - LE MOBILE MONEY EST FERMÉ tant qu'un vrai agrégateur n'est pas en place. La ligne est
          commentée et non supprimée : c'est elle qu'on rouvrira. L'API refuse de toute façon un
          mode qu'elle ne liste plus — l'écran n'est pas la garde, il la double.
    */
    public const MODES_REGLEMENT = [
        'ESPECES' => 'Espèces — remises en main propre',
        // 'MOBILE_MONEY' => 'Mobile money — envoyées sur un téléphone',
        'CHEQUE' => 'Chèque — tiré sur le compte en banque de l\'entreprise',
    ];

    /*
        - Turbo n'affiche une réponse à un POST que si elle redirige ou porte un statut d'erreur.
          Un formulaire réaffiché en 200 resterait muet.
    */
    protected const EN_ERREUR = Response::HTTP_UNPROCESSABLE_ENTITY;

    /**
     * CE QUE L'ÉCRAN DIT APRÈS UN VERSEMENT, et il ne dit pas la même chose selon le mode.
     *
     * Trois modes, trois vérités sur l'argent — et le chèque est le seul qui ne touche pas la
     * caisse du poste. Le dire évite que l'opérateur cherche l'écart dans son tiroir.
     *
     * Écrit ici parce que DEUX écrans versent : le formulaire complet et la file du guichet. Deux
     * copies de ces trois phrases finiraient par ne plus dire la même chose du même geste.
     */
    protected function messageVersement(?string $mode): string
    {
        return match($mode) {
            'MOBILE_MONEY' => 'Versement engagé. Il sera confirmé par la passerelle.',
            'CHEQUE' => 'Chèque enregistré. Il est tiré sur le compte en banque de l\'entreprise : la caisse du poste n\'a pas bougé.',
            default => 'Versement enregistré. Les espèces ont quitté la caisse du poste.',
        };
    }

    protected function jetonValide(Request $request): bool
    {
        return $this->isCsrfTokenValid(self::JETON, (string) $request->request->get('_csrf_token'));
    }

    protected function utilisateur(): ApiUser
    {
        $utilisateur = $this->getUser();
        \assert($utilisateur instanceof ApiUser);

        return $utilisateur;
    }

    /** Une chaîne vidée par l'utilisateur vaut null, pas la chaîne vide. */
    protected function ouNull(mixed $valeur): ?string
    {
        $texte = trim((string) $valeur);

        return $texte === '' ? null : $texte;
    }

    protected function entierOuNull(mixed $valeur): ?int
    {
        $texte = trim((string) $valeur);

        return $texte === '' ? null : (int) $texte;
    }

    /*
        - LE CHEMIN VERS LE JUSTIFICATIF D'UNE LIGNE, ou rien. Six écrans le composent — les
          versements et leur fiche, le grand livre, les trois demandes — et la règle tient en une
          phrase : la ligne publie sa pièce, le routeur donne l'adresse.

        - UNE SEULE MÉTHODE parce que c'est un NOM DE ROUTE qu'on recopierait sinon six fois. Le
          jour où '/justificatifs/{id}' change, un oubli ne lèverait pas à la compilation : il
          rendrait un lien mort sur un écran, et seulement sur celui-là.

        - NULL EST UNE RÉPONSE, pas un trou : la plupart des lignes n'ont pas de pièce, et la
          cellule affiche un tiret. Composer l'URL quand même donnerait un lien qui répond 404, ce
          qui ferait douter du document plutôt que de son absence.

        @param array<string, mixed> $ligne
    */
    protected function urlJustificatif(array $ligne): ?string
    {
        return isset($ligne['pieceJointe']['id'])
            ? $this->generateUrl('justificatif.voir', ['id' => $ligne['pieceJointe']['id']])
            : null;
    }

    /*
        - Les options d'une liste déroulante, indexées par identifiant.

        - Construire cette carte côté Twig ne marche pas : le filtre 'merge' se comporte comme
          'array_merge', qui renumérote les clés entières. Les options prenaient alors les valeurs
          0, 1, 2… au lieu des identifiants, et le formulaire postait un site inexistant.
    */
    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array<int, string>
     */
    protected function options(array $items, string $libelle): array
    {
        $options = [];

        foreach ($items as $item) {
            $options[(int) $item['id']] = (string) $item[$libelle];
        }

        return $options;
    }

    /*
        - LA PÉRIODE D'UN FILTRE DE TABLE, traduite en deux bornes d'API. Elle ne se RELAIE pas
          comme les autres filtres : le composant écrit 'periode_debut' et 'periode_fin' dans
          l'URL, l'API attend 'champ[after]' et 'champ[before]'. Les noms ne se rencontrent nulle
          part, d'où cette traduction — et elle n'a rien à faire dans la liste blanche des filtres,
          qui ne sait que recopier une clé sur une autre.

        - LA BORNE HAUTE COUVRE LA JOURNÉE ENTIÈRE, et c'est tout l'intérêt de la méthode. Sans
          l'heure, « au 24/11 » s'arrête à minuit et laisse dehors toutes les lignes du jour qu'on
          vient de demander. L'utilisateur voit une liste qui s'arrête la veille, sans un mot pour
          le lui dire : il croit à un trou dans les données.

        - LE CHAMP EST UN PARAMÈTRE parce que les écrans ne datent pas la même chose : une pesée
          par sa sortie du pont ('peseeAt2'), un geste du journal ou un envoi de poste par leur
          création. Trois écrans écrivaient sinon trois fois les mêmes six lignes, et la troisième
          aurait fini par oublier les 23:59:59.

        - UNE BORNE VIDE DISPARAÎT, elle ne devient pas une date par défaut : « depuis le début »
          et « jusqu'à aujourd'hui » sont des réponses légitimes, et un filtre à moitié rempli ne
          doit pas inventer l'autre moitié.

        @return array<string, string>
    */
    protected function bornesDePeriode(Request $request, string $champ): array
    {
        $debut = trim((string) $request->query->get('periode_debut', ''));
        $fin = trim((string) $request->query->get('periode_fin', ''));

        return array_filter([
            $champ . '[after]' => $debut !== '' ? $debut : null,
            $champ . '[before]' => $fin !== '' ? $fin . ' 23:59:59' : null,
        ], static fn(?string $borne): bool => $borne !== null);
    }
}
