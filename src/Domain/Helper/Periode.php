<?php

namespace App\Domain\Helper;

use Symfony\Component\HttpFoundation\Request;

/*
    - La plage de dates affichée, partagée par le tableau de bord, les relevés et les bilans.

    - DEUX FAÇONS DE LA POSER, et c'est l'écran qui choisit. 'depuis()' retombe sur le mois en
      cours : c'est ce qu'on regarde en arrivant sur un tableau de bord, et ça évite d'agréger des
      années de chiffres que personne n'a demandées. 'libre()' n'impose rien.

    - POURQUOI LE BILAN DES PESÉES PREND 'libre()'. Le mois en cours y était posé d'office, et une
      pesée d'un autre mois devenait introuvable : l'écran n'était pas vide, il était INCOMPLET,
      ce qui ne se voit pas. On y cherche une pesée avant de savoir de quel mois elle est ; les
      deux champs de dates de l'en-tête restent là pour qui veut resserrer.

    - Une borne vaut donc 'null', et ce n'est pas une valeur manquante : c'est « pas de limite de
      ce côté-là ». 'versParametres()' la laisse tomber au lieu d'envoyer une date vide, que
      l'API lirait comme une borne à part entière.
*/
final class Periode
{
    private function __construct(
        public readonly ?string $du,
        public readonly ?string $au
    ) {
    }

    public static function depuis(Request $request): self
    {
        return new self(
            self::date($request->query->get('du')) ?? (new \DateTimeImmutable('first day of this month'))->format('Y-m-d'),
            self::date($request->query->get('au')) ?? (new \DateTimeImmutable('last day of this month'))->format('Y-m-d')
        );
    }

    /** Les bornes telles que l'utilisateur les a posées, et rien d'autre : aucune ne se devine. */
    public static function libre(Request $request): self
    {
        return new self(
            self::date($request->query->get('du')),
            self::date($request->query->get('au'))
        );
    }

    /**
     * @return array<string, string>
     */
    public function versParametres(): array
    {
        return array_filter(
            ['du' => $this->du, 'au' => $this->au],
            static fn(?string $borne): bool => $borne !== null
        );
    }

    public function libelle(): string
    {
        $formateur = new \IntlDateFormatter('fr_FR', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE);
        $jour = static fn(string $date): string => (string) $formateur->format(new \DateTimeImmutable($date));

        return match(true) {
            $this->du !== null && $this->au !== null => sprintf('du %s au %s', $jour($this->du), $jour($this->au)),
            $this->du !== null => sprintf('depuis le %s', $jour($this->du)),
            $this->au !== null => sprintf("jusqu'au %s", $jour($this->au)),
            default => 'sur toute la période',
        };
    }

    /*
        - LE MÊME ÉNONCÉ POUR UN NOM DE FICHIER : pas de place pour une phrase, et deux tirets bas
          à la place des bornes ne diraient pas que le fichier les porte toutes.
    */
    public function pourNomDeFichier(): string
    {
        return match(true) {
            $this->du !== null && $this->au !== null => $this->du . '_' . $this->au,
            $this->du !== null => 'depuis-' . $this->du,
            $this->au !== null => 'jusquau-' . $this->au,
            default => 'tout',
        };
    }

    // Une date invalide est traitée comme absente : on retombe sur ce que l'écran a prévu
    private static function date(mixed $valeur): ?string
    {
        if (!is_string($valeur) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $valeur) !== 1) {
            return null;
        }

        return $valeur;
    }
}
