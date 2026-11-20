import './stimulus_bootstrap.js';

import './styles/app.css';
import { initTheme, peindreLeTheme } from './modules/theme.js';
import { initDropdowns } from './modules/dropdown.js';
import { initSidebar, initSidebarResize } from './modules/sidebar.js';
import { initGraphiques } from './modules/graphiques.js';
import { initConfirmation } from './modules/confirmation.js';
import { initModeReglement } from './modules/mode_reglement.js';
import { initCollection } from './modules/collection.js';
import { initSurcouche } from './modules/surcouche.js';

/*
    - UNE SEULE FOIS pour toute la session. Ces modules posent leurs écouteurs sur 'document' ou
      sur 'window', qui survivent au remplacement de la page par Turbo. Les relancer à chaque
      'turbo:load' empilerait les mêmes écouteurs page après page : au troisième écran visité, un
      clic serait traité trois fois.
    - Le prix à payer : aucun de ces écouteurs ne garde d'élément en mémoire. Ils retrouvent ce
      dont ils ont besoin au moment du geste, car les nœuds de la page précédente sont détachés.
*/
initConfirmation()
initDropdowns()
initSidebarResize()
initTheme() // L'écouteur de la préférence système, et le menu du thème : tous deux sur des objets qui survivent à Turbo
initSurcouche() // Vide les portails ouverts avant que Turbo ne photographie la page

document.addEventListener('turbo:before-render', (event) => {
    if(!document.startViewTransition) { /*
            - L'api 'ViewTransition'
        */
        return
    }
    event.preventDefault()

    /*
        - 'resume()' rend la main à Turbo pour qu'il remplace la page. Tant qu'il n'est pas appelé,
          rien ne s'affiche.
        - Une transition peut être avortée par le navigateur — c'est le cas juste après la
          fermeture d'une fenêtre modale, qui quitte la couche supérieure au même instant. Sans
          ce rattrapage, l'échec emportait la navigation avec lui : le formulaire partait, le
          serveur répondait, et la page restait figée sans le moindre message.
    */
    let repris = false
    const reprendre = () => {
        if(repris) {
            return
        }
        repris = true
        event.detail.resume()
    }

    try {
        const transition = document.startViewTransition(reprendre)
        transition.ready.catch(reprendre)
        transition.finished.catch(() => {}) // Déjà traité, on évite juste un rejet non capturé
    } catch {
        reprendre()
    }
})

/*
    - À CHAQUE CORPS DE PAGE. Ces modules câblent des éléments du corps, que Turbo remplace : les
      écouteurs de la page précédente partent avec elle, il n'y a rien à empiler, et ceux-ci
      doivent être reposés sur les nouveaux nœuds.

    - DEUX ÉVÉNEMENTS, ET NON LE SEUL 'turbo:load'. Un formulaire invalide est servi en 422 : Turbo
      REMPLACE le corps, mais n'émet que 'turbo:submit-end', 'turbo:before-render' et
      'turbo:render' — jamais 'turbo:load', qui ne concerne que les VISITES. Tout ce qui est
      câblé ici mourait donc dès la première erreur de saisie, sur la page même où l'on vient de
      se tromper : « Ajouter une tranche » ne répondait plus, le menu latéral se figeait, et les
      champs du versement cessaient de suivre le mode de règlement choisi. Aucune erreur en
      console : la page est là, elle ne réagit simplement plus.

    - Le garde-fou retient le corps déjà câblé, car sur une visite normale les deux événements se
      suivent sur le MÊME corps : sans lui, chaque écouteur serait posé deux fois et un clic
      ajouterait deux lignes.
*/
let corpsCable = null

function cablerLeCorps() {
    if(corpsCable === document.body) {
        return
    }

    corpsCable = document.body

    peindreLeTheme() // La barre du haut est remplacée à chaque visite : son icône et sa coche sont à repeindre
    initSidebar()
    initGraphiques()
    initModeReglement()
    initCollection() // Les tranches d'un barème, qui se saisissent justement sur un formulaire refusable
}

document.addEventListener('turbo:load', cablerLeCorps)
document.addEventListener('turbo:render', cablerLeCorps)
