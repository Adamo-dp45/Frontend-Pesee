import * as React from 'react'
import { Button } from '@/assets/components/ui/button'
import { Input } from '@/assets/components/ui/input'
import { Label } from '@/assets/components/ui/label'
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/assets/components/ui/dialog'
import { Pesee } from '../../models/pesee.model'

/*
    - VERSER SANS QUITTER LA FILE. Le geste de l'écran se faisait sur une autre page : on cliquait,
      on payait, on revenait — et on avait perdu ses filtres, sa page et sa place dans la file, le
      planteur suivant devant soi.

    - ELLE NE DÉCIDE RIEN. Les deux restes viennent de l'API, qui seule connaît la retenue, le déjà
      versé et le déjà engagé ; un plafond calculé ici accepterait ce que le serveur refuse. Elle se
      contente de BORNER les champs à ces deux chiffres et de fermer ce qui est fermé.

    - ELLE POSTE ET REDIRIGE, comme tout formulaire de cette application : un POST qui rend une vue
      est avalé par Turbo. Un refus de l'API revient donc en bandeau sur la file, pas sous le champ.
      C'est tenable parce que les deux refus courants sont empêchés d'avance — le montant est borné,
      et le mobile money disparaît quand le planteur n'a pas de numéro.
*/

export type PartARegler = 'tout' | 'produit' | 'transport'

export interface LigneAVerser extends Pesee {
    urlVersement: string
    urlPaiement: string
}

interface Props {
    ligne: LigneAVerser | null
    part: PartARegler
    jeton: string
    onFermer: () => void
}

const francs = (valeur: number) => `${valeur.toLocaleString('fr-FR')} F`

/* Ce que porte un champ, en francs. Vide ou illisible vaut zéro, comme côté serveur. */
const entier = (saisie: string): number => {
    const nombre = Number(saisie.trim())

    return saisie.trim() === '' || Number.isNaN(nombre) ? 0 : Math.trunc(nombre)
}

/* Une part sans rien à payer s'ouvre VIDE plutôt qu'à zéro : le zéro se tape, le vide se remplit. */
const montantPropose = (reste: number): string => (reste > 0 ? String(reste) : '')

/* Les trois modes, et ce que chacun exige en plus du montant. */
/* Le mobile money est fermé tant qu'un vrai agrégateur n'est pas en place : ligne commentée, pas supprimée. */
const MODES = [
    { valeur: 'ESPECES', libelle: 'Espèces' },
    // { valeur: 'MOBILE_MONEY', libelle: 'Mobile money' },
    { valeur: 'CHEQUE', libelle: 'Chèque' },
] as const

const RESEAUX = ['ORANGE', 'MTN', 'MOOV', 'WAVE'] as const

export default function ModaleVersement({ ligne, part, jeton, onFermer }: Props) {
    const resteProduit = ligne?.resteaengagerproduit ?? 0
    const resteTransport = ligne?.resteaengagertransport ?? 0

    /*
        - LE NUMÉRO DU PLANTEUR NE SERT PLUS À RIEN TANT QUE LE MOBILE MONEY EST FERMÉ. On le
          garde pour le jour où il rouvre : c'est lui qui décidait si le mode était proposable,
          et le champ du destinataire s'en préremplit.
    */
    const numero = ligne?.fournisseur?.contact1 ?? ''

    /*
        - LES DEUX MONTANTS SONT DES CHAÎNES, pas des nombres, et c'est pour une raison précise :
          un champ vidé doit RESTER vide. Avec un nombre en état, effacer le champ repassait par
          'Number('') || 0', donc par zéro, que React réaffichait aussitôt — et la frappe suivante
          donnait '01000'. L'état garde ce qui est tapé ; le nombre ne se déduit qu'au moment de
          compter.

        - Un champ vide n'est pas un zéro non plus dans le métier : il veut dire « on n'y touche
          pas », et c'est exactement ce que le serveur en fait.
    */
    const [montantProduit, setMontantProduit] = React.useState('')
    const [montantTransport, setMontantTransport] = React.useState('')
    const [mode, setMode] = React.useState<string>('ESPECES')
    const [destinataire, setDestinataire] = React.useState('')
    const [reseau, setReseau] = React.useState('')
    const [cheque, setCheque] = React.useState('')

    /*
        - Le raccourci choisi sur la ligne décide de ce qui est pré-rempli, et l'ouverture le rejoue :
          sans cette remise à zéro, la modale rouvrait avec les montants du planteur précédent.
    */
    React.useEffect(() => {
        if (!ligne) return

        setMontantProduit(part === 'transport' ? '' : montantPropose(resteProduit))
        setMontantTransport(part === 'produit' ? '' : montantPropose(resteTransport))
        setMode('ESPECES') // Le seul mode ouvert par défaut ; c'était le mobile money quand le planteur avait un numéro
        setDestinataire(numero)
        setReseau(ligne.fournisseur?.reseau ?? '')
        setCheque('')
    }, [ligne, part, resteProduit, resteTransport, numero])

    if (!ligne) {
        return null
    }

    const produit = entier(montantProduit)
    const transport = entier(montantTransport)
    const total = produit + transport

    /* Ce qui empêche d'envoyer, dit en toutes lettres plutôt qu'un bouton gris sans explication. */
    const empeche = (): string | null => {
        if (total <= 0) return 'Saisissez au moins un montant.'
        if (produit > resteProduit) return `La récolte dépasse ce qui reste à engager (${francs(resteProduit)}).`
        if (transport > resteTransport) return `Le transport dépasse ce qui reste à engager (${francs(resteTransport)}).`
        if (mode === 'MOBILE_MONEY' && (destinataire.trim() === '' || reseau === '')) return 'Le numéro et le réseau sont obligatoires pour un versement mobile money.'
        if (mode === 'CHEQUE' && cheque.trim() === '') return 'Le numéro du chèque est obligatoire : sans lui, le règlement est introuvable sur le relevé bancaire.'
        return null
    }

    const refus = empeche()

    return (
        <Dialog open onOpenChange={ouverte => { if (!ouverte) onFermer() }}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Verser à {ligne.fournisseur?.nomComplet ?? 'ce planteur'}</DialogTitle>
                    <DialogDescription>
                        Ticket {ligne.numticket ?? ligne.codepesee ?? '—'}
                        {ligne.produit ? ` · ${ligne.produit.libelle}` : ''}
                        {ligne.poidsnet ? ` · ${ligne.poidsnet.toLocaleString('fr-FR')} kg` : ''}
                    </DialogDescription>
                </DialogHeader>

                {/*
                    - 'encType' À LA MAIN, et c'est le piège de ce fichier : ce formulaire est écrit
                      en JSX, pas rendu par 'form_start()' — personne ne le pose à notre place. Sans
                      lui, le champ fichier part comme un simple nom de fichier, le serveur ne voit
                      aucun téléversement, et l'écran annonce pourtant un versement réussi.
                */}
                <form method="post" action={ligne.urlVersement} encType="multipart/form-data" className="grid gap-4">
                    {/* 'defaultValue' et non 'value' : le contrôleur CSRF sans état remplace le contenu du champ au moment du 'submit', et un champ contrôlé par React reverrouille la propriété derrière lui. */}
                    <input type="hidden" name="_csrf_token" data-controller="csrf-protection" defaultValue={jeton} />

                    <div className="grid grid-cols-2 gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="montantProduit">Récolte</Label>
                            <Input
                                id="montantProduit"
                                name="montantProduit"
                                type="number"
                                min={0}
                                max={resteProduit}
                                value={montantProduit}
                                disabled={resteProduit === 0}
                                onChange={e => setMontantProduit(e.target.value)}
                            />
                            <span className="text-xs text-muted-foreground">
                                {resteProduit > 0 ? `reste ${francs(resteProduit)}` : 'rien à payer'}
                            </span>
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="montantTransport">Transport</Label>
                            <Input
                                id="montantTransport"
                                name="montantTransport"
                                type="number"
                                min={0}
                                max={resteTransport}
                                value={montantTransport}
                                disabled={resteTransport === 0}
                                onChange={e => setMontantTransport(e.target.value)}
                            />
                            <span className="text-xs text-muted-foreground">
                                {resteTransport > 0 ? `reste ${francs(resteTransport)}` : 'rien à payer'}
                            </span>
                        </div>
                    </div>

                    <div className="grid gap-1.5">
                        <Label>Mode de règlement</Label>
                        <input type="hidden" name="modeReglement" value={mode} />
                        <div className="flex gap-2">
                            {MODES.map(({ valeur, libelle }) => {
                                /* Quand le mobile money rouvrira : const ferme = valeur === 'MOBILE_MONEY' && numero === '' */
                                return (
                                    <Button
                                        key={valeur}
                                        type="button"
                                        size="sm"
                                        variant={mode === valeur ? 'default' : 'outline'}
                                        className="flex-1"
                                        onClick={() => setMode(valeur)}
                                    >
                                        {libelle}
                                    </Button>
                                )
                            })}
                        </div>
                        {/* Quand le mobile money rouvrira : rappeler ici qu'un planteur sans numéro ne peut pas l'utiliser */}
                    </div>

                    {mode === 'MOBILE_MONEY' && (
                        <div className="grid grid-cols-2 gap-3">
                            <div className="grid gap-1.5">
                                <Label htmlFor="numeroDestinataire">Numéro</Label>
                                <Input
                                    id="numeroDestinataire"
                                    name="numeroDestinataire"
                                    value={destinataire}
                                    onChange={e => setDestinataire(e.target.value)}
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="reseau">Réseau</Label>
                                <select
                                    id="reseau"
                                    name="reseau"
                                    value={reseau}
                                    onChange={e => setReseau(e.target.value)}
                                    className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                >
                                    <option value="">Choisir…</option>
                                    {RESEAUX.map(r => <option key={r} value={r}>{r}</option>)}
                                </select>
                            </div>
                        </div>
                    )}

                    {mode === 'CHEQUE' && (
                        <div className="grid gap-1.5">
                            <Label htmlFor="numeroCheque">Numéro du chèque</Label>
                            <Input id="numeroCheque" name="numeroCheque" value={cheque} onChange={e => setCheque(e.target.value)} />
                            <span className="text-xs text-muted-foreground">
                                C'est avec lui qu'on retrouvera le règlement sur le relevé bancaire.
                            </span>
                        </div>
                    )}

                    {/*
                        - LE REÇU SIGNÉ, PHOTOGRAPHIÉ SUR-LE-CHAMP. C'est ici que la pièce a le plus
                          de sens : l'opérateur a le planteur, le papier et le téléphone en main au
                          même instant, et c'est la seule occasion — un versement ne se justifie pas
                          après coup, et aucun écran ne permet d'y revenir.

                        - UN SEUL CHAMP, là où le formulaire complet en a trois. Le numéro de pièce
                          comptable est une notion de classeur que personne n'a au guichet, et
                          l'intitulé se remplace par le nom du fichier. Deux champs de plus sur une
                          modale qu'on remplit debout, c'est deux champs qu'on saute.

                        - 'accept' NE GARDE PERSONNE : il range le sélecteur de fichiers du
                          téléphone, où tout faire défiler est pénible. Le serveur revérifie, et
                          'capture' absent est volontaire — on photographie, ou on reprend un scan
                          déjà pris.
                    */}
                    <div className="grid gap-1.5">
                        <Label htmlFor="justificatif">Justificatif (facultatif)</Label>
                        <Input
                            id="justificatif"
                            name="justificatif"
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png,.webp"
                        />
                        <span className="text-xs text-muted-foreground">
                            Le reçu signé, photographié. PDF ou image, 5 Mo au plus.
                        </span>
                    </div>

                    {refus && <p className="text-xs text-destructive">{refus}</p>}

                    <DialogFooter className="items-center gap-2 sm:justify-between">
                        {/* Le formulaire complet reste à un clic : il porte la caisse du poste et l'historique des versements de la pesée. */}
                        <a href={ligne.urlPaiement} className="text-xs text-muted-foreground underline underline-offset-4">
                            Page complète
                        </a>
                        <div className="flex gap-2">
                            <Button type="button" variant="outline" size="sm" onClick={onFermer}>Annuler</Button>
                            <Button type="submit" size="sm" disabled={refus !== null}>
                                Verser {francs(total)}
                            </Button>
                        </div>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    )
}
