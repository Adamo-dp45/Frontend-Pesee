import * as React from 'react'
import { ColumnDef } from '@tanstack/react-table'
import { ChevronDown, Info, TriangleAlert } from 'lucide-react'
import { Button, buttonVariants } from '@/assets/components/ui/button'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/assets/components/ui/dropdown-menu'
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/assets/components/ui/tooltip'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/assets/components/ui/select'
import { cn } from '@/assets/lib/utils'
import { ServerDataTable } from '../../components/server/server-data-table'
import { entetesDepuis } from '../../components/server/server-data-table-column-header'
import { dateSeule, Etat, numero, texte } from '../../components/cellules'
import { ServerMeta, ServerTableFilter, SortMeta } from '../../hooks/useServerTable'
import ModaleVersement, { LigneAVerser, PartARegler } from './ModaleVersement'
import ModaleVersementLot, { LotAVerser, PartDuLot } from './ModaleVersementLot'
import { Checkbox } from '@/assets/components/ui/checkbox'

/*
    - La file d'attente du guichet : ce qu'il reste à payer, et rien d'autre. L'opérateur a le
      planteur devant lui, et c'est tout l'écran — la liste est bornée d'avance aux pesées
      terminées et non soldées.

    - UNE COLONNE PAR NOMBRE, comme au bilan. Elle en portait quatre, et les montants s'empilaient
      en lignes secondaires sous le reste : lisible pour une ligne, illisible pour en comparer
      vingt-cinq. Le tableau défile donc de côté — et la colonne d'action, elle, NE DÉFILE PAS.
      C'est le geste de l'écran : s'il disparaît dès qu'on regarde un montant, la file ne sert plus.

    - CHAQUE MESSAGE VA SUR LA PROPRIÉTÉ QU'IL CONCERNE, sous forme d'icône : le nom du planteur
      pour « pas de numéro », le transport pour un barème qui s'explique, le payable pour ce qui
      ferme le versement. Les phrases vivaient à trois endroits à la fois — une bande rouge pleine
      largeur sous la ligne, une phrase sous le prix, une autre sous le transport — et chacune
      poussait la ligne vers le bas ou élargissait sa colonne. Vingt-cinq lignes de hauteurs
      différentes ne se comparent plus, ce qui est pourtant l'unique raison d'avoir un tableau.

    - L'ICÔNE DIT LA GRAVITÉ AVANT D'ÊTRE LUE : triangle rouge quand le versement est refusé, 'i'
      grise quand il n'y a qu'une explication. Le détail vient au survol, au clavier et au doigt —
      le déclencheur est un vrai bouton, donc une tabulation parcourt la file sans souris.

    - ET ELLE EST OÙ SE TROUVE LA RÉPONSE : une icône groupée en tête de ligne obligeait à ouvrir
      l'infobulle pour savoir de quelle colonne on parlait.

    - LA CARTE DU TÉLÉPHONE GARDE SES PHRASES. Une infobulle au doigt se ferme dès qu'on la lit, et
      là-bas la place ne manque pas : c'est une carte par planteur, pas vingt-cinq lignes.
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
    /* Où poste le versement groupé : la route du contrôleur, qui relaie à '/api/paiements/lot' */
    urlVersementGroupe: string
}

const franc = (valeur: number | null | undefined) => `${(valeur ?? 0).toLocaleString('fr-FR')} F`

/*
    - UN ZÉRO N'EST PAS UNE ABSENCE, et la distinction se voit ici plus qu'ailleurs : un transport à
      zéro veut dire « ce planteur n'en touche pas », une récolte à zéro « ce produit n'est pas
      tarifé ». Ces cases portent un tiret. Là où le zéro est un résultat — reste nul sur une part
      réglée — il s'affiche.
*/
const franize = (valeur: number | null | undefined) => (valeur ? franc(valeur) : '—')

export default function TableAPayer({ items, meta, queryParams, sortMeta, sites, planteurs, produits, multiSite, jeton, urlVersementGroupe }: Props) {
    const entete = entetesDepuis(sortMeta)

    /* La modale est rendue UNE fois pour la table : une par ligne monterait vingt-cinq formulaires. */
    const [versement, setVersement] = React.useState<{ ligne: Ligne; part: PartARegler } | null>(null)

    /*
        - LA SÉLECTION, pour régler plusieurs pesées d'un même planteur en un geste. Au guichet il
          se présente avec trois tickets : les régler un par un, c'est trois fois l'écran et trois
          fois le risque d'en oublier un.

        - UN SEUL PLANTEUR À LA FOIS, et le verrou se voit : dès qu'une ligne est cochée, les cases
          des autres planteurs se ferment. Un versement sort d'une caisse vers UNE personne, et
          l'API refuse un lot mélangé — mieux vaut l'empêcher que l'expliquer après coup.

        - ELLE SE VIDE À CHAQUE PAGE, parce qu'elle vit dans ce composant et que changer de page le
          remonte. C'est le bon comportement : cocher sur deux pages puis verser donnerait un total
          dont la moitié n'est plus à l'écran.
    */
    const [coches, setCoches] = React.useState<number[]>([])
    const [partDuLot, setPartDuLot] = React.useState<PartDuLot>('tout')
    const [lotAConfirmer, setLotAConfirmer] = React.useState<LotAVerser | null>(null)

    const sel = items.filter(ligne => coches.includes(ligne.id))
    const planteurVerrouille = sel[0]?.fournisseur?.id ?? null

    const basculer = (ligne: Ligne) => setCoches(avant =>
        avant.includes(ligne.id) ? avant.filter(id => id !== ligne.id) : [...avant, ligne.id]
    )

    /* Ce qui reste À ENGAGER, et non à payer : un versement en vol a déjà quitté la caisse, et l'API l'écarterait en silence. */
    const totalProduit = sel.reduce((somme, ligne) => somme + (ligne.resteaengagerproduit ?? 0), 0)
    const totalTransport = sel.reduce((somme, ligne) => somme + (ligne.resteaengagertransport ?? 0), 0)

    const colonnes: ColumnDef<Ligne, unknown>[] = [
        {
            id: 'choix',
            header: '',
            meta: { classe: 'w-9 pr-0' },
            /*
                - UNE CASE FERMÉE N'EST PAS UNE CASE ABSENTE : elle reste visible et grise, pour que
                  la ligne garde sa place et que le verrou se comprenne. La faire disparaître
                  laisserait croire à un défaut d'affichage.
            */
            cell: ({ row }) => {
                const ligne = row.original
                const autrePlanteur = planteurVerrouille !== null && ligne.fournisseur?.id !== planteurVerrouille
                const rienAEngager = (ligne.resteaengagerproduit ?? 0) + (ligne.resteaengagertransport ?? 0) <= 0

                return (
                    <Checkbox
                        checked={coches.includes(ligne.id)}
                        disabled={!!ligne.motifNonPayable || autrePlanteur || rienAEngager}
                        onCheckedChange={() => basculer(ligne)}
                        aria-label={`Sélectionner la pesée ${ligne.numticket ?? ligne.codepesee ?? ligne.id}`}
                    />
                )
            },
        },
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
            /* Le motif du PLANTEUR, et non celui de la pesée : « pas de numéro » ne se corrige pas au même endroit que « part déjà réglée ». */
            cell: ({ row }) => (
                <div className="min-w-32">
                    <div className="flex items-center gap-1 font-medium">
                        {texte(row.original.fournisseur?.nomComplet)}
                        <Infobulle texte={row.original.fournisseur?.motifNonPayable} grave />
                    </div>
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
            /* D'OÙ VIENT CE PRIX, à côté du prix : trois étages le décident, et deux pesées à 450 F sont indiscernables sans ça. */
            cell: ({ row }) => (
                <span className="inline-flex items-center justify-end gap-1">
                    {franize(row.original.prixunitaire)}
                    <Infobulle texte={row.original.origineTarifLibelle} />
                </span>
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
            /* « 15 F le kilo », « Forfait », les bornes du tarif : la phrase vient de l'API, déjà écrite. */
            cell: ({ row }) => (
                <span className="inline-flex items-center justify-end gap-1">
                    {franize(row.original.montanttransport)}
                    <Infobulle texte={row.original.explicationTransport} />
                </span>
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
            /* CE QUI FERME LE VERSEMENT va ici : c'est le chiffre qu'on vient chercher, et le refus porte sur lui. */
            cell: ({ row }) => (
                <span className="inline-flex items-center justify-end gap-1 font-medium">
                    {franize(row.original.montantpayable)}
                    <Infobulle texte={row.original.motifNonPayable} grave />
                </span>
            ),
        },
        {
            id: 'montantpaye',
            header: 'Versé',
            meta: { aDroite: true },
            cell: ({ row }) => franize(row.original.montantpaye),
        },
        {
            id: 'montantenvol',
            header: 'Transfert en cours',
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

    const francs = (valeur: number) => `${valeur.toLocaleString('fr-FR')} F`

    const totalDuLot = (partDuLot === 'TRANSPORT' ? 0 : totalProduit) + (partDuLot === 'RECOLTE' ? 0 : totalTransport)

    return (
        <>
            {/*
                - LA BARRE N'APPARAÎT QUE QUAND ON A COCHÉ, et elle dit les trois choses qu'on vérifie
                  avant de sortir l'argent : à qui, combien de pesées, et combien par part. Un total
                  seul ne répond pas à « et le carburant ? ».

                - ELLE EST AU-DESSUS DU TABLEAU, pas en bas : la file se parcourt du haut vers le
                  bas, et une barre flottante masquerait les dernières lignes — celles qu'on vient
                  justement de cocher.

                - COLLANTE ET TEINTÉE, et les deux vont ensemble. Une file de vingt-cinq lignes se
                  parcourt en défilant : une barre restée en haut sort de l'écran, et l'opérateur
                  coche sans plus voir ce qu'il a déjà pris. Le fond coloré la distingue du
                  tableau — sur un fond de carte ordinaire, les deux se confondaient.

                - DEUX BOÎTES, ET C'EST LE PRIX DU COLLANT : la teinte est une COULEUR TRANSPARENTE,
                  donc les lignes du tableau se voyaient au travers pendant le défilement. La boîte
                  extérieure pose un fond OPAQUE, l'intérieure la teinte. Une seule classe de fond
                  ne peut pas faire les deux.

                - TROIS CLASSES POUR UNE SEULE MESURE, celle du padding de '.content' (1.5rem, voir
                  'elements/main.css'), et elles ne se comprennent qu'ensemble :

                  · '-top-6' parce qu'un élément collant se cale sur le bord INTÉRIEUR du conteneur
                    qui défile. À 'top-0' il s'arrête 24 px plus bas, et les lignes du tableau
                    passaient en clair dans cette bande ;
                  · 'pt-6' pour que le fond opaque COUVRE cette bande une fois collé ;
                  · '-mt-6' pour annuler ce même 'pt-6' AU REPOS, afin que la barre teintée retombe
                    pile où elle serait sans tout cet appareil.

                  C'est la seule mesure du gabarit que ce composant connaît : si la marge de
                  '.content' change, ces trois classes changent avec elle.

                - LA BOÎTE EXTÉRIEURE N'A AUCUN HABILLAGE, et c'est ce qui la rend invisible. Avec un
                  coin arrondi et une ombre, elle dessinait un rectangle blanc 24 px plus haut que
                  la barre — on voyait une bande claire AU-DESSUS du fond teinté, à l'intérieur du
                  même cadre. Elle ne porte donc qu'un fond opaque, de la même couleur que la page ;
                  la bordure, l'arrondi et l'ombre vivent sur la boîte teintée, celle qu'on voit.
            */}
            {sel.length > 0 && (
                <div className="sticky -top-6 z-30 -mt-6 mb-4 bg-background pt-6">
                    <div className="flex flex-wrap items-center gap-3 rounded-lg border border-primary/60 bg-primary/20 px-4 py-3 shadow-md">
                    <div className="min-w-44 flex-1">
                        <div className="text-sm font-medium">
                            {texte(sel[0]?.fournisseur?.nomComplet)} · {sel.length} pesée{sel.length > 1 ? 's' : ''}
                        </div>
                        <div className="text-xs text-muted-foreground">
                            récolte {francs(totalProduit)} · transport {francs(totalTransport)}
                        </div>
                    </div>

                    <Select
                        value={partDuLot}
                        onValueChange={valeur => setPartDuLot((valeur ?? 'tout') as PartDuLot)}
                        items={{ tout: 'Tout', RECOLTE: 'La récolte', TRANSPORT: 'Le transport' }}
                    >
                        <SelectTrigger className="h-9 w-40">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="tout">Tout</SelectItem>
                            <SelectItem value="RECOLTE">La récolte</SelectItem>
                            <SelectItem value="TRANSPORT">Le transport</SelectItem>
                        </SelectContent>
                    </Select>

                    <Button variant="outline" size="sm" onClick={() => setCoches([])}>Tout décocher</Button>

                    <Button
                        size="sm"
                        disabled={totalDuLot <= 0}
                        onClick={() => setLotAConfirmer({
                            planteur: texte(sel[0]?.fournisseur?.nomComplet),
                            tickets: sel.map(ligne => ligne.numticket ?? ligne.codepesee ?? `#${ligne.id}`),
                            operationIds: sel.map(ligne => ligne.id),
                            produit: totalProduit,
                            transport: totalTransport,
                        })}
                    >
                        Verser {francs(totalDuLot)}
                    </Button>
                    </div>
                </div>
            )}

            <ServerDataTable
                columns={colonnes}
                data={items}
                meta={meta}
                queryParams={queryParams}
                filters={filtres}
                messageVide="Rien à payer : toutes les pesées terminées sont soldées."
                classeTable="min-w-max"
                /*
                    - LES AUTRES PLANTEURS S'ESTOMPENT dès qu'on en choisit un. Leur case est déjà
                      fermée, mais une case grise au bout d'une ligne qui, elle, reste franche se
                      remarque mal : on s'acharne dessus avant de comprendre. La ligne entière dit
                      alors qu'elle est sortie du geste en cours.

                    - L'OPACITÉ ET NON LA DISPARITION : ces pesées restent à payer, et les masquer
                      ferait croire que la file s'est vidée.
                */
                classeLigne={ligne => planteurVerrouille !== null && ligne.fournisseur?.id !== planteurVerrouille
                    ? 'opacity-40 transition-opacity'
                    : undefined}
                carte={ligne => <Carte ligne={ligne} onVerser={part => setVersement({ ligne, part })} />}
            />

            <ModaleVersement
                ligne={versement?.ligne ?? null}
                part={versement?.part ?? 'tout'}
                jeton={jeton}
                onFermer={() => setVersement(null)}
            />

            <ModaleVersementLot
                lot={lotAConfirmer}
                part={partDuLot}
                url={urlVersementGroupe}
                jeton={jeton}
                onFermer={() => setLotAConfirmer(null)}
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
                    <div className="text-right text-xs text-muted-foreground">{franc(ligne.montantenvol)} en cours de transfert</div>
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
    - CE QUE LA LIGNE A À DIRE, rangé par nature. Les quatre messages viennent de l'API et d'elle
      seule : elle refusera le versement pour exactement la même raison, et l'écran annonce ce
      qu'elle répondrait plutôt que de le paraphraser.

    - DEUX NATURES, et les mélanger serait les perdre : ce qui FERME le versement, et ce qui
      explique simplement un chiffre. L'icône de la ligne prend la plus grave des deux.

    - Le motif du PLANTEUR est repris quand il diffère de celui de la pesée : « pas de numéro »
      n'est pas « part déjà réglée », et les deux ne se corrigent pas au même endroit.
*/
type Messages = { bloquants: string[]; explications: string[] }

function messagesDe(ligne: Ligne): Messages {
    const motif = ligne.motifNonPayable
    const duPlanteur = ligne.fournisseur?.motifNonPayable

    return {
        bloquants: [motif, duPlanteur !== motif ? duPlanteur : null].filter(Boolean) as string[],
        explications: [ligne.origineTarifLibelle, ligne.explicationTransport].filter(Boolean) as string[],
    }
}

/*
    - UNE ICÔNE SUR LA PROPRIÉTÉ, et la phrase au survol. Rien à dire, rien à afficher : une icône
      grise sur chaque ligne de chaque colonne ne distinguerait plus celles qui méritent un regard.

    - LE DÉCLENCHEUR EST UN BOUTON, donc focalisable : l'infobulle s'ouvre aussi au clavier et au
      doigt, et une tabulation parcourt la file sans souris.

    - 'grave' sépare ce qui FERME le versement de ce qui l'explique simplement. Les mélanger ferait
      du rouge la couleur de l'information, et plus personne ne le verrait.
*/
function Infobulle({ texte, grave = false }: { texte?: string | null; grave?: boolean }) {
    if (!texte) {
        return null
    }

    const Icone = grave ? TriangleAlert : Info

    return (
        <TooltipProvider>
            <Tooltip>
                <TooltipTrigger
                    aria-label={texte}
                    className={cn(
                        'inline-flex size-5 shrink-0 items-center justify-center rounded transition-colors hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                        grave ? 'text-destructive' : 'text-muted-foreground',
                    )}
                >
                    <Icone className="size-3.5" />
                </TooltipTrigger>

                <TooltipContent side="top" className="max-w-72 text-left">{texte}</TooltipContent>
            </Tooltip>
        </TooltipProvider>
    )
}

/*
    - LA MÊME CHOSE SUR LA CARTE DU TÉLÉPHONE, mais en toutes lettres : une infobulle au doigt se
      ferme dès qu'on la lit, et il n'y a là-bas ni colonne étroite ni vingt-cinq lignes à aligner.

    - Les explications restent dehors : sur un téléphone on verse, on ne vérifie pas d'où sort un
      prix — ça se fait sur la fiche.
*/
function Avertissement({ ligne }: { ligne: Ligne }) {
    const { bloquants } = messagesDe(ligne)

    if (bloquants.length === 0) {
        return null
    }

    return (
        <div className="flex items-start gap-2 rounded-md bg-destructive/10 px-3 py-2 text-xs text-destructive">
            <TriangleAlert className="mt-0.5 size-3.5 shrink-0" />
            <span>{bloquants.join(' ')}</span>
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
