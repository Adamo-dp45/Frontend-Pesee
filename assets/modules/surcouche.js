/*
    - CE QUI NE DOIT PAS ENTRER DANS LE CACHE DE TURBO.

    - Turbo photographie le corps de la page avant de la quitter, et rejoue cette photo au bouton
      RETOUR. Une fenêtre modale ouverte au moment du départ part donc dans la photo — et elle
      revient avec, collée sur l'écran suivant. Plus personne ne peut la fermer : son JavaScript
      n'existe plus, le bouton de fermeture est un nœud mort, et le verrou de défilement posé sur
      'body' revient avec elle. La page est là, visible derrière un voile, et elle ne répond plus.

    - LE CAS QUI L'A RÉVÉLÉ : la modale de versement porte un lien « Page complète ». On l'ouvre, on
      suit le lien, on revient — et la modale du planteur précédent est là, par-dessus la file, sans
      aucun moyen d'en sortir. Elle survivait même jusqu'à l'écran de connexion.

    - CE QU'ON RETIRE : les portails de base-ui, qui vivent en enfants directs de 'body' et portent
      tous un 'data-slot' en '-portal' — modales, tiroirs, panneaux, menus déroulants, bulles. Aucun
      n'a de raison d'être photographié : ils décrivent un geste en cours, pas la page.

    - ON LE FAIT SUR LE DOM VIVANT, et c'est sans danger : 'turbo:before-cache' ne se déclenche
      qu'au moment où la page va être remplacée. Ce qu'on enlève allait disparaître de toute façon.
*/
export function initSurcouche() {
    document.addEventListener('turbo:before-cache', () => {
        document.querySelectorAll('[data-slot$="-portal"]').forEach(portail => portail.remove())

        /*
            - Le verrou de défilement, posé en style en ligne sur 'body' tant qu'une modale est
              ouverte. Oublié dans la photo, il rendait la page suivante immobile — un défaut bien
              plus difficile à relier à sa cause que la modale elle-même, parce que rien ne se voit.
        */
        document.body.style.removeProperty('overflow')
        document.body.style.removeProperty('padding-right')

        if(document.body.getAttribute('style') === '') {
            document.body.removeAttribute('style')
        }
    })
}
