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
     * @param \Closure(array<string, mixed>, string): (string|int|null)                         $valeur     Extrait UNE case d'une ligne de l'API
     * @param \Closure(list<array<string, mixed>>): list<array{libelle: string, valeur: string}> $totaux     Le pied du document, déjà mis en forme
     */
    private function __construct(
        public readonly string $endpoint,
        public readonly string $titre,
        public readonly string $prefixe,
        public readonly array $colonnes,
        public readonly array $numeriques,
        public readonly \Closure $valeur,
        public readonly \Closure $totaux
    ) {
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
            'prixunitaire' => 'Prix unitaire',
            'montantdu' => 'Montant dû',
            // Payé EN PLUS de la récolte : sans cette colonne, le total du document ne correspond pas à ce qui est sorti de la caisse
            'montanttransport' => 'Transport',
            'retenue' => 'Retenue',
            'montantpaye' => 'Montant payé',
        ];

        return new self(
            '/api/operations',
            'Bilan des pesées',
            'bilan',
            $colonnes,
            ['poids1', 'poids2', 'poidsnet', 'prixunitaire', 'montantdu', 'montanttransport', 'retenue', 'montantpaye'],
            static fn(array $p, string $colonne) => match($colonne) {
                'site' => $p['site']['libellesite'] ?? null,
                'produit' => $p['produit']['libelle'] ?? null,
                'fournisseur' => $p['fournisseur']['nomComplet'] ?? null,
                'peseeAt2' => self::horodatage($p['peseeAt2'] ?? null),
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
            }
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
        ];

        return new self(
            '/api/paiements',
            'Bilan des versements',
            'versements',
            $colonnes,
            ['montantproduit', 'montanttransport', 'montant'],
            static fn(array $p, string $colonne) => match($colonne) {
                'site' => $p['site']['libellesite'] ?? null,
                'fournisseur' => $p['fournisseur']['nomComplet'] ?? null,
                /* Un retrait d'épargne n'a pas de pesée : la case reste vide, et c'est ce qui le distingue d'un versement sur récolte. */
                'numticket' => $p['operation']['numticket'] ?? null,
                'modeReglement' => $p['modeReglementLibelle'] ?? $p['modeReglement'] ?? null,
                'statut' => $p['statutLibelle'] ?? $p['statut'] ?? null,
                'createdAt' => self::horodatage($p['createdAt'] ?? null),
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
                    ['libelle' => 'En vol', 'valeur' => self::francs($enVol)],
                    ['libelle' => 'Remboursé', 'valeur' => self::francs($rendu)],
                    ['libelle' => 'Dont récolte', 'valeur' => self::francs($t['montantproduit'])],
                    ['libelle' => 'Dont transport', 'valeur' => self::francs($t['montanttransport'])],
                ];
            }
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
            'sens' => 'Sens',
            'montant' => 'Montant',
            'soldeAvant' => 'Solde avant',
            'soldeApres' => 'Solde après',
            'motif' => 'Motif',
        ];

        return new self(
            '/api/mouvement_caisses',
            'Bilan des caisses',
            'caisses',
            $colonnes,
            ['montant', 'soldeAvant', 'soldeApres'],
            static fn(array $m, string $colonne) => match($colonne) {
                /* Les écritures du compte de l'entreprise n'ont pas de poste : la case reste vide, elle ne vaut pas zéro. */
                'site' => $m['site']['libellesite'] ?? null,
                'compte' => ($m['compte'] ?? '') === 'ENTREPRISE' ? 'Entreprise' : 'Pont bascule',
                'caisse' => $m['caisseLibelle'] ?? $m['caisse'] ?? null,
                'type' => $m['typeLibelle'] ?? $m['type'] ?? null,
                'sens' => ($m['sens'] ?? '') === 'CREDIT' ? 'Entrée' : 'Sortie',
                'createdAt' => self::horodatage($m['createdAt'] ?? null),
                default => $m[$colonne] ?? null,
            },
            static function(array $lignes): array {
                $entrees = 0;
                $sorties = 0;

                /* Le montant d'un mouvement est TOUJOURS positif : c'est le sens qui porte la direction. Les sommer sans distinguer donnerait un nombre qui n'est ni un flux ni un solde. */
                foreach($lignes as $m) {
                    if(($m['sens'] ?? '') === 'CREDIT') {
                        $entrees += (int) ($m['montant'] ?? 0);
                    } else {
                        $sorties += (int) ($m['montant'] ?? 0);
                    }
                }

                return [
                    ['libelle' => 'Écritures', 'valeur' => self::nombre(count($lignes))],
                    ['libelle' => 'Entrées', 'valeur' => self::francs($entrees)],
                    ['libelle' => 'Sorties', 'valeur' => self::francs($sorties)],
                    ['libelle' => 'Variation', 'valeur' => self::francs($entrees - $sorties)],
                ];
            }
        );
    }

    /* ---- La mise en forme, commune aux trois états ----------------------------------------- */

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

    private static function francs(int $valeur): string
    {
        return self::nombre($valeur) . ' F CFA';
    }

    private static function horodatage(mixed $valeur): ?string
    {
        return is_string($valeur) && $valeur !== ''
            ? (new \DateTimeImmutable($valeur))->format('d/m/Y H:i')
            : null;
    }
}
