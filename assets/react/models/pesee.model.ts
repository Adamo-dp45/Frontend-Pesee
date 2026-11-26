/* La forme d'une pesée telle que l'API la renvoie sur '/api/operations'. */

export type StatutReglement = 'NON_PAYE' | 'PARTIEL' | 'SOLDE' | 'RETENU'

export interface Pesee {
    id: number
    /* CE QUE L'API AUTORISE ENCORE À ÉCRIRE sur cette pesée : le prix au kilo se ferme au premier
       règlement de la récolte, le transport au premier règlement du trajet. Les deux se ferment
       indépendamment, d'où deux champs. C'est l'API qui tranche — elle connaît le déjà versé et le
       déjà engagé — et un test recopié ici ouvrirait un formulaire qui échouerait. */
    prixModifiable?: boolean
    transportModifiable?: boolean
    numticket: string | null
    /* Le compteur du poste : une pesée en cours n'a pas encore de ticket, mais elle a ce numéro. */
    codepesee: string | null
    peseeAt1: string
    peseeAt2: string | null
    statut: 'EN_COURS' | 'TERMINEE'
    site: { id: number; libellesite: string } | null
    produit: { id: number; libelle: string } | null
    /* Le planteur imbriqué porte de quoi décider d'un versement sans ouvrir sa fiche : son numéro,
       son réseau, et le motif qui l'empêche d'être payé — tous calculés par l'API. */
    fournisseur: {
        id: number
        nomComplet: string
        contact1: string | null
        reseau: string | null
        motifNonPayable: string | null
    } | null
    immatriculation: string | null
    chauffeur: string | null
    client: string | null
    /* Le numéro de la pesée CHEZ LE POSTE, renvoyé tel quel dans l'accusé de synchronisation.
       Une chaîne et non un entier : c'est la clé de rapprochement, et la reformater la casserait. */
    refDesktop: string | null
    /* LES CHAMPS LIBRES de l'écran de pesage : du texte tapé au poste, sans règle métier
       derrière. Ce sont eux que le bilan propose en listes déroulantes, et ces listes ne
       contiennent que ce qui a déjà été saisi quelque part. */
    mouvement: string | null
    destination: string | null
    provenance: string | null
    transporteur: string | null
    remorque: string | null
    peseur: string | null
    contactPl: string | null
    conteneur: string | null
    plomb: string | null
    poids1: number | null
    poids2: number | null
    /* Le poids du chargement AVANT tare, quand le poste le distingue du net. Il reste nul tant que
       le camion n'est pas ressorti, comme 'poids2' : c'est le panneau PESEE EN ATTENTE. */
    poidsbrut: number | null
    poidsnet: number | null
    prixunitaire: number | null
    /* D'où vient ce prix, déjà traduit par l'API : « Tarif du planteur », « Tarif de sa catégorie »… */
    origineTarifLibelle: string | null
    /* Comment le transport a été calculé : « Forfait », « 15 F le kilo », « de 20 à 50 km (35 km) ». */
    explicationTransport: string | null
    /* Pourquoi il est resté à zéro alors qu'un barème existe, ou null. */
    montantdu: number | null
    /* Le transport payé EN PLUS de la récolte, aux planteurs qui la livrent eux-mêmes. 'montantdu'
       reste la valeur de la récolte seule : les deux ne s'additionnent que dans le payable. */
    prixtransport: number | null
    montanttransport: number | null
    /* Ce qui part sur l'épargne du planteur, et le taux au kilo qui l'a produit. Nuls tant que la
       pesée n'a pas été arbitrée ; zéro quand elle l'a été sans prélèvement. */
    retenue: number | null
    tauxRetenue: number | null
    /* DEUX PARTS PARTOUT, depuis qu'on règle la récolte et le transport séparément, chacun en
       plusieurs fois. Les totaux restent à côté, pour les écrans qui n'ont pas à ventiler.
       Tout est calculé par l'API : elle seule connaît la retenue, le déjà versé et le déjà
       engagé, et un calcul fait ici afficherait un chiffre qu'elle refuserait. */
    payableproduit: number | null
    payabletransport: number | null
    /* Ce qu'on remettra vraiment au planteur au guichet : la récolte, plus le transport, moins la
       retenue. C'est LUI qui borne un versement — 'montantdu' reste ce que vaut la récolte seule. */
    montantpayable: number | null
    /* Le seul montant CONFIRMÉ par la passerelle. Tant qu'un versement est en vol, il ne bouge pas. */
    montantpaye: number | null
    montantpayeproduit: number | null
    montantpayetransport: number | null
    /* La créance du planteur : le payable moins ce qui lui a déjà été versé. */
    resteapayer: number | null
    resteapayerproduit: number | null
    resteapayertransport: number | null
    /* Ce qui a quitté la caisse sans réponse de la passerelle, et 'resteaengager' ce que l'API
       acceptera encore. Sans ces deux-là, une pesée qu'on vient de payer affiche le même reste
       qu'avant le versement, et on la repaie. */
    montantenvol: number | null
    montantenvolproduit: number | null
    montantenvoltransport: number | null
    resteaengager: number | null
    resteaengagerproduit: number | null
    resteaengagertransport: number | null
    statutReglement: StatutReglement | null
    /* Ce qui empêche de verser sur CETTE pesée, planteur compris : produit jamais tarifé, pesée déjà
       soldée, camion encore sur le pont. Calculé par l'API, qui refusera le versement pour la même
       raison — l'écran ne redécide rien, il dit à l'avance ce que le serveur répondrait. */
    motifNonPayable: string | null
    /* Et le motif DE CHAQUE PART : une récolte sans prix n'empêche plus de payer le transport, donc
       l'écran de versement doit pouvoir ouvrir une part et fermer l'autre, chacune avec sa raison. */
    motifNonPayableProduit: string | null
    motifNonPayableTransport: string | null
    /* QUAND LE POSTE L'A ENVOYÉE, et c'est autre chose que la date de pesée : une barrière coupée
       du réseau remonte ses pesées des heures plus tard, parfois le lendemain. Nulle pour une
       pesée saisie sur le web. */
    syncAt: string | null
    createdAt: string
    /* LES LIBELLÉS VIENNENT DE L'API, qui porte déjà la traduction de chaque état. Un
       dictionnaire recopié ici serait un second énoncé de la même règle, et le jour où un
       état changerait de nom, l'un des deux le dirait encore à l'ancienne. */
    statutLibelle: string
    statutReglementLibelle: string
}
