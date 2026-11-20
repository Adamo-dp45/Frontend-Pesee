import * as React from 'react'
import { ColumnDef } from '@tanstack/react-table'
import { ServerDataTable } from '../../components/server/server-data-table'
import { entetesDepuis } from '../../components/server/server-data-table-column-header'
import { dateHeure, MenuActions } from '../../components/cellules'
import { ServerMeta, ServerTableFilter, SortMeta } from '../../hooks/useServerTable'
import { CategorieFournisseur } from '../../models/gestion.model'

/*
    - Les classes de planteurs. Ce que la liste doit faire comprendre d'un coup d'œil : combien
      d'hommes chaque catégorie décide de payer. Le reste — la grille de tarifs — vit sur la fiche,
      parce qu'il s'y saisit d'un bloc et qu'il revalorise des pesées.
*/

type Ligne = CategorieFournisseur & { url: string; urlEdit: string; urlDelete: string }

interface Props {
    items: Ligne[]
    meta: ServerMeta
    queryParams: Record<string, string>
    sortMeta: SortMeta
    /* Faux pour un agent et un opérateur, qui lisent sans classer */
    modifiable: boolean
    supprimable: boolean
    jeton: string
}

export default function TableCategories({ items, meta, queryParams, sortMeta, modifiable, supprimable, jeton }: Props) {
    const entete = entetesDepuis(sortMeta)

    const colonnes: ColumnDef<Ligne, unknown>[] = [
        {
            id: 'libelle',
            header: () => entete('libelle', 'Catégorie'),
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.libelle}</div>
                    {/*
                        - La description sous le nom, et pas ailleurs : c'est elle qui répond à
                          « pourquoi celui-là et pas l'autre », et c'est au moment de parcourir la
                          liste qu'on se pose la question.
                    */}
                    {row.original.description && (
                        <div className="text-xs text-muted-foreground">{row.original.description}</div>
                    )}
                </div>
            ),
        },
        {
            id: 'planteursCount',
            header: 'Planteurs',
            meta: { aDroite: true },
            /* Une catégorie à zéro se supprime sans conséquence ; une catégorie peuplée est un refus annoncé */
            cell: ({ row }) => row.original.planteursCount > 0
                ? row.original.planteursCount.toLocaleString('fr-FR')
                : <span className="text-muted-foreground">0</span>,
        },
        {
            id: 'transport',
            header: 'Transport',
            /*
                - UNE CATÉGORIE DÉCIDE DE DEUX CHOSES : ce qu'on paie la récolte de ses planteurs,
                  et ce qu'on leur paie pour venir. La seconde se décidait sans jamais s'afficher.
            */
            cell: ({ row }) => row.original.baremeTransport
                ? <span>{row.original.baremeTransport.libelle}</span>
                : <span className="text-xs text-muted-foreground">Aucun</span>,
        },
        {
            id: 'createdAt',
            header: () => entete('createdAt', 'Créée le'),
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
                        { libelle: 'Voir et tarifer', href: row.original.url },
                        /* « Modifier », comme partout ailleurs : le formulaire porte aussi le barème et la base d'admission */
                        ...(modifiable ? [{ libelle: 'Modifier', href: row.original.urlEdit }] : []),
                    ]}
                    actions={supprimable ? [{
                        libelle: 'Supprimer',
                        action: row.original.urlDelete,
                        destructive: true,
                        confirmer: `Supprimer « ${row.original.libelle} » ?`,
                        detail: 'Refusé tant qu\'un planteur y est rattaché. Les pesées déjà valorisées gardent leur montant.',
                        libelleAction: 'Supprimer',
                    }] : []}
                />
            ),
        },
    ]

    const filtres: ServerTableFilter[] = [
        { type: 'text', name: 'recherche', label: 'Rechercher', placeholder: 'Libellé ou description…' },
    ]

    return (
        <ServerDataTable
            columns={colonnes}
            data={items}
            meta={meta}
            queryParams={queryParams}
            filters={filtres}
            messageVide="Aucune catégorie. Sans elle, tous les planteurs sont payés au prix du produit."
        />
    )
}
