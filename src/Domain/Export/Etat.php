<?php

namespace App\Domain\Export;

/*
    - CE QU'ON EXPORTE, séparé de COMMENT on fabrique le fichier. 'ExportService' sait produire un
      classeur et un PDF ; il n'a pas à savoir qu'une pesée porte un numéro de ticket et un
      versement une référence.

    - Trois états, trois ressources, trois jeux de colonnes — et une seule mécanique de pagination,
      de mise en forme et de totaux. Sans cette séparation, le troisième état aurait recopié la
      boucle de pagination, et c'est précisément elle qui avait déjà tronqué un export en silence.
*/
final class Etat
{
    /**
     * @param array<string, string>                                                             $colonnes   'clé' => 'en-tête du document'
     * @param list<string>                                                                      $numeriques Alignées à droite et formatées avec séparateurs
     * @param array<string, string>                                                             $unites     'clé' => 'F' ou 'kg' ; absente, la colonne n'en porte pas
     * @param array<string, string>                                                             $ordre      Les paramètres de tri envoyés à l'API
     * @param list<string>                                                                      $dates      Colonnes dont la valeur brute est un horodatage ISO
     * @param list<string>                                                                      $cumulables Colonnes dont la somme veut dire quelque chose
     * @param \Closure(array<string, mixed>, string): (string|int|null)                         $valeur     Extrait UNE case d'une ligne de l'API
     * @param \Closure(list<array<string, mixed>>): list<array{libelle: string, valeur: string}> $totaux     Le pied du document, déjà mis en forme
     */
    private function __construct(
        public readonly string $endpoint,
        public readonly string $titre,
        public readonly string $prefixe,
        public readonly array $colonnes,
        public readonly array $numeriques,
        /*
            - L'UNITÉ PAR COLONNE, parce que « numérique » ne suffit pas à dire ce qu'on compte.
              Un poids, un prix et un nombre de pesées s'alignaient tous à droite sans que rien ne
              les distingue : 18 000 à côté de 7 200 000 laisse deviner lequel est en kilos.
            - Une colonne absente de cette carte n'en porte aucune, et c'est le cas des compteurs.
        */
        public readonly array $unites,
        public readonly \Closure $valeur,
        public readonly \Closure $totaux,
        /*
            - L'ORDRE DEMANDÉ À L'API, et ce n'est pas un confort. Le grand livre sortait en
              'createdAt DESC', toutes caisses mélangées : son propre commentaire promet qu'« une
              écriture reprend le solde de la précédente », et c'était invérifiable — deux lignes
              qui se suivent n'étaient presque jamais du même compte, et quand elles l'étaient,
              elles étaient à l'envers. Un document se lit du plus ancien au plus récent.
        */
        public readonly array $ordre = [],
        /* Ce qui ne concerne que le papier : colonnes imprimées, détail, groupes, totaux. */
        public readonly ?Impression $impression = null,
        /*
            - LES COLONNES QUI PORTENT UNE DATE, et c'est le classeur seul que ça intéresse. Il en
              fait de VRAIES dates : un horodatage écrit en texte se trie dans l'ordre alphabétique,
              donc le 03 décembre avant le 25 novembre, et aucun filtre par mois ne le voit.
            - On les désigne par leur clé parce que la valeur brute de l'API est à cette clé-là ;
              'valeur' rend déjà la version lisible dont le document imprimé a besoin.
        */
        public readonly array $dates = [],
        /*
            - LES COLONNES QUI S'ADDITIONNENT, et elles ne sont pas toutes les colonnes numériques.
              La somme des prix au kilo, celle des poids de camion vide et celle des soldes
              successifs d'un grand livre sont des chiffres que rien ne décrit — et un total faux
              posé en bas d'un classeur ne se signale jamais comme tel.
        */
        public readonly array $cumulables = []
    ) {
    }

    /** L'unité d'une colonne, précédée d'une espace, ou rien. */
    public function unite(string $colonne): string
    {
        return isset($this->unites[$colonne]) ? ' ' . $this->unites[$colonne] : '';
    }

    /**
     * Les colonnes du DOCUMENT IMPRIMÉ, dans l'ordre : le sous-ensemble choisi, ou toutes.
     *
     * @return array<string, string>
     */
    public function colonnesImprimees(): array
    {
        $choisies = $this->impression?->colonnes ?? [];

        if ($choisies === []) {
            return $this->colonnes;
        }

        $colonnes = [];

        foreach ($choisies as $cle) {
            $colonnes[$cle] = $this->colonnes[$cle] ?? $cle;
        }

        return $colonnes;
    }

    /** Les pesées, dans l'ordre de l'écran « BILAN STANDARD » du poste. */
    public static function pesees(): self
    {
        $colonnes = [
            'numticket' => 'N° ticket',
            'peseeAt2' => 'Date',
            'site' => 'Pont bascule',
            'mouvement' => 'Opération',
            'produit' => 'Produit',
            'fournisseur' => 'Planteur',
            'client' => 'Client',
            'provenance' => 'Provenance',
            'destination' => 'Destination',
            'transporteur' => 'Transporteur',
            'chauffeur' => 'Chauffeur',
            'immatriculation' => 'Véhicule',
            'poids1' => 'Poids 1',
            'poids2' => 'Poids 2',
            'poidsnet' => 'Poids net',
            /* L'état imprimé est TOUJOURS valorisé : le poste en propose un second sans montants, le web n'en garde qu'un. */
            'prixunitaire' => 'Prix au kilo',
            'montantdu' => 'Montant dû',
            // Payé EN PLUS de la récolte : sans cette colonne, le total du document ne correspond pas à ce qui est sorti de la caisse
            'montanttransport' => 'Transport',
            'retenue' => 'Retenue',
            'montantpaye' => 'Montant payé',
            /* Ce qu'il reste à sortir de la caisse sur cette pesée, décompté par l'API : « dû moins versé » ne retomberait pas dessus, la retenue et le transport s'y mêlent. */
            'reste' => 'Reste à payer',
        ];

        return new self(
            '/api/operations',
            'Bilan des pesées',
            'bilan',
            $colonnes,
            ['poids1', 'poids2', 'poidsnet', 'prixunitaire', 'montantdu', 'montanttransport', 'retenue', 'montantpaye', 'reste'],
            [
                'poids1' => 'kg', 'poids2' => 'kg', 'poidsnet' => 'kg',
                /* Le prix est au KILO, et c'est l'en-tête qui le dit : la case porte l'unité du montant, pas celle du ratio. */
                'prixunitaire' => 'F', 'montantdu' => 'F', 'montanttransport' => 'F',
                'retenue' => 'F', 'montantpaye' => 'F', 'reste' => 'F',
            ],
            static fn(array $p, string $colonne) => match($colonne) {
                'site' => $p['site']['libellesite'] ?? null,
                'produit' => $p['produit']['libelle'] ?? null,
                'fournisseur' => $p['fournisseur']['nomComplet'] ?? null,
                'peseeAt2' => self::horodatage($p['peseeAt2'] ?? null),
                'reste' => (int) ($p['resteapayerproduit'] ?? 0) + (int) ($p['resteapayertransport'] ?? 0),
                default => $p[$colonne] ?? null,
            },
            static function(array $lignes): array {
                $t = self::cumuler($lignes, ['poidsnet', 'montantdu', 'montanttransport', 'retenue', 'montantpaye']);

                return [
                    ['libelle' => 'Poids net total', 'valeur' => self::nombre($t['poidsnet']) . ' kg'],
                    ['libelle' => 'Montant dû', 'valeur' => self::francs($t['montantdu'])],
                    ['libelle' => 'Transport', 'valeur' => self::francs($t['montanttransport'])],
                    ['libelle' => 'Retenue sur épargne', 'valeur' => self::francs($t['retenue'])],
                    ['libelle' => 'Montant versé', 'valeur' => self::francs($t['montantpaye'])],
                    /* Le transport s'ajoute à ce que la caisse doit sortir, la retenue s'en retranche : sans eux, ce document annonce autre chose que ce qui sera versé. */
                    ['libelle' => 'Reste à payer', 'valeur' => self::francs(max(0, $t['montantdu'] + $t['montanttransport'] - $t['retenue'] - $t['montantpaye']))],
                ];
            },
            /* Du plus ancien au plus récent, sur la date de SORTIE : c'est le second passage qui achève la pesée et lui donne son poids net. */
            ['order[peseeAt2]' => 'asc'],
            new Impression(
                colonnes: ['numticket', 'fournisseur', 'produit', 'poidsnet', 'montantdu', 'montantpaye', 'reste'],
                /*
                    - L'ACHEMINEMENT PASSE SOUS LA LIGNE, et c'est tout l'objet de cette refonte.
                      Sept colonnes sur vingt le décrivaient — opération, client, provenance,
                      destination, transporteur, chauffeur, véhicule — et forçaient chaque pesée à
                      tenir sur TROIS lignes physiques, « T- » puis « 4503 », « Pont de » puis
                      « Soubré ». On ne les balaie jamais ; on les cherche en s'arrêtant sur une
                      ligne, ce qu'une ligne de détail sert aussi bien et sans coûter de largeur.
                    - Le classeur, lui, les garde en colonnes : une grille ne déborde pas.
                */
                detail: static function(array $p): ?string {
                    $morceaux = array_filter([
                        self::horodatage($p['peseeAt2'] ?? null),
                        $p['site']['libellesite'] ?? null,
                        /* Les deux passages ensemble : c'est leur différence qui fait le poids net, et un écart se repère là. */
                        isset($p['poids1'], $p['poids2'])
                            ? sprintf('%s → %s kg', self::nombre((int) $p['poids1']), self::nombre((int) $p['poids2']))
                            : null,
                        isset($p['prixunitaire']) ? self::nombre((int) $p['prixunitaire']) . ' F le kilo' : null,
                        ((int) ($p['montanttransport'] ?? 0)) > 0 ? '+ ' . self::francs((int) $p['montanttransport']) . ' de transport' : null,
                        ((int) ($p['retenue'] ?? 0)) > 0 ? '− ' . self::francs((int) $p['retenue']) . ' mis en compte' : null,
                        $p['mouvement'] ?? null,
                        $p['transporteur'] ?? null,
                        $p['chauffeur'] ?? null,
                        $p['immatriculation'] ?? null,
                        isset($p['provenance'], $p['destination']) ? $p['provenance'] . ' → ' . $p['destination'] : null,
                        $p['client'] ?? null,
                    ]);

                    return $morceaux === [] ? null : implode(' · ', $morceaux);
                },
                total: static function(array $lignes): array {
                    $t = self::cumuler($lignes, ['poidsnet', 'montantdu', 'montanttransport', 'retenue', 'montantpaye']);
                    $reste = 0;

                    foreach ($lignes as $p) {
                        $reste += (int) ($p['resteapayerproduit'] ?? 0) + (int) ($p['resteapayertransport'] ?? 0);
                    }

                    /* Transport et retenue ne sont pas des colonnes imprimées : ils vivent dans le libellé plutôt que sous une colonne qui ne les porte pas. */
                    return [
                        'libelle' => sprintf(
                            '%d pesée%s · transport %s · mis en compte %s',
                            count($lignes),
                            count($lignes) > 1 ? 's' : '',
                            self::francs($t['montanttransport']),
                            self::francs($t['retenue'])
                        ),
                        'valeurs' => [
                            'poidsnet' => self::nombre($t['poidsnet']) . ' kg',
                            'montantdu' => self::francs($t['montantdu']),
                            'montantpaye' => self::francs($t['montantpaye']),
                            'reste' => self::francs($reste),
                        ],
                    ];
                }
            ),
            dates: ['peseeAt2'],
            cumulables: ['poidsnet', 'montantdu', 'montanttransport', 'retenue', 'montantpaye', 'reste']
        );
    }

    /*
        - LES VERSEMENTS. Les deux parts y figurent à côté du total : depuis que la récolte et le
          transport se règlent séparément, un montant seul ne dit plus ce qui a été soldé.
        - L'état garde les ÉCHECS et les versements EN VOL. Un relevé qui ne montrerait que le
          confirmé laisserait croire qu'un versement disparu n'a jamais existé.
    */
    public static function versements(): self
    {
        $colonnes = [
            'reference' => 'Référence',
            'createdAt' => 'Date',
            'site' => 'Pont bascule',
            'fournisseur' => 'Planteur',
            'numticket' => 'N° ticket',
            'modeReglement' => 'Mode',
            'numeroDestinataire' => 'Numéro',
            'numeroCheque' => 'N° chèque',
            'montantproduit' => 'Récolte',
            'montanttransport' => 'Transport',
            'montant' => 'Montant',
            'statut' => 'État',
            /*
                - LA DERNIÈRE COLONNE, et c'est sa place : elle ne sert pas à lire le relevé, elle
                  sert à préparer un contrôle. On filtre sur « non vide » et on sait quelles lignes
                  ont un papier à sortir du classeur.
                - Pas de lien : un classeur part chez un tiers, et une adresse interne ne lui
                  servirait de rien. Ce qu'on y met est ce qui permet de RETROUVER le document.
            */
            'justificatif' => 'Justificatif',
        ];

        return new self(
            '/api/paiements',
            'Bilan des versements',
            'versements',
            $colonnes,
            ['montantproduit', 'montanttransport', 'montant'],
            ['montantproduit' => 'F', 'montanttransport' => 'F', 'montant' => 'F'],
            static fn(array $p, string $colonne) => match($colonne) {
                'site' => $p['site']['libellesite'] ?? null,
                'fournisseur' => $p['fournisseur']['nomComplet'] ?? null,
                /* Un retrait d'épargne n'a pas de pesée : la case reste vide, et c'est ce qui le distingue d'un versement sur récolte. */
                'numticket' => $p['operation']['numticket'] ?? null,
                'modeReglement' => $p['modeReglementLibelle'] ?? $p['modeReglement'] ?? null,
                'statut' => $p['statutLibelle'] ?? $p['statut'] ?? null,
                'createdAt' => self::horodatage($p['createdAt'] ?? null),
                'justificatif' => self::justificatif($p),
                default => $p[$colonne] ?? null,
            },
            static function(array $lignes): array {
                $verse = 0;
                $enVol = 0;
                $rendu = 0;

                foreach($lignes as $p) {
                    $montant = (int) ($p['montant'] ?? 0);

                    match($p['statut'] ?? '') {
                        'REUSSI' => $verse += $montant,
                        'EN_ATTENTE', 'ENVOYE' => $enVol += $montant,
                        default => $rendu += $montant,
                    };
                }

                $t = self::cumuler($lignes, ['montantproduit', 'montanttransport']);

                return [
                    ['libelle' => 'Versements', 'valeur' => self::nombre(count($lignes))],
                    /* TROIS FAMILLES QUI NE S'ADDITIONNENT PAS : ce qui a changé de main, ce qui attend la passerelle, ce qui est revenu en caisse. */
                    ['libelle' => 'Versé (confirmé)', 'valeur' => self::francs($verse)],
                    ['libelle' => 'Transfert en cours', 'valeur' => self::francs($enVol)],
                    ['libelle' => 'Remboursé', 'valeur' => self::francs($rendu)],
                    ['libelle' => 'Dont récolte', 'valeur' => self::francs($t['montantproduit'])],
                    ['libelle' => 'Dont transport', 'valeur' => self::francs($t['montanttransport'])],
                ];
            },
            /* Du plus ancien au plus récent : un document se lit dans le sens où les choses se sont passées. */
            ['order[createdAt]' => 'asc'],
            new Impression(
                colonnes: ['reference', 'createdAt', 'fournisseur', 'montantproduit', 'montanttransport', 'montant', 'statut'],
                /*
                    - LE POSTE, LA PESÉE, LE NUMÉRO ET LE BORDEREAU descendent sous la ligne. Ce
                      sont quatre colonnes dont trois sont vides la plupart du temps — un numéro de
                      chèque n'existe que pour les chèques, un numéro de téléphone que pour le
                      mobile — et quatre colonnes à moitié vides coûtent la largeur de toutes les
                      lignes pour servir quelques-unes.
                */
                detail: static function(array $p): ?string {
                    $piece = self::justificatif($p);

                    $morceaux = array_filter([
                        $p['site']['libellesite'] ?? null,
                        /* Un retrait d'épargne ne paie aucune récolte : le nommer vaut mieux qu'une case vide, qui ferait chercher une pesée inexistante. */
                        isset($p['operation']['numticket']) ? 'pesée ' . $p['operation']['numticket'] : 'retrait d\'épargne',
                        $p['numeroDestinataire'] ?? null,
                        isset($p['numeroCheque']) ? 'chèque ' . $p['numeroCheque'] : null,
                        $piece !== null ? 'pièce ' . $piece : null,
                        $p['messageErreur'] ?? null,
                    ]);

                    return $morceaux === [] ? null : implode(' · ', $morceaux);
                },
                /*
                    - UNE SECTION PAR MODE, parce que c'est la question qu'on pose à ce document :
                      ce qui est sorti du tiroir, du flotte et de la banque ne se mélange pas. Les
                      chèques sont les seuls à se rapprocher d'un relevé bancaire, et il fallait
                      jusqu'ici les repérer ligne à ligne.
                */
                groupe: static fn(array $p): string => (string) ($p['modeReglementLibelle'] ?? $p['modeReglement'] ?? 'Mode inconnu'),
                total: static function(array $lignes): array {
                    $t = self::cumuler($lignes, ['montantproduit', 'montanttransport', 'montant']);
                    $enVol = 0;

                    foreach ($lignes as $p) {
                        if (in_array($p['statut'] ?? '', ['EN_ATTENTE', 'ENVOYE'], true)) {
                            $enVol += (int) ($p['montant'] ?? 0);
                        }
                    }

                    /* Le transfert en cours se compte DANS son mode : c'est le tiroir concerné qui est plus léger qu'il n'en a l'air, pas l'entreprise en général. */
                    $libelle = sprintf('%d règlement%s', count($lignes), count($lignes) > 1 ? 's' : '');

                    if ($enVol > 0) {
                        $libelle .= sprintf(' · dont %s en transfert', self::francs($enVol));
                    }

                    return [
                        'libelle' => $libelle,
                        'valeurs' => [
                            'montantproduit' => self::francs($t['montantproduit']),
                            'montanttransport' => self::francs($t['montanttransport']),
                            'montant' => self::francs($t['montant']),
                        ],
                    ];
                }
            ),
            dates: ['createdAt'],
            cumulables: ['montantproduit', 'montanttransport', 'montant']
        );
    }

    /*
        - LES MOUVEMENTS DE CAISSE. Le solde avant et après y sont, et ce n'est pas décoratif : pour
          une même caisse, le solde après d'une écriture doit être le solde avant de la suivante.
          Un relevé imprimé est l'endroit où un écart se voit.
    */
    public static function caisses(): self
    {
        $colonnes = [
            'createdAt' => 'Date',
            'compte' => 'Compte',
            'site' => 'Pont bascule',
            'caisse' => 'Caisse',
            'type' => 'Cause',
            /*
                - DEUX COLONNES PLUTÔT QU'UN MONTANT ET UN SENS. Le montant d'une écriture est
                  toujours positif, la direction vivait dans une colonne « Sens » à côté : il
                  fallait lire deux cases pour savoir si l'argent entrait ou sortait, et une
                  colonne de montants tous positifs ne s'additionne pas. Entrée et sortie séparées,
                  la lecture est immédiate et chaque colonne a une somme qui veut dire quelque chose.
            */
            'entree' => 'Entrée',
            'sortie' => 'Sortie',
            'soldeAvant' => 'Solde avant',
            'soldeApres' => 'Solde après',
            'motif' => 'Motif',
            /* Presque toujours vide, et c'est exact : seules la recharge et la dotation portent un bordereau, les autres écritures naissent d'un versement ou d'une demande qui le porte à leur place. */
            'justificatif' => 'Justificatif',
        ];

        $credit = static fn(array $m): bool => ($m['sens'] ?? '') === 'CREDIT';

        return new self(
            '/api/mouvement_caisses',
            'Grand livre',
            'caisses',
            $colonnes,
            ['entree', 'sortie', 'soldeAvant', 'soldeApres'],
            ['entree' => 'F', 'sortie' => 'F', 'soldeAvant' => 'F', 'soldeApres' => 'F'],
            static fn(array $m, string $colonne) => match($colonne) {
                /* Les écritures du compte de l'entreprise n'ont pas de poste : la case reste vide, elle ne vaut pas zéro. */
                'site' => $m['site']['libellesite'] ?? null,
                'compte' => ($m['compte'] ?? '') === 'ENTREPRISE' ? 'Entreprise' : 'Pont bascule',
                'caisse' => $m['caisseLibelle'] ?? $m['caisse'] ?? null,
                'type' => $m['typeLibelle'] ?? $m['type'] ?? null,
                /* Une seule des deux cases est remplie, et c'est ce qui dit le sens. L'autre reste NULLE — un zéro se lirait « on a fait entrer zéro franc ». */
                'entree' => ($m['sens'] ?? '') === 'CREDIT' ? (int) ($m['montant'] ?? 0) : null,
                'sortie' => ($m['sens'] ?? '') === 'CREDIT' ? null : (int) ($m['montant'] ?? 0),
                'createdAt' => self::horodatage($m['createdAt'] ?? null),
                'justificatif' => self::justificatif($m),
                default => $m[$colonne] ?? null,
            },
            static function(array $lignes): array {
                [$entrees, $sorties] = self::flux($lignes);

                return [
                    ['libelle' => 'Écritures', 'valeur' => self::nombre(count($lignes))],
                    ['libelle' => 'Entrées', 'valeur' => self::francs($entrees)],
                    ['libelle' => 'Sorties', 'valeur' => self::francs($sorties)],
                    /* La variation, pas un « total » : additionner des entrées et des sorties donnerait un nombre qui n'est ni un flux ni un solde. */
                    ['libelle' => 'Variation', 'valeur' => self::francs($entrees - $sorties)],
                ];
            },
            /*
                - DU PLUS ANCIEN AU PLUS RÉCENT, et c'est la correction qui compte. Le défaut
                  'createdAt DESC' faisait lire le livre à l'envers : le solde après d'une écriture
                  se trouvait sur la ligne AU-DESSUS, quand par chance les deux étaient du même
                  compte. L'état promettait qu'un écart se voit ; il était invérifiable.
            */
            ['order[createdAt]' => 'asc'],
            new Impression(
                colonnes: ['createdAt', 'type', 'entree', 'sortie', 'soldeApres'],
                /* Le motif et le bordereau descendent sous la ligne : on les cherche quand on s'arrête sur une écriture, jamais en balayant la colonne des soldes. */
                detail: static function(array $m): ?string {
                    $piece = self::justificatif($m);

                    $morceaux = array_filter([
                        $m['motif'] ?? null,
                        $piece !== null ? 'pièce ' . $piece : null,
                    ]);

                    return $morceaux === [] ? null : implode(' · ', $morceaux);
                },
                /*
                    - UNE SECTION PAR COMPTE ET PAR CAISSE : c'est la seule façon de rendre le
                      chaînage lisible. Rien ne traverse d'une caisse à l'autre, donc chaque
                      section est une suite continue, et une rupture se voit à l'œil.
                */
                groupe: static fn(array $m): string => sprintf(
                    '%s — %s',
                    ($m['compte'] ?? '') === 'ENTREPRISE' ? 'Entreprise' : ($m['site']['libellesite'] ?? 'Pont bascule'),
                    mb_strtolower((string) ($m['caisseLibelle'] ?? $m['caisse'] ?? 'caisse'))
                ),
                total: static function(array $lignes): array {
                    [$entrees, $sorties] = self::flux($lignes);
                    $derniere = $lignes === [] ? null : $lignes[array_key_last($lignes)];

                    return [
                        'libelle' => sprintf('%d écriture%s', count($lignes), count($lignes) > 1 ? 's' : ''),
                        'valeurs' => [
                            'entree' => self::francs($entrees),
                            'sortie' => self::francs($sorties),
                            'soldeApres' => self::francs($derniere['soldeApres'] ?? 0),
                        ],
                    ];
                },
                /*
                    - LE REPORT D'OUVERTURE, pris sur le 'soldeAvant' de la PREMIÈRE écriture de la
                      section. Sans lui, la colonne des soldes commence à un chiffre que rien
                      n'explique, et on ne peut plus refaire l'addition depuis le haut.
                */
                report: static function(array $lignes): ?array {
                    if ($lignes === []) {
                        return null;
                    }

                    return [
                        'libelle' => 'Report au début de la période',
                        'valeurs' => ['soldeApres' => self::francs($lignes[0]['soldeAvant'] ?? 0)],
                    ];
                }
            ),
            dates: ['createdAt'],
            cumulables: ['entree', 'sortie']
        );
    }

    /**
     * Les entrées et les sorties d'un ensemble d'écritures, comptées à part.
     *
     * Un montant de mouvement est TOUJOURS positif : c'est le sens qui porte la direction. Les
     * sommer sans distinguer donnerait un nombre qui n'est ni un flux ni un solde.
     *
     * @param list<array<string, mixed>> $lignes
     *
     * @return array{0: int, 1: int}
     */
    private static function flux(array $lignes): array
    {
        $entrees = 0;
        $sorties = 0;

        foreach ($lignes as $m) {
            if (($m['sens'] ?? '') === 'CREDIT') {
                $entrees += (int) ($m['montant'] ?? 0);
            } else {
                $sorties += (int) ($m['montant'] ?? 0);
            }
        }

        return [$entrees, $sorties];
    }

    /* ---- La mise en forme, commune aux trois états ----------------------------------------- */

    /*
        - CE QUI PERMET DE RETROUVER LE DOCUMENT, pas de l'ouvrir. Un classeur ou un PDF part chez
          un tiers : une adresse interne ne lui servirait de rien, et le fichier lui-même ne tient
          pas dans une case.

        - LE NUMÉRO DE PIÈCE COMPTABLE D'ABORD, parce que c'est lui qu'on cherche dans le classeur.
          Le nom du fichier à défaut, et « Oui » en dernier recours — une pièce déposée au guichet
          n'a souvent ni l'un ni l'autre, et il faut quand même pouvoir dire qu'elle existe.

        - VIDE, ET NON « Non », quand il n'y en a pas : une colonne vide se filtre d'un clic dans un
          tableur, et le relevé ne se charge pas d'une colonne de « Non » qui n'apprend rien.

        @param array<string, mixed> $ligne
    */
    private static function justificatif(array $ligne): ?string
    {
        $piece = $ligne['pieceJointe'] ?? null;

        if(!is_array($piece)) {
            return null;
        }

        $reference = trim((string) ($piece['reference'] ?? ''));
        $nom = trim((string) ($piece['nomOrigine'] ?? ''));

        return $reference !== '' ? $reference : ($nom !== '' ? $nom : 'Oui');
    }

    /** @param list<array<string, mixed>> $lignes @param list<string> $champs @return array<string, int> */
    private static function cumuler(array $lignes, array $champs): array
    {
        $totaux = array_fill_keys($champs, 0);

        foreach($lignes as $ligne) {
            foreach($champs as $champ) {
                $totaux[$champ] += (int) ($ligne[$champ] ?? 0);
            }
        }

        return $totaux;
    }

    private static function nombre(int $valeur): string
    {
        return number_format($valeur, 0, ',', ' ');
    }

    /*
        - « F » ET NON « F CFA », parce que les CASES disent « F » : deux écritures de la même
          unité dans le même document font douter qu'il s'agisse de la même. Le document le dit
          une fois en toutes lettres, en pied.
    */
    private static function francs(int $valeur): string
    {
        return self::nombre($valeur) . ' F';
    }

    private static function horodatage(mixed $valeur): ?string
    {
        return is_string($valeur) && $valeur !== ''
            ? (new \DateTimeImmutable($valeur))->format('d/m/Y H:i')
            : null;
    }
}
