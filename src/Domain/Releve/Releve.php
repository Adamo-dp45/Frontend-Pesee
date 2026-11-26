<?php

namespace App\Domain\Releve;

use App\Domain\Helper\Periode;

/*
    - LE DOCUMENT ASSEMBLÉ, prêt à être rendu en PDF ou écrit dans un classeur. Il ne sait ni
      appeler l'API, ni mettre en forme : il porte des blocs déjà remplis, et c'est tout.

    - POURQUOI UN OBJET PLUTÔT QU'UN TABLEAU : deux relevés existent, un troisième viendra, et
      chacun est assemblé par sa propre classe. Le point commun qu'ils doivent respecter doit se
      voir — titre, identité, blocs, note — sans quoi le gabarit finirait par tester l'existence
      de chaque clé.

    - LA NOTE DU PIED N'EST PAS DÉCORATIVE. Un relevé met côte à côte des chiffres qui ne
      s'additionnent pas — un achat n'est pas une sortie de caisse tant qu'il n'est pas réglé — et
      c'est elle qui l'écrit noir sur blanc. Sans elle, un lecteur pressé fait l'addition.
*/
final class Releve
{
    /**
     * @param list<string> $identite Les lignes du cartouche, en haut à droite
     * @param list<Bloc>   $blocs
     */
    /**
     * @param list<string> $identite Les lignes du cartouche, en haut à droite
     * @param list<Bloc>   $blocs
     * @param array{libelle: string, valeur: string} $cloture La position de fin, au bas du document
     */
    public function __construct(
        public readonly string $titre,
        public readonly string $sousTitre,
        public readonly array $identite,
        public readonly Periode $periode,
        public readonly array $blocs,
        /*
            - LA POSITION DE CLÔTURE, en bas et en toutes lettres. C'est ce qu'on recopie quand on
              classe le document, et ce qu'un établissement lit en premier s'il n'en lit qu'une
              ligne. Les tuiles de tête disent la même chose en détail ; celle-ci la résume en une
              phrase qu'on peut citer.
        */
        public readonly array $cloture,
        public readonly string $note,
        /* Le préfixe du nom de fichier : 'releve-planteur', 'releve-entreprise'. */
        public readonly string $prefixe
    ) {
    }

    public function nomFichier(string $extension): string
    {
        return sprintf('%s_%s_%s.%s', $this->prefixe, $this->periode->du, $this->periode->au, $extension);
    }
}
