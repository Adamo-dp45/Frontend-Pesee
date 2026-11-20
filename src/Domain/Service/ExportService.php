<?php

namespace App\Domain\Service;

use App\Domain\Export\Etat;
use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\Periode;
use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Twig\Environment;

/*
    - Les exports des bilans, produits côté serveur. CE QU'ON SORT est décrit par 'Etat' ; ce
      fichier ne sait que fabriquer un classeur et un document.

    - Le point qui change tout : ils REPAGINENT l'API pour sortir l'intégralité du résultat
      filtré. L'ancien code exportait en lisant le tableau HTML affiché, donc uniquement la page
      en cours — un bilan de trois mille pesées produisait un fichier de vingt-cinq lignes, sans
      que rien ne le signale.

    - Un plafond existe malgré tout : au-delà, on préfère un fichier tronqué avec un avertissement
      à une requête qui expire au bout de deux minutes.
*/
final class ExportService
{
    /*
        - LA TAILLE DE PAGE EST CELLE DE L'API, pas un souhait. Elle plafonne une page à
          'pagination_maximum_items_per_page' et TRONQUE en silence au-delà : demander 500 en
          rendait 100, et la boucle qui s'arrêtait « quand une page n'est pas pleine » comparait
          100 à 500 — jamais égal, donc sortie dès la PREMIÈRE page. Un export filtré sur mille
          pesées en rendait cent, sans une ligne d'avertissement, et personne ne pouvait le voir
          sur le fichier lui-même.

        - D'où la constante partagée plutôt qu'un nombre recopié : le jour où l'API relèvera son
          plafond, il n'y aura rien à retrouver ici.
    */
    private const PAR_PAGE = ApiHelper::PAGE_MAX;
    private const LIGNES_MAX = 20_000;

    public function __construct(
        private readonly ApiHelper $api,
        private readonly Environment $twig
    ) {
    }

    /** @param array<string, mixed> $requete Les paramètres d'API du résultat filtré, construits par le contrôleur */
    public function excel(Etat $etat, array $requete, Periode $periode): StreamedResponse
    {
        $lignes = $this->rassembler($etat->endpoint, $requete);
        $colonnes = $etat->colonnes;

        $classeur = new Spreadsheet();
        $feuille = $classeur->getActiveSheet();
        $feuille->setTitle($etat->titre);

        $feuille->fromArray(array_values($colonnes), null, 'A1');

        $entete = $feuille->getStyle('A1:' . $feuille->getHighestColumn() . '1');
        $entete->getFont()->setBold(true);
        $entete->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1E3A5F');
        $entete->getFont()->getColor()->setRGB('FFFFFF');
        $entete->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $numero = 2;
        foreach ($lignes as $ligne) {
            $feuille->fromArray($this->versLigne($etat, $ligne), null, 'A' . $numero);
            ++$numero;
        }

        foreach (range('A', $feuille->getHighestColumn()) as $colonne) {
            $feuille->getColumnDimension($colonne)->setAutoSize(true);
        }

        // La ligne d'en-tête reste visible au défilement : un bilan se lit sur des centaines de lignes
        $feuille->freezePane('A2');

        $reponse = new StreamedResponse(static function () use ($classeur): void {
            (new Xlsx($classeur))->save('php://output');
        });

        $reponse->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $reponse->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $this->nomFichier($etat, $periode, 'xlsx')
        ));

        return $reponse;
    }

    /** @param array<string, mixed> $requete Les paramètres d'API du résultat filtré, construits par le contrôleur */
    public function pdf(Etat $etat, array $requete, Periode $periode): Response
    {
        $lignes = $this->rassembler($etat->endpoint, $requete);
        $colonnes = $etat->colonnes;

        $html = $this->twig->render('bilan/export.html.twig', [
            'titre' => $etat->titre,
            'colonnes' => $colonnes,
            // Le gabarit ne devine pas ce qui est un nombre : on le lui dit
            'numeriques' => $etat->numeriques,
            'lignes' => array_map(
                fn (array $ligne) => array_combine(array_keys($colonnes), $this->versLigne($etat, $ligne)),
                $lignes
            ),
            'periode' => $periode,
            'nbLignes' => count($lignes),
            'totaux' => ($etat->totaux)($lignes),
        ]);

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        // Paysage : quinze colonnes ne tiennent pas en portrait
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return new Response($dompdf->output(), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_INLINE,
                $this->nomFichier($etat, $periode, 'pdf')
            ),
        ]);
    }

    /*
        - Le reçu d'un versement, en A5 portrait : c'est un justificatif de main à main, pas un état.
          Le planteur repart avec, et la RÉFÉRENCE est ce qui permet de retrouver l'opération auprès
          de la passerelle en cas de contestation — d'où sa place en évidence.

        - Le reçu se génère à la demande et n'est pas stocké : il ne fait que remettre en forme des
          données qui vivent dans l'API. Le régénérer donne exactement le même document.

        @param array<string, mixed> $paiement Le versement tel que l'API le rend
    */
    public function recu(array $paiement): Response
    {
        $html = $this->twig->render('paiement/recu.html.twig', ['paiement' => $paiement]);

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A5', 'portrait');
        $dompdf->render();

        return new Response($dompdf->output(), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_INLINE,
                sprintf('recu_%s.pdf', $paiement['reference'] ?? 'versement')
            ),
        ]);
    }

    /**
     * Parcourt toutes les pages du résultat filtré.
     *
     * @param array<string, mixed> $requete
     *
     * @return list<array<string, mixed>>
     */
    private function rassembler(string $endpoint, array $requete): array
    {
        $requete['itemsPerPage'] = self::PAR_PAGE;

        $lignes = [];
        $page = 1;

        do {
            $requete['page'] = $page;
            $resultat = $this->api->page($endpoint, $requete);

            $lignes = array_merge($lignes, $resultat['items']);
            ++$page;

            /*
                - DEUX SORTIES, et la seconde n'est pas du zèle : une page incomplète dit qu'on
                  tient la fin, mais le total de l'API la confirme. Se fier à la seule taille de
                  page redemande une page de trop quand le total est un multiple exact — et,
                  surtout, boucle sans fin le jour où la taille demandée et celle rendue ne
                  coïncident plus. C'est précisément ce qui s'était passé en sens inverse.
            */
            $reste = count($resultat['items']) >= self::PAR_PAGE && count($lignes) < (int) ($resultat['total'] ?? 0);
        } while ($reste && count($lignes) < self::LIGNES_MAX);

        return array_slice($lignes, 0, self::LIGNES_MAX);
    }

    /**
     * Une ligne de l'API aplatie dans l'ordre des colonnes de l'état.
     *
     * @param array<string, mixed> $ligne
     *
     * @return list<string|int|null>
     */
    private function versLigne(Etat $etat, array $ligne): array
    {
        $valeurs = [];

        foreach (array_keys($etat->colonnes) as $colonne) {
            $valeurs[] = ($etat->valeur)($ligne, $colonne);
        }

        return $valeurs;
    }

    private function nomFichier(Etat $etat, Periode $periode, string $extension): string
    {
        return sprintf('%s_%s_%s.%s', $etat->prefixe, $periode->du, $periode->au, $extension);
    }
}
