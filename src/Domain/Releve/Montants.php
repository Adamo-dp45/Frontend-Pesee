<?php

namespace App\Domain\Releve;

/*
    - La mise en forme des nombres d'un relevé, au même endroit pour les deux documents. Recopiée
      dans chaque assembleur, elle aurait divergé sur l'espace insécable ou sur le « F » final, et
      deux relevés du même dossier n'auraient plus eu la même allure.
*/
trait Montants
{
    /*
        - AVEC le « F », PARTOUT OÙ C'EST DE L'ARGENT : tuiles, cellules, totaux, position de
          clôture. Un relevé sort de l'entreprise et se lit par quelqu'un qui n'a pas le contexte
          — une colonne de nombres nus l'oblige à deviner ce qu'il compte.
    */
    private static function francs(int|float|null $valeur): string
    {
        return number_format((int) $valeur, 0, ',', ' ') . ' F';
    }

    /*
        - SANS unité : pour ce qui se COMPTE et non ce qui se paie — un nombre de pesées, un nombre
          d'écritures. L'argent, lui, porte son « F » partout, cellules comprises : un relevé sort
          de l'entreprise, et une colonne de nombres nus s'y lit mal. C'est le gabarit qui empêche
          le montant de se couper en deux, pas la suppression de l'unité.
    */
    private static function nombre(int|float|null $valeur): string
    {
        return number_format((int) $valeur, 0, ',', ' ');
    }

    /*
        - UN TIRET QUAND L'API DIT NULL, et c'est tout sauf cosmétique : les soldes de l'entreprise
          sont nuls pour un opérateur, à qui la trésorerie globale ne regarde pas. Les afficher à
          zéro se lirait « l'entreprise n'a plus rien » — exactement le contresens que l'API évite
          en les rendant nuls plutôt qu'à zéro.
    */
    private static function francsOuRien(int|float|null $valeur): string
    {
        return $valeur === null ? '—' : self::francs($valeur);
    }

    /* Le signe EN PLUS du montant : sur un livret, « 360 000 » et « − 360 000 » ne disent pas la même chose, et le sens vit dans une colonne à part côté API. */
    private static function signe(int $montant, bool $credit): string
    {
        return ($credit ? '+ ' : '− ') . number_format($montant, 0, ',', ' ');
    }

    private static function kilos(int|float|null $valeur): string
    {
        return number_format((int) $valeur, 0, ',', ' ') . ' kg';
    }

    /* Une date de l'API ('2026-11-23T07:51:00+00:00') en date lisible. Nulle reste vide : une case vide se voit, « 01/01/1970 » se croit. */
    private static function jour(?string $iso): string
    {
        if ($iso === null || $iso === '') {
            return '';
        }

        try {
            return (new \DateTimeImmutable($iso))->format('d/m/Y');
        } catch (\Exception) {
            return '';
        }
    }

    /** @param list<array<string, mixed>> $lignes @param list<string> $champs @return array<string, int> */
    private static function cumuler(array $lignes, array $champs): array
    {
        $totaux = array_fill_keys($champs, 0);

        foreach ($lignes as $ligne) {
            foreach ($champs as $champ) {
                $totaux[$champ] += (int) ($ligne[$champ] ?? 0);
            }
        }

        return $totaux;
    }
}
