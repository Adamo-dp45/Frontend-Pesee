<?php

namespace App\Domain\Releve;

use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\Periode;

/*
    - LE RELEVÉ DE COMPTE D'UN PLANTEUR : tout ce qui le concerne sur une période, sur une page.
      Ses livraisons, ce qu'on lui a réglé, et — s'il en a un — son compte d'épargne.

    - CE QU'IL AJOUTE AUX ÉTATS QUI EXISTENT. Le bilan des pesées et celui des versements savent
      déjà filtrer par planteur ; ce qu'ils ne savent pas faire, c'est les mettre l'un sous
      l'autre avec une position de clôture. Et l'ÉPARGNE n'apparaît nulle part ailleurs : c'est de
      l'argent que l'entreprise doit, et aucun export ne le portait.

    - LES QUATRE CHIFFRES DE TÊTE NE FORMENT PAS UNE ÉQUATION, et la note du pied le dit. « Versé »
      compte les règlements DE LA PÉRIODE, qui peuvent solder des livraisons plus anciennes ;
      « Reste » vient des pesées elles-mêmes, que l'API décompte à l'instant où on lit. Les
      soustraire donnerait un nombre faux la plupart du temps.

    - L'ÉPARGNE EST OPTIONNELLE, et ce n'est pas qu'une section qu'on cache : la cocher ajoute la
      colonne RETENUE aux livraisons. Une mise en compte est de l'argent qu'on ne verse pas, et un
      relevé qui la tairait ferait croire à un impayé.
*/
final class RelevePlanteur
{
    use Montants;

    public function __construct(private readonly ApiHelper $api)
    {
    }

    public function assembler(int $planteurId, Periode $periode, bool $avecEpargne): Releve
    {
        $planteur = $this->api->item('/api/fournisseurs/' . $planteurId) ?? [];

        $livraisons = $this->api->all('/api/operations', [
            'fournisseur' => $planteurId,
            /*
                - LA DATE DE SORTIE DU CAMION, comme au bilan des pesées : c'est le second passage
                  qui achève la pesée et lui donne son poids net. Dater sur l'entrée ferait tomber
                  dans la période un camion entré le 31 et ressorti le 1er.
            */
            'peseeAt2[after]' => $periode->du,
            'peseeAt2[before]' => $periode->au . ' 23:59:59',
            'order[peseeAt2]' => 'asc',
        ]);

        $reglements = $this->api->all('/api/paiements', [
            'fournisseur' => $planteurId,
            'createdAt[after]' => $periode->du,
            'createdAt[before]' => $periode->au . ' 23:59:59',
            'order[createdAt]' => 'asc',
        ]);

        $blocs = [$this->position($planteur, $livraisons, $reglements, $avecEpargne)];
        $blocs[] = $this->livraisons($livraisons, $avecEpargne);
        $blocs[] = $this->reglements($reglements);

        if ($avecEpargne) {
            $blocs[] = $this->epargne($planteurId, $periode);
        }

        $reste = self::cumuler($livraisons, ['resteapayerproduit', 'resteapayertransport']);

        return new Releve(
            titre: 'Relevé de compte',
            sousTitre: (string) ($planteur['site']['libellesite'] ?? 'Pont bascule inconnu'),
            identite: array_values(array_filter([
                (string) ($planteur['nomComplet'] ?? 'Planteur inconnu'),
                $planteur['code'] ?? null,
                $planteur['contact1'] ?? null,
            ])),
            periode: $periode,
            blocs: $blocs,
            /* La phrase qu'on recopie en classant le document, et la seule qu'un lecteur pressé lira. */
            cloture: [
                'libelle' => 'Position au ' . self::jour($periode->au),
                'valeur' => $avecEpargne
                    ? sprintf(
                        '%s dus · %s en compte',
                        self::francs($reste['resteapayerproduit'] + $reste['resteapayertransport']),
                        self::francs($planteur['soldeEpargne'] ?? 0)
                    )
                    : sprintf('%s dus', self::francs($reste['resteapayerproduit'] + $reste['resteapayertransport'])),
            ],
            note: $this->note($avecEpargne),
            prefixe: 'releve-planteur-' . $planteurId
        );
    }

    /** @param array<string, mixed> $planteur @param list<array<string, mixed>> $livraisons @param list<array<string, mixed>> $reglements */
    private function position(array $planteur, array $livraisons, array $reglements, bool $avecEpargne): Bloc
    {
        $l = self::cumuler($livraisons, ['montantdu', 'montanttransport', 'retenue', 'resteapayerproduit', 'resteapayertransport']);

        /*
            - SEULS LES RÈGLEMENTS CONFIRMÉS COMPTENT comme versés. Un transfert en cours a quitté
              la caisse mais peut encore revenir : l'annoncer comme versé au planteur, sur un
              document qu'il emporte, serait une promesse qu'on ne tient pas toujours.
        */
        $verse = 0;

        foreach ($reglements as $reglement) {
            if (($reglement['statut'] ?? '') === 'REUSSI') {
                $verse += (int) ($reglement['montant'] ?? 0);
            }
        }

        $cases = [
            ['libelle' => 'Livré sur la période', 'valeur' => self::francs($l['montantdu'] + $l['montanttransport'])],
            ['libelle' => 'Versé sur la période', 'valeur' => self::francs($verse)],
            ['libelle' => 'Reste sur ces livraisons', 'valeur' => self::francs($l['resteapayerproduit'] + $l['resteapayertransport'])],
        ];

        if ($avecEpargne) {
            /* Le solde du compte, à l'instant où le document est tiré — pas à la fin de la période. Le pied le dit. */
            $cases[] = ['libelle' => 'Épargne en compte', 'valeur' => self::francs((int) ($planteur['soldeEpargne'] ?? 0))];
        }

        return Bloc::chiffres($cases);
    }

    /** @param list<array<string, mixed>> $livraisons */
    private function livraisons(array $livraisons, bool $avecEpargne): Bloc
    {
        $colonnes = [
            'date' => 'Date',
            'ticket' => 'Ticket',
            'produit' => 'Produit',
            'net' => 'Net',
            'prix' => 'Prix au kilo',
            'recolte' => 'Récolte',
            'transport' => 'Transport',
        ];

        if ($avecEpargne) {
            $colonnes['retenue'] = 'Retenue';
        }

        $colonnes['reste'] = 'Reste';

        $lignes = array_map(fn (array $p): array => array_filter([
            'date' => self::jour($p['peseeAt2'] ?? null),
            'ticket' => $p['numticket'] ?? '',
            'produit' => $p['produit']['libelle'] ?? '',
            'net' => self::kilos($p['poidsnet'] ?? 0),
            'prix' => self::francs($p['prixunitaire'] ?? 0),
            'recolte' => self::francs($p['montantdu'] ?? 0),
            'transport' => self::francs($p['montanttransport'] ?? 0),
            'retenue' => $avecEpargne ? self::francs($p['retenue'] ?? 0) : null,
            'reste' => self::francs((int) ($p['resteapayerproduit'] ?? 0) + (int) ($p['resteapayertransport'] ?? 0)),
        ], static fn ($v): bool => $v !== null), $livraisons);

        $t = self::cumuler($livraisons, ['poidsnet', 'montantdu', 'montanttransport', 'retenue', 'resteapayerproduit', 'resteapayertransport']);

        /* Le libellé dit DE QUOI la ligne est la somme ; les montants tombent sous leurs colonnes. */
        $valeurs = [
            'net' => self::kilos($t['poidsnet']),
            'recolte' => self::francs($t['montantdu']),
            'transport' => self::francs($t['montanttransport']),
            'reste' => self::francs($t['resteapayerproduit'] + $t['resteapayertransport']),
        ];

        if ($avecEpargne) {
            $valeurs['retenue'] = self::francs($t['retenue']);
        }

        return Bloc::tableau(
            'Livraisons',
            $colonnes,
            $lignes,
            ['net', 'prix', 'recolte', 'transport', 'retenue', 'reste'],
            [
                'libelle' => sprintf('%d livraison%s', count($livraisons), count($livraisons) > 1 ? 's' : ''),
                'valeurs' => $valeurs,
            ],
            $livraisons === [] ? 'Aucune livraison sur cette période.' : null
        );
    }

    /** @param list<array<string, mixed>> $reglements */
    private function reglements(array $reglements): Bloc
    {
        $lignes = array_map(static fn (array $r): array => [
            'date' => self::jour($r['createdAt'] ?? null),
            'reference' => $r['reference'] ?? '',
            /* Un retrait d'épargne emprunte le chemin d'un versement sans payer de récolte : la colonne doit le nommer, un ticket vide ferait chercher une pesée qui n'existe pas. */
            'objet' => $r['operation']['numticket'] ?? 'Retrait d\'épargne',
            'mode' => $r['modeReglementLibelle'] ?? $r['modeReglement'] ?? '',
            'recolte' => self::francs($r['montantproduit'] ?? 0),
            'transport' => self::francs($r['montanttransport'] ?? 0),
            'montant' => self::francs($r['montant'] ?? 0),
            'etat' => $r['statutLibelle'] ?? $r['statut'] ?? '',
        ], $reglements);

        $t = self::cumuler($reglements, ['montantproduit', 'montanttransport', 'montant']);

        return Bloc::tableau(
            'Règlements',
            [
                'date' => 'Date',
                'reference' => 'Référence',
                'objet' => 'Pesée',
                'mode' => 'Mode',
                'recolte' => 'Récolte',
                'transport' => 'Transport',
                'montant' => 'Montant',
                'etat' => 'État',
            ],
            $lignes,
            ['recolte', 'transport', 'montant'],
            [
                'libelle' => sprintf('%d règlement%s', count($reglements), count($reglements) > 1 ? 's' : ''),
                'valeurs' => [
                    'recolte' => self::francs($t['montantproduit']),
                    'transport' => self::francs($t['montanttransport']),
                    'montant' => self::francs($t['montant']),
                ],
            ],
            $reglements === [] ? 'Aucun règlement sur cette période.' : null
        );
    }

    private function epargne(int $planteurId, Periode $periode): Bloc
    {
        $mouvements = $this->api->all('/api/mouvement_epargnes', [
            'compte.fournisseur' => $planteurId,
            'createdAt[after]' => $periode->du,
            'createdAt[before]' => $periode->au . ' 23:59:59',
            'order[createdAt]' => 'asc',
        ]);

        $lignes = array_map(static fn (array $m): array => [
            'date' => self::jour($m['createdAt'] ?? null),
            'nature' => $m['typeLibelle'] ?? $m['type'] ?? '',
            'objet' => $m['operation']['numticket'] ?? ($m['motif'] ?? ''),
            'montant' => self::signe((int) ($m['montant'] ?? 0), ($m['sens'] ?? '') === 'CREDIT'),
            /* Le solde APRÈS chaque écriture : c'est ce qui fait d'une liste un livret. Deux lignes qui se suivent doivent se chaîner, et un écart se voit à l'œil. */
            'solde' => self::francs($m['soldeApres'] ?? 0),
        ], $mouvements);

        $credits = 0;
        $debits = 0;

        foreach ($mouvements as $m) {
            if (($m['sens'] ?? '') === 'CREDIT') {
                $credits += (int) ($m['montant'] ?? 0);
            } else {
                $debits += (int) ($m['montant'] ?? 0);
            }
        }

        return Bloc::tableau(
            'Épargne',
            ['date' => 'Date', 'nature' => 'Nature', 'objet' => 'Pesée ou motif', 'montant' => 'Montant', 'solde' => 'Solde après'],
            $lignes,
            ['montant', 'solde'],
            [
                'libelle' => sprintf('mis en compte %s · retiré %s', self::francs($credits), self::francs($debits)),
                'valeurs' => [],
            ],
            $mouvements === [] ? 'Aucun mouvement d\'épargne sur cette période.' : null
        );
    }

    private function note(bool $avecEpargne): string
    {
        $phrases = [
            'Les blocs ne s\'additionnent pas entre eux : « Versé » compte les règlements de la période, qui peuvent solder des livraisons antérieures, tandis que « Reste » porte sur les livraisons listées ici.',
            'Seuls les règlements confirmés sont comptés comme versés ; un transfert en cours a quitté la caisse sans être confirmé.',
        ];

        if ($avecEpargne) {
            /* Le retrait figure deux fois, et il faut le dire : en Règlements parce que l'argent est sorti de la caisse, en Épargne parce que le compte a été débité. Ce sont deux faits, pas un double comptage. */
            $phrases[] = 'Un retrait d\'épargne apparaît dans les deux sections : en Règlements comme sortie de caisse, en Épargne comme débit du compte.';
            $phrases[] = 'L\'épargne en compte est le solde du jour, pas celui de la fin de la période.';
        }

        return implode(' ', $phrases) . ' Montants en francs CFA.';
    }
}
