import * as React from 'react'
import { ColumnDef } from '@tanstack/react-table'
import { ArrowDownLeft, ArrowUpRight } from 'lucide-react'
import { Badge } from '@/assets/components/ui/badge'
import { ServerDataTable } from '../../components/server/server-data-table'
import { entetesDepuis } from '../../components/server/server-data-table-column-header'
import { CelluleJustificatif, dateHeure, montant, texte } from '../../components/cellules'
import { ServerMeta, ServerTableFilter, SortMeta } from '../../hooks/useServerTable'
import { MouvementCaisse } from '../../models/gestion.model'

/*
    - Le grand livre. Chaque ligne porte le solde AVANT et APRÈS : deux écritures qui se suivent sur
      un même compte doivent se chaîner, le « après » de l'une étant le « avant » de la suivante.
      C'est ce qui rend une anomalie visible à l'œil nu.

    - Une dotation apparaît deux fois : un débit chez l'entreprise, un crédit chez le site. L'argent
      se déplace, il ne se crée pas.

    - Aucune action de ligne : une écriture ne se modifie ni ne s'annule. On la corrige par une
      écriture inverse, jamais en réécrivant l'histoire.
*/

/*
    - Le chemin vers la pièce est composé par le contrôleur, et il est nul quand l'écriture n'en
      porte pas. Seules deux natures en ont une aujourd'hui — la recharge et la dotation, les deux
      seuls gestes de caisse qui partent d'un formulaire. Les autres naissent d'un versement ou
      d'une demande, et c'est CELLE-LÀ qui porte le papier.
*/
type Ligne = MouvementCaisse & { urlJustificatif: string | null }

interface Props {
    items: Ligne[]
    meta: ServerMeta
    queryParams: Record<string, string>
    sortMeta: SortMeta
    /* La map 'id => libellé' que rend 'GestionController::options()' */
    sites: Record<string, string>
    /*
        - LES NATURES RENCONTRÉES SUR LA PÉRIODE, telles que le bilan les a comptées. Elles
          viennent de l'API plutôt que d'une liste écrite ici : une nature qui s'ajoute côté
          serveur se propose toute seule, et aucune ne se propose si elle ne rendrait rien.
    */
    natures: { type: string; libelle: string }[]
}

export default function TableMouvements({ items, meta, queryParams, sortMeta, sites, natures }: Props) {
    const entete = entetesDepuis(sortMeta)

    const colonnes: ColumnDef<Ligne, unknown>[] = [
        {
            id: 'createdAt',
            header: () => entete('createdAt', 'Date'),
            cell: ({ row }) => <span className="text-xs">{dateHeure(row.original.createdAt)}</span>,
        },
        {
            id: 'compte',
            header: 'Compte',
            // Le compte de l'entreprise n'a pas de site : c'est ce qui distingue les deux niveaux de caisse
            cell: ({ row }) => row.original.compte === 'ENTREPRISE'
                ? <span className="font-medium">Entreprise</span>
                : (
                    <div>
                        <div>{texte(row.original.site?.libellesite)}</div>
                        {row.original.site?.code && <div className="font-mono text-xs text-muted-foreground">{row.original.site.code}</div>}
                    </div>
                ),
        },
        {
            id: 'caisse',
            header: 'Caisse',
            /* Sans cette colonne, deux chaînes de soldes s'entrelacent dans la liste et le chaînage
               « avant → après » paraît rompu à chaque alternance. */
            cell: ({ row }) => (
                <Badge variant="outline">{row.original.caisseLibelle ?? row.original.caisse}</Badge>
            ),
        },
        {
            id: 'type',
            header: 'Nature',
            cell: ({ row }) => (
                <div className="flex items-center gap-1.5">
                    {row.original.sens === 'CREDIT'
                        ? <ArrowDownLeft className="size-3.5 text-emerald-600 dark:text-emerald-500" />
                        : <ArrowUpRight className="size-3.5 text-destructive" />}
                    {/* Le libellé vient de l'API, qui porte déjà la liste des natures de mouvement.
                        Il était recopié ici : le jour où une nature s'ajoute côté serveur, la table
                        affiche sa constante brute — RECHARGE, en capitales — sans que rien ne casse,
                        donc sans que personne ne le remonte. */}
                    <span>{row.original.typeLibelle ?? row.original.type}</span>
                </div>
            ),
        },
        {
            id: 'motif',
            header: 'Motif',
            cell: ({ row }) => row.original.motif
                ? <span className="text-xs">{row.original.motif}</span>
                : <span className="text-muted-foreground">—</span>,
        },
        {
            id: 'montant',
            header: () => entete('montant', 'Montant', true),
            meta: { aDroite: true },
            cell: ({ row }) => (
                <span className={row.original.sens === 'CREDIT' ? 'text-emerald-600 dark:text-emerald-500' : 'text-destructive'}>
                    {row.original.sens === 'CREDIT' ? '+' : '−'} {montant(row.original.montant)}
                </span>
            ),
        },
        {
            id: 'chainage',
            header: 'Avant → après',
            meta: { aDroite: true },
            /* Les deux soldes côte à côte : c'est la lecture qui rend une rupture de chaînage visible sans requête. */
            cell: ({ row }) => (
                <span className="text-xs text-muted-foreground">
                    {montant(row.original.soldeAvant)} → <span className="text-foreground">{montant(row.original.soldeApres)}</span>
                </span>
            ),
        },
        {
            id: 'effectuePar',
            header: 'Par',
            // Une écriture sans auteur vient d'un automatisme : la synchronisation ou la passerelle
            cell: ({ row }) => row.original.effectuePar
                ? <span className="text-xs">{row.original.effectuePar.nomComplet}</span>
                : <span className="text-xs text-muted-foreground">Automatique</span>,
        },
        {
            id: 'justificatif',
            header: 'Justificatif',
            /*
                - LE TIRET EST LA RÉPONSE HABITUELLE, et c'est normal : la plupart des écritures
                  naissent d'un versement ou d'une demande, qui portent elles-mêmes le papier. Seuls
                  la recharge et la dotation se justifient ici, parce qu'elles seules partent d'un
                  formulaire sans autre ligne derrière.
                - En lecture seule, comme partout : le bordereau se joint au moment du geste.
            */
            cell: ({ row }) => <CelluleJustificatif url={row.original.urlJustificatif} piece={row.original.pieceJointe} />,
        },
    ]

    const filtres: ServerTableFilter[] = [
        {
            type: 'select',
            name: 'compte',
            label: 'Tous les comptes',
            options: [
                { label: 'Entreprise', value: 'ENTREPRISE' },
                { label: 'Ponts bascules', value: 'SITE' },
            ],
        },
        {
            /* Lire le journal d'une seule caisse : c'est ainsi qu'on vérifie que sa chaîne de soldes se tient. */
            type: 'select',
            name: 'caisse',
            label: 'Toutes les caisses',
            options: [
                { label: 'Espèces', value: 'PHYSIQUE' },
                { label: 'Flotte mobile money', value: 'NUMERIQUE' },
                /* La banque n'apparaît qu'au niveau de l'entreprise, mais elle DOIT figurer ici :
                   sans elle, filtrer par caisse masquait les règlements par chèque sans le dire,
                   et le libellé « les deux caisses » devenait un mensonge. */
                { label: 'Banque', value: 'BANCAIRE' },
            ],
        },
        {
            /* 'mouvement' et non 'sens' : ce dernier porte déjà le sens du TRI, et les confondre vidait la liste. */
            type: 'select',
            name: 'mouvement',
            label: 'Entrées et sorties',
            options: [
                { label: 'Entrées', value: 'CREDIT' },
                { label: 'Sorties', value: 'DEBIT' },
            ],
        },
        /*
            - LA NATURE : « qu'est-ce qui a vidé cette caisse ». Le filtre existait côté API et
              était relayé par le contrôleur, mais aucune liste déroulante ne le proposait — il
              était donc inatteignable depuis l'écran, et seul un paramètre tapé à la main dans
              l'URL y donnait accès.
        */
        {
            type: 'select',
            name: 'type',
            label: 'Toutes les natures',
            options: natures.map(nature => ({ value: nature.type, label: nature.libelle })),
        },
        { type: 'select', name: 'site', label: 'Tous les ponts bascules', options: Object.entries(sites).map(([valeur, libelle]) => ({ value: valeur, label: libelle })) },
    ]

    return (
        <ServerDataTable
            columns={colonnes}
            data={items}
            meta={meta}
            queryParams={queryParams}
            filters={filtres}
            messageVide="Aucune écriture au grand livre"
        />
    )
}
