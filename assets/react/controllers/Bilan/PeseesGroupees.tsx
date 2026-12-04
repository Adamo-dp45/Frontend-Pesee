import * as React from 'react'
import { AlertTriangle, ChevronRight } from 'lucide-react'
import { cn } from '@/assets/lib/utils'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/assets/components/ui/table'
import { dateHeure, teinteDuReste, texte } from '../../components/cellules'
import { GroupeBilan, MoisGroupe, PlanteurGroupe } from '../../models/bilan.model'

/*
    - LE BILAN PLIÉ : mois, puis planteur, puis ses pesées. Tout est fermé en arrivant — on ouvre ce
      qu'on vient chercher, et une saison entière tient sur un écran.

    - UN EN-TÊTE REPLIÉ PORTE SES CHIFFRES. Sans eux, une ligne fermée ne dit rien et il faut
      l'ouvrir pour savoir s'il y a quelque chose à voir : c'est ce qui rend les accordéons
      pénibles. Le nombre de pesées, le tonnage, le montant et le reste suffisent à décider.

    - CE QUI EST FERMÉ N'EST PAS RENDU. Un mois replié ne monte aucun de ses planteurs, et un
      planteur replié aucune de ses pesées : l'arbre peut porter trois mille lignes sans que le
      navigateur en dessine plus d'une vingtaine.

    - LA TABLE INTÉRIEURE EST RESSERRÉE à huit colonnes. La table du bilan en porte quinze et
      défile de côté ; indentée sous deux niveaux, elle ne se lirait plus. C'est le même arbitrage
      que le document imprimé, qui garde ce qu'on lit et met le reste en ligne de détail.
*/

/*
    - UN ZÉRO N'EST PAS UNE ABSENCE, ici comme dans la table à plat : un transport à zéro veut dire
      « ce planteur n'en touche pas », une récolte à zéro « ce produit n'est pas tarifé ». Afficher
      « 0 F » les ferait passer pour un calcul.
*/
const nombre = (valeur: number, unite: string) => (valeur ? `${valeur.toLocaleString('fr-FR')} ${unite}` : '—')

/* Là où le zéro est un RÉSULTAT — un total, un reste soldé — il s'affiche. */
const franc = (valeur: number) => `${valeur.toLocaleString('fr-FR')} F`

const tonnes = (kilos: number) => `${(kilos / 1000).toLocaleString('fr-FR', { maximumFractionDigits: 1 })} t`

const pluriel = (nb: number) => `${nb.toLocaleString('fr-FR')} pesée${nb > 1 ? 's' : ''}`

interface Props {
    groupe: GroupeBilan
    /* La map 'id => nom avec code' des planteurs du périmètre : elle porte le code que la pesée n'a pas. */
    planteurs: Record<string, string>
}

export function PeseesGroupees({ groupe, planteurs }: Props) {
    /*
        - UN SEUL JEU DE CLÉS OUVERTES pour les deux niveaux : un mois et un planteur ne peuvent pas
          porter la même, puisque celle d'un planteur contient celle de son mois. Un planteur livre
          plusieurs mois de suite, et ouvrir décembre ne doit pas ouvrir son novembre.
    */
    const [ouverts, setOuverts] = React.useState<ReadonlySet<string>>(new Set())

    const basculer = (cle: string) => setOuverts(precedent => {
        const suivant = new Set(precedent)

        if(!suivant.delete(cle)) {
            suivant.add(cle)
        }

        return suivant
    })

    if(groupe.mois.length === 0) {
        return <p className="px-3 py-10 text-center text-sm text-muted-foreground">Aucune pesée ne correspond aux critères</p>
    }

    return (
        <>
            {/*
                - LA COUPURE SE DIT, et en premier. Un arbre tronqué qui se tait est pire qu'une
                  liste vide : ses totaux ont l'air complets, et rien ne laisse deviner qu'ils ne
                  portent que sur un morceau.
            */}
            {groupe.tronque && (
                <p className="flex items-start gap-2 border-b bg-muted px-3 py-2.5 text-xs">
                    <AlertTriangle className="mt-0.5 size-4 shrink-0 text-impaye" />
                    <span>
                        <strong className="text-impaye">Liste coupée.</strong>{' '}
                        {groupe.total.toLocaleString('fr-FR')} pesées répondent à ces critères, les{' '}
                        {groupe.groupees.toLocaleString('fr-FR')} plus récentes sont groupées ci-dessous.
                        Resserrez la période, le pont bascule ou le planteur pour tout voir — l'export Excel, lui, sort l'intégralité.
                    </span>
                </p>
            )}

            <div className="flex items-center justify-between gap-3 border-b px-3 py-2 text-xs text-muted-foreground">
                <span>{pluriel(groupe.groupees)} · {groupe.mois.length} mois</span>
                {ouverts.size > 0 && (
                    <button type="button" className="font-medium text-foreground hover:underline" onClick={() => setOuverts(new Set())}>
                        Tout replier
                    </button>
                )}
            </div>

            <div className="divide-y">
                {groupe.mois.map(mois => (
                    <Mois
                        key={mois.cle}
                        mois={mois}
                        planteurs={planteurs}
                        ouverts={ouverts}
                        basculer={basculer}
                    />
                ))}
            </div>
        </>
    )
}

function Mois({ mois, planteurs, ouverts, basculer }: {
    mois: MoisGroupe
    planteurs: Record<string, string>
    ouverts: ReadonlySet<string>
    basculer: (cle: string) => void
}) {
    const ouvert = ouverts.has(mois.cle)

    return (
        <div>
            <Entete
                ouvert={ouvert}
                onBasculer={() => basculer(mois.cle)}
                titre={mois.libelle}
                classeTitre="font-semibold"
                detail={`${pluriel(mois.nb)} · ${tonnes(mois.net)}`}
                montant={mois.recolte + mois.transport}
                reste={mois.reste}
                classe="px-3 py-3"
            />

            {/* Le filet à gauche tient le rattachement : sans lui, un planteur ouvert flotte entre deux mois. */}
            {ouvert && (
                <div className="border-t bg-muted/20 py-1 pl-5">
                    <div className="divide-y border-l-2 border-primary/40">
                        {mois.planteurs.map(planteur => (
                            <Planteur
                                key={planteur.cle}
                                planteur={planteur}
                                nom={planteurs[planteur.cle] ?? planteur.nom}
                                ouvert={ouverts.has(`${mois.cle}/${planteur.cle}`)}
                                onBasculer={() => basculer(`${mois.cle}/${planteur.cle}`)}
                            />
                        ))}
                    </div>
                </div>
            )}
        </div>
    )
}

function Planteur({ planteur, nom, ouvert, onBasculer }: {
    planteur: PlanteurGroupe
    nom: string
    ouvert: boolean
    onBasculer: () => void
}) {
    return (
        <div>
            <Entete
                ouvert={ouvert}
                onBasculer={onBasculer}
                titre={nom}
                classeTitre="font-medium"
                detail={`${pluriel(planteur.nb)} · ${tonnes(planteur.net)}`}
                montant={planteur.recolte + planteur.transport}
                reste={planteur.reste}
                classe="px-3 py-2"
            />

            {ouvert && (
                <div className="overflow-x-auto border-t bg-background">
                    <Table className="text-xs">
                        <TableHeader>
                            <TableRow>
                                <TableHead>Date</TableHead>
                                <TableHead>Ticket</TableHead>
                                <TableHead>Pont bascule</TableHead>
                                <TableHead>Produit</TableHead>
                                <TableHead className="text-right">Net</TableHead>
                                <TableHead className="text-right">Récolte</TableHead>
                                <TableHead className="text-right">Transport</TableHead>
                                <TableHead className="text-right">Reste</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {planteur.pesees.map(pesee => (
                                <TableRow key={pesee.id}>
                                    <TableCell className="whitespace-nowrap">{dateHeure(pesee.date)}</TableCell>
                                    <TableCell>
                                        <a href={pesee.url} className="font-mono hover:underline">{pesee.ticket ?? '—'}</a>
                                        {/* Un camion encore sur le pont n'a ni poids net ni montant : il faut que ça se voie. */}
                                        {pesee.encours && <div className="text-muted-foreground">sur le pont</div>}
                                    </TableCell>
                                    <TableCell>{texte(pesee.site)}</TableCell>
                                    <TableCell>{texte(pesee.produit)}</TableCell>
                                    <TableCell className="text-right tabular-nums">{nombre(pesee.net, 'kg')}</TableCell>
                                    <TableCell className="text-right tabular-nums">{nombre(pesee.recolte, 'F')}</TableCell>
                                    <TableCell className="text-right tabular-nums">{nombre(pesee.transport, 'F')}</TableCell>
                                    <TableCell className={cn('text-right tabular-nums', teinteDuReste(pesee.recolte + pesee.transport, pesee.reste))}>
                                        {pesee.recolte + pesee.transport > 0 ? franc(pesee.reste) : '—'}
                                    </TableCell>
                                </TableRow>
                            ))}

                            {/* Le total du planteur SOUS ses lignes : c'est le chiffre qu'on vient chercher, et il se lit après les avoir parcourues. */}
                            <TableRow className="font-medium hover:bg-transparent">
                                <TableCell colSpan={4}>Total {nom}</TableCell>
                                <TableCell className="text-right tabular-nums">{nombre(planteur.net, 'kg')}</TableCell>
                                <TableCell className="text-right tabular-nums">{nombre(planteur.recolte, 'F')}</TableCell>
                                <TableCell className="text-right tabular-nums">{nombre(planteur.transport, 'F')}</TableCell>
                                <TableCell className={cn('text-right tabular-nums', teinteDuReste(planteur.recolte + planteur.transport, planteur.reste))}>
                                    {franc(planteur.reste)}
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </div>
            )}
        </div>
    )
}

/*
    - LE MÊME EN-TÊTE AUX DEUX NIVEAUX, à la graisse et au calage près : ce sont les mêmes chiffres
      qui s'y lisent, et deux rendus séparés finiraient par ne plus les poser au même endroit.

    - UN BOUTON, donc atteignable au clavier, avec 'aria-expanded' : un accordéon qui ne répond
      qu'à la souris exclut qui parcourt la page à la tabulation.
*/
function Entete({ ouvert, onBasculer, titre, classeTitre, detail, montant, reste, classe }: {
    ouvert: boolean
    onBasculer: () => void
    titre: string
    classeTitre: string
    detail: string
    montant: number
    reste: number
    classe: string
}) {
    const teinte = teinteDuReste(montant, reste)

    return (
        <button
            type="button"
            onClick={onBasculer}
            aria-expanded={ouvert}
            className={cn('flex w-full items-center gap-3 text-left transition-colors hover:bg-muted/50', classe)}
        >
            <ChevronRight className={cn('size-4 shrink-0 text-muted-foreground transition-transform', ouvert && 'rotate-90')} />

            <span className="min-w-0 flex-1">
                <span className={cn('block truncate text-sm', classeTitre)}>{titre}</span>
                <span className="block text-xs text-muted-foreground">{detail}</span>
            </span>

            <span className="shrink-0 text-right tabular-nums">
                <span className="block text-sm font-medium">{nombre(montant, 'F')}</span>
                <span className={cn('block text-xs', teinte ?? 'text-muted-foreground')}>
                    {teinte === undefined ? 'non valorisé' : reste > 0 ? `reste ${franc(reste)}` : 'soldé'}
                </span>
            </span>
        </button>
    )
}
