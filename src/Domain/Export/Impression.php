<?php

namespace App\Domain\Export;

/*
    - CE QUI NE CONCERNE QUE LE PDF, séparé de ce que l'état décrit. Un état dit QUELLES DONNÉES on
      exporte — l'adresse, les colonnes, les unités, comment lire une case. Celui-ci dit comment on
      les MET SUR DU PAPIER : lesquelles s'impriment, ce qui passe en ligne de détail, comment on
      groupe, ce qui fait un total.

    - POURQUOI LES DEUX NE SE CONFONDENT PLUS. Le classeur et le document imprimé partageaient leurs
      colonnes, et vingt colonnes tiennent dans un tableur mais pas sur une feuille : chaque pesée
      prenait TROIS lignes physiques, « T- » puis « 4503 », « Pont de » puis « Soubré ». Un
      classeur est une grille, un document se lit — les forcer à la même forme desservait les deux.

    - TOUT EST FACULTATIF. Un état sans impression s'imprime comme avant : toutes les colonnes, pas
      de groupe, pas de détail. C'est ce qui a permis de reprendre les trois états un par un.
*/
final class Impression
{
    /**
     * @param list<string>                              $colonnes Les clés à imprimer, dans l'ordre ; vide = toutes
     * @param (\Closure(array<string, mixed>): ?string)|null $detail  La ligne grise sous chaque ligne
     * @param (\Closure(array<string, mixed>): string)|null  $groupe  Le titre de section d'une ligne
     * @param (\Closure(list<array<string, mixed>>): array{libelle: string, valeurs: array<string, string>})|null $total
     * @param (\Closure(list<array<string, mixed>>): ?array{libelle: string, valeurs: array<string, string>})|null $report
     */
    public function __construct(
        public readonly array $colonnes = [],
        /*
            - LA LIGNE DE DÉTAIL : ce qu'on ne lit pas en balayant mais qu'on veut trouver en
              s'arrêtant sur une ligne. L'acheminement d'une pesée, le poste d'un versement. En
              colonnes elle rendait le tableau illisible ; en dessous, en petit, elle ne coûte rien.
        */
        public readonly ?\Closure $detail = null,
        /*
            - LE GROUPE : une section par mode de règlement, une par caisse. Ce n'est pas de la
              décoration — c'est ce qui rend un sous-total possible, et pour le grand livre, ce qui
              rend le CHAÎNAGE DES SOLDES vérifiable. Mélangées, deux écritures qui se suivent
              n'appartiennent presque jamais au même compte.
        */
        public readonly ?\Closure $groupe = null,
        /* Le total d'un ensemble de lignes, sous leurs propres colonnes : il sert au groupe comme au document entier. */
        public readonly ?\Closure $total = null,
        /*
            - LE REPORT D'OUVERTURE d'un groupe, pour les états qui portent un solde. Sans lui, la
              première ligne d'une section tombe d'un solde que rien n'explique.
        */
        public readonly ?\Closure $report = null
    ) {
    }
}
