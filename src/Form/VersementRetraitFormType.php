<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/*
    - Servir au guichet un retrait déjà accordé. AUCUN CHAMP DE MONTANT, et c'est le point : il a
      été décidé par l'administrateur, et le laisser saisir ici rendrait l'accord décoratif.

    - Le reste est exactement l'écran de versement d'une pesée — le mode décide de la caisse, le
      numéro ne vaut que pour le mobile, le numéro de chèque ne vaut que pour le chèque — parce que
      c'est le même circuit qui règle les deux.
*/
class VersementRetraitFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('modeReglement', ChoiceType::class, [
                'label' => 'Mode de règlement',
                'choices' => array_flip($options['modes']),
                'placeholder' => false,
                'constraints' => [new NotNull(message: 'Le mode de règlement est obligatoire')],
                'attr' => ['data-mode-reglement' => 'mode'],
            ])
            ->add('numeroDestinataire', TextType::class, [
                'label' => 'Numéro mobile money',
                'help' => 'Celui du planteur, pré-rempli. Vérifiez-le avec lui avant d\'engager.',
                'required' => false,
                'constraints' => [new Length(max: 30)],
            ])
            ->add('reseau', ChoiceType::class, [
                'label' => 'Réseau',
                'choices' => array_combine($options['reseaux'], $options['reseaux']),
                'placeholder' => '— Choisir un réseau —',
                'required' => false,
            ])
            ->add('numeroCheque', TextType::class, [
                'label' => 'Numéro du chèque',
                'help' => 'Celui qui permettra de retrouver ce règlement sur le relevé bancaire.',
                'required' => false,
                'constraints' => [new Length(max: 50)],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'paiement',
            'reseaux' => [],
            'modes' => [],
        ]);
    }
}
