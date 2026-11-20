import * as React from 'react'
import { ColumnDef } from '@tanstack/react-table'
import { ChevronDown, TriangleAlert } from 'lucide-react'
import { Button, buttonVariants } from '@/assets/components/ui/button'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/assets/components/ui/dropdown-menu'
import { cn } from '@/assets/lib/utils'
import { ServerDataTable } from '../../components/server/server-data-table'
import { entetesDepuis } from '../../components/server/server-data-table-column-header'
import { dateSeule, Etat, numero, texte } from '../../components/cellules'
import { ServerMeta, ServerTableFilter, SortMeta } from '../../hooks/useServerTable'
import ModaleVersement, { LigneAVerser, PartARegler } from './ModaleVersement'

/*
    - La file d'attente du guichet : ce qu'il reste à payer, et rien d'autre. L'opérateur a le
      planteur devant lui, et c'est tout l'écran — la liste est bornée d'avance aux pesées
      terminées et non soldées.

    - UNE COLONNE PAR NOMBRE, comme au bilan. Elle en portait quatre, et les montants s'empilaient
      en lignes secondaires sous le reste : lisible pour une ligne, illisible pour en comparer
      vingt-cinq. Le tableau défile donc de côté — et la colonne d'action, elle, NE DÉFILE PAS.
      C'est le geste de l'écran : s'il disparaît dès qu'on regarde un montant, la file ne sert plus.

    - LES AVERTISSEMENTS SONT SOUS LA LIGNE, en bande pleine largeur. Logés dans une cellule, ils
      l'élargissaient et poussaient tout le tableau de côté.
*/

type Ligne = LigneAVerser & { url: string }

interface Props {
    items: Ligne[]
    meta: ServerMeta
    queryParams: Record<string, string>
    sortMeta: SortMeta
    /* Les maps 'id => libellé' que rend 'GestionController::options()' */
    sites: Record<string, string>
    planteurs: Record<string, string>
    produits: Record<string, string>
    /* Vrai pour l'administrateur, qui voit plusieurs postes : l'opérateur n'en tient qu'un */
    multiSite: boolean
    jeton: string
}

const franc = (valeur: number | null | undefined) => `${(valeur ?? 0).toLocaleString('fr-FR')} F`

/*
    - UN ZÉRO N'EST PAS UNE ABSENCE, et la distinction se voit ici plus qu'ailleurs : un transport à
      zéro veut dire « ce planteur n'en touche pas », une récolte à zéro « ce produit n'est pas
      tarifé ». Ces cases portent un tiret. Là où le zéro est un résultat — reste nul sur une part
      réglée — il s'affiche.
*/
const franize = (valeur: number | null | undefined) => (valeur ? franc(valeur) : '—')

export default function TableAPayer({ items, meta, queryParams, sortMeta, sites, planteurs, produits, multiSite, jeton }: Props) {
    const entete = entetesDepuis(sortMeta)

    /* La modale est rendue UNE fois pour la table : une par ligne monterait vingt-cinq formulaires. */
    const [versement, setVersement] = React.useState<{ ligne: Ligne; part: PartARegler } | null>(null)

    const colonnes: ColumnDef<Ligne, unknown>[] = [
        {
            id: 'peseeAt2',
            header: () => entete('peseeAt2', 'Date'),
            cell: ({ row }) => <span className="whitespace-nowrap text-xs">{dateSeule(row.original.peseeAt2)}</span>,
        },
        {
            id: 'numticket',
            header: () => entete('numticket', 'Ticket'),
            cell: ({ row }) => (
                <a href={row.original.url} className="font-mono text-xs font-medium underline-offset-4 hover:underline">
                    {row.original.numticket ?? row.original.codepesee ?? '—'}
                </a>
            ),
        },
        {
            id: 'fournisseur',
            header: 'Planteur',
            cell: ({ row }) => (
                <div className="min-w-32">
                    <div className="font-medium">{texte(row.original.fournisseur?.nomComplet)}</div>
                    <div className="text-xs text-muted-foreground">{numero(row.original.fournisseur?.contact1)}</div>
                </div>
            ),
        },
        ...(multiSite ? [{
            id: 'site',
            header: 'Pont bascule',
            cell: ({ row }) => texte(row.original.site?.libellesite),
        } as ColumnDef<Ligne, unknown>] : []),
        {
            id: 'produit',
            header: 'Produit',
            cell: ({ row }) => texte(row.original.produit?.libelle),
        },
        {
            id: 'poidsnet',
            header: () => entete('poidsnet', 'Net', true),
            meta: { aDroite: true },
            cell: ({ row }) => (row.original.poidsnet ? `${row.original.poidsnet.toLocaleString('fr-FR')} kg` : '—'),
        },
        {
            id: 'prixunitaire',
            header: 'Prix',
            meta: { aDroite: true },
            /* D'OÙ VIENT LE PRIX, sous le prix : trois étages le décident, et deux pesées à 450 F sont indiscernables sans ça. */
            cell: ({ row }) => (
                <div>
                    <div>{franize(row.original.prixunitaire)}</div>
                    {row.original.origineTarifLibelle && (
                        <div className="max-w-36 text-xs font-normal whitespace-normal text-muted-foreground">{row.original.origineTarifLibelle}</div>
                    )}
                </div>
            ),
        },
        {
            id: 'montantdu',
            header: () => entete('montantdu', 'Récolte', true),
            meta: { aDroite: true },
            cell: ({ row }) => franize(row.original.montantdu),
        },
        {
            id: 'montanttransport',
            header: 'Transport',
            meta: { aDroite: true },
            /* Un barème qui ne peut rien donner le DIT, au lieu de figer un zéro muet. */
            cell: ({ row }) => (
                <div>
                    <div>{franize(row.original.montanttransport)}</div>
                    {row.original.explicationTransport && (
                        <div className="max-w-36 text-xs font-normal whitespace-normal text-muted-foreground">{row.original.explicationTransport}</div>
                    )}
                    {row.original.motifTransportIncalculable && (
                        <div className="max-w-36 text-xs font-normal whitespace-normal text-destructive">{row.original.motifTransportIncalculable}</div>
                    )}
                </div>
            ),
        },
        {
            id: 'retenue',
            header: 'Retenue',
            meta: { aDroite: true },
            /* Ce qui part sur l'épargne : c'est l'écart avec le ticket que le planteur a en main, où il lit la récolte SEULE. */
            cell: ({ row }) => (row.original.retenue ? `− ${franc(row.original.retenue)}` : '—'),
        },
        {
            id: 'montantpayable',
            header: 'Payable',
            meta: { aDroite: true },
            cell: ({ row }) => <span className="font-medium">{franize(row.original.montantpayable)}</span>,
        },
        {
            id: 'montantpaye',
            header: 'Versé',
            meta: { aDroite: true },
            cell: ({ row }) => franize(row.original.montantpaye),
        },
        {
            id: 'montantenvol',
            header: 'En vol',
            meta: { aDroite: true },
            /* Sorti de la caisse sans réponse de la passerelle. Sans lui, la file affiche le même reste avant et après un versement, comme si le geste n'avait rien produit. */
            cell: ({ row }) => (
                <span className={row.original.montantenvol ? 'text-muted-foreground' : undefined}>
                    {franize(row.original.montantenvol)}
                </span>
            ),
        },
        {
            id: 'resteapayer',
            header: 'Reste',
            meta: { aDroite: true },
            /*
                - LA CRÉANCE DU PLANTEUR, et c'est ce que totalise la carte du haut : les deux
                  chiffres doivent se recouper à l'œil. Ce qu'on peut encore ENGAGER est plus bas
                  de l'en-vol, et c'est la modale qui le borne — elle seule en a besoin.
            */
            cell: ({ row }) => {
                const produit = row.original.resteapayerproduit ?? 0
                const transport = row.original.resteapayertransport ?? 0

                return (
                    <div>
                        <div className="font-semibold">{franc(produit + transport)}</div>
                        {produit > 0 && transport > 0 && (
                            <div className="text-xs font-normal text-muted-foreground">
                                récolte {franc(produit)} · transport {franc(transport)}
                            </div>
                        )}
                    </div>
                )
            },
        },
        {
            id: 'statutReglement',
            header: 'Règlement',
            cell: ({ row }) => <Etat statut={row.original.statutReglement} />,
        },
        {
            id: 'actions',
            header: '',
            /*
                - LA COLONNE QUI NE DÉFILE PAS. À quinze colonnes la table défile de côté, et le
                  bouton du guichet partirait avec elle dès qu'on regarde un montant.
                - Un fond opaque est indispensable : sans lui, les colonnes passent dessous en
                  transparence pendant le défilement.
            */
            meta: { aDroite: true, classe: 'sticky right-0 bg-background shadow-[-8px_0_8px_-8px_rgba(0,0,0,0.15)]' },
            cell: ({ row }) => <Actions ligne={row.original} onVerser={part => setVersement({ ligne: row.original, part })} />,
        },
    ]

    const filtres: ServerTableFilter[] = [
        { type: 'text', name: 'recherche', label: 'Rechercher', placeholder: 'Numéro de ticket…' },
        /*
            - LA PÉRIODE. Le type existait dans 'ServerTableFilter' et dans la table depuis le
              début, et aucun écran ne l'avait jamais posé : le filtre était là, inatteignable.
            - Il écrit 'periode_debut' et 'periode_fin' ; c'est le contrôleur qui les traduit en
              bornes sur la date de sortie du camion, une fois, pour la liste comme pour les totaux.
        */
        { type: 'date_range', name: 'periode', label: 'Période' },
        { type: 'select', name: 'fournisseur', label: 'Tous les planteurs', options: Object.entries(planteurs).map(([valeur, libelle]) => ({ value: valeur, label: libelle })) },
        { type: 'select', name: 'produit', label: 'Tous les produits', options: Object.entries(produits).map(([valeur, libelle]) => ({ value: valeur, label: libelle })) },
        ...(multiSite
            ? [{ type: 'select', name: 'site', label: 'Tous les ponts bascules', options: Object.entries(sites).map(([valeur, libelle]) => ({ value: valeur, label: libelle })) } as ServerTableFilter]
            : []),
    ]

    return (
        <>
            <ServerDataTable
                columns={colonnes}
                data={items}
                meta={meta}
                queryParams={queryParams}
                filters={filtres}
                messageVide="Rien à payer : toutes les pesées terminées sont soldées."
                classeTable="min-w-max"
                sousLigne={ligne => <Avertissement ligne={ligne} />}
                carte={ligne => <Carte ligne={ligne} onVerser={part => setVersement({ ligne, part })} />}
            />

            <ModaleVersement
                ligne={versement?.ligne ?? null}
                part={versement?.part ?? 'tout'}
                jeton={jeton}
                onFermer={() => setVersement(null)}
            />
        </>
    )
}

/*
    - LA MÊME PESÉE, SUR UN TÉLÉPHONE. Quinze colonnes ne se lisent pas de côté : on perd de vue à
      qui appartient le montant qu'on regarde. La carte garde ce qui décide le geste — qui, quoi,
      combien il reste — et renvoie le détail à la fiche.
    - L'avertissement y occupe toute la largeur, comme dans le tableau : c'est la même règle, et
      c'est elle qui empêche une phrase un peu longue de pousser le reste.
*/
function Carte({ ligne, onVerser }: { ligne: Ligne; onVerser: (part: PartARegler) => void }) {
    const produit = ligne.resteapayerproduit ?? 0
    const transport = ligne.resteapayertransport ?? 0

    return (
        <div>
            <div className="px-3 py-3">
                <div className="flex items-baseline justify-between gap-3">
                    <span className="font-medium">{texte(ligne.fournisseur?.nomComplet)}</span>
                    <a href={ligne.url} className="font-mono text-xs text-muted-foreground underline-offset-4 hover:underline">
                        {ligne.numticket ?? ligne.codepesee ?? '—'}
                    </a>
                </div>

                <div className="mt-0.5 text-xs text-muted-foreground">
                    {[
                        ligne.produit?.libelle,
                        ligne.poidsnet ? `${ligne.poidsnet.toLocaleString('fr-FR')} kg` : null,
                        dateSeule(ligne.peseeAt2),
                    ].filter(Boolean).join(' · ')}
                </div>

                <div className="mt-3 flex items-baseline justify-between gap-3">
                    <span className="text-xs text-muted-foreground">Reste</span>
                    <span className="text-lg font-semibold">{franc(produit + transport)}</span>
                </div>

                {produit > 0 && transport > 0 && (
                    <div className="text-right text-xs text-muted-foreground">
                        récolte {franc(produit)} · transport {franc(transport)}
                    </div>
                )}

                {/* L'en-vol explique un reste qui n'a pas bougé après un versement : l'argent est parti, rien ne le compte versé. */}
                {(ligne.montantenvol ?? 0) > 0 && (
                    <div className="text-right text-xs text-muted-foreground">{franc(ligne.montantenvol)} en vol</div>
                )}
            </div>

            <Avertissement ligne={ligne} />

            <div className="flex gap-2 px-3 pb-3 pt-2">
                <a href={ligne.url} className={cn(buttonVariants({ size: 'sm', variant: 'outline' }), 'flex-1')}>Détail</a>
                {ligne.motifNonPayable
                    ? <span className={cn(buttonVariants({ size: 'sm', variant: 'outline' }), 'pointer-events-none flex-1 opacity-60')} aria-disabled="true">Verser</span>
                    : <Button size="sm" className="flex-1" onClick={() => onVerser('tout')}>Verser</Button>}
            </div>
        </div>
    )
}

/*
    - CE QUI EMPÊCHE DE PAYER CETTE LIGNE, en toutes lettres et sur toute la largeur. Le motif vient
      de l'API, qui refusera le versement pour la même raison : l'écran annonce ce que le serveur
      répondrait, il ne le paraphrase pas.
    - Celui du planteur est repris quand il diffère : « pas de numéro » n'est pas « part déjà
      réglée », et les deux ne se corrigent pas au même endroit.
*/
function Avertissement({ ligne }: { ligne: Ligne }) {
    const motif = ligne.motifNonPayable
    const duPlanteur = ligne.fournisseur?.motifNonPayable

    const phrases = [motif, duPlanteur !== motif ? duPlanteur : null].filter(Boolean) as string[]

    if (phrases.length === 0) {
        return null
    }

    return (
        <div className="flex items-start gap-2 rounded-md bg-destructive/10 px-3 py-2 text-xs text-destructive">
            <TriangleAlert className="mt-0.5 size-3.5 shrink-0" />
            <span>{phrases.join(' ')}</span>
        </div>
    )
}

/*
    - LE GESTE, ET SES RACCOURCIS. Le bouton règle tout ; le menu propose chaque part séparément,
      AVEC SON MONTANT — un raccourci qui ne dit pas ce qu'il sort de la caisse n'est pas un
      raccourci, c'est un pari.
    - Une part sans rien à payer reste visible mais fermée : un menu qui change de forme d'une ligne
      à l'autre se relit à chaque fois.
*/
function Actions({ ligne, onVerser }: { ligne: Ligne; onVerser: (part: PartARegler) => void }) {
    const produit = ligne.resteaengagerproduit ?? 0
    const transport = ligne.resteaengagertransport ?? 0
    const motif = ligne.motifNonPayable

    if (motif) {
        /* Un 'span' et non un bouton désactivé : la cible reste un geste refusé, et le motif est déjà sous la ligne. */
        return (
            <span
                className={cn(buttonVariants({ size: 'sm', variant: 'outline' }), 'pointer-events-none opacity-60')}
                title={motif}
                aria-disabled="true"
            >
                Verser
            </span>
        )
    }

    return (
        <div className="inline-flex items-center gap-1">
            <Button size="sm" onClick={() => onVerser('tout')}>Verser</Button>

            <DropdownMenu>
                <DropdownMenuTrigger render={<Button size="sm" className="px-2" />}>
                    <span className="sr-only">Autres façons de régler</span>
                    <ChevronDown className="size-3.5" />
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuItem onClick={() => onVerser('tout')}>
                        Régler tout — {franc(produit + transport)}
                    </DropdownMenuItem>
                    <DropdownMenuItem disabled={produit <= 0} onClick={() => onVerser('produit')}>
                        {produit > 0 ? `Régler la récolte — ${franc(produit)}` : 'Récolte : rien à payer'}
                    </DropdownMenuItem>
                    <DropdownMenuItem disabled={transport <= 0} onClick={() => onVerser('transport')}>
                        {transport > 0 ? `Régler le transport — ${franc(transport)}` : 'Transport : rien à payer'}
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem render={<a href={ligne.url} />}>Détail de la pesée</DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    )
}
