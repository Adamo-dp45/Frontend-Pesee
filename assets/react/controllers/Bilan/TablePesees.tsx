import * as React from 'react'
import { ColumnDef } from '@tanstack/react-table'
import { Badge } from '@/assets/components/ui/badge'
import { ServerDataTable } from '../../components/server/server-data-table'
import { ServerTableFiltres } from '../../components/server/server-table-filtres'
import { entetesDepuis } from '../../components/server/server-data-table-column-header'
import { dateHeure, MenuActions, texte } from '../../components/cellules'
import { ServerMeta, ServerTableFilter, SortMeta } from '../../hooks/useServerTable'
import { Pesee, StatutReglement } from '../../models/pesee.model'
import { GroupeBilan } from '../../models/bilan.model'
import { PeseesGroupees } from './PeseesGroupees'

/*
    - La table du bilan. Elle ne décrit que les colonnes : le tri, les filtres et la pagination
      viennent de 'ServerDataTable', et l'état vit dans l'URL.

    - DEUX DISPOSITIONS, UNE SEULE DÉFINITION DE FILTRES. L'écran se lit à plat ou plié par mois
      puis par planteur, et les deux filtrent la même liste par la même URL : les critères se
      construisent donc ici, une fois, avant de choisir ce qu'on affiche. C'est le contrôleur qui
      dit laquelle des deux il a préparée, en envoyant ou non l'arbre.

    - UNE COLONNE PAR NOMBRE. Les montants étaient groupés sous « Montant », le transport et les
      restes en lignes secondaires dessous : lisible pour une ligne, illisible pour en comparer
      vingt-cinq. Le bilan est l'écran où l'on cherche une colonne, pas un paragraphe — quitte à
      le faire défiler de côté.

    - Les données arrivent en props depuis le contrôleur Symfony, déjà filtrées et cloisonnées par
      l'API. Ce composant ne fait aucun appel réseau, et ne recalcule aucun montant : les restes
      par part viennent de l'API, qui seule connaît la retenue, le versé et ce qui est en vol.

    - Seules quatre colonnes sont triables : celles que l'API expose à son 'OrderFilter'. Proposer
      une flèche sur les autres promettrait un tri qui retomberait silencieusement sur la date, ce
      qui est pire que pas de flèche du tout.
*/

const REGLEMENT: Record<StatutReglement, { libelle: string; variant: 'default' | 'secondary' | 'outline' }> = {
    SOLDE: { libelle: 'Soldée', variant: 'default' },
    PARTIEL: { libelle: 'Partielle', variant: 'secondary' },
    RETENU: { libelle: 'Retenue', variant: 'secondary' }, // Tout est parti sur l'épargne : rien à verser au guichet
    NON_PAYE: { libelle: 'Non payée', variant: 'outline' },
}

/*
    - UN ZÉRO N'EST PAS UNE ABSENCE. Un transport à zéro veut dire « ce planteur n'en touche pas »,
      une récolte à zéro « ce produit n'est pas tarifé » : dans les deux cas il n'y a pas de
      chiffre, et afficher « 0 F » le ferait passer pour un calcul.
*/
const nombre = (valeur: number | null | undefined, unite: string) =>
    valeur ? `${valeur.toLocaleString('fr-FR')} ${unite}` : '—'

/* Là où le zéro est un RÉSULTAT — une pesée soldée reste à zéro, et c'est l'information. */
const franc = (valeur: number | null | undefined) => `${(valeur ?? 0).toLocaleString('fr-FR')} F`

type Ligne = Pesee & { url: string; urlPaiement: string | null }

interface Commun {
    queryParams: Record<string, string>
    /* Vrai pour un administrateur ou un opérateur : eux seuls versent aux planteurs */
    payable: boolean
    /* Les maps 'valeur => libellé' des listes déroulantes, bornées au périmètre par l'API */
    sites: Record<string, string>
    produits: Record<string, string>
    planteurs: Record<string, string>
    referentiels: Record<string, string[]>
}

/*
    - LES DEUX FORMES SONT EXCLUSIVES, et le typage le dit. La vue groupée ne pagine pas — ce sont
      ses mois qui tiennent ce rôle — et n'a aucune colonne triable : lui passer 'meta' et
      'sortMeta' vides laisserait croire à une liste de zéro ligne, triable par surcroît.
*/
type Props = Commun & (
    | { groupe: GroupeBilan; items?: never; meta?: never; sortMeta?: never }
    | { groupe: null; items: Ligne[]; meta: ServerMeta; sortMeta: SortMeta }
)

export default function TablePesees(props: Props) {
    const { queryParams, payable, sites, produits, planteurs, referentiels } = props

    /*
        - Les valeurs des listes déroulantes libres viennent de '/api/stats/referentiels' : ce sont
          celles RÉELLEMENT rencontrées dans les pesées du périmètre. Un transporteur qui n'est
          jamais passé n'a aucune raison d'apparaître.
    */
    const libre = (nom: string, label: string): ServerTableFilter => ({
        type: 'select',
        name: nom,
        label,
        options: (referentiels[nom] ?? []).map(v => ({ value: v, label: v })),
    })

    /* Les référentiels qui sont des ENTITÉS, eux, arrivent par leur propre ressource : on filtre sur
       l'identifiant, pas sur un libellé, et deux planteurs homonymes restent deux planteurs. */
    const entite = (nom: string, label: string, options: Record<string, string>): ServerTableFilter => ({
        type: 'select',
        name: nom,
        label,
        options: Object.entries(options).map(([valeur, libelle]) => ({ value: valeur, label: libelle })),
    })

    const filtres: ServerTableFilter[] = [
        { type: 'text', name: 'recherche', label: 'Rechercher', placeholder: 'Numéro de ticket…' },
        entite('site', 'Tous les ponts bascules', sites),
        entite('produit', 'Tous les produits', produits),
        entite('fournisseur', 'Tous les planteurs', planteurs),
        {
            type: 'select',
            name: 'statutReglement',
            label: 'Tous les règlements',
            options: [
                { label: 'Non payée', value: 'NON_PAYE' },
                { label: 'Partielle', value: 'PARTIEL' },
                { label: 'Soldée', value: 'SOLDE' },
                // Tout est parti sur l'épargne : ni un impayé, ni un solde, et elle manquait à la liste
                { label: 'Retenue', value: 'RETENU' },
            ],
        },
        libre('mouvement', 'Toutes les opérations'),
        libre('destination', 'Toutes les destinations'),
        libre('provenance', 'Toutes les provenances'),
        libre('client', 'Tous les clients'),
        libre('transporteur', 'Tous les transporteurs'),
        libre('chauffeur', 'Tous les chauffeurs'),
        libre('vehicule', 'Tous les véhicules'),
    ]

    /*
        - LA MÊME BARRE DE FILTRES AU-DESSUS DE L'ARBRE, dans le même cadre : on resserre la liste,
          puis on la parcourt pliée, sans repasser par la vue à plat.
    */
    if(props.groupe !== null) {
        return (
            <div className="overflow-hidden rounded-md border">
                <ServerTableFiltres filters={filtres} queryParams={queryParams} />
                <PeseesGroupees groupe={props.groupe} planteurs={planteurs} />
            </div>
        )
    }

    const entete = entetesDepuis(props.sortMeta)

    const colonnes: ColumnDef<Ligne, unknown>[] = [
        {
            id: 'peseeAt2',
            header: () => entete('peseeAt2', 'Date'),
            cell: ({ row }) => <span className="whitespace-nowrap text-xs">{dateHeure(row.original.peseeAt2)}</span>,
        },
        {
            id: 'numticket',
            header: () => entete('numticket', 'Ticket'),
            cell: ({ row }) => (
                <div>
                    <span className="font-mono text-xs">{row.original.numticket ?? row.original.codepesee ?? '—'}</span>
                    {/* Un camion encore sur le pont n'a ni poids net ni montant : il faut que ça se voie */}
                    {row.original.statut === 'EN_COURS' && <div className="text-xs text-muted-foreground">sur le pont</div>}
                </div>
            ),
        },
        {
            id: 'site',
            header: 'Pont bascule',
            cell: ({ row }) => texte(row.original.site?.libellesite),
        },
        {
            id: 'produit',
            header: 'Produit',
            cell: ({ row }) => texte(row.original.produit?.libelle),
        },
        {
            id: 'fournisseur',
            header: 'Planteur',
            cell: ({ row }) => texte(row.original.fournisseur?.nomComplet),
        },
        {
            id: 'immatriculation',
            header: 'Véhicule',
            cell: ({ row }) => texte(row.original.immatriculation),
        },
        {
            id: 'poidsnet',
            header: () => entete('poidsnet', 'Net', true),
            meta: { aDroite: true },
            cell: ({ row }) => (
                <div className="whitespace-nowrap">
                    <div>{nombre(row.original.poidsnet, 'kg')}</div>
                    {/* Les deux passages sous le net : c'est ce qui permet de contester un poids */}
                    <div className="text-xs text-muted-foreground">
                        {nombre(row.original.poids1, '')} → {nombre(row.original.poids2, '')}
                    </div>
                </div>
            ),
        },
        {
            /* Le prix au kilo FIGÉ sur la pesée, avec d'où il vient. Deux pesées à 470 F sans cette
               ligne sont indiscernables, et « pourquoi mon voisin touche 500 » n'a pas de réponse. */
            id: 'prixunitaire',
            header: 'Prix',
            meta: { aDroite: true },
            cell: ({ row }) => (
                <div className="whitespace-nowrap">
                    <div>{nombre(row.original.prixunitaire, 'F')}</div>
                    {row.original.origineTarifLibelle && (
                        <div className="text-xs text-muted-foreground">{row.original.origineTarifLibelle}</div>
                    )}
                </div>
            ),
        },
        {
            /* La récolte SEULE, celle qu'imprime le ticket du planteur. Le transport ne s'y ajoute jamais. */
            id: 'montantdu',
            header: () => entete('montantdu', 'Récolte', true),
            meta: { aDroite: true },
            cell: ({ row }) => <span className="whitespace-nowrap">{nombre(row.original.montantdu, 'F')}</span>,
        },
        {
            /* Payé EN PLUS, à ceux qui livrent eux-mêmes, et comment le barème l'a calculé. */
            id: 'montanttransport',
            header: 'Transport',
            meta: { aDroite: true },
            cell: ({ row }) => (
                <div className="whitespace-nowrap">
                    <div>{nombre(row.original.montanttransport, 'F')}</div>
                    {/* D'où sort ce montant : « 15 F le kilo », « Forfait », et les bornes du tarif quand il en porte */}
                    {row.original.explicationTransport && (
                        <div className="text-xs text-muted-foreground">{row.original.explicationTransport}</div>
                    )}
                </div>
            ),
        },
        {
            /* Ce qui part à l'épargne au lieu du guichet. Un tiret vaut pour « jamais arbitrée »
               comme pour « arbitrée à taux nul » : dans les deux cas rien n'est retenu. */
            id: 'retenue',
            header: 'Retenue',
            meta: { aDroite: true },
            cell: ({ row }) => (
                <span className="whitespace-nowrap">
                    {row.original.retenue ? `− ${row.original.retenue.toLocaleString('fr-FR')} F` : '—'}
                </span>
            ),
        },
        {
            /* Ce qu'on remet vraiment au guichet : récolte + transport − retenue. Il vaut zéro sur
               une pesée dont l'épargne a tout absorbé, et ce zéro-là EST le résultat. */
            id: 'montantpayable',
            header: 'Payable',
            meta: { aDroite: true },
            cell: ({ row }) => {
                /* Valorisée au sens du guichet : une pesée non tarifée paie quand même son transport. */
                const valorisee = (row.original.montantdu ?? 0) > 0 || (row.original.montanttransport ?? 0) > 0

                return (
                    <span className="whitespace-nowrap font-medium">
                        {valorisee ? franc(row.original.montantpayable) : '—'}
                    </span>
                )
            },
        },
        {
            /* Le seul montant CONFIRMÉ par la passerelle : ce qui est en vol n'y est pas. */
            id: 'montantpaye',
            header: 'Versé',
            meta: { aDroite: true },
            cell: ({ row }) => (
                <div className="whitespace-nowrap">
                    <div>{nombre(row.original.montantpaye, 'F')}</div>
                    {/* Ce qui a quitté la caisse sans réponse : sans cette ligne, on croit pouvoir réengager la totalité */}
                    {(row.original.montantenvol ?? 0) > 0 && (
                        <div className="text-xs text-muted-foreground">
                            {nombre(row.original.montantenvol, 'F')} en cours de transfert
                        </div>
                    )}
                </div>
            ),
        },
        {
            id: 'reste',
            header: 'Reste',
            meta: { aDroite: true },
            cell: ({ row }) => {
                const valorisee = (row.original.montantdu ?? 0) > 0 || (row.original.montanttransport ?? 0) > 0
                const resteProduit = row.original.resteapayerproduit ?? 0
                const resteTransport = row.original.resteapayertransport ?? 0

                return (
                    <div className="whitespace-nowrap">
                        <div>{valorisee ? franc(resteProduit + resteTransport) : '—'}</div>
                        {/* SUR QUOI il reste à sortir : depuis que les deux parts se règlent séparément,
                            un reste global ne dit plus si c'est la récolte ou le carburant qui attend. */}
                        {resteProduit > 0 && resteTransport > 0 ? (
                            <div className="text-xs text-muted-foreground">
                                récolte {resteProduit.toLocaleString('fr-FR')} · transport {resteTransport.toLocaleString('fr-FR')}
                            </div>
                        ) : resteTransport > 0 && resteProduit <= 0 ? (
                            <div className="text-xs text-muted-foreground">transport seul</div>
                        ) : null}
                    </div>
                )
            },
        },
        {
            id: 'statutReglement',
            header: 'Règlement',
            cell: ({ row }) => {
                const etat = row.original.statutReglement ? REGLEMENT[row.original.statutReglement] : null

                return etat ? <Badge variant={etat.variant}>{etat.libelle}</Badge> : <span>—</span>
            },
        },
        {
            id: 'actions',
            header: '',
            meta: { aDroite: true },
            /*
                - Le versement part d'ici : c'est en regardant une pesée qu'on décide de payer, pas en
                  ouvrant un écran de paiements vide. C'est le contrôleur qui décide si la ligne est
                  payable — terminée, non soldée, et l'utilisateur habilité.
            */
            cell: ({ row }) => (
                <MenuActions
                    liens={[
                        { libelle: 'Voir la pesée', href: row.original.url },
                        // Sous le trait : c'est de l'argent qui part, pas une page qu'on regarde
                        ...(payable && row.original.urlPaiement ? [{ libelle: 'Verser au planteur', href: row.original.urlPaiement, engage: true }] : []),
                    ]}
                />
            ),
        },
    ]

    return (
        <ServerDataTable
            columns={colonnes}
            data={props.items}
            meta={props.meta}
            queryParams={queryParams}
            filters={filtres}
            messageVide="Aucune pesée ne correspond aux critères"
        />
    )
}
