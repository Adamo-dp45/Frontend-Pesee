/*
    - L'arbre du bilan groupé, tel que 'GroupementPesees' le compose côté Symfony : les mois, leurs
      planteurs, et les pesées de chacun.

    - LES TOTAUX ARRIVENT CALCULÉS, ils ne se refont pas ici. Ils portent sur tout le résultat
      filtré, repaginé par le contrôleur ; les recomposer en additionnant ce qui est affiché
      donnerait le même chiffre faux que l'API rend quand on lit une page pour un tout.

    - UNE PESÉE N'Y PORTE QUE SES ONZE CHAMPS UTILES, pas les quarante de '/api/operations' : c'est
      ce qui permet à trois mille d'entre elles de tenir dans un attribut HTML.
*/

export interface PeseeGroupee {
    id: number
    /* Composée par le routeur Symfony : aucun chemin ne se fabrique ici. */
    url: string
    /* Nulle tant que le camion n'est pas ressorti — c'est alors 'encours' qui le dit. */
    date: string | null
    ticket: string | null
    encours: boolean
    site: string | null
    produit: string | null
    net: number
    recolte: number
    transport: number
    /* Les deux parts additionnées, telles que l'API les calcule : retenue et versements compris. */
    reste: number
}

/** Les totaux que porte un niveau de l'arbre, replié comme déplié. */
interface Totaux {
    nb: number
    net: number
    recolte: number
    transport: number
    reste: number
}

export interface PlanteurGroupe extends Totaux {
    /* L'identifiant du planteur, ou 'sans' : deux homonymes restent deux planteurs. */
    cle: string
    nom: string
    pesees: PeseeGroupee[]
}

export interface MoisGroupe extends Totaux {
    cle: string
    libelle: string
    planteurs: PlanteurGroupe[]
}

export interface GroupeBilan {
    mois: MoisGroupe[]
    /* Ce que le filtre ramène VRAIMENT, tel que l'API l'annonce. */
    total: number
    /* Ce qui a pu être lu et groupé. L'écart avec 'total' EST la troncature, et l'écran le dit. */
    groupees: number
    tronque: boolean
}
