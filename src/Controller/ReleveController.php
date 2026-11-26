<?php

namespace App\Controller;

use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\Periode;
use App\Domain\Releve\ReleveEntreprise;
use App\Domain\Releve\RelevePlanteur;
use App\Domain\Service\ExportService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/*
    - LES RELEVÉS, et ce qui les sépare des BILANS. Un bilan répond à « montre-moi les lignes qui
      correspondent à ces filtres » : il se consulte à l'écran, se trie, se filtre. Un relevé
      répond à « donne-moi un document à remettre » : il croise plusieurs ressources, porte une
      position de clôture, et sa forme est figée parce qu'elle sort de l'entreprise.

    - D'OÙ UN ÉCRAN À PART. Les mettre en boutons supplémentaires sur les bilans aurait mélangé
      deux gestes : on y choisit déjà une période et des filtres, et un troisième bouton qui rend
      un document d'une autre nature se confond avec les deux exports déjà présents.

    - L'ÉCRAN NE RÉSUME RIEN : il ne porte que les paramètres. Un aperçu à l'écran serait un
      quatrième endroit où lire les mêmes chiffres, avec le risque habituel — deux écrans de la
      même donnée finissent par ne plus filtrer pareil.

    - 'PAIEMENT_VOIR' suffit à ouvrir la page : c'est le droit que partagent tous ceux qui ont une
      raison de tirer un relevé. Chaque appel reste gardé par l'API de toute façon.
*/
#[Route('/releves', name: 'releve.')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
#[IsGranted('PAIEMENT_VOIR')]
final class ReleveController extends GestionController
{
    public function __construct(
        private readonly ApiHelper $api,
        private readonly ExportService $export,
        private readonly RelevePlanteur $planteurs,
        private readonly ReleveEntreprise $entreprises
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->render('releve/index.html.twig', [
            'periode' => Periode::depuis($request),
            /*
                - 'all()' et non 'collection()' : l'API plafonne une page à cent lignes et tronque
                  en SILENCE. Le cent unième planteur manquerait à la liste sans qu'une erreur ne
                  le dise, et son relevé deviendrait impossible à tirer depuis cet écran.
            */
            'planteurs' => $this->options($this->api->all('/api/fournisseurs'), 'nomAvecCode'),
            'sites' => $this->options($this->api->all('/api/sites'), 'libellesite'),
        ]);
    }

    /*
        - LE RELEVÉ D'UN PLANTEUR. Le format est dans l'URL et non dans un champ : deux boutons,
          deux adresses, et un relevé se partage par son lien.
        - L'ÉPARGNE EST OPTIONNELLE, et la case n'est pas qu'un affichage : elle ajoute la colonne
          des retenues aux livraisons. Une mise en compte est de l'argent qu'on ne verse pas, et la
          taire ferait passer une pesée soldée pour un impayé.
    */
    #[Route('/planteur.{format<pdf|xlsx>}', name: 'planteur', methods: ['GET'])]
    public function planteur(string $format, Request $request): Response
    {
        $planteurId = $this->entierOuNull($request->query->get('planteur'));

        if ($planteurId === null) {
            $this->addFlash('danger', 'Choisissez un planteur avant de tirer son relevé.');

            return $this->redirectToRoute('releve.index', $request->query->all());
        }

        $releve = $this->planteurs->assembler(
            $planteurId,
            Periode::depuis($request),
            $request->query->getBoolean('epargne')
        );

        return $format === 'xlsx' ? $this->export->releveExcel($releve) : $this->export->relevePdf($releve);
    }

    /*
        - LE RELEVÉ DE L'ENTREPRISE, sur tous les postes ou sur un seul. Le libellé du poste est
          résolu ICI plutôt que dans l'assembleur : celui-ci n'a pas à redemander la liste des
          sites pour écrire un sous-titre.
    */
    #[Route('/entreprise.{format<pdf|xlsx>}', name: 'entreprise', methods: ['GET'])]
    public function entreprise(string $format, Request $request): Response
    {
        $siteId = $this->entierOuNull($request->query->get('site'));
        $sites = $this->options($this->api->all('/api/sites'), 'libellesite');

        $releve = $this->entreprises->assembler(
            Periode::depuis($request),
            $siteId,
            $siteId === null ? null : ($sites[$siteId] ?? null)
        );

        return $format === 'xlsx' ? $this->export->releveExcel($releve) : $this->export->relevePdf($releve);
    }
}
