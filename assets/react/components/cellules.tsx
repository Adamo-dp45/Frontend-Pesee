import * as React from 'react'
import { MoreHorizontal } from 'lucide-react'
import { Badge } from '@/assets/components/ui/badge'
import { Button } from '@/assets/components/ui/button'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/assets/components/ui/dropdown-menu'

/*
    - Les briques d'affichage partagées par toutes les tables de gestion : un montant se formate
      partout pareil, un statut porte partout la même couleur.
*/

type Variante = 'default' | 'secondary' | 'destructive' | 'outline'

export const montant = (valeur: number | null | undefined, unite = 'F'): string =>
    valeur === null || valeur === undefined ? '—' : `${valeur.toLocaleString('fr-FR')} ${unite}`

export const texte = (valeur: string | null | undefined): string =>
    valeur === null || valeur === undefined || valeur === '' ? '—' : valeur

/*
    - VERT CE QUI EST FINI, ROUGE CE QUI RESTE DÛ. La règle est énoncée ICI et nulle part ailleurs :
      la file du guichet et le bilan groupé la lisent tous les deux, et deux énoncés finiraient par
      peindre le même montant de deux couleurs d'un écran à l'autre.

    - CE QUI N'EST PAS VALORISÉ N'EST NI L'UN NI L'AUTRE, et c'est le piège à éviter. Une récolte
      sans prix et un transport sans barème valent zéro, donc un reste nul : en vert, ils
      annonceraient un règlement que personne n'a fait. Ils gardent le gris, comme le dit
      'StatutReglement' côté API — une pesée non tarifée n'est jamais soldée.

    - Le rouge n'est pas 'destructive' : il ne dit pas qu'on s'est trompé, il dit qu'il y a encore
      de l'argent à sortir.
*/
export const teinteDuReste = (valorise: number, reste: number): string | undefined =>
    valorise <= 0 ? undefined : reste > 0 ? 'text-impaye' : 'text-solde'

/*
    - L'API range les numéros au format que les agrégateurs exigent, '+2250701020304'. C'est
      illisible pour qui doit le vérifier de vive voix avec un planteur, alors on le regroupe à
      l'affichage — sans jamais toucher à la valeur stockée, qui, elle, doit rester canonique.
    - Ce qui ne ressemble pas à un numéro ivoirien est rendu tel quel : c'est une saisie venue du
      poste que personne n'a encore corrigée, et la masquer empêcherait de la reconnaître.
*/
export const numero = (valeur: string | null | undefined): string => {
    if(!valeur) return '—'

    const chiffres = valeur.replace(/[^0-9]/g, '')

    if(!valeur.startsWith('+225') || chiffres.length !== 13) return valeur

    return `+225 ${chiffres.slice(3).replace(/(\d{2})(?=\d)/g, '$1 ')}`
}

/*
    - 'timeZone: UTC' n'est pas un détail : le navigateur formaterait sinon avec le fuseau de la
      MACHINE qui regarde. L'application stocke et calcule en UTC, l'écran doit lire la même heure —
      sinon un poste de développement à Paris affiche des pesées décalées d'une ou deux heures, et
      c'est le genre d'écart qu'on met longtemps à soupçonner.
    - C'est le seul endroit où le fuseau se pose côté client : PHP ne décide de rien dans le
      navigateur.
*/
const FUSEAU = 'UTC'

export const dateHeure = (valeur: string | null | undefined): string =>
    valeur ? new Date(valeur).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short', timeZone: FUSEAU }) : '—'

/** La date sans l'heure, quand la ligne est déjà chargée — mêmes règles de fuseau. */
export const dateSeule = (valeur: string | null | undefined): string =>
    valeur ? new Date(valeur).toLocaleDateString('fr-FR', { dateStyle: 'short', timeZone: FUSEAU }) : '—'

/* Un seul dictionnaire pour tous les états du domaine : ils ne se contredisent jamais d'un écran à l'autre. */
const ETATS: Record<string, { libelle: string; variant: Variante }> = {
    ACTIF: { libelle: 'Actif', variant: 'default' },
    SUSPENDU: { libelle: 'Suspendu', variant: 'destructive' },
    ACTIVE: { libelle: 'Active', variant: 'default' },
    DESACTIVEE: { libelle: 'Désactivée', variant: 'destructive' },
    BLOQUE: { libelle: 'Bloqué', variant: 'destructive' },
    // L'état d'une pesée : le camion est-il ressorti ? Même libellé et même couleur que côté Twig
    EN_COURS: { libelle: 'En cours', variant: 'secondary' },
    TERMINEE: { libelle: 'Terminée', variant: 'default' },
    EN_ATTENTE: { libelle: 'En attente', variant: 'secondary' },
    ENVOYE: { libelle: 'Envoyé', variant: 'secondary' },
    REUSSI: { libelle: 'Réussi', variant: 'default' },
    ECHOUE: { libelle: 'Échoué', variant: 'destructive' },
    ANNULE: { libelle: 'Annulé', variant: 'outline' },
    APPROUVEE: { libelle: 'Approuvée', variant: 'default' },
    REJETEE: { libelle: 'Rejetée', variant: 'destructive' },
    ANNULEE: { libelle: 'Annulée', variant: 'outline' },
    NON_PAYE: { libelle: 'Non payée', variant: 'outline' },
    PARTIEL: { libelle: 'Partielle', variant: 'secondary' },
    RETENU: { libelle: 'Retenue', variant: 'secondary' }, // Tout est parti sur l'épargne : rien à verser au guichet
    SOLDE: { libelle: 'Soldée', variant: 'default' },
}

export function Etat({ statut }: { statut: string | null | undefined }) {
    if (!statut) {
        return <span>—</span>
    }

    const etat = ETATS[statut] ?? { libelle: statut, variant: 'outline' as Variante }

    return <Badge variant={etat.variant}>{etat.libelle}</Badge>
}

/*
    - Les actions de ligne sont de simples liens vers des pages dédiées, pas des fenêtres modales :
      chaque action a besoin de contexte (le solde avant de doter, le motif avant de rejeter), et
      une page se partage, se recharge et fonctionne au clavier sans rien de plus.
*/
/*
    - LE JUSTIFICATIF D'UNE LIGNE, EN LECTURE SEULE, et c'est la règle de toutes les listes : une
      pièce se joint au moment du geste — le reçu signé en main, le bordereau tamponné — et jamais
      après coup. Rouvrir le dépôt depuis une liste rendrait le document d'origine indiscernable de
      celui qu'on aurait trouvé ensuite.

    - UNE CELLULE PARTAGÉE parce que cinq tables la rendent : les versements, le grand livre et les
      trois demandes. Recopiée cinq fois, la troncature, l'infobulle et le tiret auraient divergé —
      et c'est la ligne SANS pièce qui compte le plus ici, puisque la question qu'on pose à une
      liste est « lesquelles n'en ont pas ».

    - 'url' est composée par le CONTRÔLEUR, jamais ici : le routeur reste la seule source des
      chemins, et elle est nulle quand il n'y a pas de pièce. Un lien mort ferait douter du
      document plutôt que de son absence.

    - NOUVEL ONGLET, comme le reçu : pris dans l'onglet courant, le lecteur PDF remplace la liste,
      et revenir en arrière la rouvre sans ses filtres ni sa page.
*/
export function CelluleJustificatif({ url, piece }: {
    url: string | null | undefined
    piece: { libelle: string | null; nomOrigine: string | null } | null | undefined
}) {
    if (!url) {
        return <span className="text-xs text-muted-foreground">—</span>
    }

    return (
        <a
            href={url}
            target="_blank"
            rel="noopener"
            /*
                - « VOIR », ET NON LE NOM DU FICHIER. Le nom ne sert à rien dans une colonne : on
                  ne choisit pas entre deux documents, il n'y en a qu'un par ligne. Il forçait une
                  troncature à 176 px sur des tables déjà larges, et « Grille_Primes_Apport… » ne
                  disait pas mieux que « Voir » ce qu'on allait ouvrir.
                - Il reste en INFOBULLE, avec le libellé quand il y en a un : qui veut savoir avant
                  de cliquer le survole, et personne ne perd une colonne pour ça.
                - La couleur du lien ('text-primary') le distingue d'un texte de cellule : une
                  colonne où presque tout est un tiret doit montrer d'un coup d'œil les lignes qui
                  portent quelque chose.
            */
            className="text-sm font-medium text-primary underline-offset-4 hover:underline"
            title={[piece?.libelle, piece?.nomOrigine].filter(Boolean).join(' — ') || undefined}
        >
            Voir
        </a>
    )
}

export function Lien({ href, children }: { href: string; children: React.ReactNode }) {
    return (
        <a href={href} className="text-sm font-medium underline-offset-4 hover:underline">
            {children}
        </a>
    )
}

/*
    - Le menu d'actions de fin de ligne. Les actions sont DÉCLARÉES, pas composées en JSX comme dans
      Transport, et c'est base-ui qui l'impose : son popup se démonte à la fermeture. Or la
      confirmation maison est asynchrone — elle retient le clic, pose la question, puis rejoue le clic
      APRÈS réponse. Rejoué sur un bouton démonté, il ne soumet rien, en silence.

    - Les formulaires sont donc rendus ici, dans la CELLULE, hors du popup, et l'entrée du menu ne
      fait que cliquer leur bouton — qui, lui, survit à la fermeture.

    - 'render' et non 'asChild' : le kit de ce projet est bâti sur base-ui, celui de Transport sur radix.
*/

/** Une action qui mène à une page. L'URL est composée par le contrôleur, jamais concaténée ici. */
export interface ActionLien {
    libelle: string
    href: string
    /*
        - Range le lien du côté de ce qui ENGAGE plutôt que de ce qui se consulte, donc sous le trait.

        - Le menu sépare deux natures d'entrées : on regarde, ou on agit. La coupure suivait jusqu'ici
          la mécanique — 'liens' pour ce qui navigue, 'actions' pour ce qui poste — et ça marchait tant
          que les deux coïncidaient. « Verser au planteur » les fait diverger : c'est une simple
          navigation vers un formulaire, mais c'est le geste qui sort l'argent de la caisse. Il se
          retrouvait donc collé à « Voir la pesée », seul geste engageant de l'application à ne pas
          être détaché du reste.
    */
    engage?: boolean
    /*
        - Ouvre la cible dans un ONGLET À PART. Pour un document qu'on imprime, et c'est le cas du
          reçu : le lecteur PDF prend la page, l'impression lancée, il faut revenir en arrière pour
          retrouver la liste — et sur un poste de terrain on vient d'en perdre les filtres et la
          pagination, le planteur suivant devant soi.

        - 'rel' n'est pas décoratif : sans lui, la page ouverte garde une poignée sur celle qui l'a
          ouverte et peut la faire naviguer ailleurs.
    */
    nouvelOnglet?: boolean
}

/** Une action qui poste. 'confirmer' déclenche la question de 'modules/confirmation.js'. */
export interface ActionPost {
    libelle: string
    action: string
    confirmer: string
    detail?: string
    libelleAction?: string
    destructive?: boolean
}

/* Les attributs d'un lien qui s'ouvre ailleurs, ou rien du tout. */
const cible = (lien: ActionLien) => lien.nouvelOnglet ? { target: '_blank', rel: 'noopener noreferrer' } : {}

export function MenuActions({ liens = [], actions = [], jeton }: { liens?: ActionLien[]; actions?: ActionPost[]; jeton?: string }) {
    const boutons = React.useRef<Record<string, HTMLButtonElement | null>>({})

    /* Le trait sépare ce qu'on consulte de ce qui engage, quelle que soit la mécanique derrière. */
    const consultation = liens.filter(lien => !lien.engage)
    const engagement = liens.filter(lien => lien.engage)

    if(liens.length === 0 && actions.length === 0) {
        return null // Une ligne sans action n'affiche pas un menu vide
    }

    return (
        <>
            {actions.map(action => (
                <form key={action.action} method="post" action={action.action} className="hidden">
                    {/* '_csrf_token' et non '_token' : c'est le nom que lit 'GestionController::jetonValide', et l'identifiant du jeton est 'gestion' pour tous les formulaires de gestion. */}
                    {/* 'defaultValue' et non 'value' : le contrôleur CSRF sans état remplace le contenu du champ par un aléa au moment du 'submit'. Un champ contrôlé par React reverrouille la propriété derrière lui, et le champ repartirait avec l'ancienne valeur. */}
                    <input type="hidden" name="_csrf_token" data-controller="csrf-protection" defaultValue={jeton} />
                    <button
                        ref={n => { boutons.current[action.action] = n }}
                        type="submit"
                        data-confirmer={action.confirmer}
                        data-confirmer-detail={action.detail}
                        data-confirmer-action={action.libelleAction}
                    />
                </form>
            ))}

            <DropdownMenu>
                <DropdownMenuTrigger render={<Button variant="ghost" className="size-8 p-0" />}>
                    <span className="sr-only">Ouvrir le menu</span>
                    <MoreHorizontal className="size-4" />
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    {consultation.map(lien => (
                        <DropdownMenuItem key={lien.href} render={<a href={lien.href} {...cible(lien)} />}>{lien.libelle}</DropdownMenuItem>
                    ))}

                    {/* Jamais orphelin : il faut quelque chose des DEUX côtés pour que le trait apparaisse */}
                    {consultation.length > 0 && engagement.length + actions.length > 0 && <DropdownMenuSeparator />}

                    {engagement.map(lien => (
                        <DropdownMenuItem key={lien.href} render={<a href={lien.href} {...cible(lien)} />}>{lien.libelle}</DropdownMenuItem>
                    ))}

                    {actions.map(action => (
                        <DropdownMenuItem
                            key={action.action}
                            variant={action.destructive ? 'destructive' : 'default'}
                            onClick={() => boutons.current[action.action]?.click()}
                        >
                            {action.libelle}
                        </DropdownMenuItem>
                    ))}
                </DropdownMenuContent>
            </DropdownMenu>
        </>
    )
}
