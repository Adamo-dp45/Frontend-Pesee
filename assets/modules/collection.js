/*
    - AJOUTER ET RETIRER DES LIGNES d'une collection de formulaire, sans rechargement. Symfony rend
      un « prototype » — le gabarit d'une ligne vide, avec '__name__' à la place de l'index — et
      c'est tout ce dont on a besoin : on le recopie en remplaçant l'index.

    - ÉCRIT POUR LES TRANCHES D'UN BARÈME, où la suite se complète au fur et à mesure qu'on découvre
      les villages. Rien ici ne connaît les tranches : ce module ne sait que compter des lignes.

    - IL NE VALIDE RIEN. La cohérence de la suite — ni trou, ni chevauchement, une seule ligne
      ouverte — se juge côté API, sur la suite entière. La recopier ici en donnerait deux versions,
      et c'est toujours la mauvaise qui survit.

    - UN MODULE, PAS UN CONTRÔLEUR STIMULUS : tout le JavaScript applicatif de cette application
      est fait ainsi, et une exception pour un seul écran oblige à connaître les deux conventions
      pour lire le dossier. Il se câble à chaque 'turbo:load' parce qu'il touche des éléments du
      corps de la page, que Turbo remplace à chaque visite — il n'y a donc rien à empiler.
*/
export function initCollection() {
    for(const bloc of document.querySelectorAll('[data-collection]')) {
        cabler(bloc)
    }
}

function cabler(bloc) {
    const lignes = bloc.querySelector('[data-collection-lignes]')
    const ajouter = bloc.querySelector('[data-collection-ajouter]')

    if(lignes === null || ajouter === null) {
        return // Un gabarit incomplet : mieux vaut ne rien faire que câbler à moitié
    }

    /*
        - L'INDEX REPART DU NOMBRE DE LIGNES DÉJÀ RENDUES, jamais de zéro : à la modification d'un
          barème qui en porte trois, une nouvelle ligne à l'index 0 écraserait la première.
    */
    let index = lignes.children.length

    for(const ligne of lignes.children) {
        poserLeBouton(ligne)
    }

    ajouter.addEventListener('click', (event) => {
        event.preventDefault()

        const rendu = document.createElement('div')
        rendu.innerHTML = bloc.dataset.collection.replace(/__name__/g, String(index++))

        /* Le prototype rend les champs nus : on leur donne la même enveloppe que les lignes existantes. */
        const enveloppe = document.createElement('div')
        enveloppe.className = 'grid grid-cols-1 gap-3 sm:grid-cols-3 rounded-md border border-border p-3'
        enveloppe.append(...rendu.children)

        lignes.appendChild(enveloppe)
        poserLeBouton(enveloppe)
    })
}

/* Un bouton « retirer » par ligne : retirer la dernière ne suffit pas, on corrige souvent au milieu. */
function poserLeBouton(ligne) {
    if(ligne.querySelector('[data-collection-retirer]') !== null) {
        return
    }

    const bouton = document.createElement('button')
    bouton.type = 'button'
    bouton.dataset.collectionRetirer = ''
    bouton.className = 'btn btn-secondary text-xs sm:col-span-3 sm:justify-self-end'
    bouton.textContent = 'Retirer cette tranche'
    bouton.addEventListener('click', () => ligne.remove())

    ligne.appendChild(bouton)
}
