<?php

namespace App\Domain\Releve;

use App\Domain\Helper\ApiHelper;
use App\Domain\Helper\Periode;

/*
    - LE RELEVÉ D'ACTIVITÉ DE L'ENTREPRISE : ce qu'elle a acheté, ce qu'elle a réglé, ce qu'elle
      doit encore — à ses planteurs comme à leurs comptes d'épargne — sur une période.

    - UNE SYNTHÈSE, PAS UN JOURNAL. Les trois états détaillés existent déjà (pesées, versements,
      grand livre) et se joignent en annexe. Ce document-ci répond à « qu'est-ce qui s'est passé
      ce mois-ci », en quatre chiffres et trois tableaux ; le refaire ligne à ligne serait un
      quatrième journal, et deux journaux de la même ressource finissent par ne plus filtrer
      pareil.

    - PAS DE VENTILATION PAR MODE DE RÈGLEMENT : elle vit déjà au bilan des versements, avec ses
      filtres. La recopier ici en ferait un second endroit où lire le même chiffre.

    - LES CAISSES DU PIED SONT CELLES DU JOUR, et c'est écrit tel quel. '/stats/caisse' rend des
      SOLDES À L'INSTANT, pas à une date : les présenter comme la clôture d'une période passée
      serait faux, et personne ne s'en apercevrait.
*/
final class ReleveEntreprise
{
    use Montants;

    public function __construct(private readonly ApiHelper $api)
    {
    }

    public function assembler(Periode $periode, ?int $siteId, ?string $siteLibelle): Releve
    {
        $parametres = $periode->versParametres() + array_filter(['site' => $siteId]);

        $production = $this->api->item('/api/stats/production', $parametres) ?? [];
        $caisses = $this->api->item('/api/stats/caisses', $parametres) ?? [];
        $tresorerie = $this->api->item('/api/stats/caisse') ?? [];
        $epargne = $this->epargne($periode, $siteId);

        $entreprise = $this->api->item('/api/me/entreprise') ?? [];

        return new Releve(
            titre: 'Relevé d\'activité',
            sousTitre: $siteLibelle ?? 'Tous les ponts bascules',
            identite: array_values(array_filter([
                (string) ($entreprise['nom'] ?? 'Entreprise'),
                $entreprise['codeentreprise'] ?? null,
                $entreprise['contact1'] ?? null,
            ])),
            periode: $periode,
            blocs: [
                $this->position($production, $tresorerie),
                $this->achats($production),
                $this->mouvements($caisses),
                $this->livret($epargne),
                $this->tresorerie($tresorerie),
            ],
            cloture: [
                'libelle' => 'Position au ' . self::jour($periode->au),
                'valeur' => sprintf(
                    '%s dus aux planteurs · %s en épargne',
                    self::francs($production['totaux']['montantRestant'] ?? 0),
                    self::francs($tresorerie['epargneDue'] ?? 0)
                ),
            ],
            note: 'Les blocs ne s\'additionnent pas entre eux : un achat n\'est pas une sortie de caisse tant qu\'il n\'est pas réglé, et une dotation déplace de l\'argent sans en créer. Les soldes de caisse sont ceux du jour, pas ceux de la fin de la période. Montants en francs CFA.',
            prefixe: 'releve-entreprise'
        );
    }

    /** @param array<string, mixed> $production @param array<string, mixed> $tresorerie */
    private function position(array $production, array $tresorerie): Bloc
    {
        $t = $production['totaux'] ?? [];

        return Bloc::chiffres([
            ['libelle' => 'Acheté', 'valeur' => self::francs((int) ($t['montantDu'] ?? 0) + (int) ($t['montantTransport'] ?? 0))],
            ['libelle' => 'Réglé', 'valeur' => self::francs($t['montantPaye'] ?? 0)],
            ['libelle' => 'Dû aux planteurs', 'valeur' => self::francs($t['montantRestant'] ?? 0)],
            /* Ce qu'on garde POUR les planteurs : une dette, pas un avoir. Elle est au jour du tirage, comme les caisses. */
            ['libelle' => 'Épargne due', 'valeur' => self::francs($tresorerie['epargneDue'] ?? 0)],
        ]);
    }

    /** @param array<string, mixed> $production */
    private function achats(array $production): Bloc
    {
        $lignes = array_map(static fn (array $l): array => [
            'site' => $l['site'] ?? '',
            'produit' => $l['produit'] ?? '',
            'pesees' => (string) ($l['nbPesees'] ?? 0),
            'net' => self::kilos($l['tonnageNet'] ?? 0),
            'du' => self::francs($l['montantDu'] ?? 0),
            'paye' => self::francs($l['montantPaye'] ?? 0),
        ], $production['lignes'] ?? []);

        $t = $production['totaux'] ?? [];

        return Bloc::tableau(
            'Achats par poste et par produit',
            ['site' => 'Pont bascule', 'produit' => 'Produit', 'pesees' => 'Pesées', 'net' => 'Net', 'du' => 'Dû', 'paye' => 'Réglé'],
            $lignes,
            ['pesees', 'net', 'du', 'paye'],
            [
                /* Transport et retenue ne sont PAS des colonnes du tableau : ils vivent dans le libellé plutôt que sous une colonne qui ne les porte pas. */
                'libelle' => sprintf(
                    'Total · transport %s · mis en compte %s',
                    self::francs($t['montantTransport'] ?? 0),
                    self::francs($t['retenue'] ?? 0)
                ),
                'valeurs' => [
                    'pesees' => self::nombre($t['nbPesees'] ?? 0),
                    'net' => self::kilos($t['tonnageNet'] ?? 0),
                    'du' => self::francs($t['montantDu'] ?? 0),
                    'paye' => self::francs($t['montantPaye'] ?? 0),
                ],
            ],
            ($production['lignes'] ?? []) === [] ? 'Aucune pesée terminée sur cette période.' : null
        );
    }

    /** @param array<string, mixed> $caisses */
    private function mouvements(array $caisses): Bloc
    {
        /*
            - PAR NATURE, et le SENS en colonne à part : un montant de mouvement est toujours
              positif, c'est le sens qui porte la direction. Les sommer sans distinguer donnerait
              un nombre qui n'est ni un flux ni un solde.
        */
        $lignes = array_map(static fn (array $l): array => [
            'nature' => $l['libelle'] ?? $l['type'] ?? '',
            'sens' => ($l['sens'] ?? '') === 'CREDIT' ? 'Entrée' : 'Sortie',
            'nombre' => (string) ($l['nombre'] ?? 0),
            'montant' => self::francs($l['montant'] ?? 0),
        ], $caisses['parType'] ?? []);

        $t = $caisses['totaux'] ?? [];

        return Bloc::tableau(
            'Mouvements de caisse par nature',
            ['nature' => 'Nature', 'sens' => 'Sens', 'nombre' => 'Écritures', 'montant' => 'Montant'],
            $lignes,
            ['nombre', 'montant'],
            [
                /* Entrées et sorties ne s'empilent pas dans une colonne « Montant » : leur somme ne voudrait rien dire, c'est leur DIFFÉRENCE qui a un sens. */
                'libelle' => sprintf(
                    'Entrées %s · sorties %s · variation %s',
                    self::francs($t['entrees'] ?? 0),
                    self::francs($t['sorties'] ?? 0),
                    self::francs($t['variation'] ?? 0)
                ),
                'valeurs' => [],
            ],
            ($caisses['parType'] ?? []) === [] ? 'Aucune écriture sur cette période.' : null
        );
    }

    /** @param array{credits: int, debits: int, nombre: int} $epargne */
    private function livret(array $epargne): Bloc
    {
        return Bloc::tableau(
            'Épargne des planteurs',
            ['libelle' => 'Mouvement', 'montant' => 'Montant'],
            [
                ['libelle' => 'Mis en compte sur la période', 'montant' => self::francs($epargne['credits'])],
                ['libelle' => 'Retiré sur la période', 'montant' => self::francs($epargne['debits'])],
            ],
            ['montant'],
            [
                'libelle' => sprintf('%d écriture%s', $epargne['nombre'], $epargne['nombre'] > 1 ? 's' : ''),
                'valeurs' => ['montant' => self::francs($epargne['credits'] - $epargne['debits'])],
            ],
            'Le solde dû aux planteurs figure en tête de ce relevé : il est au jour du tirage.'
        );
    }

    /** @param array<string, mixed> $tresorerie */
    private function tresorerie(array $tresorerie): Bloc
    {
        return Bloc::tableau(
            'Caisses au jour du tirage',
            ['caisse' => 'Caisse', 'montant' => 'Solde'],
            [
                /*
                    - 'soldeEntreprise…' et non 'solde…' : les noms de l'API distinguent le niveau
                      ENTREPRISE du niveau POSTE, et les deux cohabitent dans la même charge utile.
                      Les avoir devinés sortait trois zéros sur un document qui annonce une
                      trésorerie — le genre d'erreur qu'aucune exception ne signale.
                    - NULS POUR UN OPÉRATEUR, à qui la trésorerie globale ne regarde pas : le tiret
                      est alors la bonne réponse, zéro en serait une fausse.
                */
                ['caisse' => 'Entreprise — espèces', 'montant' => self::francsOuRien($tresorerie['soldeEntreprisePhysique'] ?? null)],
                ['caisse' => 'Entreprise — flotte mobile money', 'montant' => self::francsOuRien($tresorerie['soldeEntrepriseNumerique'] ?? null)],
                /* La troisième caisse n'existe QU'À CE NIVEAU : un pont bascule ne tient pas de carnet de chèques. */
                ['caisse' => 'Entreprise — banque', 'montant' => self::francsOuRien($tresorerie['soldeEntrepriseBancaire'] ?? null)],
                ['caisse' => 'Dans les caisses des postes', 'montant' => self::francs($tresorerie['soldeSites'] ?? 0)],
                /* L'immobilisé explique l'écart entre ce qu'un poste affiche et ce qu'il peut engager : des versements sont sortis sans être confirmés. */
                ['caisse' => 'dont transferts en cours', 'montant' => self::francs($tresorerie['montantImmobilise'] ?? 0)],
            ],
            ['montant'],
            null,
            'Ces soldes sont ceux du jour où le document est tiré, et non ceux de la fin de la période.'
        );
    }

    /**
     * Les deux sens de l'épargne sur la période, comptés sur le livre lui-même.
     *
     * @return array{credits: int, debits: int, nombre: int}
     */
    private function epargne(Periode $periode, ?int $siteId): array
    {
        $mouvements = $this->api->all('/api/mouvement_epargnes', array_filter([
            'createdAt[after]' => $periode->du,
            'createdAt[before]' => $periode->au . ' 23:59:59',
            'site' => $siteId,
        ]));

        $credits = 0;
        $debits = 0;

        foreach ($mouvements as $m) {
            if (($m['sens'] ?? '') === 'CREDIT') {
                $credits += (int) ($m['montant'] ?? 0);
            } else {
                $debits += (int) ($m['montant'] ?? 0);
            }
        }

        return ['credits' => $credits, 'debits' => $debits, 'nombre' => count($mouvements)];
    }
}
