# Webpesee — le web

> Ce fichier est fait pour qu'on s'y retrouve après six mois d'absence. **Les règles métier ne sont
> pas ici** : elles vivent toutes dans `Backend-Webpesee-V2`, dont le README est le document de
> référence. Celui-ci ne parle que de l'affichage et de ses pièges.

---

## 1. Ce que cette application est — et n'est pas

Une application Symfony qui **consomme l'API** et n'a aucune base de données à elle. Elle
s'authentifie en JWT, garde la charge utile de `/api/me` en session, et **ne décide rien**.

La règle tient en une phrase : **quand un écran doit savoir s'il peut proposer un bouton, l'API le
lui a déjà dit.**

- Les droits arrivent à plat dans `/api/me` (`SITE_VOIR`, `PAIEMENT_PAYER`…). `AccesVoter` ne fait
  qu'un `in_array` dessus — il ne tient aucune table.
- Les verdicts par ligne arrivent avec la ligne : `motifNonPayable` sur une pesée,
  `droitsSurCeCompte` et `motifNonGerable` sur un compte.
- Un motif affiché est **mot pour mot** celui que l'API renverrait en refusant. L'écran annonce la
  réponse du serveur, il ne la paraphrase pas.

Ce dépôt a tenu trois copies de règles de l'API — la table des droits, la hiérarchie des comptes,
les libellés de rôle. Elles avaient commencé à diverger en silence : un bouton absent ne lève
aucune erreur. Elles ont toutes été supprimées. **Ne pas les réintroduire.**

---

## 2. Comment c'est assemblé

```
Twig                 toute la mise en page, les formulaires, les fiches
React (îlots)        seulement les TABLES : tri, filtres, pagination côté serveur
JavaScript maison    assets/modules/*.js — pas de Stimulus pour notre code
Tailwind 4           + des composants shadcn portés en Twig (templates/components/)
```

Les îlots React sont montés par Symfony UX :

```twig
<div {{ react_component('Caisse/TableAPayer', { items, meta, queryParams, sortMeta }) }}></div>
```

⚠ `react_component()` rend des **attributs**, pas une balise. Il va donc **dans** un `<div>`, pas à
la place.

### Le JavaScript

Pas de contrôleur Stimulus pour le code applicatif : un module par sujet dans `assets/modules/`,
branché dans `app.js`. Et `app.js` sépare deux familles, pour une raison qui coûte cher à
redécouvrir :

```js
/* UNE SEULE FOIS pour la session — écouteurs sur 'document' ou 'window', qui survivent à Turbo */
initConfirmation()
initDropdowns()
initSidebarResize()

/* À CHAQUE PAGE — éléments du corps, que Turbo remplace à chaque visite */
document.addEventListener('turbo:load', () => { initTheme(); initSidebar(); … })
```

Reposer un écouteur de `document` à chaque `turbo:load` **l'empile** : au troisième écran visité, un
clic est traité trois fois. Mesuré, puis corrigé. Le corollaire : un écouteur posé une fois ne doit
retenir **aucun élément** — il retrouve ce dont il a besoin au moment du geste, car les nœuds de la
page précédente sont détachés.

---

## 3. La forme d'un écran de liste

Tous les écrans de liste se ressemblent, et c'est voulu.

```php
private const TRIS = ['createdAt', 'montant'];              // liste blanche
private const FILTRES = ['statut' => 'statut', 'site' => 'site'];  // clé du form => filtre de l'API

$donnees = $this->table->handleIndex('/api/…', $request->query->all(), self::FILTRES, self::TRIS);
```

- **La liste blanche des tris n'est pas du zèle** : un tri inconnu fait répondre l'API en erreur,
  ou pire, est ignoré en laissant croire au classement demandé.
- `handleIndex()` rend `items / meta / queryParams / sortMeta`, qu'on passe tels quels au composant.
- Les filtres déclarés en PHP et ceux déclarés dans le `.tsx` **doivent porter les mêmes noms**.
- Chaque ligne est enrichie par le contrôleur avec ses URL et ses booléens d'action. Le droit et
  l'état sont **deux conditions distinctes** : `'traitable' => $enAttente && $traiteur`.

**La période ne se relaie pas, elle se TRADUIT.** Le composant écrit `periode_debut` et
`periode_fin` dans l'URL ; l'API attend `champ[after]` et `champ[before]`. Les deux vocabulaires ne
se rencontrent nulle part, et la liste blanche ne sait que recopier une clé sur une autre : la
période passe donc par `bornesDePeriode()` et arrive en filtre **fixe**, fusionné après elle.

```php
$donnees = $this->table->handleRelated(
    '/api/activites', $request->query->all(),
    $this->bornesDePeriode($request, 'createdAt'),   // le champ dépend de l'écran
    self::FILTRES, self::TRIS
);
```

⚠ **La borne haute couvre la journée entière** (`… 23:59:59`), et c'est toute la raison d'être de
la méthode. Sans l'heure, « au 24/11 » s'arrête à minuit : la liste s'arrête la veille, et rien ne
le dit — on croit à un trou dans les données. Le champ est un paramètre parce que les écrans ne
datent pas la même chose : une pesée par sa sortie du pont (`peseeAt2`), un geste du journal ou un
envoi de poste par leur création. Trois écrans écrivaient sinon trois fois les mêmes six lignes, et
la troisième aurait fini par oublier les secondes.

`GestionController` porte les outils communs : `options()` (rend `id => libellé`), `jetonValide()`,
`bornesDePeriode()`, `EN_ERREUR` (422 pour qu'un formulaire invalide ne soit pas servi en 200).

### Un écran qui annonce avant d'écrire

La grille de tarifs se saisit en **deux temps**, et c'est le seul écran de ce genre. Elle sert à
**deux porteurs** — une catégorie de planteurs et un planteur en propre — par le même partiel
(`partials/_grille_tarifs.html.twig`), le même écran de confirmation
(`partials/_grille_confirmation.html.twig`) et le même `GrilleTarifaireHelper` :

1. le bouton de la grille envoie un **GET** vers l'écran de confirmation — l'API recalcule tout et
   rend le bilan **plus le nombre de pesées qui seraient revalorisées**, sans rien écrire ;
2. l'écran de confirmation renvoie les mêmes cases en **POST**, qui applique et redirige.

Deux choses à retenir si on refait ce motif ailleurs :

- **L'aperçu est un GET parce qu'il ne modifie rien** — et parce qu'un POST qui rend une page au
  lieu de rediriger est avalé par Turbo : l'utilisateur reste sur l'écran de départ sans comprendre.
  Dans cette application, **un POST rend toujours une redirection**, sauf un formulaire invalide
  servi en 422.
- Les cases voyagent **dans l'URL**, pas en session : un aperçu oublié dans un onglet ne peut pas
  s'appliquer en croyant décrire la grille d'aujourd'hui, puisque c'est le POST qui écrit et que
  l'API le juge sur les valeurs qu'il porte.

**Un barème ne porte plus de collection.** Il tenait une suite de tranches ajoutées dans la page
par `modules/collection.js`, qui recopiait le prototype rendu par Symfony ; depuis qu'une tranche
est un barème à elle seule, le module n'avait plus d'appelant et il est parti avec elles. Le
formulaire tient en six champs, et c'est **le mode qui décide de ce qu'on voit** : le prix au kilo
ou le forfait, jamais les deux, et les bornes en kilomètres au seul forfait. Ils étaient montrés
ensemble, au motif qu'on ne cache pas une règle derrière un affichage conditionnel — l'intention
était bonne, le résultat non : on remplissait le mauvais champ et c'est l'API qui le disait, après
coup. Le serveur reste la garde, l'écran ne propose plus que ce qui a un sens. Les blocs sont
rangés par `modules/mode_reglement.js`, le même qu'au guichet : son attribut parle de règlement et
désigne en réalité « le champ qui décide des autres ».

Pourquoi tout ce détour pour un formulaire : chaque case écrite revalorise des pesées, et une pesée
qui acquiert une valeur voit sa retenue d'épargne **figée pour toujours**. Il n'y a pas de bouton
« annuler » derrière.

**Ce que la grille affiche sous une case vide n'est pas le prix du produit**, mais ce que vider la
case donnerait vraiment : pour une catégorie les deux coïncident, pour un planteur c'est le tarif
de **sa** catégorie. Ce chiffre vient de `GET /api/fournisseurs/{id}/tarifs` — la fiche du planteur
ne porte que ses tarifs propres, et aucun écran ne peut deviner le reste.

### Le tableau de bord

L'écran d'accueil, et **un seul appel** : `/api/stats/tableau-de-bord` rend tout. Sur une connexion
de terrain, six requêtes pour peupler une page se paient cash.

Il tient en **deux rangées de tuiles, qui ne répondent pas à la même question** :

| | Ce qu'elle dit |
|---|---|
| Première rangée | Ce qui a été pesé **sur la période** et ce que ça vaut : tonnage, récolte, transport, mise en compte |
| Seconde rangée | Où en est **l'argent** : reste sur la période, créance totale, disponible aux guichets, caisses de l'entreprise |

Les mélanger, c'était l'écran d'avant : « Montant dû » et « Ma caisse » côte à côte, deux grandeurs
sans rapport que l'œil additionne.

**Le transport a sa propre tuile**, et ce n'est pas de la place perdue : il ne s'additionne nulle
part ailleurs que dans le payable. L'ajouter à la récolte gonflerait la valeur de la production et
élargirait l'assiette de l'épargne — on prélèverait sur le carburant que le planteur a avancé.

**Deux restes, nommés à part.** « Reste sur la période » s'arrête aux pesées du mois affiché ;
« Créance totale » compte toute la file du guichet, quelle que soit la date. Ils portaient le même
nom sur deux écrans et ne donnaient pas le même nombre : on croyait comparer, on comparait deux
choses. C'est la seconde qui répond à « combien doit-on, en tout ».

**« Disponible » et non le solde.** L'immobilisé est déjà sorti de la caisse sans réponse de la
passerelle ; l'afficher comme disponible annonce de l'argent qui n'est plus là, et c'est au
guichet, devant le planteur, qu'on l'apprend. L'épargne due, elle, n'en est **pas** retranchée :
les billets sont bien dans le tiroir, c'est une dette qui naît à côté, et elle a sa propre tuile.

**L'opérateur n'a pas la même page**, et le gabarit ne décide rien : l'API lui envoie `null` pour
le solde de l'entreprise et pour l'épargne due. La tuile « Caisses de l'entreprise » disparaît —
une tuile à zéro se lirait « elle n'a plus rien » — et « Disponible aux guichets » devient
« Disponible à mon guichet ».

**Trois bandes, et chacune ne paraît que si elle a quelque chose à dire** : les ponts bascules
muets depuis trois jours, les pesées dont le produit n'est pas tarifé — elles ne valent rien et ne
sortiront jamais de la file, le lien mène aux PRODUITS parce que c'est là que ça se corrige — et
les demandes en attente, détaillées par file. « 3 demandes » ne dit pas quel écran ouvrir.

### Les trois bilans

`/bilan`, `/bilan/versements`, `/bilan/caisses` : ce qui a été pesé, ce qui est sorti vers les
planteurs, ce qui a bougé en caisse. Même forme pour les trois — période dans l'URL, totaux en
tête, liste filtrable, un export Excel et une impression — et un partiel d'onglets
(`bilan/_onglets.html.twig`) qui emporte la période d'un écran à l'autre. Sans elle, on
comparerait deux périodes en croyant comparer deux chiffres.

**Le bilan des pesées, lui, n'impose AUCUNE période.** Les deux autres s'ouvrent sur le mois en
cours — on y regarde de l'argent qui a bougé, et c'est la bonne question. Sur les pesées, non : on
y cherche un ticket avant de savoir de quel mois il est, et le mois posé d'office rendait
introuvable tout ce qui tombait ailleurs. L'écran n'était pas vide, il était **incomplet**, ce qui
ne se voit pas. `Periode::libre()` lit les bornes sans en inventer, et les deux champs de dates
restent là pour resserrer. Côté API, `/stats/production` a cessé de supposer le mois en cours pour
la même raison : des cartes de totaux décrivant décembre au-dessus d'une liste qui montre tout,
c'est deux chiffres pour un même écran, dont l'un est faux sans le dire.

**Et il se lit de deux façons** (`?vue=groupe`) : à plat, ou plié par mois puis par planteur, tout
refermé au départ, chaque en-tête portant ses propres totaux. Ces totaux sont la seule difficulté
de l'écran — calculés sur les vingt-cinq lignes affichées ils seraient faux, et un planteur se
retrouverait coupé en deux d'une page à l'autre. Le contrôleur repagine donc tout le résultat
filtré, comme le font les exports (`ApiHelper::allUpTo()`, `GroupementPesees`), et **dit où il
s'est arrêté** : au-delà de trois mille pesées, une bande annonce combien le filtre en ramène
vraiment et renvoie vers l'export. Une page voyage dans un attribut HTML et vit dans la mémoire du
navigateur, là où un classeur se télécharge — d'où un plafond plus bas que celui des exports, et
jamais muet. Le tri par colonne disparaît en vue groupée : l'ordre y est imposé, et une flèche qui
ne trierait qu'à l'intérieur d'un planteur promettrait autre chose que ce qu'elle fait.

**Ce sont les SEULS écrans de leur ressource.** `/paiements` affichait la même table de versements
sans période, sans totaux et sans export : **l'adresse n'existe plus**, et il ne reste de
`PaiementController` que ce qui n'est pas une liste — engager un versement, et le reçu. Le grand
livre, lui, était affiché une seconde fois au bas de `/caisse`, lui aussi sans période ni totaux.
Deux listes de la même ressource côte à côte finissent toujours par ne plus filtrer pareil, et
celui qui lit la mauvaise n'a aucun moyen de s'en apercevoir.

**`/caisse` est devenu la trésorerie, et ne porte plus que des SOLDES** : ceux de l'entreprise, ceux
de chaque poste, l'immobilisé, l'épargne due — plus les deux gestes qui les déplacent, recharger et
doter. Un poste peut n'avoir rien reçu du mois et avoir le tiroir plein : la période ne veut rien
dire sur cet écran, et c'est pourquoi il n'en a pas.

**Doter a désormais son écran** (`/caisse/dotation`), à côté de `/caisse/recharge` : les deux gestes
d'argent sont au même endroit, et le poste est un **champ** du formulaire. Il vivait sur la fiche
d'un site, ce qui coûtait trois fiches pour doter trois postes le matin — et surtout faisait doter
**sans voir le solde de l'entreprise**, qui est pourtant ce qu'on prélève et que cette fiche ne
montre pas. Le bouton « Doter » de la trésorerie y amène avec `?site=`, le poste déjà choisi ; la
fiche d'un site garde un lien, parce que c'est là qu'on constate un tiroir vide.

> L'ancienne route postait sur `site.dotation`, **qui n'avait pas de vue** : le moindre refus de
> l'API devenait un bandeau rouge sur la fiche et la saisie était perdue. Elle a été **retirée**
> plutôt que laissée en place — une route de geste d'argent que plus aucun écran n'emprunte ne se
> vérifie plus, et finit par diverger de celle qui sert.

**La barre latérale suit ce découpage** : *Exploitation* (tableau de bord, bilan des pesées,
journal, synchronisations), *Argent* (à payer, versements, grand livre, trésorerie), *Demandes*
(solde, mises en compte, retraits) et *Référentiels*. Les demandes ont quitté le bloc de l'argent :
ce sont des décisions à prendre, pas des montants à lire, et elles en faisaient une liste de sept
où l'on cherchait. Le repère d'onglet actif du bilan des pesées est **exact** (`== 'bilan.index'`)
et non « commence par » : les trois bilans partagent le préfixe `bilan.`, et trois entrées
s'allumaient ensemble.

**Les totaux viennent de l'API, jamais des lignes affichées** : `/api/stats/production`,
`/api/stats/paiements`, `/api/stats/caisses`. Les recomposer en additionnant la page donnerait un
chiffre faux dès la cent-unième ligne, et rien ne le dirait — c'est le piège de la pagination,
appliqué aux montants.

**Un seul bouton d'impression**, et son état est valorisé. Le poste en propose deux — « Imprimer »
et « Imprimer avec gain » — et le web les avait recopiés, avec un paramètre `gain` dans l'URL. Deux
boutons voisins dont l'un est un sous-ensemble de l'autre font hésiter sans que le choix change
rien d'utile.

**Ce qu'on exporte vit dans `Domain/Export/Etat`**, pas dans `ExportService` : colonnes, unités,
extraction d'une case, et le pied du document. Le service, lui, ne sait que paginer et fabriquer un
fichier. Un quatrième état n'aura ni boucle de pagination à recopier — c'est elle qui avait déjà
tronqué un export en silence — ni gabarit à écrire.

**Le document imprimé n'est plus le classeur**, et `Domain/Export/Impression` tient la différence.
Un classeur est une grille : vingt colonnes y tiennent. Une feuille, non — chaque pesée prenait
**trois lignes physiques**, « T- » puis « 4503 », « Pont de » puis « Soubré ». Le PDF n'imprime donc
que les colonnes qu'on lit, met le reste en **ligne de détail** sous chacune, et se coupe en
**sections** quand l'état le demande. Le classeur garde tout.

| État | Ce que l'impression change |
|---|---|
| Pesées | 7 colonnes lues ; l'acheminement en ligne de détail. 21 colonnes dans le classeur |
| Versements | Une section par **mode de règlement**, avec son sous-total ; poste, pesée, numéro et pièce en détail |
| Grand livre | Une section par **compte et par caisse**, report d'ouverture, entrée et sortie en deux colonnes |

> **Le grand livre promettait une propriété qu'il ne tenait pas.** Son commentaire dit depuis
> toujours que « le solde après d'une écriture doit être le solde avant de la suivante — un relevé
> imprimé est l'endroit où un écart se voit ». Il sortait en `createdAt DESC`, **toutes caisses
> mélangées** : deux lignes qui se suivent n'étaient presque jamais du même compte, et quand elles
> l'étaient, elles étaient à l'envers. D'où `Etat::$ordre`, que le document impose à l'écran — la
> structure du document en dépend, et qui veut un autre ordre le reprend dans le tableur.

> **Entrée et sortie en deux colonnes**, et non un montant plus une colonne « Sens ». Un montant de
> mouvement est toujours positif : il fallait lire deux cases pour savoir le sens, et une colonne de
> montants tous positifs ne s'additionne pas. Une seule des deux cases est remplie ; l'autre reste
> **nulle**, parce que « 0 F » se lirait « on a fait entrer zéro franc ».

> **L'unité est dans la case**, pas seulement dans l'en-tête : alignés à droite, « 18 000 » et
> « 7 200 000 » se ressemblent trop pour qu'on devine lequel est un poids. Dans le classeur c'est un
> **format de nombre** (`#,##0" F"`) : la case contient `7200000` et affiche « 7 200 000 F », donc
> elle s'additionne encore. Du texte l'aurait tuée comme base de calcul.

### La saisie des tarifs a son écran

Ce qu'un planteur touche au kilo se décide à trois étages : son tarif propre l'emporte sur celui de
sa catégorie, qui l'emporte sur le prix du produit. **Les deux premiers se saisissaient au bas
d'une fiche** — l'un au milieu de la description d'une catégorie, l'autre entre l'épargne d'un
planteur et ses dernières pesées. Pour tarifer trois catégories il fallait savoir qu'une grille
dormait au bas de chacune, et rien dans le menu ne disait que les tarifs existaient : un
gestionnaire qui cherchait « où règle-t-on les prix » tombait sur la fiche produit, c'est-à-dire sur
le troisième étage, le seul qui ne distingue personne.

`/tarifs` réunit les trois :

| | Où ça se saisit |
|---|---|
| Prix du produit | En lecture ici, écrit sur la fiche du produit, qui porte le reste de ce qu'on en sait |
| Grille d'une catégorie | `/tarifs/categories/{id}` |
| Tarifs propres d'un planteur | `/tarifs/planteurs/{id}` |

**Les deux fiches gardent la LECTURE de leur grille**, et mènent à l'écran de saisie : c'est la
question qu'on se pose en ouvrant une catégorie ou un planteur, et le partiel
`partials/_grille_tarifs.html.twig` la rend déjà en lecture seule avec `modifiable: false`. Il n'y
a donc qu'une implémentation, pas deux.

**Le chemin d'écriture n'a pas bougé d'un pouce** : aperçu en GET, confirmation, puis POST — voir
« Un écran qui annonce avant d'écrire » plus haut. Seules les adresses de retour ont changé.

**L'écran MONTRE les tarifs en vigueur**, il ne fait pas que mener aux formulaires : une colonne
par produit pour chaque catégorie — en gras ce qui a été saisi, en gris le prix du produit qui
s'applique faute de mieux — et une ligne par tarif propre de planteur. C'est la comparaison qu'on
vient faire : ce que chaque classe touche sur la même culture, et combien de gens ont été
négociés à part. Leur NOMBRE est le signal : trente tarifs propres identiques sont une classe
qu'on n'a pas créée.

**Ce que l'écran ne recalcule pas** : ce qu'un planteur toucherait SANS son tarif propre. La
résolution à trois sauts est une règle métier ; la refaire dans un gabarit, c'est accepter
qu'elle diverge. Elle s'affiche sur sa grille, sous chaque case, où l'API la résout
(`GET /api/fournisseurs/{id}/tarifs`).

### La file du guichet

`/pesees/a-payer` : les pesées terminées et non soldées, et le geste qui les fait sortir de la
file. Écran d'ACTION, pas d'analyse — l'opérateur a le planteur devant lui.

**On verse depuis la liste.** Un clic ouvrait une autre page ; on payait, on revenait, et on avait
perdu ses filtres, sa page et sa place dans la file. La modale garde tout ça. Elle ne décide rien :
les deux restes viennent de l'API, qui seule connaît la retenue, le déjà versé et le déjà engagé —
elle BORNE les champs à ces deux chiffres et ferme le mobile money quand le planteur n'a pas de
numéro. Le menu du bouton propose chaque part séparément, **avec son montant** : un raccourci qui
ne dit pas ce qu'il sort de la caisse n'est pas un raccourci, c'est un pari.

**Elle poste et redirige**, comme tout formulaire ici : un POST qui rend une vue est avalé par
Turbo. Un refus de l'API revient donc en bandeau sur la file, pas sous le champ. C'est tenable
parce que les deux refus courants sont empêchés d'avance. Le formulaire complet reste à un clic —
il porte la caisse du poste et l'échéancier de la pesée.

**On règle aussi plusieurs pesées d'un coup**, en les cochant : au guichet le planteur se présente
avec trois tickets. **Aucun montant ne se saisit** — cocher une part veut dire la régler en entier,
et c'est l'API qui calcule ce qui reste. **On coche une PART, et non une pesée** : la case vit dans
la colonne de la récolte et dans celle du transport, et celle du bout de ligne n'est qu'un raccourci
qui prend les deux ensemble. Le planteur réclame le transport du dernier voyage, qu'il a avancé de
sa poche, et la récolte d'avant-hier, qui est pesée depuis — une part unique pour tout le lot
l'obligeait à deux versements. Trois décisions d'écran portent ce geste :

- **Un seul planteur à la fois, et le verrou se voit.** Dès qu'une ligne est cochée, les cases des
  autres planteurs se ferment et leurs lignes s'estompent (`classeLigne`). L'API refuse un lot
  mélangé ; mieux vaut l'empêcher que l'expliquer après coup. L'opacité et non la disparition : ces
  pesées restent à payer, et les masquer ferait croire que la file s'est vidée.
- **Une case fermée reste visible**, et grise. La faire disparaître laisserait croire à un défaut
  d'affichage, et la ligne perdrait sa place.
- **La sélection se vide en changeant de page**, parce qu'elle vit dans `TableAPayer` et que la
  page la remonte. C'est le bon comportement : cocher sur deux pages puis verser donnerait un total
  dont la moitié n'est plus à l'écran.

La barre qui apparaît alors dit **à qui, combien de pesées, et combien par part** — un total seul
ne répond pas à « et le carburant ? ». Elle est au-dessus du tableau et non en bas : la file se
parcourt du haut vers le bas, et une barre flottante masquerait les lignes qu'on vient de cocher.
Son total est le reste **à engager**, pas le reste à payer — voir le tableau des pièges.

**Les avertissements se posent SUR la propriété qu'ils concernent** : une icône au bout de la
colonne, la phrase au survol. Ils ont d'abord vécu dans une cellule, qu'ils élargissaient — une
phrase un peu longue poussait tout le tableau de côté — puis en bande pleine largeur sous la ligne
(`sousLigne`), où ils disaient bien la chose mais pas l'endroit : un numéro manquant se corrige sur
la fiche du planteur, une part déjà réglée ne se corrige nulle part, et c'est la colonne qui le dit
le plus vite. Les quatre messages viennent de l'API, qui refusera le versement pour exactement la
même raison — l'écran annonce ce qu'elle répondrait, il ne le paraphrase pas. Une icône n'apparaît
que s'il y a quelque chose à dire, et `grave` sépare ce qui **ferme** le versement de ce qui
explique simplement un chiffre — les mélanger ferait du rouge la couleur de l'information, et plus
personne ne le verrait. Le déclencheur est un bouton, donc l'infobulle s'ouvre aussi au clavier et
au doigt.

> `sousLigne` est resté sur `ServerDataTable` sans qu'aucun écran ne le pose. C'est la famille
> « relayé mais inatteignable » du tableau des pièges, à ceci près que celui-ci a servi : le
> prochain écran qui a une phrase à mettre en pleine largeur le trouvera prêt.

Sur téléphone la ligne devient une carte (`carte`), parce qu'une table de quinze colonnes ne se lit
pas de côté — on perd de vue à qui appartient le montant qu'on regarde. **La bande y reste**, en
toutes lettres : une infobulle au doigt se ferme dès qu'on la lit. Seuls les messages bloquants y
passent — sur un téléphone on verse, on ne vérifie pas d'où sort un prix.

**La colonne d'action ne défile pas** (`meta.classe` → `sticky right-0`). C'est le geste de
l'écran : s'il part avec le défilement dès qu'on regarde un montant, la file ne sert plus.

**Les quatre totaux suivent les filtres** et viennent de `/api/stats/a-payer`. Ils ne s'additionnent
pas entre eux : le reste est ce qu'on doit encore sortir, le déjà-versé est sorti et confirmé,
l'en-vol a quitté la caisse sans réponse de la passerelle. Le contrôleur envoie aux totaux
**exactement** les paramètres de la liste : c'est la seule façon de garantir qu'ils la décrivent.

> La colonne « Reste » et la carte « Reste à payer » disent la MÊME chose — la créance du planteur
> — pour qu'on puisse les recouper à l'œil. Ce qu'on peut encore ENGAGER est plus bas de l'en-vol,
> et seule la modale en a besoin.

### La fiche d'une pesée écrit deux chiffres

`/pesees/{id}` porte deux formulaires que rien d'autre ne porte : le **prix au kilo** de cette
pesée — la prime — et le **montant de son transport**. Ils se ressemblent et ne se mélangent pas.

- **Deux formulaires, deux routes**, parce que les deux parts se ferment indépendamment : la
  récolte peut être réglée quand le trajet ne l'est pas encore, et un seul envoi refuserait alors
  les deux.
- **C'est l'API qui ouvre**, par `prixModifiable` et `transportModifiable` posés sur la pesée. Le
  gabarit lit deux booléens ; refaire ici « a-t-on déjà versé sur cette part » en donnerait une
  seconde version, et c'est celle de l'écran qui survivrait.
- **Le motif est facultatif et part au journal.** Il se relit le jour où un autre planteur
  demandera pourquoi son voisin a touché plus — c'est la seule trace, puisque écrire un prix
  n'écrit aucun mouvement de caisse.
- Le bloc d'origine du camion s'appelle **« Acheminement »** et non « Transport » : depuis que le
  transport est aussi une ligne d'argent, deux choses sans rapport portaient le même titre sur le
  même écran.

### Le justificatif se joint au moment du geste

Une ligne d'argent porte un **justificatif** — le reçu que le planteur vient de signer, le bordereau
que la banque vient de tamponner, la décharge que l'opérateur signe en recevant sa dotation. Le
champ est **dans le formulaire qui crée la ligne**, pas sur un écran d'après : un geste en deux
temps se termine en un temps, et la pièce ne serait jamais numérisée.

Huit écrans le portent : le versement et les trois demandes (création **et** correction), la
recharge de l'entreprise, la dotation d'un poste, et les deux modales du guichet — celle d'une
pesée et celle d'un versement groupé.

> **Les modales n'ont qu'UN champ**, là où les formulaires en ont trois. Le numéro de pièce
> comptable est une notion de classeur que personne n'a au guichet, et l'intitulé se remplace par
> le nom du fichier. Deux champs de plus sur une modale qu'on remplit debout, planteur en face,
> sont deux champs qu'on saute. Elles n'ont pas non plus de `FormInterface` : c'est
> `PieceJointeService::deposer()` qui prend l'`UploadedFile` directement, et qui contrôle la taille
> et le format **sur les constantes de `Form\Champ\Justificatif`** — une seule borne, deux chemins.

> **Un versement groupé donne UNE décharge pour N pesées**, et elle se pose sur **chacune**. Le
> modèle tient une pièce par ligne d'argent sans exception : c'est ce qui permet de dire d'une
> ligne qu'elle est justifiée sans remonter à un lot. Oui, cela fait N copies du même fichier sur
> le disque ; l'accrocher à la première seulement ferait paraître les autres injustifiées, et c'est
> le genre de détail qui se découvre devant un contrôleur. L'API rend pour cela les `ids` des
> versements **réellement écrits** — une pesée réglée à l'autre guichet pendant qu'on cochait est
> écartée en silence, et sa ligne n'existe pas.

> **Pour la dotation, c'est l'écriture du POSTE qui reçoit la décharge** — l'API rend les deux
> jambes, l'entrée en tête (`id`) et la sortie de l'entreprise en contrepartie. L'opérateur lit les
> écritures de sa caisse et jamais celles de l'entreprise : la poser sur la sortie l'aurait rendue
> invisible à celui-là même qui l'a signée.

**Deux appels, et c'est volontaire.** La ligne part par son chemin habituel — celui qui tient les
règles d'argent — puis `PieceJointeService::joindre()` dépose le fichier sur la ligne qui existe.
Faire voyager le fichier avec le versement aurait obligé à ouvrir le multipart jusque dans les
processors de caisse, qu'on ne touche pas pour un besoin d'affichage.

**Les trois champs sont décrits à un seul endroit** (`Form\Champ\Justificatif`), avec les mêmes
limites que l'API — 5 Mo, PDF et images. En double, donc, et c'est le but : ici elles refusent le
fichier **avant** que la ligne n'existe. Sans elles on créerait le versement puis on échouerait à y
joindre le document, et il n'y aurait plus d'écran pour réessayer.

> **Si le dépôt échoue quand même, la ligne reste.** Le message le dit — « Demande corrigée. En
> revanche, le justificatif n'a pas pu être joint : … » — plutôt que de laisser croire le document
> attaché. Et c'est aussi pourquoi le champ est rendu **sur la modification d'une demande** : c'est
> la seule seconde chance qu'on ait aujourd'hui. Un versement n'en a pas.

**`form_start()` pose `enctype` tout seul** dès qu'un champ fichier est présent : rien à écrire, et
rien à oublier le jour où ces lignes se déplacent. Les champs sont **`mapped: false`**, sans quoi
ils partiraient dans la charge utile de la ligne — les contrôleurs envoient `$form->getData()` tel
quel à l'API.

### Relire une pièce : `/justificatifs/{id}`

**Un lien ne porte pas de jeton**, et c'est toute la raison d'être de cet écran. La pièce est servie
par l'API derrière un `Bearer` : un `<a href>` pointant droit sur elle arriverait les mains vides —
401, ou l'écran de connexion de l'API dans un nouvel onglet, sans rien qui explique pourquoi. Le web
va donc la chercher avec **son** jeton et la remet au navigateur tel quel, en relayant le
`Content-Disposition` de l'API, qui seule connaît le nom d'origine : le disque ne porte qu'un nom
aléatoire.

**Un seul chemin pour les cinq cibles.** Une pièce est une pièce, qu'elle justifie un versement, une
dotation ou une demande — c'est la LIGNE qui décide de qui la voit, pas l'écran d'où l'on vient.
`JustificatifController` ne contrôle donc **rien** : l'API répond 403 ou 404, et
`ApiExceptionSubscriber` les traduit. Cinq routes, ou un test de périmètre recopié ici, auraient fini
par diverger sur exactement cette question.

### Où la pièce se lit, et pourquoi nulle part elle ne se dépose

Une pièce se joint **au moment du geste** — le reçu signé en main, le bordereau tamponné — et jamais
après coup : un argent déjà sorti ne se justifie pas rétroactivement, et rouvrir le dépôt depuis un
écran de consultation rendrait le document d'origine indiscernable de celui qu'on aurait trouvé
ensuite. **La seule seconde chance est la correction d'une demande**, tant qu'elle attend.

Partout ailleurs, on la relit :

| Écran | Ce qu'il montre |
|---|---|
| Les cinq listes (versements, grand livre, les trois demandes) | Une colonne **Justificatif** : un lien « Voir », ou un tiret |
| La fiche d'un versement (`/paiements/{id}`) | Une carte avec le nom, la taille, le numéro de pièce |
| Les trois écrans de décision (`…/traitement`) | La même carte, entre les chiffres et le formulaire |
| Les trois écrans de correction (`…/modifier`) | La pièce en place, **au-dessus** du champ qui la remplacerait |

**Une liste ne consulte pas un dossier**, d'où la fiche d'un versement : on cherche une ligne dans
l'une, on lit l'autre. Et une **colonne**, non une entrée de menu, parce que la question qu'on pose à
une liste est « lesquels n'en ont pas » : sous « ⋯ », il aurait fallu ouvrir chaque ligne pour y
répondre. Un tiret quand il n'y en a pas, jamais un lien mort.

**« Voir », et non le nom du fichier.** Le nom ne sert à rien dans une colonne — on ne choisit pas
entre deux documents, il n'y en a qu'un par ligne — et il forçait une troncature à 176 px sur des
tables déjà larges : `Grille_Primes_Apport_Aff…` ne disait pas mieux que « Voir » ce qu'on allait
ouvrir. Il reste en **infobulle**, avec le libellé quand il y en a un. La couleur du lien
(`text-primary`) le distingue d'un texte de cellule : dans une colonne où presque tout est un tiret,
c'est elle qui montre d'un coup d'œil les lignes qui portent quelque chose.

**Dans les exports, c'est l'inverse** : `Etat::justificatif()` écrit le **numéro de pièce comptable**,
le nom du fichier à défaut, et « Oui » en dernier recours — un classeur part chez un tiers, à qui une
adresse interne ne servirait de rien, et ce qu'on y met doit permettre de RETROUVER le document dans
une armoire. La case reste **vide** quand il n'y a pas de pièce, jamais « Non » : une colonne vide se
filtre d'un clic dans un tableur.

**Trois endroits pour toute la règle**, et pas un de plus : `CelluleJustificatif` (React) pour les
colonnes, `partials/_justificatif.html.twig` pour les cartes, et `GestionController::urlJustificatif()`
pour l'adresse. Le nom de route se recopierait sinon dans huit contrôleurs, où un oubli ne lèverait
pas à la compilation — il rendrait un lien mort sur un écran, et seulement sur celui-là.

> **Sur l'écran de correction, montrer la pièce en place n'est pas décoratif** : un nouveau dépôt
> ÉCRASE le précédent sans rien demander. Sans ce bloc, on perd le document en croyant en ajouter
> un second.

> **Le grand livre affiche surtout des tirets, et c'est exact.** Seules deux natures d'écriture
> portent une pièce — la recharge et la dotation, les deux seuls gestes de caisse qui partent d'un
> formulaire. Les autres naissent d'un versement ou d'une demande, et c'est celle-là qui porte le
> papier.

### Les relevés, et ce qui les sépare des bilans

Un **bilan** répond à « montre-moi les lignes qui correspondent à ces filtres » : il se consulte, se
trie, s'exporte. Un **relevé** répond à « donne-moi un document à remettre » : il croise plusieurs
ressources, porte une position de clôture, et sa forme est figée parce qu'il sort de l'entreprise.
D'où un écran à part, `/releves` — les mettre en troisième bouton sur les bilans les aurait confondus
avec les deux exports qui y sont déjà.

**L'écran ne montre aucun chiffre**, et c'est volontaire : il ne porte que des paramètres. Un aperçu
serait un quatrième endroit où lire les mêmes montants, avec le risque habituel — deux écrans de la
même donnée finissent par ne plus filtrer pareil.

Deux documents aujourd'hui, assemblés dans `Domain/Releve/` :

| Relevé | Ce qu'il croise |
|---|---|
| **Compte d'un planteur** | Ses livraisons, ses règlements, son compte d'épargne, et sa position |
| **Activité de l'entreprise** | Achats par poste et produit, mouvements de caisse par nature, épargne, trésorerie |

**Ce n'est pas un `Etat`.** Un état décrit UNE ressource et se rend en une table ; `ExportService`
pagine, aplatit, additionne. Un relevé est composite : il lui faut des blocs les uns sous les autres,
chacun avec son arithmétique. Forcer l'un dans l'autre aurait donné un `Etat` qui n'en est pas un.
D'où `Releve` (le document), `Bloc` (une rangée de chiffres ou un tableau), et un assembleur par
relevé. Un troisième relevé est un assembleur de plus : ni gabarit à écrire, ni écriture de classeur.

> **L'épargne du planteur est optionnelle, et la case ne cache pas qu'une section** : elle ajoute la
> colonne RETENUE aux livraisons et le solde du compte en tête. Une mise en compte est de l'argent
> qu'on ne verse pas — la taire ferait passer une pesée soldée pour un impayé.

> **Un retrait d'épargne apparaît DEUX FOIS** dans le relevé d'un planteur : en Règlements, parce
> que l'argent est sorti de la caisse, et en Épargne, parce que son compte a été débité. Les deux
> sont vrais ; le document le dit en pied, et les sections ne s'additionnent jamais entre elles.

**Les pieds de document ne sont pas décoratifs.** Un relevé met côte à côte des chiffres qui ne
s'additionnent pas — un achat n'est pas une sortie de caisse tant qu'il n'est pas réglé — et c'est
la note qui l'écrit noir sur blanc. Même chose pour les soldes de caisse : `/stats/caisse` rend des
soldes **à l'instant**, jamais à une date, et le relevé le dit plutôt que de les présenter comme une
clôture de période.

> **Dans les cellules, les nombres n'ont pas d'unité** ; les tuiles et les totaux, si. Répété sur
> neuf colonnes, le « F » faisait passer chaque montant à la ligne dans le PDF — « 7 200 000 » puis
> « F » dessous — et doublait la hauteur du tableau pour une unité qui ne change jamais. Elle est
> dite une fois, en pied de document.

**Un relevé se lit, un journal se balaie**, et leur mise en forme le dit. Les états imprimés portent
un bandeau sombre en tête de colonne et une ligne grisée sur deux : c'est ce qu'il faut pour suivre
une ligne sur trois cents. Un relevé tient sur une page, et ces repères y pèsent plus que les
chiffres — il n'a donc **ni aplat de couleur, ni zébrures** : un filet sous l'en-tête, un autre
au-dessus du total, et le seul fond du document est celui des tuiles de tête.

**Le total est une LIGNE DU TABLEAU, sous ses propres colonnes**, et non une liste de paires posée à
côté. C'est la différence entre un relevé et un pense-bête : « 7 212 000 » doit tomber sous
« Récolte », sinon il faut compter les colonnes à l'œil pour savoir ce qu'il totalise. Son libellé
occupe les colonnes de gauche et dit de quoi la ligne est la somme. Ce qui ne correspond à aucune
colonne — le transport dans un tableau d'achats, les entrées et sorties qu'on n'additionne pas —
vit dans ce libellé plutôt que sous une colonne qui ne le porte pas.

**Le document se termine par une position de clôture**, une phrase qu'on peut citer : « Position au
30/11/2026 — 5 699 724 F dus · 0 F en compte ». Les tuiles de tête disent la même chose en détail ;
celle-ci est ce qu'on recopie en classant le document, et elle ne se sépare pas de sa note
(`page-break-inside: avoid`).

### « Transfert en cours », et non « en vol »

Le vocabulaire visible dit **transfert en cours** pour un versement sorti de la caisse sans réponse
de la passerelle : tuiles, en-têtes de colonne, textes de détail et totaux d'export. « En vol » était
parlant pour qui connaît le mécanisme et opaque pour tout le monde d'autre — et ces écrans sortent
sous les yeux d'un opérateur, pas d'un développeur.

**Les noms de champs n'ont pas bougé** (`enVol`, `montantenvol`, `versementsEnVol`) : ce sont des
clés de l'API, et les renommer serait un changement de contrat des deux côtés pour un mot. Le code
dit `enVol`, l'écran dit « transfert en cours », et c'est écrit ici pour qu'on ne cherche pas la
correspondance.

### Une colonne par nombre

Le bilan des pesées et les dernières pesées d'une fiche planteur groupaient leurs montants sous une
seule colonne, les écarts en lignes secondaires dessous. C'était lisible pour une ligne, illisible
pour en comparer vingt-cinq : comparer la retenue de deux pesées demandait de lire deux
paragraphes. Chaque nombre a désormais sa colonne, et le tableau défile de côté sur un petit écran.

**Un zéro n'est pas une absence.** Un transport à zéro veut dire « ce planteur n'en touche pas »,
une récolte à zéro « ce produit n'est pas tarifé » : ces cases affichent un tiret. Là où le zéro
est un résultat — une pesée soldée dont le reste est nul — il s'affiche.

---

## 4. Les pièges qui coûtent une journée

| Piège | Ce qui se passe |
|---|---|
| **Une page d'API est plafonnée, et la troncature est MUETTE** | `pagination_maximum_items_per_page: 100`. Demander `itemsPerPage=200` rend 100 lignes et un `200 OK` : au-delà du 100ᵉ planteur, les suivants manquaient à toutes les listes déroulantes. Pire, un code qui s'arrête « quand la page n'est pas pleine » compare alors le reçu au **demandé** — 100 à 500, jamais égal — et sort dès la première page : l'export du bilan rendait 100 lignes sur 238, colonnes de montants comprises. Passer par `ApiHelper::all()`, ou boucler sur `ApiHelper::PAGE_MAX` ET le total. Deux cas de test les tiennent (`ApiHelperAllTest`, `ExportPaginationTest`). |
| **Une relation n'est pas la règle** | La fiche d'un planteur porte `baremeTransport` : SON barème, pas celui qui s'applique. Un planteur réglé par sa catégorie en a un et la colonne affichait « Aucun » — l'écran annonçait un oubli là où tout était en ordre. Même piège que les tarifs : l'API expose le **résultat** de la résolution (`transportApplique`, `motifTransportIndisponible`, `GET /api/fournisseurs/{id}/tarifs`), et c'est lui qu'on lit. Refaire le second saut ici en donnerait deux versions. |
| **Un 422 n'émet PAS `turbo:load`** | Un formulaire invalide est servi en 422 : Turbo REMPLACE le corps de la page, mais n'émet que `turbo:submit-end`, `turbo:before-render` et `turbo:render` — `turbo:load` ne concerne que les VISITES. Tout module câblé sur le seul `turbo:load` meurt donc dès la première erreur de saisie, sur la page même où l'on vient de se tromper : « Ajouter une tranche » ne répondait plus, le menu latéral se figeait, et les champs du versement cessaient de suivre le mode de règlement choisi. Aucune erreur en console. `app.js` écoute les DEUX événements, avec un garde-fou sur `document.body` : sur une visite normale ils se suivent sur le même corps, et sans lui chaque écouteur serait posé deux fois. |
| **L'option « Aucun » était toujours `disabled`** | `choice_widget_collapsed` désactivait l'option vide même sur un champ FACULTATIF. Le navigateur sautait alors sur la première option valide : une catégorie créée sans regarder le champ « barème » héritait du premier barème de la liste, et tous ses planteurs avec elle. Aucune erreur : la valeur fausse est parfaitement plausible. On ne désactive l'invite que si le champ est obligatoire, et on la sélectionne dès que la valeur est vide. |
| **`IS_AUTHENTICATED_FULLY` ferme la reconnexion silencieuse** | La session PHP meurt au bout de ~24 min d'inactivité (ramassage), au redémarrage du serveur ou à la fermeture du navigateur. Le souvenir la refait tout seul : `ApiUserProvider::loadUserByIdentifier()` rappelle l'API avec le cookie `rt` et reconstruit tout. Mais le jeton obtenu est un `RememberMeToken`, que **`FULLY` refuse par définition** — l'utilisateur était donc renvoyé au login à l'instant précis où le rattrapage venait de réussir. Le mécanisme marchait, la règle le jetait, et rien ne le disait : on ne voit qu'un écran de connexion. Le filet d'`access_control` ET les attributs des 18 contrôleurs demandent `IS_AUTHENTICATED_REMEMBERED`. Pour reproduire : se connecter en cochant « se souvenir », supprimer les fichiers `sess_*` du dossier temporaire, recharger une page. |
| **Un cookie `Secure` n'existe pas sur `http://localhost`** | Le souvenir et le cookie `rt` étaient posés `Secure` en dur : le navigateur les jetait en silence en développement, et la reconnexion silencieuse n'y a **jamais** fonctionné — un défaut qu'on ne voit qu'en local, pour une raison qu'on ne voit nulle part dans le code. Un seul interrupteur décide désormais, `app.cookie_secure` (`config/services.yaml`, `false` sous `when@dev`), lu par `security.yaml`, `ApiAuthenticator` et `RefreshTokenCookieSubscriber`. On ne demande **pas** à `isSecure()` : derrière un reverse proxy dont les `trusted_proxies` ne sont pas déclarés, il répond « non » alors que le visiteur est en HTTPS, et le jeton partirait en clair. |
| **Un tableau partagé n'a pas besoin de savoir sélectionner** | La file du guichet coche des lignes pour les régler ensemble. Rien n'a été ajouté à `ServerDataTable`, qui sert dix écrans : la case est une COLONNE ordinaire, et l'état vit dans `TableAPayer`. Une option de sélection sur le composant partagé aurait été à tenir pour tous les autres, qui n'en veulent pas. La sélection se vide au changement de page, et c'est le bon comportement : cocher sur deux pages puis verser donnerait un total dont la moitié n'est plus à l'écran. |
| **Un élément collant masque ce qu'il ne devrait pas** | La barre du versement groupé recouvre une bande de 24 px au-dessus d'elle — le padding de `.content`, où les lignes du tableau passeraient en clair. AU REPOS, ce même masque mordait sur le bas des cartes de totaux : leur bordure disparaissait sous un rectangle de la couleur de la page, et on cherchait longtemps d'où venait ce bord manquant. Le masque (`-mt-6 pt-6`) n'est donc posé que COLLÉE, ce qu'une sentinelle d'un pixel et un `IntersectionObserver` décident ; les deux classes s'annulant en hauteur, les poser et les retirer ne déplace rien. |
| **La borne d'une sélection est le reste À ENGAGER** | `resteapayer` compte ce qui n'est pas CONFIRMÉ ; `resteaengager` retire en plus ce qui est déjà parti chez la passerelle. Totaliser le premier dans la barre d'action annoncerait une somme que l'API écarterait ensuite en silence — l'opérateur verrait « 2 pesées, 486 000 F » et recevrait « 1 pesée réglée » sans comprendre. Une case dont le reste à engager est nul est d'ailleurs fermée d'avance. |
| **Un élément collant se cale sur le PADDING du conteneur** | `.content` porte `overflow-y: auto` et `padding: 1.5rem`. Une barre en `sticky top-0` s'arrête donc 24 px sous le bord de la zone qui défile, et les lignes du tableau passent **en clair** dans cette bande — on croit à un défaut de rendu. La barre du versement groupé est en `-top-6` avec un `pt-6` qui lui rend sa place. Et son fond doit être **opaque** : une teinte en `bg-primary/20` laisse voir le tableau au travers, d'où deux boîtes, l'extérieure opaque et l'intérieure teintée. |
| **Turbo veut une redirection** | Un POST qui rend directement une vue laisse la page figée. Toujours rediriger après écriture. |
| **La confirmation est sur le BOUTON** | `data-confirmer="…"` sur le bouton, jamais un `confirm()` : le module rejoue le **même** clic une fois accepté, donc le jeton CSRF et Turbo suivent naturellement. Les deux autres attributs sont `data-confirmer-detail` et `data-confirmer-action` — un nom approchant (`data-detail`) ne lève rien, la boîte s'ouvre simplement sans explication. |
| **Les couleurs des deux barres** | La sidebar porte la brique de la marque (`--sidebar-*`), la topbar un noir doux (`--topbar-*`) : **deux familles distinctes**, l'une ne se déduit pas de l'autre. Chacune **redéfinit les jetons génériques** (`--foreground`, `--border`…) pour son sous-arbre — voir les deux blocs en tête de `elements/sidebar.css`. Un composant ajouté dans une barre hérite donc des bonnes couleurs sans rien faire ; un menu déroulant, qui flotte au-dessus du contenu, les remet aux valeurs de la page via les copies `--page-*`. |
| **Le thème a TROIS états** | `light`, `dark`, `system` — et `system` est le défaut, clé absente comprise. Deux endroits lisent cette clé : `modules/theme.js` et `partials/_theme.html.twig`, inclus dans le `<head>` des DEUX gabarits racines, qui agit avant le premier rendu pour éviter le flash blanc. La connexion a longtemps eu sa propre copie, qui lisait `system` comme « clair ». **Les deux lectures doivent concorder**, sinon l'écran change de couleur une fraction de seconde après l'affichage. |
| **Deux listes de caisses, pas une** | `GestionController::CAISSES_SITE` (physique, numérique) et `CAISSES_ENTREPRISE` (les trois, chèque compris). Elles ne décrivent pas le même niveau : la bancaire est à l'entreprise seule. Une liste commune proposerait à un opérateur de réclamer une dotation bancaire pour son pont bascule — l'API refuse, mais seulement une fois la demande déposée, et c'est l'administrateur qui le découvre. Même découpage que `TypeCaisse::celles()` côté API. |
| **Les énumérations de l'API vivent à UN endroit** | `CAISSES_*`, `MODES_REGLEMENT`, `RESEAUX` sont sur `GestionController`. `RESEAUX` avait été recopiée dans deux contrôleurs ; un troisième écran en aurait fait trois exemplaires à tenir d'accord avec l'énumération de l'API. |
| **`data-si-mode` n'est pas un booléen** | `modules/mode_reglement.js` range l'écran selon la valeur choisie : `data-si-mode="MOBILE_MONEY"` pour le numéro et le réseau, `"CHEQUE"` pour le numéro de chèque. Le module ne porte aucune règle — c'est le serveur qui exige ou non le champ. |
| **Un ternaire binaire sur une énumération à trois cas** | `physique ? soldePhysique : soldeNumerique` faisait passer la caisse bancaire pour du flotte : trois montants plausibles et faux, juste au-dessus du bouton qui déplace l'argent. Composer le nom du champ (`'solde' ~ caisse|capitalize`) et afficher un tiret quand le niveau ne tient pas cette caisse — un zéro se lit « vide ». |
| **Un versement porte DEUX montants** | La récolte et le transport se règlent séparément, chacun en plusieurs fois : l'écran du guichet a deux champs, et zéro sur l'un veut dire « on n'y touche pas ». C'est l'API qui refuse les deux à zéro et qui borne chaque part — le formulaire ne borne rien, comme avant. |
| **Les restes ne se recalculent pas ici** | `resteaengagerproduit` et `resteaengagertransport` viennent de l'API, qui seule connaît la retenue, le déjà versé et le déjà engagé de chaque part. Un repli maison du genre `dû + transport − retenue − payé` proposait un montant que l'API allait rejeter. Deux de ces formules n'étaient même pas des replis mais **la** règle, et toutes deux fausses : le lien « Verser » du bilan ignorait le transport et la retenue, le « reste à payer » **imprimé** oubliait la retenue. |
| **`ApiHelper::multipart()` encodait ses champs texte en JSON** | Il faisait `json_encode` sur CHAQUE champ : `DEMANDE_SOLDE` partait donc en `"DEMANDE_SOLDE"`, guillemets compris, et l'API refusait un type de ligne qu'elle ne connaissait pas. Le helper existait depuis longtemps sans aucun appelant — il attendait le premier téléversement pour montrer le défaut. Un scalaire part désormais tel quel ; un tableau, qui n'a pas de représentation en multipart, garde son JSON. **La leçon vaut au-delà** : du code jamais exécuté n'est pas du code qui marche, et les deux helpers de fichiers (`multipart`, `raw`) chargent encore le fichier ENTIER en mémoire — ce qui plafonne la taille utile bien avant la limite de PHP. |
| **`react_component` rend des attributs** | Il se met **dans** une balise, pas à sa place. |
| **`Select` de base-ui veut des `items`** | Lui passer des enfants seuls ne suffit pas. |
| **`array_flip` sur les options** | `options()` rend `id => libellé`, `ChoiceType` attend l'inverse. |
| **Une liste déroulante plafonnée à 100** | L'API ne rend jamais plus de 100 lignes par page et **tronque en silence** au-delà : `itemsPerPage => 200` rendait les 100 premiers planteurs, et le 101e manquait à tous les formulaires. Une liste de choix se charge par `ApiHelper::all()`, qui lit toutes les pages ; `collection()` ne sert qu'aux extraits bornés exprès (« les 10 dernières pesées »). |
| **`csrf_token_id`** | Celui des formulaires (`'demande'`, `'paiement'`…) n'est **pas** celui des actions de table (`'gestion'`, via `GestionController::JETON`). |
| **`public/build` est suivi par git** | L'hébergeur n'a pas npm. Lancer **`npm run build`** (pas `dev`) avant tout commit, sinon on déploie des bundles de développement, dix fois plus lourds. |
| **Un type de filtre déclaré et jamais posé** | `date_range` existait dans `ServerTableFilter` ET dans `ServerDataTable`, qui le rendait déjà — aucun écran ne l'avait jamais déclaré. Le filtre était complet de bout en bout et personne ne pouvait s'en servir. Troisième cas de la même famille après `produit`/`fournisseur` au bilan et `type` au grand livre : chercher ce qui est **relayé mais pas proposé** vaut une relecture régulière. |
| **Turbo photographie la page, modale comprise** | Une fenêtre ouverte au moment où l'on quitte la page part dans le cache, et le bouton RETOUR la ramène — collée sur l'écran suivant, avec son voile et le verrou de défilement posé sur `body`. Son JavaScript n'existe plus : le bouton de fermeture est un nœud mort, et la page ne répond plus. `modules/surcouche.js` vide les portails de base-ui (`[data-slot$="-portal"]` : modales, tiroirs, panneaux, menus) et le verrou sur `turbo:before-cache`. Le cas s'est montré sur le lien « Page complète » de la modale de versement — la modale survivait jusqu'à l'écran de connexion. |
| **`empty_data` n'est jamais atteint sur un champ `required`** | `IntegerType` pose `required` dans le HTML. Un champ laissé vide fait donc lever au NAVIGATEUR son « Veuillez renseigner ce champ », et le formulaire ne part pas : `empty_data` ne sert à rien. Les deux montants du formulaire de versement s'ouvrent donc à **zéro**, contrairement à ceux de la modale, qui sont des champs React sans `required`. Et un POST en JavaScript ne le révèle pas : il saute la validation du navigateur. Pour juger un formulaire, `form.checkValidity()` — pas un `fetch`. |
| **Un champ numérique contrôlé par un nombre** | `value={montant}` avec `onChange={e => set(Number(e.target.value) || 0)}` : effacer le champ repasse par zéro, React le réaffiche, et la frappe suivante donne `01000`. L'état garde la CHAÎNE tapée ; le nombre ne se déduit qu'au moment de compter. Et un champ vide n'est pas un zéro dans le métier : il veut dire « on n'y touche pas ». |
| **Un `{% set %}` ne survit pas à sa boucle** | Construire une table dans un `{% for %}` pour la relire après : elle ressort **vide**. Twig rend la variable à sa valeur d'avant à la fermeture de la boucle, sans un mot. Sur le tableau des tarifs, toutes les catégories affichaient donc le prix du produit — un chiffre plausible, et faux pour celles qui ont une grille. On cherche la ligne DANS la boucle qui l'utilise (`|filter(...)|first`), ou on la construit côté PHP. |
| **`loop` n'existe pas dans un composant Twig** | `<twig:Table:Cell>{{ loop.first }}</twig:Table:Cell>` lève « Variable loop does not exist » : un composant ouvre un nouveau contexte. Capturer avant d'entrer : `{% set premier = loop.first %}`. Le `lint:twig` ne le voit pas, seul le rendu le dit. |
| **Un commentaire Twig dans un littéral** | `{# … #}` au milieu d'un `{% set x = { … } %}` — ou d'un `{{ include('…', { … }) }}` — est une erreur de syntaxe, et elle sort en 500 sur la page entière, pas sur la ligne. Le mettre au-dessus. |
| **Une classe Tailwind neuve n'existe pas tant qu'on n'a pas reconstruit** | `public/build` est du CSS COMPILÉ et suivi par git : Tailwind 4 n'y met que les classes qu'il a vues dans les sources au moment du build. Écrire `gap-x-4` dans un gabarit sans relancer `npm run build` (ou `watch`) ne produit **aucune erreur** — la classe est bien dans le HTML, le navigateur ne la connaît pas, et l'élément s'affiche sans la règle. Le cas vécu : trois liens côte à côte dans une bande d'alerte, collés les uns aux autres, et vingt minutes à chercher une faute de balisage qui n'existait pas. Un `getComputedStyle()` sur l'élément le dit en une seconde — `column-gap: normal` au lieu de `1rem`. |
| **Le padding bas d'un conteneur qui défile** | `.content` porte `overflow-y: auto` : son `padding-bottom` est rogné en fin de course, et la dernière carte se retrouve collée au bord. La marge est donc posée sur `.content-inner`, qui défile AVEC le contenu : `2rem` partout, `3rem + env(safe-area-inset-bottom)` sous 768 px pour dégager la barre de geste des téléphones sans bouton. Sur grand écran aussi : la fenêtre y est plus haute, mais un tableau de bilan la dépasse de toute façon, et la dernière ligne finissait au ras du bord. |
| **Un libellé recopié côté React** | L'API traduit déjà ses énumérations (`typeLibelle`, `sensLibelle`, `statutLibelle`, `modeReglementLibelle`…). Le grand livre en tenait sa propre copie : les deux avaient **déjà divergé** — « Versement à un planteur » d'un côté, « Paiement d'un planteur » de l'autre — et une nature ajoutée côté serveur se serait affichée en capitales brutes, sans que rien ne casse. On lit le libellé de l'API, avec la constante en repli. |
| **Un filtre relayé mais inatteignable** | Le contrôleur relaie une liste blanche de filtres à l'API ; si aucune liste déroulante ne le propose, le filtre existe et **personne ne peut s'en servir** — seul un paramètre tapé à la main dans l'URL y donne accès. C'était le cas de `produit` et `fournisseur` au bilan des pesées, de `type` au grand livre, de `mode` et `fournisseur` aux versements. Le contrôle est mécanique : pour chaque filtre, la somme des totaux valeur par valeur doit retomber sur le total sans filtre. |
| **Une relation sérialisée SANS AUCUN CHAMP** | `initiePar` sur un versement rendait `{"@id", "@type", "createdAt"}` : un objet qui a l'air rempli et ne porte ni identifiant ni nom. Un écran qui lirait `initiePar.nomComplet` afficherait un tiret, c'est-à-dire « automatique » — l'exact contraire de la vérité. Le groupe `read:` manquait sur l'entité **cible**, pas sur la relation. Le contrôle des modèles TS contre les charges réelles le rend visible. |
| **Un `<form>` JSX n'a pas d'`encType`** | `form_start()` pose `enctype="multipart/form-data"` tout seul dès qu'un champ fichier est présent ; un formulaire écrit à la main en JSX, non. Sans lui le navigateur n'envoie que le **nom** du fichier, `$request->files` est vide, le dépôt est sauté sans erreur — et l'écran annonce « Versement enregistré » sur un versement sans pièce. Les deux modales du guichet le portent explicitement. Le contrôle tient en une ligne dans la console : `document.querySelector('form').enctype`. |

---

## 5. Où se trouve quoi

```
src/
  Controller/          Un par écran. GestionController porte le commun
  Domain/Helper/       ApiHelper (appels), TableHelper (listes), ApiExceptionHandlerHelper
  Domain/Export/       Etat : CE QU'on exporte (colonnes, unités, valeurs, totaux), un par bilan
                       Impression : ce qui ne concerne que le PDF (colonnes, détail, sections)
  Domain/Releve/       Releve et Bloc (le document), un assembleur par relevé
  Domain/Service/      ApiClientService (jeton, session), ExportService (PDF, Excel),
                       PieceJointeService (dépose un justificatif sur une ligne qui existe)
  Entity/ApiUser.php   L'utilisateur connecté, hydraté depuis /api/me
  Form/                Les FormType ; Champ/Justificatif, les trois champs d'une pièce
  Security/            ApiAuthenticator, ApiUserProvider, AccesVoter (affichage seulement)
assets/
  app.js               Le point d'entrée, et la séparation « une fois » / « à chaque page »
  modules/*.js         Le JavaScript maison
  react/controllers/   Les tables, par domaine
  react/models/        Les formes que l'API renvoie — miroir des groupes de sérialisation
templates/
  components/          Les composants shadcn portés en Twig
  partials/            _etat (les pastilles), _kpi, _donnee
```

`assets/react/models/` doit suivre les groupes `read:` de l'API. Quand un champ apparaît côté
serveur, il s'ajoute ici — sinon TypeScript ne le connaît pas, et la donnée arrive pourtant : elle
est simplement **inatteignable**, une colonne qu'on croit impossible alors qu'elle est là. Le
contrôle se fait à la main et prend une minute : lire une page de chaque ressource, faire l'union
des clés servies, la comparer aux champs déclarés. Il avait trouvé quinze champs manquants sur
`Pesee`, trois sur `Paiement`, quatre sur `MouvementCaisse`.

---

## 6. Commandes

```bash
composer install
npm install

npm run dev       # développement
npm run watch     # développement, en continu
npm run build     # production — OBLIGATOIRE avant un commit

php -S localhost:8001 -t public
php bin/console lint:twig templates
php bin/console lint:container
npx tsc --noEmit
```

⚠ Ne pas passer `public/index.php` en script routeur à `php -S` : les fichiers statiques sortent
alors avec une erreur PHP collée à la suite, Turbo ne démarre plus, et rien ne marche.

L'API doit tourner en parallèle (`localhost:8000` par défaut, réglé dans `.env`).

**Les journaux de production** vivent dans `var/log/prod-AAAA-MM-JJ.log`, un fichier par jour et
quinze jours gardés, en texte et non en JSON parce qu'ils se lisent par FTP. Rien ne s'y écrit tant
que tout va bien : le tampon de la requête n'est déversé qu'à la première erreur. La recette de
Symfony les envoyait dans `php://stderr`, c'est-à-dire dans le journal d'Apache, auquel on n'a pas
accès sur un mutualisé. Le raisonnement complet — et ce que Monolog ne verra jamais, les erreurs
fatales d'avant le démarrage du noyau — est au §12 du README de l'API, qui porte le déploiement.

---

## 7. Ce qui reste à faire

Les fonctionnalités prévues, ce qu'il faut avoir tranché avant chacune et les écarts connus vivent
dans `brl.md`, à la racine du dépôt de l'API — elles touchent les deux côtés, et l'API porte les
règles. C'est un brouillon de travail, **non versionné** : il ne suit pas un clone neuf.
