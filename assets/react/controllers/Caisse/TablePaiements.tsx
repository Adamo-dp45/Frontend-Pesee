import * as React from 'react'
import { ColumnDef } from '@tanstack/react-table'
import { Badge } from '@/assets/components/ui/badge'
import { ServerDataTable } from '../../components/server/server-data-table'
import { entetesDepuis } from '../../components/server/server-data-table-column-header'
import { CelluleJustificatif, dateHeure, Etat, MenuActions, montant, texte } from '../../components/cellules'
import { ServerMeta, ServerTableFilter, SortMeta } from '../../hooks/useServerTable'
import { Paiement } from '../../models/gestion.model'

/*
    - Les versements aux planteurs, quel que soit le mode. Un versement porte sur une pesée, qui
      peut être payée en plusieurs fois — OU SUR RIEN DU TOUT : un retrait d'épargne emprunte le
      même chemin sans pesée, et c'est la colonne Pesée qui doit le dire.

    - Un versement EN COURS est déjà sorti de la caisse sans être confirmé : c'est lui qui explique
      l'écart entre le solde affiché d'un poste et ce que son opérateur peut réellement engager.

    - Aucune action de ligne : on n'annule pas un versement, c'est la passerelle qui tranche, et un
      échec donne lieu à un remboursement automatique.
*/

type Ligne = Paiement & {
    urlVersement: string
    urlPesee: string | null
    urlRecu: string
    /* Nulle quand la ligne n'a pas de pièce : la colonne le dit, plutôt que d'offrir un lien qui répondrait 404 */
    urlJustificatif: string | null
}

interface Props {
    items: Ligne[]
    meta: ServerMeta
    queryParams: Record<string, string>
    sortMeta: SortMeta
    /* Les maps 'id => libellé' que rend 'GestionController::options()' */
    sites: Record<string, string>
    planteurs: Record<string, string>
}

export default function TablePaiements({ items, meta, queryParams, sortMeta, sites, planteurs }: Props) {
    const entete = entetesDepuis(sortMeta)

    const colonnes: ColumnDef<Ligne, unknown>[] = [
        {
            id: 'reference',
            header: 'Référence',
            // C'est elle qu'on relit sur un reçu ou qu'on donne à la passerelle en cas de litige
            cell: ({ row }) => <span className="font-mono text-xs">{row.original.reference}</span>,
        },
        {
            id: 'createdAt',
            header: () => entete('createdAt', 'Engagé le'),
            cell: ({ row }) => <span className="text-xs">{dateHeure(row.original.createdAt)}</span>,
        },
        {
            id: 'fournisseur',
            header: 'Planteur',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{texte(row.original.fournisseur?.nomComplet)}</div>
                    <div className="text-xs text-muted-foreground">
                        {texte(row.original.numeroDestinataire)}
                        {row.original.reseau && ` · ${row.original.reseau}`}
                    </div>
                </div>
            ),
        },
        {
            id: 'site',
            header: 'Pont bascule',
            cell: ({ row }) => texte(row.original.site?.libellesite),
        },
        {
            id: 'operation',
            header: 'Pesée',
            /* Le ticket est le lien entre l'argent et la marchandise — sauf pour un retrait
               d'épargne, qui ne paie aucune récolte. Un tiret y laisserait croire à un versement
               orphelin ; mieux vaut nommer ce que la ligne a servi. */
            cell: ({ row }) => row.original.operation
                ? <span className="font-mono text-xs">{texte(row.original.operation.numticket)}</span>
                : <span className="text-xs text-muted-foreground italic">Retrait d'épargne</span>,
        },
        {
            id: 'modeReglement',
            header: 'Mode',
            /* Le mode dit de quelle caisse l'argent est sorti, et pourquoi certaines lignes sont
               confirmées d'emblée : des espèces ne passent par aucune passerelle. */
            cell: ({ row }) => (
                <div>
                    <Badge variant="outline">{row.original.modeReglementLibelle ?? row.original.modeReglement}</Badge>
                    {/* Le numéro du chèque se lit ici : c'est avec lui qu'on retrouve la ligne sur le relevé de banque */}
                    {row.original.numeroCheque && (
                        <div className="mt-1 font-mono text-xs text-muted-foreground">{row.original.numeroCheque}</div>
                    )}
                </div>
            ),
        },
        {
            id: 'montant',
            header: () => entete('montant', 'Montant', true),
            meta: { aDroite: true },
            /* La ventilation sous le total : depuis qu'on règle la récolte et le transport
               séparément, un montant seul ne dit plus ce que ce versement a payé. Elle ne
               s'affiche que lorsqu'il y a bien deux parts — sinon le total suffit. */
            cell: ({ row }) => (
                <div>
                    <div>{montant(row.original.montant)}</div>
                    {row.original.montantproduit > 0 && row.original.montanttransport > 0 && (
                        <div className="text-xs text-muted-foreground">
                            récolte {montant(row.original.montantproduit)} · transport {montant(row.original.montanttransport)}
                        </div>
                    )}
                    {row.original.montantproduit === 0 && row.original.montanttransport > 0 && (
                        <div className="text-xs text-muted-foreground">transport seul</div>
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
                    {/* Le message de la passerelle explique un échec : sans lui, on relance à l'aveugle */}
                    {row.original.messageErreur && <div className="mt-1 text-xs text-destructive">{row.original.messageErreur}</div>}
                    {row.original.confirmeAt && <div className="mt-1 text-xs text-muted-foreground">{dateHeure(row.original.confirmeAt)}</div>}
                </div>
            ),
        },
        {
            id: 'justificatif',
            header: 'Justificatif',
            /*
                - ON LE LIT D'ICI, ON NE LE DÉPOSE PAS. Une pièce de versement se joint au guichet,
                  le reçu signé en main, et nulle part ailleurs : rouvrir le dépôt sur une liste
                  reviendrait à justifier après coup un argent déjà sorti, et plus rien ne
                  distinguerait le document d'origine de celui qu'on aurait trouvé ensuite.

                - UNE COLONNE ET NON UNE ENTRÉE DE MENU : la question qu'on pose à cette liste est
                  « lesquels n'en ont pas ». Cachée sous « ⋯ », il aurait fallu ouvrir chaque ligne
                  pour y répondre.

                - DANS UN NOUVEL ONGLET, comme le reçu : pris dans l'onglet courant, le lecteur PDF
                  remplace la liste, et revenir en arrière la rouvre sans ses filtres ni sa page.
            */
            cell: ({ row }) => <CelluleJustificatif url={row.original.urlJustificatif} piece={row.original.pieceJointe} />,
        },
        {
            id: 'actions',
            header: '',
            meta: { aDroite: true },
            cell: ({ row }) => (
                <MenuActions
                    liens={[
                        /* La fiche porte le détail d'un versement, dont son justificatif : une liste sert à trouver une ligne, pas à consulter un dossier. */
                        { libelle: 'Voir le versement', href: row.original.urlVersement },
                        /* Le reçu est ce que le planteur emporte : il porte la référence, qui identifie
                           l'opération auprès de la passerelle. Il s'ouvre À PART, parce qu'on l'imprime :
                           pris dans l'onglet courant, le lecteur PDF remplace la liste, et revenir en
                           arrière la rouvre sans ses filtres ni sa page — planteur suivant devant soi. */
                        { libelle: 'Reçu à imprimer', href: row.original.urlRecu, nouvelOnglet: true },
                        ...(row.original.urlPesee ? [{ libelle: 'Voir la pesée', href: row.original.urlPesee }] : []),
                    ]}
                />
            ),
        },
    ]

    const filtres: ServerTableFilter[] = [
        { type: 'text', name: 'recherche', label: 'Rechercher', placeholder: 'Référence…' },
        { type: 'select', name: 'site', label: 'Tous les ponts bascules', options: Object.entries(sites).map(([valeur, libelle]) => ({ value: valeur, label: libelle })) },
        /*
            - LE PLANTEUR : « combien a-t-on versé à celui-ci ce mois-ci » est la question du
              guichet, et il fallait jusqu'ici lire la liste entière à l'œil. Le filtre existait
              côté API, aucun écran ne le proposait.
        */
        { type: 'select', name: 'fournisseur', label: 'Tous les planteurs', options: Object.entries(planteurs).map(([valeur, libelle]) => ({ value: valeur, label: libelle })) },
        /*
            - LE MODE dit de quelle caisse l'argent est sorti : le tiroir, la flotte, ou la banque.
              C'est ce qu'on isole quand une caisse ne tombe pas juste — et un chèque ne touche
              aucune caisse de poste, donc le chercher ailleurs ferait perdre la journée.
        */
        {
            type: 'select',
            name: 'mode',
            label: 'Tous les modes',
            /*
                - LE MOBILE MONEY RESTE FILTRABLE bien qu'il soit fermé à la saisie : les versements
                  déjà partis le portent, et un bilan qui ne saurait plus les retrouver effacerait
                  une partie de l'histoire. C'est l'écran de SAISIE qui ne le propose plus.
            */
            options: [
                { label: 'Espèces', value: 'ESPECES' },
                { label: 'Mobile money', value: 'MOBILE_MONEY' },
                { label: 'Chèque', value: 'CHEQUE' },
            ],
        },
        {
            type: 'select',
            name: 'statut',
            label: 'Tous les états',
            options: [
                { label: 'En attente', value: 'EN_ATTENTE' },
                { label: 'Envoyé', value: 'ENVOYE' },
                { label: 'Réussi', value: 'REUSSI' },
                { label: 'Échoué', value: 'ECHOUE' },
                { label: 'Annulé', value: 'ANNULE' },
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
            messageVide="Aucun versement"
        />
    )
}
