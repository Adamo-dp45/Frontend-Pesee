import * as React from 'react'
import { Button } from '@/assets/components/ui/button'
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/assets/components/ui/dialog'
import { Input } from '@/assets/components/ui/input'
import { Label } from '@/assets/components/ui/label'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/assets/components/ui/select'

/*
    - LA CONFIRMATION D'UN VERSEMENT GROUPÉ, et rien de plus. Aucun montant ne s'y saisit : cocher
      une part veut dire la régler EN ENTIER, et c'est la décision qui tient tout le reste — il
      n'y a pas de répartition à décider, donc pas de champ à remplir, donc pas de façon de se
      tromper d'un franc.

    - DEUX LISTES PARTENT D'ICI, et non une liste plus une part : le planteur règle le transport
      d'une pesée et la récolte d'une autre en un seul passage à la caisse. Une pesée dont les
      deux parts sont cochées figure dans les deux.

    - CE QU'ELLE DEMANDE : le mode de règlement, et le numéro du chèque s'il y a lieu. Ce qu'elle
      MONTRE : à qui, combien, sur quelles pesées — les trois choses qu'on vérifie avant de sortir
      l'argent, avec un planteur en face de soi.

    - LES DEUX PARTS SÉPARÉES, comme partout : « 486 000 F » ne dit pas si le carburant est payé, et
      c'est la question que pose un planteur revenu le lendemain.

    - PAS DE MOBILE MONEY ICI. L'API refuse un lot par passerelle, et pour une bonne raison : trois
      envois sous une transaction dont le deuxième échoue laisseraient un lot à moitié parti. La
      liste n'offre donc que les modes qui se confirment sur-le-champ.
*/

const MODES = [
    { valeur: 'ESPECES', libelle: 'Espèces' },
    { valeur: 'CHEQUE', libelle: 'Chèque' },
] as const

export interface LotAVerser {
    planteur: string
    tickets: string[]
    /* Les pesées dont on règle la récolte, celles dont on règle le transport. Une pesée peut être dans les deux. */
    recolteIds: number[]
    transportIds: number[]
    produit: number
    transport: number
}

interface Props {
    lot: LotAVerser | null
    url: string
    jeton: string
    onFermer: () => void
}

const francs = (valeur: number) => `${valeur.toLocaleString('fr-FR')} F`

export default function ModaleVersementLot({ lot, url, jeton, onFermer }: Props) {
    const [mode, setMode] = React.useState<string>('ESPECES')
    const [cheque, setCheque] = React.useState('')

    /* Le mode repart aux espèces à chaque ouverture : un chèque saisi la fois d'avant ne doit pas se rejouer. */
    React.useEffect(() => {
        if (lot !== null) {
            setMode('ESPECES')
            setCheque('')
        }
    }, [lot])

    if (lot === null) {
        return null
    }

    const total = lot.produit + lot.transport
    const pesees = new Set([...lot.recolteIds, ...lot.transportIds]).size

    const refus = mode === 'CHEQUE' && cheque.trim() === ''
        ? 'Le numéro du chèque est obligatoire : sans lui, le règlement est introuvable sur le relevé bancaire.'
        : null

    return (
        <Dialog open onOpenChange={ouverte => { if (!ouverte) onFermer() }}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Verser à {lot.planteur}</DialogTitle>
                    <DialogDescription>
                        {pesees} pesée{pesees > 1 ? 's' : ''} · {lot.tickets.join(', ')}
                    </DialogDescription>
                </DialogHeader>

                {/* 'encType' à la main : ce formulaire est écrit en JSX, pas rendu par 'form_start()', et personne ne le pose à notre place — sans lui le fichier part comme un simple nom, et l'écran annonce un versement réussi sans pièce. */}
                <form method="post" action={url} encType="multipart/form-data" className="grid gap-4">
                    {/* 'defaultValue' et non 'value' : le contrôleur CSRF sans état remplace le contenu du champ au moment du 'submit', et un champ contrôlé par React reverrouille la propriété derrière lui. */}
                    <input type="hidden" name="_csrf_token" data-controller="csrf-protection" defaultValue={jeton} />
                    {lot.recolteIds.map(id => (
                        <input key={`r${id}`} type="hidden" name="recolteIds[]" value={id} />
                    ))}
                    {lot.transportIds.map(id => (
                        <input key={`t${id}`} type="hidden" name="transportIds[]" value={id} />
                    ))}

                    {/*
                        - LE DÉTAIL AVANT LE TOTAL, et non l'inverse : c'est la ventilation qu'on
                          vérifie, le total ne fait que la résumer. Une part à zéro reste affichée —
                          « transport 0 F » répond d'avance à « et mon carburant ? ».
                    */}
                    <div className="grid gap-1.5 rounded-md border border-border px-3 py-2.5 text-sm">
                        <div className="flex items-center justify-between gap-3">
                            <span className="text-muted-foreground">Récolte</span>
                            <span>{francs(lot.produit)}</span>
                        </div>
                        <div className="flex items-center justify-between gap-3">
                            <span className="text-muted-foreground">Transport</span>
                            <span>{francs(lot.transport)}</span>
                        </div>
                        <div className="mt-1 flex items-center justify-between gap-3 border-t border-border pt-2 font-medium">
                            <span>Total</span>
                            <span>{francs(total)}</span>
                        </div>
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="modeReglementLot">Mode de règlement</Label>
                        {/* Le Select de base-ui peut rendre null : on retombe sur les espèces, jamais sur un mode vide */}
                        <Select value={mode} onValueChange={valeur => setMode(valeur ?? 'ESPECES')} items={Object.fromEntries(MODES.map(m => [m.valeur, m.libelle]))}>
                            <SelectTrigger id="modeReglementLot">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {MODES.map(m => <SelectItem key={m.valeur} value={m.valeur}>{m.libelle}</SelectItem>)}
                            </SelectContent>
                        </Select>
                        <input type="hidden" name="modeReglement" value={mode} />
                    </div>

                    {mode === 'CHEQUE' && (
                        <div className="grid gap-1.5">
                            <Label htmlFor="numeroChequeLot">Numéro du chèque</Label>
                            <Input id="numeroChequeLot" name="numeroCheque" value={cheque} onChange={e => setCheque(e.target.value)} />
                        </div>
                    )}

                    {/*
                        - UNE DÉCHARGE POUR LE LOT ENTIER : le planteur signe un seul papier pour
                          ses trois tickets, et c'est tout l'intérêt du geste groupé.

                        - MAIS ELLE SE POSE SUR CHAQUE LIGNE. Le modèle tient une pièce par ligne
                          d'argent, sans exception — c'est ce qui permet de dire d'une ligne qu'elle
                          est justifiée sans remonter à un lot. Le contrôleur dépose donc le même
                          document autant de fois qu'il y a de versements écrits ; l'accrocher au
                          premier seulement ferait paraître les autres injustifiés.
                    */}
                    <div className="grid gap-1.5">
                        <Label htmlFor="justificatifLot">Justificatif (facultatif)</Label>
                        <Input
                            id="justificatifLot"
                            name="justificatif"
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png,.webp"
                        />
                        <span className="text-xs text-muted-foreground">
                            La décharge signée pour ces {pesees} pesées. Elle sera jointe à chacune.
                        </span>
                    </div>

                    {refus && <p className="text-xs text-destructive">{refus}</p>}

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onFermer}>Annuler</Button>
                        <Button type="submit" disabled={refus !== null || total <= 0}>
                            Verser {francs(total)}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    )
}
