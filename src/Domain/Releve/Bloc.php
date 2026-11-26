<?php

namespace App\Domain\Releve;

/*
    - UN MORCEAU DE RELEVÉ, et il n'y en a que deux sortes : une rangée de CHIFFRES, ou un TABLEAU.
      C'est peu, et c'est voulu — un document qui s'assemble à partir de deux formes se rend par un
      seul gabarit et s'écrit dans un seul classeur, quel que soit le relevé qu'on ajoutera ensuite.

    - CE N'EST PAS UN 'Etat'. Un état décrit UNE ressource de l'API et se rend en une table ;
      'ExportService' pagine, aplatit, additionne. Un relevé est un document composite : il croise
      trois ou quatre ressources et doit les présenter l'une sous l'autre, avec sa propre
      arithmétique. Forcer l'un dans l'autre aurait donné un 'Etat' qui n'en est pas un.
*/
final class Bloc
{
    public const CHIFFRES = 'chiffres';
    public const TABLEAU = 'tableau';

    /**
     * @param list<array{libelle: string, valeur: string}>        $cases      Pour une rangée de chiffres
     * @param array<string, string>                              $colonnes   'clé' => 'en-tête', pour un tableau
     * @param list<array<string, string|int|null>>               $lignes     Les lignes, déjà mises en forme
     * @param list<string>                                       $numeriques Les clés alignées à droite
     * @param array{libelle: string, valeurs: array<string, string>}|null $total
     */
    private function __construct(
        public readonly string $type,
        public readonly string $titre,
        public readonly array $cases,
        public readonly array $colonnes,
        public readonly array $lignes,
        public readonly array $numeriques,
        public readonly ?array $total,
        public readonly ?string $note
    ) {
    }

    /*
        - LA RANGÉE DE CHIFFRES EN TÊTE : ce qu'on lit avant le détail, et souvent la seule chose
          qu'on lit. Chaque case porte son libellé — un nombre sans nom dans un document qui sort de
          l'entreprise ne se défend pas.

        @param list<array{libelle: string, valeur: string}> $cases
    */
    public static function chiffres(array $cases, ?string $note = null): self
    {
        return new self(self::CHIFFRES, '', $cases, [], [], [], null, $note);
    }

    /*
        - LE TOTAL EST UNE LIGNE DU TABLEAU, sous ses propres colonnes, et non une liste de paires
          posée à côté. C'est la différence entre un relevé et un pense-bête : « 7 212 000 » doit
          tomber sous « Récolte », sinon il faut compter les colonnes à l'œil pour savoir ce qu'il
          totalise.
        - Son libellé occupe les colonnes de gauche, celles qui ne totalisent rien — « 2 livraisons
          · 18 030 kg » dit de quoi la ligne est la somme.

        @param array<string, string>                                   $colonnes
        @param list<array<string, string|int|null>>                    $lignes
        @param list<string>                                            $numeriques
        @param array{libelle: string, valeurs: array<string, string>}|null $total
    */
    public static function tableau(
        string $titre,
        array $colonnes,
        array $lignes,
        array $numeriques = [],
        ?array $total = null,
        ?string $note = null
    ): self {
        return new self(self::TABLEAU, $titre, [], $colonnes, $lignes, $numeriques, $total, $note);
    }

    /*
        - COMBIEN DE COLONNES LE LIBELLÉ DU TOTAL OCCUPE : toutes celles qui précèdent la première
          colonne totalisée. Calculé ici plutôt que dans le gabarit, qui n'a pas à compter.
        - Au moins une, même si la première colonne porte déjà un total : un libellé sans case
          disparaîtrait.
    */
    public function colonnesDuLibelle(): int
    {
        if ($this->total === null) {
            return 1;
        }

        $rang = 0;

        foreach (array_keys($this->colonnes) as $cle) {
            if (isset($this->total['valeurs'][$cle])) {
                return max(1, $rang);
            }

            ++$rang;
        }

        return max(1, count($this->colonnes));
    }
}
