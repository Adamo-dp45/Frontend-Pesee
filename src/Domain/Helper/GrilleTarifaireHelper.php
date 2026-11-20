<?php

namespace App\Domain\Helper;

/*
    - CE QUE LES DEUX ÉCRANS DE GRILLE ONT EN COMMUN : celui d'une catégorie de planteurs et celui
      d'un planteur en propre. Les deux portent exactement la même chose — un prix par produit — et
      passent par le même verbe d'API, qui annonce avant d'écrire.

    - POURQUOI CE N'EST PAS RECOPIÉ DANS LES DEUX CONTRÔLEURS : la lecture d'une case vide, la
      traduction d'un identifiant en IRI et le résumé du bilan sont trois endroits où une divergence
      ne se verrait pas à l'œil. Une case vide lue comme « zéro » d'un côté et « retirer » de
      l'autre mettrait les pesées d'un planteur à néant sans qu'une seule erreur n'apparaisse.

    - LES DEUX GRILLES NE LISENT PAS LA MÊME CHOSE, en revanche, et c'est le seul endroit où elles
      divergent ici. Sous une case vide, une catégorie retombe sur le prix du produit ; un planteur
      retombe sur le tarif de SA catégorie, qui n'est pas le même nombre. Afficher le prix du
      produit dans les deux cas disait au gestionnaire qu'il ramènerait un « Gros livreur » à 400 F
      alors qu'il le laisserait à 450. D'où deux méthodes, et deux sources.

    - Il ne décide de rien : c'est l'API qui résout les prix, compte les pesées et écrit.
*/
final class GrilleTarifaireHelper
{
    public function __construct(private readonly ApiHelper $api)
    {
    }

    /**
     * La grille d'une CATÉGORIE : une ligne par produit de l'entreprise, tarifée ou non.
     *
     * Partir de la grille n'afficherait que les cases déjà remplies, et les trous — ceux qui paient
     * au prix du produit sans qu'on l'ait décidé — resteraient invisibles. C'est précisément eux
     * qu'on vient regarder.
     *
     * @param list<array<string, mixed>> $tarifs tels que la fiche de l'API les porte
     *
     * @return list<array<string, mixed>>
     */
    public function lignesCategorie(array $tarifs): array
    {
        $tarifes = [];

        foreach($tarifs as $tarif) {
            $tarifes[(int) ($tarif['produit']['id'] ?? 0)] = (int) ($tarif['prix'] ?? 0);
        }

        $lignes = [];

        foreach($this->api->all('/api/produits') as $produit) {
            $id = (int) $produit['id'];
            $prixProduit = (int) ($produit['prix'] ?? 0);

            $lignes[] = [
                'id' => $id,
                'libelle' => (string) $produit['libelle'],
                /* Ce qu'une case vide donnerait : pour une catégorie, le prix du produit. */
                'repli' => $prixProduit,
                'prix' => $tarifes[$id] ?? null,
            ];
        }

        return $lignes;
    }

    /**
     * La grille d'un PLANTEUR, telle que l'API la résout pour lui.
     *
     * Elle seule connaît la grille de sa catégorie — la fiche du planteur ne porte que ses tarifs
     * propres. Le repli affiché est donc ce qu'il toucherait VRAIMENT si l'on vidait la case, et
     * non le prix du produit.
     *
     * @return list<array<string, mixed>>
     */
    public function lignesPlanteur(int $fournisseur): array
    {
        $grille = $this->api->item('/api/fournisseurs/' . $fournisseur . '/tarifs');

        $lignes = [];

        foreach($grille['lignes'] ?? [] as $ligne) {
            $lignes[] = [
                'id' => (int) $ligne['produit'],
                'libelle' => (string) $ligne['libelle'],
                'repli' => (int) ($ligne['prixSansTarifPropre'] ?? 0),
                /* La case ne porte QUE son tarif propre : le reste est du repli, pas une saisie. */
                'prix' => ($ligne['sien'] ?? false) ? (int) $ligne['prix'] : null,
            ];
        }

        return $lignes;
    }

    /**
     * Ce qu'un planteur touche, produit par produit, pour les listes déroulantes.
     *
     * LE PRIX EST DANS LE LIBELLÉ parce que c'est lui qui borne le taux de mise en compte, et le
     * cacher reviendrait à faire deviner le gestionnaire puis à le faire refuser par l'API. Ce prix
     * est celui du PLANTEUR, pas celui du produit : depuis les catégories, les deux diffèrent, et
     * l'écran annonçait une borne que l'API ne tenait pas.
     *
     * Les produits qu'il ne touche à aucun prix sont écartés : un prélèvement dessus ne mettrait
     * jamais un franc de côté, et l'API le refuse.
     *
     * @return array<int, string>
     */
    public function produitsTarifes(int $fournisseur): array
    {
        $grille = $this->api->item('/api/fournisseurs/' . $fournisseur . '/tarifs');
        $options = [];

        foreach($grille['lignes'] ?? [] as $ligne) {
            $prix = (int) ($ligne['prix'] ?? 0);

            if($prix <= 0) {
                continue;
            }

            $options[(int) $ligne['produit']] = sprintf(
                '%s — %s F le kilo%s',
                (string) $ligne['libelle'],
                number_format($prix, 0, ',', ' '),
                /* On dit d'où vient le prix quand ce n'est pas celui du produit : sinon il contredit la fiche produit. */
                ($ligne['origine'] ?? 'PRODUIT') === 'PRODUIT' ? '' : ' (' . (string) $ligne['origineLibelle'] . ')'
            );
        }

        return $options;
    }

    /**
     * Les cases saisies, sous les deux formes dont la suite a besoin.
     *
     * UNE CASE VIDE VEUT DIRE « PAS DE TARIF », jamais « zéro » : elle fait retomber la valorisation
     * sur le saut suivant. Un zéro serait lu comme un prix, et les pesées concernées ne vaudraient
     * plus rien.
     *
     * @param array<int|string, mixed> $prix tel que la requête le porte, en GET comme en POST
     *
     * @return array{charge: list<array<string, mixed>>, brute: array<int, int|null>}
     */
    public function saisie(array $prix): array
    {
        $charge = [];
        $brute = [];

        foreach($prix as $produitId => $valeur) {
            $id = (int) $produitId;

            if($id <= 0) {
                continue;
            }

            $montant = trim((string) $valeur) === '' ? null : (int) $valeur;

            $charge[] = ['produit' => '/api/produits/' . $id, 'prix' => $montant];
            $brute[$id] = $montant;
        }

        return ['charge' => $charge, 'brute' => $brute];
    }

    /** Vrai si l'enregistrement ne changerait rien : inutile de faire confirmer un écran vide. */
    public function sansEffet(array $bilan): bool
    {
        return (int) ($bilan['creees'] ?? 0) + (int) ($bilan['modifiees'] ?? 0) + (int) ($bilan['retirees'] ?? 0) === 0;
    }

    /** @param array<string, mixed> $bilan */
    public function resume(array $bilan): string
    {
        return sprintf(
            'Grille enregistrée : %d créé(s), %d modifié(s), %d retiré(s). %d pesée(s) revalorisée(s).',
            (int) ($bilan['creees'] ?? 0),
            (int) ($bilan['modifiees'] ?? 0),
            (int) ($bilan['retirees'] ?? 0),
            (int) ($bilan['peseesConcernees'] ?? 0)
        );
    }
}
