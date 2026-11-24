/*
    - UN CHAMP EN PILOTE D'AUTRES. Deux écrans s'en servent, et pour la même raison : un formulaire
      qui montre les champs de tous les cas à la fois fait hésiter celui qui le remplit, et au
      guichet il a un planteur en face de lui.

      · LE VERSEMENT : le numéro et le réseau n'ont de sens qu'en mobile money, le numéro de chèque
        qu'en chèque. En espèces, aucun des trois.
      · LE BARÈME DE TRANSPORT : un barème au kilo n'a pas de forfait, un forfait n'a pas de prix au
        kilo. L'API refuse d'ailleurs celui que le mode ne porte pas.

    - CE MODULE NE FAIT QUE MASQUER : il ne vide aucun champ, il ne porte aucune règle. Sans
      JavaScript la page reste utilisable — tous les champs s'affichent, et le serveur ignore ceux
      qui n'ont pas lieu d'être. C'est le serveur qui décide, ici on ne fait que ranger l'écran.

    - BALISAGE : un <select data-mode-reglement> pilote les <div data-si-mode="MOBILE_MONEY"> de son
      FORMULAIRE. La portée au formulaire n'est pas décorative : deux formulaires pilotés sur la
      même page se voleraient leurs blocs, et le second n'afficherait plus rien de juste.

    - L'attribut porte le MODE et non un booléen. Ils étaient deux, ils sont trois côté versement ;
      plusieurs modes sur un même bloc se séparent par une espace.
*/
export const initModeReglement = () => {
    document.querySelectorAll('[data-mode-reglement]').forEach(pilote => {
        /*
            - La portée : le formulaire du pilote, et à défaut le document — une page de
              démonstration peut poser le select hors de tout <form> sans que le module s'éteigne.
        */
        const portee = pilote.closest('form') ?? document
        const blocs = portee.querySelectorAll('[data-si-mode]')

        const appliquer = () => {
            blocs.forEach(bloc => {
                const modes = (bloc.dataset.siMode || '').split(/\s+/).filter(Boolean)
                bloc.hidden = !modes.includes(pilote.value)
            })
        }

        /*
            - L'écouteur est posé sur le champ lui-même, pas sur le document : Turbo remplace le
              corps de la page à chaque navigation, donc le <select> retrouvé ici est neuf à chaque
              appel et repart sans écouteur. Un écouteur délégué sur le document, lui, s'empilerait
              à chaque 'turbo:load'.
        */
        pilote.addEventListener('change', appliquer)

        // L'état d'ouverture compte autant que le changement : le mode arrive parfois pré-choisi
        appliquer()
    })
}
