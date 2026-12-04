import * as React from 'react'
import { Input } from '@/assets/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/assets/components/ui/select'
import { ServerTableFilter, useServerTable } from '../../hooks/useServerTable'

/*
    - LA BARRE DE FILTRES, sortie de la table le jour où le bilan a su s'afficher groupé. Les deux
      dispositions filtrent la même liste, par la même URL : si chacune portait sa barre, l'une
      finirait par proposer un critère que l'autre ignore, et on filtrerait sans le voir.

    - Elle écrit dans l'URL, comme le tri et la pagination : un écran filtré se partage tel quel,
      et c'est le contrôleur Symfony qui traduit ces paramètres pour l'API, après sa liste blanche.
*/
interface Props {
    filters: ServerTableFilter[]
    queryParams: Record<string, string>
}

export function ServerTableFiltres({ filters, queryParams }: Props) {
    const { navigate } = useServerTable(queryParams)
    const debounce = React.useRef<ReturnType<typeof setTimeout> | null>(null)

    /* Le délai laisse finir la frappe : sans lui, « Gagnoa » partirait en six navigations. */
    const differer = (action: () => void, delai = 400) => {
        if(debounce.current) {
            clearTimeout(debounce.current)
        }

        debounce.current = setTimeout(action, delai)
    }

    if(filters.length === 0) {
        return null
    }

    return (
        <div className="flex items-center gap-2 overflow-x-auto border-b px-3 py-3">
            {filters.map(filtre => {
                if(filtre.type === 'text') {
                    return (
                        <Input
                            key={filtre.name}
                            placeholder={filtre.placeholder ?? filtre.label}
                            defaultValue={queryParams[filtre.name] ?? ''}
                            className="w-72 shrink-0"
                            onChange={e => {
                                const valeur = e.target.value

                                differer(() => navigate({ [filtre.name]: valeur || null, page: '1' }))
                            }}
                        />
                    )
                }

                if(filtre.type === 'select') {
                    return (
                        <Select
                            key={filtre.name}
                            defaultValue={queryParams[filtre.name] ?? 'all'}
                            items={{ all: filtre.label, ...Object.fromEntries((filtre.options ?? []).map(o => [o.value, o.label])) }} /*
                                - Sans 'items', le déclencheur de base-ui affiche la valeur brute : un filtre rechargé depuis l'URL montrait 'BLOQUE' au lieu de 'Bloqué'.
                            */
                            onValueChange={v => navigate({ [filtre.name]: v === 'all' ? null : v, page: '1' })}
                        >
                            <SelectTrigger className="w-45 shrink-0">
                                <SelectValue placeholder={filtre.label} />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">{filtre.label}</SelectItem>
                                {filtre.options?.map(option => (
                                    <SelectItem key={option.value} value={option.value}>{option.label}</SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    )
                }

                return (
                    <div key={filtre.name} className="flex shrink-0 items-center gap-1.5">
                        <Input
                            type="date"
                            defaultValue={queryParams[`${filtre.name}_debut`] ?? ''}
                            className="w-40"
                            onChange={e => differer(() => navigate({ [`${filtre.name}_debut`]: e.target.value || null, page: '1' }), 0)} // Pas de délai sur un sélecteur de date
                        />
                        <span className="text-sm text-muted-foreground">→</span>
                        <Input
                            type="date"
                            defaultValue={queryParams[`${filtre.name}_fin`] ?? ''}
                            className="w-40"
                            onChange={e => differer(() => navigate({ [`${filtre.name}_fin`]: e.target.value || null, page: '1' }), 0)}
                        />
                    </div>
                )
            })}
        </div>
    )
}
