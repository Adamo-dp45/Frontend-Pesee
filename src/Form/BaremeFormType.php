<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Positive;

/*
    - LE BARÈME ET SES TRANCHES, dans un seul formulaire. Les tranches ne s'enregistrent pas une par
      une : leur cohérence — ni trou, ni chevauchement, un départ à zéro, une seule ligne ouverte —
      ne se juge que sur la suite entière, et l'enregistrer par morceaux la laisserait incohérente
      entre deux saisies, le temps que quelqu'un valorise une pesée.

    - LES TROIS CHAMPS DE MODE SONT TOUS LÀ, et c'est volontaire : on ne cache pas la règle derrière
      un affichage conditionnel. L'API refuse ceux que le mode ne porte pas, et son message nomme le
      mode — ce qui apprend la règle au lieu de la masquer. Le contrôleur, lui, vide les champs des
      autres modes avant d'envoyer, pour qu'un changement de mode ne traîne pas l'ancien.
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
            ->add('mode', ChoiceType::class, [
                'label' => 'Mode de facturation',
                'choices' => [
                    'Au kilo — le montant suit le tonnage' => 'AU_KILO',
                    'Forfait — un montant par pesée, quel que soit le tonnage' => 'FORFAIT',
                    'Par tranches de kilomètres — il faut une distance sur la fiche du planteur' => 'TRANCHES',
                ],
                'placeholder' => '— Choisir un mode —',
                'constraints' => [new NotNull()],
            ])
            ->add('prixAuKilo', IntegerType::class, [
                'label' => 'Prix au kilo (F CFA)',
                'help' => 'Mode « au kilo » seulement.',
                'required' => false,
                'constraints' => [new Positive()],
            ])
            ->add('montant', IntegerType::class, [
                'label' => 'Forfait (F CFA)',
                'help' => 'Mode « forfait » seulement.',
                'required' => false,
                'constraints' => [new Positive()],
            ])
            /*
                - 'allow_add' et 'allow_delete' : la suite se complète et se raccourcit à l'écran, et
                  'by_reference: false' force le passage par les accesseurs — sans lui, une ligne
                  retirée resterait attachée.
            */
            ->add('tranches', CollectionType::class, [
                'label' => 'Tranches de kilomètres',
                'entry_type' => TrancheFormType::class,
                'allow_add' => true,
                'allow_delete' => true,
                'by_reference' => false,
                'required' => false,
                'prototype' => true,
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'bareme',
        ]);
    }
}
