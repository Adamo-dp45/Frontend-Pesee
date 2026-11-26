<?php

namespace App\Domain\Service;

use App\Domain\Export\Etat;
use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\Periode;
use App\Domain\Releve\Bloc;
use App\Domain\Releve\Releve;
use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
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

    /*
        - LE CLASSEUR EST UNE GRILLE QU'ON INTERROGE, pas une capture d'écran. C'est la seule
          différence qui compte avec le document imprimé : celui-ci se lit du haut vers le bas et
          ne répond qu'aux questions qu'on a prévues, celui-là se trie, se filtre, se recoupe et
          doit donc répondre à celles qu'on n'a pas prévues. Il sortait pourtant en vidage plat —
          des dates en TEXTE, aucun filtre, aucun total — c'est-à-dire avec tout ce qui en fait
          une grille en moins.

        - Les trois défauts, dans l'ordre où ils coûtent cher :
          1. LES DATES ÉTAIENT DU TEXTE. « 03/11/2026 » et « 25/11/2026 » se trient alors dans
             l'ordre alphabétique — le 03 décembre remonte avant le 25 novembre — et aucun filtre
             par mois n'existe, parce qu'Excel ne voit pas une date là où il y a dix caractères.
          2. AUCUN TOTAL. On exporte un bilan d'argent : la première chose qu'on y fait est de
             sélectionner une colonne pour en lire la somme en bas de la fenêtre. Et cette somme-là
             se perd dès qu'on ferme le fichier.
          3. AUCUN FILTRE. Isoler un planteur ou un mode de règlement demandait de passer par
             « Trier et filtrer » soi-même, sur un fichier dont on ne sait pas s'il commence en A1.

        - LE TOTAL EST UN SOUS-TOTAL, et c'est tout l'intérêt : 'SUBTOTAL' ne compte QUE les lignes
          que le filtre laisse voir. On filtre sur un poste, le total devient celui du poste. Avec
          'SUM' il serait resté celui du fichier entier, c'est-à-dire faux pour tout le monde dès le
          premier filtre posé — un chiffre faux qui ne se signale pas.

        - ON NE TOTALISE PAS TOUT CE QUI EST UN NOMBRE. Additionner des prix au kilo, des soldes
          successifs ou des poids de camion vide donne un chiffre que rien ne décrit ; l'état dit
          lui-même lesquelles de ses colonnes s'additionnent.

        @param array<string, mixed> $requete Les paramètres d'API du résultat filtré, construits par le contrôleur
    */
    public function excel(Etat $etat, array $requete, Periode $periode): StreamedResponse
    {
        /* Le même ordre que le document imprimé : deux exports du même écran qui ne se lisent pas pareil finissent par faire douter des deux. */
        $lignes = $this->rassembler($etat->endpoint, array_merge($requete, $etat->ordre));
        $colonnes = $etat->colonnes;
        $cles = array_keys($colonnes);
        $derniere = Coordinate::stringFromColumnIndex(count($cles));

        $classeur = new Spreadsheet();

        /*
            - CE QUE LE FICHIER DIT DE LUI-MÊME. Le nom porte l'état et la période, mais un nom se
              perd au premier renommage ou au premier envoi par messagerie ; les propriétés, non.
        */
        $classeur->getProperties()
            ->setTitle($etat->titre)
            ->setSubject(sprintf('Du %s au %s', self::jour($periode->du), self::jour($periode->au)))
            ->setCategory('Webpesee');

        $feuille = $classeur->getActiveSheet();
        $feuille->setTitle($etat->titre);

        $feuille->fromArray(array_values($colonnes), null, 'A1');

        /*
            - L'EN-TÊTE N'A PLUS DE FOND. Le bandeau bleu plein sur toute la largeur était un décor
              d'écran posé sur une grille : à l'impression il vide une cartouche, à la lecture il
              pèse plus lourd que les chiffres qu'il annonce, et il résiste au thème sombre comme
              au mode contraste. Du gras et un filet suffisent à dire « ceci est la ligne des
              noms » — c'est ce que fait le document imprimé depuis sa refonte.
        */
        $entete = $feuille->getStyle('A1:' . $derniere . '1');
        $entete->getFont()->setBold(true);
        $entete->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN);

        /*
            - LES LARGEURS SE MESURENT PENDANT QU'ON ÉCRIT. 'setAutoSize' fait tenir la plus longue
              case de la colonne, ce qui laisse une provenance ou un nom de fichier pousser les
              colonnes d'argent hors de l'écran : on ouvre un bilan de versements et on ne voit pas
              les montants. On borne donc, et on mesure sur le texte AFFICHÉ — « 7 200 000 F » est
              deux fois plus large que le 7200000 qui est dans la case.
        */
        $largeurs = [];

        foreach ($cles as $rang => $cle) {
            $largeurs[$rang] = mb_strlen($colonnes[$cle]);
        }

        $numero = 2;

        foreach ($lignes as $ligne) {
            $valeurs = [];

            foreach ($cles as $rang => $cle) {
                /*
                    - UNE DATE EST ÉCRITE COMME UN NOMBRE, et c'est ce qui la rend triable : le
                      format de colonne la REMET en « 25/11/2026 14:30 » à l'affichage. L'état, lui,
                      continue de rendre du texte — c'est ce dont le document imprimé a besoin ; on
                      reprend donc la valeur BRUTE de l'API pour cette colonne-là.
                */
                if (in_array($cle, $etat->dates, true)) {
                    $brut = $ligne[$cle] ?? null;
                    $valeurs[] = is_string($brut) && $brut !== ''
                        ? Date::PHPToExcel(new \DateTimeImmutable($brut))
                        : null;
                    $largeurs[$rang] = max($largeurs[$rang], 16);

                    continue;
                }

                $valeur = ($etat->valeur)($ligne, $cle);
                $valeurs[] = $valeur;
                $largeurs[$rang] = max($largeurs[$rang], mb_strlen($this->affiche($etat, $cle, $valeur)));
            }

            /*
                - LE QUATRIÈME ARGUMENT N'EST PAS UN DÉTAIL : sans lui, 'fromArray' compare chaque
                  valeur à null SANS TYPE et saute donc les ZÉROS. « Transport 0 » sortait en case
                  VIDE, qui se lit « sans objet » là où le chiffre dit « rien n'a été payé sur ce
                  trajet » — et la colonne ne totalisait pas la même chose que l'écran.
                - Le défaut est silencieux par construction : un classeur à trous reste un classeur
                  valide, et personne ne compte les cases manquantes.
            */
            $feuille->fromArray($valeurs, null, 'A' . $numero, true);
            ++$numero;
        }

        $fin = $numero - 1;
        $vide = $fin < 2;

        /*
            - L'UNITÉ EST UN FORMAT DE NOMBRE, pas du texte collé derrière. « 7 200 000 F » écrit à
              la main ferait une chaîne : la colonne cesserait de s'additionner, de se trier et de
              se filtrer, et un classeur qui ne calcule plus n'a plus de raison d'être un classeur.
              Avec un format, la case CONTIENT 7200000 et AFFICHE « 7 200 000 F ».
            - C'est la différence avec le relevé, qui sort du texte : lui se lit, il ne se calcule
              pas.
        */
        foreach ($cles as $rang => $cle) {
            $lettre = Coordinate::stringFromColumnIndex($rang + 1);
            $format = $this->format($etat, $cle);

            if ($format !== null && !$vide) {
                $feuille->getStyle($lettre . '2:' . $lettre . $fin)->getNumberFormat()->setFormatCode($format);
            }

            /* Les nombres à droite, le texte à gauche, l'en-tête du même côté que sa colonne : une colonne dont le titre et les chiffres ne s'alignent pas se lit en deux fois. */
            if (in_array($cle, $etat->numeriques, true)) {
                $feuille->getStyle($lettre . '1:' . $lettre . max(2, $fin))
                    ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            }

            $feuille->getColumnDimension($lettre)->setWidth(min(42, max(11, $largeurs[$rang] + 3)));
        }

        /*
            - LA LIGNE DE TOTAUX, séparée des données par une ligne vide : collée dessous, elle
              serait prise pour une ligne de plus par le filtre, par un tri et par un tableau
              croisé, et elle s'additionnerait à elle-même.
        */
        if (!$vide && $etat->cumulables !== []) {
            $ligneTotal = $fin + 2;
            $feuille->setCellValue('A' . $ligneTotal, 'Total des lignes affichées');

            foreach ($cles as $rang => $cle) {
                if (!in_array($cle, $etat->cumulables, true)) {
                    continue;
                }

                $lettre = Coordinate::stringFromColumnIndex($rang + 1);
                $feuille->setCellValue($lettre . $ligneTotal, sprintf('=SUBTOTAL(9,%s2:%s%d)', $lettre, $lettre, $fin));

                $format = $this->format($etat, $cle);

                if ($format !== null) {
                    $feuille->getStyle($lettre . $ligneTotal)->getNumberFormat()->setFormatCode($format);
                }
            }

            $total = $feuille->getStyle('A' . $ligneTotal . ':' . $derniere . $ligneTotal);
            $total->getFont()->setBold(true);
            $total->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
        }

        /* Le filtre sur la seule plage des données : posé d'avance, parce que c'est le premier geste de qui ouvre un bilan. */
        if (!$vide) {
            $feuille->setAutoFilter('A1:' . $derniere . $fin);
        }

        /*
            - ON FIGE AUSSI LA PREMIÈRE COLONNE. Ces états font jusqu'à vingt colonnes : arrivé au
              montant payé, on ne sait plus de quelle pesée il s'agit. La colonne gelée est celle
              qui NOMME la ligne — le numéro de ticket, la référence, la date.
        */
        $feuille->freezePane('B2');

        /*
            - LA MISE EN PAGE D'IMPRESSION, parce qu'un classeur FINIT imprimé. Sans elle, les vingt
              colonnes partent sur quatre feuilles dont trois sans en-tête, et on les repose côte à
              côte sur la table pour relire une ligne.
        */
        $page = $feuille->getPageSetup();
        $page->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $page->setPaperSize(PageSetup::PAPERSIZE_A4);
        $page->setFitToWidth(1);
        $page->setFitToHeight(0);
        $page->setRowsToRepeatAtTopByStartAndEnd(1, 1);

        $feuille->getHeaderFooter()->setOddHeader(sprintf(
            '&L&"-,Bold"%s&R du %s au %s',
            $etat->titre,
            self::jour($periode->du),
            self::jour($periode->au)
        ));
        $feuille->getHeaderFooter()->setOddFooter('&LMontants en francs CFA.&RPage &P / &N');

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

    /** Le format de nombre d'une colonne : son unité, une date, ou rien si c'est du texte. */
    private function format(Etat $etat, string $cle): ?string
    {
        if (in_array($cle, $etat->dates, true)) {
            return 'dd/mm/yyyy hh:mm';
        }

        $unite = $etat->unites[$cle] ?? null;

        if ($unite !== null) {
            return '#,##0" ' . $unite . '"';
        }

        /* Un nombre sans unité garde quand même ses séparateurs : « 1250 » et « 1 250 » ne se relisent pas à la même vitesse. */
        return in_array($cle, $etat->numeriques, true) ? '#,##0' : null;
    }

    /** Le texte que la case AFFICHERA, qui est ce qui décide de la largeur de la colonne — pas ce qu'elle contient. */
    private function affiche(Etat $etat, string $cle, string|int|float|null $valeur): string
    {
        if ($valeur === null) {
            return '';
        }

        if (!in_array($cle, $etat->numeriques, true)) {
            return (string) $valeur;
        }

        return number_format((float) $valeur, 0, ',', ' ') . $etat->unite($cle);
    }

    /** La période arrive en 'Y-m-d' : elle se lit en 'd/m/Y' partout où un humain la relit. */
    private static function jour(string $date): string
    {
        return (new \DateTimeImmutable($date))->format('d/m/Y');
    }

    /*
        - LE DOCUMENT IMPRIMÉ N'EST PLUS LE CLASSEUR. Le classeur garde toutes les colonnes — c'est
          une grille, elle ne déborde pas ; le document n'imprime que celles qu'on lit, met le
          reste en ligne de détail, et se coupe en sections quand l'état le demande.

        - L'ORDRE DE L'ÉTAT L'EMPORTE sur celui de l'écran, et c'est voulu : la structure du
          document en dépend. Un grand livre dont les écritures descendent du plus récent au plus
          ancien ne chaîne plus ses soldes, et c'est précisément ce qu'il est censé montrer. Qui
          veut un autre ordre le reprend dans le tableur.

        @param array<string, mixed> $requete Les paramètres d'API du résultat filtré, construits par le contrôleur
    */
    public function pdf(Etat $etat, array $requete, Periode $periode): Response
    {
        $lignes = $this->rassembler($etat->endpoint, array_merge($requete, $etat->ordre));
        $colonnes = $etat->colonnesImprimees();
        $impression = $etat->impression;

        /*
            - UN SEUL GROUPE SANS GROUPEUR : le gabarit ne connaît qu'une forme, celle des
              sections, et un état qui n'en veut pas en a simplement une, sans titre. Deux chemins
              de rendu auraient fini par diverger sur le détail ou sur le total.
        */
        $parGroupe = [];

        foreach ($lignes as $ligne) {
            $titre = $impression?->groupe !== null ? ($impression->groupe)($ligne) : '';
            $parGroupe[$titre][] = $ligne;
        }

        $groupe = $impression?->groupe !== null;
        $sections = [];

        foreach ($parGroupe as $titre => $lignesDuGroupe) {
            $sections[] = [
                'titre' => $groupe ? (string) $titre : null,
                'report' => $this->avecSaut($colonnes, $impression?->report !== null ? ($impression->report)($lignesDuGroupe) : null),
                'lignes' => array_map(fn (array $l): array => [
                    'cases' => $this->casesImprimees($etat, $colonnes, $l),
                    'detail' => $impression?->detail !== null ? ($impression->detail)($l) : null,
                ], $lignesDuGroupe),
                /*
                    - LE TOTAL DE SECTION N'A DE SENS QUE S'IL Y A DES SECTIONS. Sur un document
                      d'un seul tenant il doublerait le pied, à un mot près, deux centimètres plus
                      haut.
                */
                'total' => $this->avecSaut($colonnes, $groupe && $impression?->total !== null ? ($impression->total)($lignesDuGroupe) : null),
            ];
        }

        $html = $this->twig->render('bilan/export.html.twig', [
            'titre' => $etat->titre,
            'colonnes' => $colonnes,
            // Le gabarit ne devine pas ce qui est un nombre, ni en quoi il se compte : on le lui dit
            'numeriques' => $etat->numeriques,
            'unites' => $etat->unites,
            'sections' => $sections,
            'periode' => $periode,
            'nbLignes' => count($lignes),
            /* Le total du document entier, sous ses colonnes, quand l'état sait le composer. */
            'total' => $this->avecSaut($colonnes, $impression?->total !== null ? ($impression->total)($lignes) : null),
            'totaux' => ($etat->totaux)($lignes),
        ]);

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        // Paysage : même réduit, un bilan reste plus large que haut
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
        - COMBIEN DE COLONNES LE LIBELLÉ D'UN TOTAL OCCUPE : toutes celles qui PRÉCÈDENT la première
          colonne totalisée. Calculé ici et non dans le gabarit, parce que Twig ne sait pas garder
          une variable au travers d'une boucle — un '{% set %}' y retrouve sa valeur d'avant à la
          fermeture, sans un mot.
        - Le compter par soustraction, « nombre de colonnes moins nombre de valeurs », était faux
          dès qu'une colonne du milieu ne totalisait rien : sur les versements, le libellé mangeait
          la colonne Récolte et ses onze millions disparaissaient du sous-total.

        @param array<string, string> $colonnes
        @param array{libelle: string, valeurs: array<string, string>}|null $total
        @return array{libelle: string, valeurs: array<string, string>, saut: int}|null
    */
    private function avecSaut(array $colonnes, ?array $total): ?array
    {
        if ($total === null) {
            return null;
        }

        $rang = 0;

        foreach (array_keys($colonnes) as $cle) {
            if (isset($total['valeurs'][$cle])) {
                break;
            }

            ++$rang;
        }

        return $total + ['saut' => max(1, $rang)];
    }

    /**
     * Une ligne de l'API réduite aux colonnes imprimées, indexée par clé.
     *
     * @param array<string, string> $colonnes
     * @param array<string, mixed>  $ligne
     *
     * @return array<string, string|int|null>
     */
    private function casesImprimees(Etat $etat, array $colonnes, array $ligne): array
    {
        $cases = [];

        foreach (array_keys($colonnes) as $cle) {
            $cases[$cle] = ($etat->valeur)($ligne, $cle);
        }

        return $cases;
    }

    /*
        - UN RELEVÉ EN PDF. Il est déjà ASSEMBLÉ quand il arrive ici : ce service ne sait que le
          mettre sur du papier. Le découpage tient en une phrase — les classes de 'Domain\Releve'
          décident de ce qu'on montre, celle-ci de la forme du document.

        - A4 PORTRAIT, à la différence des états : un relevé se lit et se classe, il n'a pas quinze
          colonnes à faire tenir. Le paysage aurait donné des tableaux étirés sur toute la largeur
          pour quatre colonnes.
    */
    public function relevePdf(Releve $releve): Response
    {
        $html = $this->twig->render('releve/document.html.twig', ['releve' => $releve]);

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return new Response($dompdf->output(), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_INLINE,
                $releve->nomFichier('pdf')
            ),
        ]);
    }

    /*
        - LE MÊME RELEVÉ EN CLASSEUR, et sur UNE SEULE FEUILLE. Une feuille par bloc aurait semblé
          plus propre et aurait cassé l'usage : on ouvre un relevé pour le lire d'un trait, et un
          tableur qui oblige à changer d'onglet pour rapprocher deux chiffres se fait recopier à
          la main dans un troisième fichier.

        - LES CHIFFRES SONT ÉCRITS COMME DU TEXTE, « 1 500 000 F » et non 1500000. C'est un relevé,
          pas une base de calcul : les états détaillés, eux, sortent des nombres. Mélanger les deux
          dans le même classeur donnerait des colonnes qui s'additionnent et d'autres non, sans que
          rien ne le dise.
    */
    public function releveExcel(Releve $releve): StreamedResponse
    {
        $classeur = new Spreadsheet();
        $feuille = $classeur->getActiveSheet();
        $feuille->setTitle('Relevé');

        $numero = 1;

        $feuille->setCellValue('A' . $numero, $releve->titre);
        $feuille->getStyle('A' . $numero)->getFont()->setBold(true)->setSize(14);
        ++$numero;

        foreach ([$releve->sousTitre, implode(' · ', $releve->identite), $releve->periode->libelle()] as $ligne) {
            $feuille->setCellValue('A' . $numero, $ligne);
            ++$numero;
        }

        ++$numero;

        foreach ($releve->blocs as $bloc) {
            $numero = $this->ecrireBloc($feuille, $bloc, $numero) + 1;
        }

        /* La position de clôture, comme en bas du PDF : c'est la ligne qu'on recopie en classant. */
        $feuille->setCellValue('A' . $numero, $releve->cloture['libelle']);
        $feuille->setCellValue('B' . $numero, $releve->cloture['valeur']);
        $feuille->getStyle('A' . $numero . ':B' . $numero)->getFont()->setBold(true);
        $numero += 2;

        $feuille->setCellValue('A' . $numero, $releve->note);

        foreach (range('A', $feuille->getHighestColumn()) as $colonne) {
            $feuille->getColumnDimension($colonne)->setAutoSize(true);
        }

        $reponse = new StreamedResponse(static function () use ($classeur): void {
            (new Xlsx($classeur))->save('php://output');
        });

        $reponse->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $reponse->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $releve->nomFichier('xlsx')
        ));

        return $reponse;
    }

    /** Écrit un bloc à partir de la ligne donnée, et rend la ligne suivante. */
    private function ecrireBloc(Worksheet $feuille, Bloc $bloc, int $numero): int
    {
        if ($bloc->type === Bloc::CHIFFRES) {
            /* La rangée de tête : les libellés sur une ligne, les valeurs dessous — c'est ainsi qu'on la relit d'un coup d'œil. */
            $feuille->fromArray(array_column($bloc->cases, 'libelle'), null, 'A' . $numero);
            $feuille->getStyle('A' . $numero . ':' . $feuille->getHighestColumn() . $numero)->getFont()->setBold(true);
            $feuille->fromArray(array_column($bloc->cases, 'valeur'), null, 'A' . ($numero + 1));

            return $numero + 2;
        }

        $feuille->setCellValue('A' . $numero, $bloc->titre);
        $feuille->getStyle('A' . $numero)->getFont()->setBold(true);
        ++$numero;

        /*
            - UN BLOC VIDE SE DIT, il ne se totalise pas. Le PDF n'affiche alors que la phrase
              d'absence ; le classeur alignait en plus des en-têtes sans ligne et un total à zéro,
              qui se lisait comme un résultat alors qu'il n'y avait rien à résumer. Les deux
              formats doivent raconter la même chose.
        */
        if ($bloc->lignes === []) {
            $feuille->setCellValue('A' . $numero, $bloc->note ?? 'Rien à afficher.');

            return $numero + 1;
        }

        /* En gras et rien de plus : pas d'aplat sombre. Un relevé se lit, il ne se balaie pas sur trois cents lignes comme un journal. */
        $feuille->fromArray(array_values($bloc->colonnes), null, 'A' . $numero);
        $feuille->getStyle('A' . $numero . ':' . $feuille->getHighestColumn() . $numero)->getFont()->setBold(true);
        ++$numero;

        foreach ($bloc->lignes as $ligne) {
            $valeurs = [];

            foreach (array_keys($bloc->colonnes) as $cle) {
                $valeurs[] = $ligne[$cle] ?? '';
            }

            $feuille->fromArray($valeurs, null, 'A' . $numero, true);
            ++$numero;
        }

        if ($bloc->note !== null) {
            $feuille->setCellValue('A' . $numero, $bloc->note);
            ++$numero;
        }

        /*
            - LE TOTAL SOUS SES PROPRES COLONNES, comme dans le PDF. La ligne se construit donc à
              la TAILLE du tableau, chaque valeur à son rang : l'écrire en « libellé puis valeurs à
              la suite » les décalait d'une colonne, et une somme sous la mauvaise en-tête est pire
              qu'une absence de somme.
            - Le libellé tient dans la première case et les suivantes restent vides : un classeur
              ne fusionne pas de cellules, sinon il cesse de se trier et de se filtrer.
        */
        if ($bloc->total !== null) {
            $cles = array_keys($bloc->colonnes);
            $valeurs = array_fill(0, count($cles), '');
            $valeurs[0] = $bloc->total['libelle'];

            foreach ($cles as $rang => $cle) {
                if (isset($bloc->total['valeurs'][$cle])) {
                    $valeurs[$rang] = $bloc->total['valeurs'][$cle];
                }
            }

            $feuille->fromArray($valeurs, null, 'A' . $numero, true);
            $feuille->getStyle('A' . $numero . ':' . $feuille->getHighestColumn() . $numero)->getFont()->setBold(true);
            ++$numero;
        }

        return $numero;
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


    private function nomFichier(Etat $etat, Periode $periode, string $extension): string
    {
        return sprintf('%s_%s_%s.%s', $etat->prefixe, $periode->du, $periode->au, $extension);
    }
}
