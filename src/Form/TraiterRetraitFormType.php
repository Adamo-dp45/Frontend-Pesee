<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Positive;

/*
    - La décision de l'administrateur : accorder, ou refuser. Les deux dans le même formulaire parce
      qu'elles portent sur le même objet et s'excluent.

    - UN CHAMP DE MONTANT, contrairement à la demande de mise en compte où le taux vient du
      planteur. Ici l'administrateur peut accorder moins que demandé — c'est le cas quand la caisse
      du poste ne couvre pas tout — mais jamais plus : l'API le refuse, et le dit.

    - Le motif de rejet n'est pas obligatoire ICI : il ne l'est que pour le rejet, et c'est l'API
      qui tranche, avec un message qui dit pourquoi.
*/
class TraiterRetraitFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('decision', ChoiceType::class, [
                'label' => 'Décision',
                'choices' => [
                    'Accorder le retrait' => 'approbation',
                    'Rejeter la demande' => 'rejet',
                ],
                'expanded' => true,
                'constraints' => [new NotNull()],
            ])
            ->add('montantAccorde', IntegerType::class, [
                'label' => 'Montant accordé (F CFA)',
                'help' => 'Pré-rempli au montant demandé. Vous pouvez accorder moins, jamais plus.',
                'required' => false,
                'constraints' => [new Positive(message: 'Le montant accordé doit être supérieur à zéro')],
            ])
            ->add('motifRejet', TextareaType::class, [
                'label' => 'Motif du rejet',
                'help' => 'Obligatoire en cas de rejet : sans explication, l\'opérateur ne sait pas quoi dire au planteur.',
                'required' => false,
                'constraints' => [new Length(max: 500)],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'demande',
        ]);
    }
}
