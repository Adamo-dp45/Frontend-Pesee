<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Positive;
use Symfony\Component\Validator\Constraints\PositiveOrZero;

/*
    - UN BARÈME TIENT EN SIX CHAMPS, et il en tenait beaucoup plus : il portait une COLLECTION de
      tranches, ajoutées et retirées à l'écran, dont la cohérence — ni trou, ni chevauchement, un
      départ à zéro, une seule ligne ouverte — ne se jugeait que sur la suite entière. Une tranche
      est maintenant un barème à elle seule, et ces quatre règles n'ont plus d'objet.

    - LE MODE PILOTE L'AFFICHAGE, et c'est le changement de ce formulaire. Les deux champs de
      montant étaient montrés ensemble, au motif qu'on ne cache pas une règle derrière un affichage
      conditionnel. L'intention était bonne, le résultat non : on remplissait le mauvais champ et
      c'est l'API qui le disait, après coup. Le serveur reste la garde — il refuse toujours le
      champ que le mode ne porte pas — mais l'écran ne propose plus que ce qui a un sens.

    - LES BORNES NE PARAISSENT QU'AU FORFAIT. Elles ne calculent rien : elles disent à qui ce
      barème s'adresse, et c'est ce qui distingue « Trajet court » de « Trajet long » dans une liste
      de forfaits — là où un prix au kilo se nomme déjà par son prix. C'est aussi ce qui remplaçait
      les anciennes tranches, et c'est au forfait qu'elles s'appliquaient.
*/
class BaremeFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('libelle', TextType::class, [
                'label' => 'Libellé',
                'help' => 'Le nom que les opérateurs verront sur la fiche d\'un planteur.',
                'constraints' => [
                    new NotBlank(message: 'Le libellé est obligatoire'),
                    new Length(max: 255),
                ],
            ])
            /*
                - 'data-mode-reglement' pilote les blocs 'data-si-mode' de CE formulaire : c'est le
                  module 'modules/mode_reglement.js', partagé avec l'écran de versement. Le nom de
                  l'attribut vient de là et parle de règlement ; il désigne en réalité « le champ
                  qui décide des autres », et le renommer obligerait à toucher deux écrans qui
                  marchent.
            */
            ->add('mode', ChoiceType::class, [
                'label' => 'Mode de facturation',
                'choices' => [
                    'Au kilo — le montant suit le tonnage' => 'AU_KILO',
                    'Forfait — un montant par pesée, quel que soit le tonnage' => 'FORFAIT',
                ],
                'placeholder' => '— Choisir un mode —',
                'attr' => ['data-mode-reglement' => 'mode'],
                'constraints' => [new NotNull()],
            ])
            ->add('prixAuKilo', IntegerType::class, [
                'label' => 'Prix au kilo (F CFA)',
                'help' => 'Multiplié par le poids net de chaque pesée.',
                'required' => false,
                'constraints' => [new Positive()],
            ])
            ->add('montant', IntegerType::class, [
                'label' => 'Forfait (F CFA)',
                'help' => 'Le même montant à chaque pesée, quel que soit le tonnage.',
                'required' => false,
                'constraints' => [new Positive()],
            ])
            /*
                - LES DEUX BORNES SONT FACULTATIVES, et les quatre combinaisons ont un sens : aucune
                  (un barème qui ne parle pas de distance), les deux (un intervalle), le départ seul
                  (« au-delà de 50 km »), la fin seule (« moins de 10 km »). Les rendre obligatoires
                  forcerait à inventer un zéro ou un plafond là où l'entreprise n'a rien décidé.

                - 'PositiveOrZero' sur le départ : un barème de proximité commence bien à zéro.
            */
            ->add('kmMin', IntegerType::class, [
                'label' => 'À partir de (km)',
                'help' => 'Facultatif. Sert à nommer et à classer le forfait, jamais à calculer.',
                'required' => false,
                'constraints' => [new PositiveOrZero()],
            ])
            ->add('kmMax', IntegerType::class, [
                'label' => 'Jusqu\'à (km)',
                'help' => 'Facultatif. Laisser vide pour un barème sans limite haute.',
                'required' => false,
                'constraints' => [new Positive()],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null]);
    }
}
