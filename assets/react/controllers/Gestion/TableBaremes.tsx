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
      chacun facture, et combien. Les tranches, elles, vivent sur la fiche — une suite d'intervalles
      ne tient pas dans une cellule, et c'est leur cohérence qu'on vient vérifier, pas leur nombre.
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
            /*
                - UNE COLONNE POUR TROIS MODES, parce qu'ils répondent à la même question. Un barème
                  par tranches n'a pas de montant unique : la cellule renvoie à la fiche plutôt que
                  d'inventer une moyenne, qui ne correspondrait à aucun trajet réel.
            */
            cell: ({ row }) => {
                if (row.original.prixAuKilo) {
                    return <span>{montant(row.original.prixAuKilo)} / kg</span>
                }

                if (row.original.montant) {
                    return <span>{montant(row.original.montant)}</span>
                }

                return <span className="text-xs text-muted-foreground">voir les tranches</span>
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
                { label: 'Par tranches', value: 'TRANCHES' },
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
