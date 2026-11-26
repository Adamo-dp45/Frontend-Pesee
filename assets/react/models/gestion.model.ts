/* Les ressources de gestion, telles que l'API les renvoie. */

export type Statut = 'ACTIF' | 'SUSPENDU'
export type StatutSite = 'ACTIF' | 'BLOQUE'
export type ReseauMobile = 'ORANGE' | 'MTN' | 'MOOV' | 'WAVE'

/* Les deux natures d'argent : les espèces du tiroir et le flotte mobile money. Elles ne se
   convertissent pas l'une en l'autre, et chacune tient sa propre chaîne de grand livre. */
/* 'BANCAIRE' n'existe qu'au niveau de l'ENTREPRISE : un pont bascule ne tient pas de carnet de
   chèques. Le type ne sait pas l'exprimer — c'est 'TypeCaisse::celles()' qui le tient, côté API. */
export type TypeCaisse = 'PHYSIQUE' | 'NUMERIQUE' | 'BANCAIRE'

/* Les relations arrivent imbriquées, réduites aux champs utiles à l'affichage. */
export interface SiteBref {
    id: number
    code: string
    libellesite: string
}

/* Compteur calculé en SQL par l'API : la liste ne reçoit jamais la collection, seulement son total. */
interface AvecPesees {
    peseesCount: number
}

export interface UserBref {
    id: number
    nomComplet: string
    email?: string
}

/* Les deux façons de facturer un trajet. L'API rend aussi le libellé, déjà traduit. */
export type ModeTransport = 'AU_KILO' | 'FORFAIT'

/*
    - Un barème de transport. Les BORNES sont descriptives : elles disent pour quel kilométrage ce
      tarif a été pensé, et c'est ce qui distingue deux forfaits de même montant. Aucun calcul ne
      les lit — un barème par tranches allait autrefois chercher la distance du planteur, et c'est
      exactement ce qu'on a retiré.
*/
export interface BaremeTransport {
    id: number
    libelle: string
    mode: ModeTransport
    modeLibelle: string | null
    /* Mode « au kilo » seulement, nul ailleurs. */
    prixAuKilo: number | null
    /* Mode « forfait » seulement, nul ailleurs. */
    montant: number | null
    /* Les deux bornes sont facultatives, et les quatre combinaisons ont un sens. */
    kmMin: number | null
    kmMax: number | null
    createdAt: string | null
}

/* Réduit à ce que la fiche d'un planteur affiche de son barème. */
export interface BaremeBref {
    id: number
    libelle: string
    createdAt: string | null
}

/*
    - Une classe de planteurs. La grille de tarifs arrive AUSSI sur la liste — l'écran des tarifs
      montre celle de chaque catégorie, et elles se comptent sur les doigts d'une main — mais elle
      n'est pas déclarée ici : seul le gabarit Twig la lit, aucune table React ne l'affiche.
*/
export interface CategorieFournisseur {
    id: number
    libelle: string
    description: string | null
    planteursCount: number
    /* Ce qu'elle paie pour le trajet de ses planteurs qui n'ont pas de barème propre. */
    baremeTransport: BaremeBref | null
    createdAt: string | null
}

/* Réduite à ce que la liste et le formulaire du planteur affichent. */
export interface CategorieBref {
    id: number
    libelle: string
    createdAt: string | null
}

export interface Produit extends AvecPesees {
    id: number
    codeproduit: string | null
    libelle: string
    prix: number
    actif: boolean
    /* Quand le prix a bougé pour la dernière fois. 'updatedAt' ne repond pas : il bouge aussi sur un libellé. */
    prixModifieAt: string | null
    createdAt: string | null
}

export interface Fournisseur extends AvecPesees {
    id: number
    codefournisseur: string | null
    nom: string
    prenom: string | null
    nomComplet: string
    /* Le nom suivi de son code, tel que l'API l'assemble : c'est ce qui remplit les listes
       déroulantes, où deux homonymes sans code seraient indiscernables. */
    nomAvecCode: string
    contact1: string | null
    contact2: string | null
    reseau: ReseauMobile | null
    /* Son barème de transport, ou null : on ne paie pas de trajet à la plupart des planteurs. */
    baremeTransport: BaremeBref | null
    statut: Statut
    site: SiteBref | null
    /* Nulle pour la quasi-totalité des planteurs : ils sont payés au prix du produit. */
    categorie: CategorieBref | null
    /* Ce que l'entreprise lui doit. Zéro quand il n'a jamais épargné : l'absence de compte se lit comme un solde nul. */
    soldeEpargne: number
    /* Pourquoi ses pesées ne peuvent pas être réglées, ou null. */
    motifBloquant: string | null
    /* Renseigné quand le planteur ne peut pas être payé : numéro absent, réseau inconnu… */
    motifNonPayable: string | null
    /* Le barème qui s'applique VRAIMENT, celui de sa catégorie compris. 'baremeTransport' ne porte que le sien. */
    transportApplique: string | null
    createdAt: string | null
}

export interface Site extends AvecPesees {
    id: number
    code: string
    libellesite: string
    localite: string | null
    entreprise: { id: number; nom: string } | null
    operateur: UserBref | null
    /* Les deux caisses du poste. 'solde' en est le cumul : il se lit, il ne se dépense pas — un
       versement va chercher celle de son mode de règlement. */
    soldePhysique: number
    soldeNumerique: number
    solde: number
    statut: StatutSite
    /* Le libellé du statut vient de l'API : les deux écrans ne peuvent pas diverger. */
    statutLibelle: string
    createdAt: string | null
}

export interface Utilisateur {
    id: number
    email: string
    roles: string[]
    nom: string
    prenom: string | null
    nomComplet: string
    telephone: string | null
    statut: Statut
    /* Le compte qui a inscrit l'entreprise : ni suspendable ni supprimable par un pair. */
    fondateur: boolean
    entreprise: { id: number; nom: string; codeentreprise?: string } | null
    sitesGeres: string[]
    /* Libellés calculés par l'API : le dictionnaire des rôles et des statuts n'existe qu'à un seul endroit. */
    roleLibelle: string
    statutLibelle: string
    createdAt: string | null
}

export interface Entreprise {
    id: number
    nom: string
    codeentreprise: string
    adresse: string | null
    contact1: string | null
    contact2: string | null
    email: string | null
    soldePhysique: number
    soldeNumerique: number
    /* La banque, qui n'existe qu'ici : 'solde' cumule les TROIS, et le détail doit suivre sous
       peine d'afficher un total qui n'est plus la somme de ses parts. */
    soldeBancaire: number
    solde: number
    statut: 'ACTIVE' | 'DESACTIVEE'
    /* Compteurs calculés en SQL par l'API : la liste ne reçoit jamais les collections. */
    sitesCount: number
    comptesCount: number
    createdAt: string | null
}

export type StatutPaiement = 'EN_ATTENTE' | 'ENVOYE' | 'REUSSI' | 'ECHOUE' | 'ANNULE'

/* Espèces ou mobile money. Le mode décide de la caisse qui se vide, de la nécessité d'un numéro,
   et du moment où le versement est confirmé : les espèces le sont d'emblée. */
export type ModeReglement = 'ESPECES' | 'MOBILE_MONEY' | 'CHEQUE'

export interface Paiement {
    id: number
    reference: string
    /* LE TOTAL, et sa ventilation. Un versement reste un mouvement d'argent, donc un montant :
       la caisse, la passerelle et le grand livre ne voient que lui. Les deux parts disent ce
       qu'il a réglé — la récolte, le transport, ou les deux d'un même geste. */
    montant: number
    montantproduit: number
    montanttransport: number
    statut: StatutPaiement
    /* Traduit par l'API, comme le mode : l'écran n'a pas à tenir un second dictionnaire des états. */
    statutLibelle: string
    modeReglement: ModeReglement
    modeReglementLibelle: string
    /* Nuls pour un règlement en espèces : des billets ne vont à aucun numéro. */
    numeroDestinataire: string | null
    reseau: ReseauMobile | null
    /* Le numéro du chèque, pour ce mode seulement : c'est la seule référence qui permette le
       rapprochement avec le relevé bancaire. */
    numeroCheque: string | null
    messageErreur: string | null
    confirmeAt: string | null
    createdAt: string
    site: SiteBref | null
    fournisseur: { id: number; nomComplet: string } | null
    /* NUL POUR UN RETRAIT D'ÉPARGNE : depuis le retrait, un versement n'est plus forcément
       adossé à une pesée. L'écran doit le dire, sinon la ligne a l'air orpheline. */
    operation: { id: number; numticket: string | null } | null
    /* LA RÉFÉRENCE CHEZ LA PASSERELLE, et non la nôtre : c'est elle qu'on lui donne quand un
       versement reste en vol et qu'il faut lui demander ce qu'il est devenu. Nulle pour des
       espèces ou un chèque, qui ne passent par aucune passerelle. */
    gatewayTransactionId: string | null
    /* Qui a engagé l'argent. Nul quand c'est un automatisme : la réconciliation, ou le
       remboursement d'un versement échoué. */
    initiePar: UserBref | null
    /* Le justificatif, quand il y en a un. Joint AU MOMENT du versement et jamais après : ce que
       la ligne en publie ne sert donc qu'à le relire. 'chemin' n'y est pas, et c'est voulu — le
       nom sur le disque est la seconde barrière du stockage et ne sort jamais de l'API. */
    pieceJointe: PieceJointeBref | null
}

/*
    - Ce qu'une ligne d'argent publie de sa pièce : de quoi la NOMMER à l'écran, pas de quoi
      l'ouvrir. Le fichier se demande au web, qui va le chercher avec son jeton — un lien direct
      vers l'API arriverait sans rien.
*/
export interface PieceJointeBref {
    id: number
    /* Le nom envoyé par l'utilisateur. Il ne sert qu'à réafficher, jamais à ouvrir quoi que ce soit. */
    nomOrigine: string | null
    typeMime: string | null
    taille: number
    /* Le numéro de pièce COMPTABLE, celui du classeur — à ne pas confondre avec 'Paiement.reference',
       qui vient de la passerelle et sert de clé d'idempotence au webhook. */
    reference: string | null
    libelle: string | null
}

export type StatutDemande = 'EN_ATTENTE' | 'APPROUVEE' | 'REJETEE' | 'ANNULEE'

/*
    - La demande de mise en compte. Pas de « taux accordé » en face du taux demandé : contrairement
      à une demande de solde, l'administrateur ouvre au taux réclamé ou refuse — le chiffre vient du
      planteur, pas de lui.
*/
export interface DemandePrelevement {
    id: number
    /* En francs PAR KILO : sur une pesée de 500 kg, un taux de 20 met 10 000 F de côté. */
    tauxDemande: number
    /* Le produit sur lequel porte le prélèvement. C'est son prix au kilo qui borne le taux : un
       planteur peut avoir plusieurs prélèvements, un par culture, à des taux différents. */
    produit: { id: number; libelle: string; prix: number } | null
    motif: string | null
    motifRejet: string | null
    statut: StatutDemande
    fournisseur: { id: number; nomComplet: string; soldeEpargne: number } | null
    site: SiteBref | null
    demandePar: UserBref | null
    traitePar: UserBref | null
    traiteAt: string | null
    createdAt: string
    /* Le libellé du statut vient de l'API : les deux écrans ne peuvent pas diverger. */
    statutLibelle: string
    /* La demande écrite du planteur, quand elle a été numérisée. Jointe à la création ou à la
       correction : une demande, elle, se corrige tant qu'elle attend. */
    pieceJointe: PieceJointeBref | null
}

/*
    - La demande de retrait d'épargne. Elle a un état de plus que les autres, et il n'est pas dans
      'statut' : une demande ACCORDÉE n'est pas finie, elle attend le guichet. C'est
      'attenteDeVersement' qui le dit, et c'est la file de travail de l'opérateur.
*/
export interface DemandeRetrait {
    id: number
    montantDemande: number
    /* Renseigné à l'accord seulement. Il peut être inférieur au demandé, jamais supérieur. */
    montantAccorde: number | null
    motif: string | null
    motifRejet: string | null
    statut: StatutDemande
    /* L'épargne du planteur vient avec la demande : un montant réclamé ne se juge pas seul. Le
       numéro et le réseau servent à pré-remplir le versement mobile au guichet. */
    fournisseur: { id: number; nomComplet: string; soldeEpargne: number; contact1: string | null; reseau: string | null; motifNonPayable: string | null } | null
    site: SiteBref | null
    demandePar: UserBref | null
    traitePar: UserBref | null
    traiteAt: string | null
    /* Accordée mais pas encore servie. Le nom vient du sérialiseur, qui n'accepte un groupe que
       sur un getter — d'où 'getAttenteDeVersement()' côté API et non 'attendLeVersement()'. */
    attenteDeVersement: boolean
    /* Le versement qui l'a servie, ou null tant qu'elle attend le guichet. C'est lui qui
       distingue une demande accordée d'une demande servie : le statut reste 'APPROUVEE' dans
       les deux cas, parce que l'accord, lui, n'a pas changé. */
    paiement: { createdAt: string } | null
    createdAt: string
    /* La demande écrite du planteur. C'est elle qu'on relit avant d'accorder un retrait. */
    pieceJointe: PieceJointeBref | null
}

export interface DemandeSolde {
    id: number
    montantDemande: number
    montantAccorde: number | null
    motif: string | null
    motifRejet: string | null
    /* La caisse réclamée : être à court de billets pendant que le flotte déborde est courant. */
    caisse: TypeCaisse
    caisseLibelle: string
    statut: StatutDemande
    site: SiteBref | null
    demandePar: UserBref | null
    traitePar: UserBref | null
    traiteAt: string | null
    createdAt: string
    /* Le libellé du statut vient de l'API : les deux écrans ne peuvent pas diverger. */
    statutLibelle: string
    /* Le bordereau qui motive la demande : l'état de caisse du poste, le décompte des billets. */
    pieceJointe: PieceJointeBref | null
}

export type SensMouvement = 'CREDIT' | 'DEBIT'

export interface MouvementCaisse {
    id: number
    compte: 'ENTREPRISE' | 'SITE'
    /* 'compte' dit de qui est la caisse, 'caisse' laquelle de ses deux : les deux ensemble
       désignent un solde, et un seul. Sans quoi deux chaînes entrelacées paraissent rompues. */
    caisse: TypeCaisse
    caisseLibelle: string
    sens: SensMouvement
    sensLibelle: string
    type: string
    /* TRADUIT PAR L'API. La table en tenait sa propre version : deux énoncés de la même liste,
       dont l'un ne connaîtrait pas la prochaine nature de mouvement et afficherait sa constante
       brute — sans que rien ne casse, donc sans que personne ne le voie. */
    typeLibelle: string
    montant: number
    soldeAvant: number
    soldeApres: number
    motif: string | null
    site: SiteBref | null
    effectuePar: UserBref | null
    /* CE QUI A CAUSÉ L'ÉCRITURE, quand elle vient d'un versement ou d'une demande de solde
       accordée. Nuls pour une recharge, qui ne tient à rien d'autre. C'est par eux qu'on
       remonte d'une sortie de caisse à ce qui l'a décidée. */
    paiement: { id: number; reference: string; montant: number } | null
    demandeSolde: { id: number } | null
    createdAt: string
    /* Le bordereau de l'écriture : le reçu d'un dépôt pour une recharge, la décharge signée par
       l'opérateur pour une dotation. Sur une dotation c'est l'écriture d'ENTRÉE qui le porte,
       celle du poste — la seule des deux que l'opérateur puisse lire. */
    pieceJointe: PieceJointeBref | null
}

/*
    - Un lot d'envoi reçu d'un poste de pesée. 'erreurs' porte le détail de ce qui a été refusé :
      c'est la seule chose qu'on vient chercher dans le journal.
*/
export interface SynchronisationLot {
    id: number
    site: SiteBref | null
    nbRecus: number
    nbCrees: number
    nbModifiees: number
    nbErreurs: number
    erreurs: { id: string | null; message: string }[] | null
    ip: string | null
    dureeMs: number | null
    createdAt: string
}

/*
    - Une ligne du journal des décisions. 'libelle' est une PHRASE composée au moment du geste, et non
      un gabarit rejoué à l'affichage : elle reste lisible même si le produit qu'elle nomme a été
      renommé ou purgé depuis. C'est tout l'intérêt d'un journal.
    - 'cibleType' et 'cibleId' ne sont pas une relation : ils survivent volontairement à la
      disparition de ce qu'ils désignent.
*/
export interface Activite {
    id: number
    type: string
    typeLibelle: string | null
    libelle: string
    cibleType: string | null
    cibleId: number | null
    auteurNom: string | null
    createdAt: string
}

/*
    - Une ligne de la corbeille. Ce n'est pas l'entité supprimée : c'est ce qu'il faut savoir pour
      décider de son sort. Les deux motifs disent POURQUOI un geste est impossible — un bouton grisé
      sans explication n'aide personne.
*/
export interface ElementCorbeille {
    type: string
    typeLibelle: string
    id: number
    libelle: string
    contexte: string | null
    entreprise: string | null
    entrepriseId: number | null
    supprimeLe: string | null
    supprimePar: string | null
    peseesCount: number
    purgeable: boolean
    motifNonPurgeable: string | null
    restaurable: boolean
    motifNonRestaurable: string | null
}
