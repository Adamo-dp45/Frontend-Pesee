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

`GestionController` porte les outils communs : `options()` (rend `id => libellé`), `jetonValide()`,
`EN_ERREUR` (422 pour qu'un formulaire invalide ne soit pas servi en 200).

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

**Les tranches d'un barème se saisissent dans la page**, sans rechargement : `modules/collection.js`
recopie le prototype rendu par Symfony. Il ne juge **rien** de la suite — ni trou, ni
chevauchement, ni la dernière tranche laissée ouverte : l'API valide la collection entière, et
recopier ces quatre règles ici en donnerait deux versions dont la mauvaise survivrait.

Pourquoi tout ce détour pour un formulaire : chaque case écrite revalorise des pesées, et une pesée
qui acquiert une valeur voit sa retenue d'épargne **figée pour toujours**. Il n'y a pas de bouton
« annuler » derrière.

**Ce que la grille affiche sous une case vide n'est pas le prix du produit**, mais ce que vider la
case donnerait vraiment : pour une catégorie les deux coïncident, pour un planteur c'est le tarif
de **sa** catégorie. Ce chiffre vient de `GET /api/fournisseurs/{id}/tarifs` — la fiche du planteur
ne porte que ses tarifs propres, et aucun écran ne peut deviner le reste.

### Les trois bilans

`/bilan`, `/bilan/versements`, `/bilan/caisses` : ce qui a été pesé, ce qui est sorti vers les
planteurs, ce qui a bougé en caisse. Même forme pour les trois — période dans l'URL, totaux en
tête, liste filtrable, un export Excel et une impression — et un partiel d'onglets
(`bilan/_onglets.html.twig`) qui emporte la période d'un écran à l'autre. Sans elle, on
comparerait deux périodes en croyant comparer deux chiffres.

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

**Ce qu'on exporte vit dans `Domain/Export/Etat`**, pas dans `ExportService` : colonnes, extraction
d'une case, et le pied du document. Le service, lui, ne sait que paginer et fabriquer un fichier.
Un quatrième état n'aura ni boucle de pagination à recopier — c'est elle qui avait déjà tronqué un
export en silence — ni gabarit à écrire.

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

**Les avertissements vivent SOUS la ligne**, en bande pleine largeur (`sousLigne` sur
`ServerDataTable`). Logés dans une cellule, ils l'élargissaient : une phrase un peu longue poussait
tout le tableau de côté. Sur téléphone la ligne devient une carte (`carte`), parce qu'une table de
quinze colonnes ne se lit pas de côté — on perd de vue à qui appartient le montant qu'on regarde.

**La colonne d'action ne défile pas** (`meta.classe` → `sticky right-0`). C'est le geste de
l'écran : s'il part avec le défilement dès qu'on regarde un montant, la file ne sert plus.

**Les quatre totaux suivent les filtres** et viennent de `/api/stats/a-payer`. Ils ne s'additionnent
pas entre eux : le reste est ce qu'on doit encore sortir, le déjà-versé est sorti et confirmé,
l'en-vol a quitté la caisse sans réponse de la passerelle. Le contrôleur envoie aux totaux
**exactement** les paramètres de la liste : c'est la seule façon de garantir qu'ils la décrivent.

> La colonne « Reste » et la carte « Reste à payer » disent la MÊME chose — la créance du planteur
> — pour qu'on puisse les recouper à l'œil. Ce qu'on peut encore ENGAGER est plus bas de l'en-vol,
> et seule la modale en a besoin.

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
| **Un commentaire Twig dans un littéral** | `{# … #}` au milieu d'un `{% set x = { … } %}` est une erreur de syntaxe. Le mettre au-dessus. |
| **Le padding bas d'un conteneur qui défile** | `.content` porte `overflow-y: auto` : son `padding-bottom` est rogné en fin de course, et la dernière carte se retrouve collée au bord. La marge est donc posée sur `.content-inner`, qui défile AVEC le contenu : `2rem` partout, `3rem + env(safe-area-inset-bottom)` sous 768 px pour dégager la barre de geste des téléphones sans bouton. Sur grand écran aussi : la fenêtre y est plus haute, mais un tableau de bilan la dépasse de toute façon, et la dernière ligne finissait au ras du bord. |
| **Un libellé recopié côté React** | L'API traduit déjà ses énumérations (`typeLibelle`, `sensLibelle`, `statutLibelle`, `modeReglementLibelle`…). Le grand livre en tenait sa propre copie : les deux avaient **déjà divergé** — « Versement à un planteur » d'un côté, « Paiement d'un planteur » de l'autre — et une nature ajoutée côté serveur se serait affichée en capitales brutes, sans que rien ne casse. On lit le libellé de l'API, avec la constante en repli. |
| **Un filtre relayé mais inatteignable** | Le contrôleur relaie une liste blanche de filtres à l'API ; si aucune liste déroulante ne le propose, le filtre existe et **personne ne peut s'en servir** — seul un paramètre tapé à la main dans l'URL y donne accès. C'était le cas de `produit` et `fournisseur` au bilan des pesées, de `type` au grand livre, de `mode` et `fournisseur` aux versements. Le contrôle est mécanique : pour chaque filtre, la somme des totaux valeur par valeur doit retomber sur le total sans filtre. |
| **Une relation sérialisée SANS AUCUN CHAMP** | `initiePar` sur un versement rendait `{"@id", "@type", "createdAt"}` : un objet qui a l'air rempli et ne porte ni identifiant ni nom. Un écran qui lirait `initiePar.nomComplet` afficherait un tiret, c'est-à-dire « automatique » — l'exact contraire de la vérité. Le groupe `read:` manquait sur l'entité **cible**, pas sur la relation. Le contrôle des modèles TS contre les charges réelles le rend visible. |

---

## 5. Où se trouve quoi

```
src/
  Controller/          Un par écran. GestionController porte le commun
  Domain/Helper/       ApiHelper (appels), TableHelper (listes), ApiExceptionHandlerHelper
  Domain/Export/       Etat : CE QU'on exporte (colonnes, valeurs, totaux), un par bilan
  Domain/Service/      ApiClientService (jeton, session), ExportService (PDF, Excel)
  Entity/ApiUser.php   L'utilisateur connecté, hydraté depuis /api/me
  Form/                Les FormType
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

---

## 7. Ce qui reste à faire

Les fonctionnalités prévues, ce qu'il faut avoir tranché avant chacune et les écarts connus vivent
dans `A-FAIRE.md`, à la racine du dépôt de l'API — elles touchent les deux côtés, et l'API porte
les règles.
