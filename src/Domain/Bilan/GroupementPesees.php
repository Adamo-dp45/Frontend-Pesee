<?php

namespace App\Domain\Bilan;

/*
    - L'ARBRE DU BILAN GROUPÉ : les pesées rangées par mois, puis par planteur. Il ne décide rien,
      il range — et il TOTALISE, ce qui est tout le sujet.

    - POURQUOI LE SERVEUR, ET SUR TOUT LE RÉSULTAT FILTRÉ. Un en-tête « Décembre 2026 — 128 pesées »
      calculé sur la page affichée serait faux : l'API plafonne une page à cent lignes et tronque
      en silence au-delà. Et un planteur se retrouverait coupé en deux d'une page à l'autre, donc
      compté deux fois. Le contrôleur repagine, comme le font déjà les exports, et c'est sur CET
      ensemble que les totaux se font.

    - LA COUPURE SE DIT. Au-delà de 'LIGNES_MAX' l'arbre n'est plus complet, et il le porte :
      'tronque' remonte jusqu'à l'écran, qui l'affiche en toutes lettres. Une liste coupée sans le
      dire est exactement le défaut qu'on corrige ici — pas celui qu'on recopie.

    - CE N'EST PAS LA LIMITE DES EXPORTS, et c'est voulu : un classeur se télécharge et s'ouvre
      ailleurs, une page voyage dans un attribut HTML puis vit dans la mémoire du navigateur.
      Vingt mille pesées y pèseraient plusieurs méga-octets avant d'afficher une seule ligne.
*/
final class GroupementPesees
{
    public const LIGNES_MAX = 3_000;

    private const MOIS_INCONNU = '0000-00';

    private const SANS_PLANTEUR = 'sans';

    /**
     * @param list<array<string, mixed>> $pesees Le résultat filtré déjà repaginé, les plus récentes d'abord
     * @param int                        $total  Ce que le filtre ramène VRAIMENT, tel que l'API l'annonce
     *
     * @return array{mois: list<array<string, mixed>>, total: int, groupees: int, tronque: bool}
     */
    public static function depuis(array $pesees, int $total): array
    {
        $arbre = [];

        foreach($pesees as $pesee) {
            $cleMois = self::cleDuMois($pesee);
            $clePlanteur = isset($pesee['fournisseur']['id']) ? (string) $pesee['fournisseur']['id'] : self::SANS_PLANTEUR;

            /*
                - LE NOM SE PREND SUR LA PREMIÈRE PESÉE DU GROUPE, pas sur la dernière : elles
                  portent toutes le même planteur, puisque c'est son identifiant qui les range.
            */
            $arbre[$cleMois][$clePlanteur]['nom'] ??= $pesee['fournisseur']['nomComplet'] ?? 'Planteur non renseigné';
            $arbre[$cleMois][$clePlanteur]['pesees'][] = self::ligne($pesee);
        }

        krsort($arbre); // Le mois le plus récent en premier : c'est celui qu'on vient regarder

        $collateur = new \Collator('fr_FR');
        $mois = [];

        foreach($arbre as $cleMois => $parPlanteur) {
            $planteurs = [];

            foreach($parPlanteur as $clePlanteur => $groupe) {
                /* Chez un planteur, ses pesées se lisent comme un relevé : de la plus ancienne à la plus récente. */
                $lignes = $groupe['pesees'];
                usort($lignes, static fn(array $a, array $b): int => ((string) ($a['date'] ?? '')) <=> ((string) ($b['date'] ?? '')));

                $planteurs[] = self::totaux(['cle' => (string) $clePlanteur, 'nom' => $groupe['nom']], $lignes) + ['pesees' => $lignes];
            }

            /* Par NOM et non par identifiant : c'est le nom qu'on cherche des yeux dans une liste pliée. */
            usort($planteurs, static fn(array $a, array $b): int => (int) $collateur->compare($a['nom'], $b['nom']));

            $mois[] = self::totaux(
                ['cle' => (string) $cleMois, 'libelle' => self::libelleDuMois((string) $cleMois)],
                array_merge(...array_column($planteurs, 'pesees'))
            ) + ['planteurs' => $planteurs];
        }

        return [
            'mois' => $mois,
            'total' => $total,
            'groupees' => count($pesees),
            /* Ce que l'API annonce contre ce qu'on a pu lire : l'écart EST la troncature. */
            'tronque' => count($pesees) < $total,
        ];
    }

    /**
     * - LES SEULES COLONNES QUE LA VUE GROUPÉE AFFICHE, et pas la pesée entière. La table complète
     *   en porte quinze et défile de côté ; indentée sous deux niveaux, elle ne se lirait plus.
     * - C'est aussi ce qui rend l'arbre transportable : trois mille pesées complètes feraient
     *   plusieurs méga-octets d'attribut HTML, les mêmes réduites à onze champs tiennent dans
     *   quelques centaines de kilo-octets.
     *
     * @param array<string, mixed> $pesee
     *
     * @return array<string, mixed>
     */
    private static function ligne(array $pesee): array
    {
        return [
            'id' => (int) $pesee['id'],
            /* L'URL vient du routeur, posée par le contrôleur : React n'en fabrique aucune. */
            'url' => (string) ($pesee['url'] ?? ''),
            'date' => $pesee['peseeAt2'] ?? null,
            'ticket' => $pesee['numticket'] ?? $pesee['codepesee'] ?? null,
            /* Un camion encore sur le pont n'a ni poids net ni montant : il faut que ça se voie. */
            'encours' => ($pesee['statut'] ?? '') === 'EN_COURS',
            'site' => $pesee['site']['libellesite'] ?? null,
            'produit' => $pesee['produit']['libelle'] ?? null,
            'net' => (int) ($pesee['poidsnet'] ?? 0),
            'recolte' => (int) ($pesee['montantdu'] ?? 0),
            'transport' => (int) ($pesee['montanttransport'] ?? 0),
            /*
                - LE RESTE EST LA SOMME DES DEUX PARTS, et il vient de l'API : elle seule connaît la
                  retenue, le déjà versé et ce qui est en vol. Le recalculer ici donnerait un
                  chiffre qu'elle refuserait.
            */
            'reste' => (int) ($pesee['resteapayerproduit'] ?? 0) + (int) ($pesee['resteapayertransport'] ?? 0),
        ];
    }

    /**
     * @param array<string, string>      $entete
     * @param list<array<string, mixed>> $lignes
     *
     * @return array<string, mixed>
     */
    private static function totaux(array $entete, array $lignes): array
    {
        return $entete + [
            'nb' => count($lignes),
            'net' => array_sum(array_column($lignes, 'net')),
            'recolte' => array_sum(array_column($lignes, 'recolte')),
            'transport' => array_sum(array_column($lignes, 'transport')),
            'reste' => array_sum(array_column($lignes, 'reste')),
        ];
    }

    /*
        - UNE PESÉE ENCORE SUR LE PONT N'A PAS DE DATE DE SORTIE : c'est son entrée qui la range.
          Sans ça elle tomberait dans un mois qui n'existe pas — et depuis que cet écran n'impose
          plus de période, elle y figure.

        @param array<string, mixed> $pesee
    */
    private static function cleDuMois(array $pesee): string
    {
        $date = $pesee['peseeAt2'] ?? $pesee['peseeAt1'] ?? null;

        return is_string($date) && strlen($date) >= 7 ? substr($date, 0, 7) : self::MOIS_INCONNU;
    }

    private static function libelleDuMois(string $cle): string
    {
        if($cle === self::MOIS_INCONNU) {
            return 'Date inconnue';
        }

        $formateur = new \IntlDateFormatter('fr_FR', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE);
        $formateur->setPattern('LLLL y'); // « Décembre 2026 », et non « décembre de 2026 »

        return ucfirst((string) $formateur->format(new \DateTimeImmutable($cle . '-01')));
    }
}
