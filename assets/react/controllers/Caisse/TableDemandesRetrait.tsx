import * as React from 'react'
import { ColumnDef } from '@tanstack/react-table'
import { ServerDataTable } from '../../components/server/server-data-table'
import { entetesDepuis } from '../../components/server/server-data-table-column-header'
import { CelluleJustificatif, dateHeure, Etat, MenuActions, montant, texte } from '../../components/cellules'
import { ServerMeta, ServerTableFilter, SortMeta } from '../../hooks/useServerTable'
import { DemandeRetrait } from '../../models/gestion.model'

/*
    - Les demandes de retrait d'épargne. À côté de ce qui est réclamé, on montre ce que le planteur
      A : un montant demandé ne se juge pas seul, et c'est sur l'écart que l'administrateur décide.

    - TROIS ÉTATS ET NON DEUX. Une demande accordée n'est pas finie : elle attend le guichet. La
      colonne « accordé » le dit, et l'action « Verser » n'apparaît que là — c'est la file de
      travail de l'opérateur, et le seul endroit où elle se voit.
*/

type Ligne = DemandeRetrait & {
    /* Nulle quand la demande n'a pas de pièce : la colonne le dit, plutôt qu'un lien qui répondrait 404 */
    urlJustificatif: string | null
    urlTraitement: string
    urlEdit: string
    urlAnnulation: string
    urlVersement: string
    traitable: boolean
    corrigeable: boolean
    versable: boolean
}

interface Props {
    items: Ligne[]
    meta: ServerMeta
    queryParams: Record<string, string>
    sortMeta: SortMeta
    /* La map 'id => libellé' que rend 'GestionController::options()' */
    sites: Record<string, string>
    jeton: string
}

export default function TableDemandesRetrait({ items, meta, queryParams, sortMeta, sites, jeton }: Props) {
    const entete = entetesDepuis(sortMeta)

    const colonnes: ColumnDef<Ligne, unknown>[] = [
        {
            id: 'createdAt',
            header: () => entete('createdAt', 'Demandée le'),
            cell: ({ row }) => <span className="text-xs">{dateHeure(row.original.createdAt)}</span>,
        },
        {
            id: 'fournisseur',
            header: 'Planteur',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{texte(row.original.fournisseur?.nomComplet)}</div>
                    <div className="text-xs text-muted-foreground">{texte(row.original.site?.libellesite)}</div>
                </div>
            ),
        },
        {
            id: 'motif',
            header: 'Motif',
            // C'est sur lui que l'administrateur décide : le cacher oblige à ouvrir chaque demande
            cell: ({ row }) => row.original.motif
                ? <span className="text-xs">{row.original.motif}</span>
                : <span className="text-muted-foreground">—</span>,
        },
        {
            id: 'montantDemande',
            header: () => entete('montantDemande', 'Demandé', true),
            meta: { aDroite: true },
            /* L'épargne sous le montant demandé : un retrait qui dépasse ce que le planteur a se voit d'un coup d'œil, sans ouvrir la demande. */
            cell: ({ row }) => {
                const solde = row.original.fournisseur?.soldeEpargne ?? 0
                const demande = row.original.montantDemande

                return (
                    <div>
                        <div>{montant(demande)}</div>
                        <div className={demande > solde ? 'text-xs text-destructive' : 'text-xs text-muted-foreground'}>
                            sur {montant(solde)} d'épargne
                        </div>
                    </div>
                )
            },
        },
        {
            id: 'montantAccorde',
            header: 'Accordé',
            meta: { aDroite: true },
            /* Accordé mais pas versé : l'argent n'a pas bougé, et c'est ce qui distingue cette file
               de celle des paiements. Le statut ne le dit pas — il reste 'APPROUVEE' une fois servie,
               parce que l'accord n'a pas changé — donc c'est ici, sous le montant, que ça se lit. */
            cell: ({ row }) => row.original.montantAccorde === null
                ? <span className="text-muted-foreground">—</span>
                : (
                    <div>
                        <div>{montant(row.original.montantAccorde)}</div>
                        {row.original.attenteDeVersement
                            ? <div className="text-xs text-muted-foreground">pas encore versé</div>
                            : row.original.paiement && (
                                <div className="text-xs text-muted-foreground">
                                    versé le {dateHeure(row.original.paiement.createdAt)}
                                </div>
                            )}
                    </div>
                ),
        },
        {
            id: 'statut',
            header: 'État',
            cell: ({ row }) => (
                <div>
                    <Etat statut={row.original.statut} />
                    {/* Le motif du rejet est ce que l'opérateur lit avant de redemander : il vit avec l'état, pas ailleurs */}
                    {row.original.motifRejet && <div className="mt-1 text-xs text-muted-foreground">{row.original.motifRejet}</div>}
                </div>
            ),
        },
        {
            id: 'traitePar',
            header: 'Traitée par',
            cell: ({ row }) => row.original.traitePar
                ? (
                    <div>
                        <div className="text-xs">{row.original.traitePar.nomComplet}</div>
                        <div className="text-xs text-muted-foreground">{dateHeure(row.original.traiteAt)}</div>
                    </div>
                )
                : <span className="text-muted-foreground">—</span>,
        },
        {
            id: 'justificatif',
            header: 'Justificatif',
            /* En lecture seule : une pièce se joint à la création ou à la correction, pas depuis une liste. */
            cell: ({ row }) => <CelluleJustificatif url={row.original.urlJustificatif} piece={row.original.pieceJointe} />,
        },
        {
            id: 'actions',
            header: '',
            meta: { aDroite: true },
            cell: ({ row }) => {
                const demande = row.original

                return (
                    <MenuActions
                        jeton={jeton}
                        liens={[
                            ...(demande.traitable ? [{ libelle: 'Traiter', href: demande.urlTraitement }] : []),
                            ...(demande.versable ? [{ libelle: 'Verser au guichet', href: demande.urlVersement }] : []),
                            ...(demande.corrigeable ? [{ libelle: 'Corriger', href: demande.urlEdit }] : []),
                        ]}
                        actions={demande.corrigeable ? [{
                            libelle: 'Annuler la demande',
                            action: demande.urlAnnulation,
                            destructive: true,
                            confirmer: 'Annuler cette demande ?',
                            detail: 'Elle sort de l\'attente, et le planteur pourra en déposer une nouvelle.',
                            libelleAction: 'Annuler la demande',
                        }] : []}
                    />
                )
            },
        },
    ]

    const filtres: ServerTableFilter[] = [
        { type: 'select', name: 'site', label: 'Tous les ponts bascules', options: Object.entries(sites).map(([valeur, libelle]) => ({ value: valeur, label: libelle })) },
        {
            type: 'select',
            name: 'statut',
            label: 'Tous les états',
            options: [
                { label: 'En attente', value: 'EN_ATTENTE' },
                { label: 'Accordée', value: 'APPROUVEE' },
                { label: 'Rejetée', value: 'REJETEE' },
                { label: 'Annulée', value: 'ANNULEE' },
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
            messageVide="Aucune demande de retrait"
        />
    )
}
