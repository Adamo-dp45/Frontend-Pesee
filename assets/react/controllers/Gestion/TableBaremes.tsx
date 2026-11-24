import * as React from 'react'
import { ColumnDef } from '@tanstack/react-table'
import { ServerDataTable } from '../../components/server/server-data-table'
import { entetesDepuis } from '../../components/server/server-data-table-column-header'
import { Badge } from '@/assets/components/ui/badge'
import { dateHeure, MenuActions, montant } from '../../components/cellules'
import { ServerMeta, ServerTableFilter, SortMeta } from '../../hooks/useServerTable'
import { BaremeTransport } from '../../models/gestion.model'

/*
    - Les barèmes de transport. Ce que la liste doit faire comprendre d'un coup d'œil : comment
      chacun facture, combien, et pour quel kilométrage. Les bornes ne décident d'aucun montant :
      elles nomment le tarif, et c'est ce qui distingue deux forfaits identiques dans la liste.
*/

type Ligne = BaremeTransport & { url: string; urlEdit: string; urlDelete: string }

interface Props {
    items: Ligne[]
    meta: ServerMeta
    queryParams: Record<string, string>
    sortMeta: SortMeta
    /* Faux pour un agent et un opérateur, qui lisent sans décider */
    modifiable: boolean
    supprimable: boolean
    jeton: string
}

export default function TableBaremes({ items, meta, queryParams, sortMeta, modifiable, supprimable, jeton }: Props) {
    const entete = entetesDepuis(sortMeta)

    const colonnes: ColumnDef<Ligne, unknown>[] = [
        {
            id: 'libelle',
            header: () => entete('libelle', 'Tarif transport'),
            cell: ({ row }) => <span className="font-medium">{row.original.libelle}</span>,
        },
        {
            id: 'mode',
            header: 'Mode',
            cell: ({ row }) => <Badge variant="outline">{row.original.modeLibelle}</Badge>,
        },
        {
            id: 'combien',
            header: 'Combien',
            meta: { aDroite: true },
            /* Une colonne pour les deux modes : ils répondent à la même question, et un seul des deux champs est rempli. */
            cell: ({ row }) => {
                if (row.original.prixAuKilo) {
                    return <span>{montant(row.original.prixAuKilo)} / kg</span>
                }

                if (row.original.montant) {
                    return <span>{montant(row.original.montant)}</span>
                }

                return <span className="text-muted-foreground">—</span>
            },
        },
        {
            id: 'bornes',
            header: 'Kilométrage',
            /*
                - CE QUI DISTINGUE DEUX FORFAITS DE MÊME MONTANT. Sans cette colonne, « Trajet court »
                  et « Trajet long » se ressemblent, et c'est précisément ce qu'on rattache à un
                  planteur. Elles ne calculent rien : le montant ne dépend pas de la distance.
            */
            cell: ({ row }) => {
                const { kmMin, kmMax } = row.original

                if (kmMin === null && kmMax === null) {
                    return <span className="text-muted-foreground">—</span>
                }

                const phrase = kmMin === null
                    ? `moins de ${kmMax} km`
                    : kmMax === null
                        ? `au-delà de ${kmMin} km`
                        : `de ${kmMin} à ${kmMax} km`

                return <span className="text-xs text-muted-foreground">{phrase}</span>
            },
        },
        {
            id: 'createdAt',
            header: () => entete('createdAt', 'Créé le'),
            cell: ({ row }) => <span className="text-xs text-muted-foreground">{dateHeure(row.original.createdAt)}</span>,
        },
        {
            id: 'actions',
            header: '',
            meta: { aDroite: true },
            cell: ({ row }) => (
                <MenuActions
                    jeton={jeton}
                    liens={[
                        { libelle: 'Voir', href: row.original.url },
                        ...(modifiable ? [{ libelle: 'Modifier', href: row.original.urlEdit }] : []),
                    ]}
                    actions={supprimable ? [{
                        libelle: 'Supprimer',
                        action: row.original.urlDelete,
                        destructive: true,
                        confirmer: `Supprimer « ${row.original.libelle} » ?`,
                        detail: 'Refusé tant qu\'un planteur ou une catégorie le suit. Les pesées déjà valorisées gardent leur montant.',
                        libelleAction: 'Supprimer',
                    }] : []}
                />
            ),
        },
    ]

    const filtres: ServerTableFilter[] = [
        { type: 'text', name: 'recherche', label: 'Rechercher', placeholder: 'Libellé…' },
        {
            type: 'select',
            name: 'mode',
            label: 'Tous les modes',
            options: [
                { label: 'Au kilo', value: 'AU_KILO' },
                { label: 'Forfait', value: 'FORFAIT' },
            ],
        },
    ]

    return (
        <ServerDataTable
            columns={colonnes}
            data={items}
            meta={meta}
            queryParams={queryParams}
            filters={filtres}
            messageVide="Aucun tarif transport. Sans tarif, on ne paie de transport à personne."
        />
    )
}
