<?php

namespace App\Form;

use App\Form\Champ\Justificatif;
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
    - La demande de retrait, déposée par l'opérateur pour le planteur qu'il a devant lui. Le
      planteur ne se choisit qu'au dépôt : déplacer une demande viderait l'épargne de quelqu'un
      d'autre.

    - Le montant n'est pas borné ici par le solde, et c'est voulu : entre le dépôt et le guichet,
      une pesée peut alimenter le compte. La seule borne qui engage est lue au versement, sous
      verrou — la poser deux fois les ferait diverger.
*/
class DemandeRetraitFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if($options['creation']) {
            $builder->add('fournisseur', ChoiceType::class, [
                'label' => 'Planteur',
                'help' => 'Une seule demande en attente par planteur, et aucune tant qu\'un retrait accordé n\'a pas été versé.',
                'choices' => array_flip($options['planteurs']), // 'options()' rend 'id => libellé', ChoiceType attend l'inverse
                'placeholder' => '— Choisir un planteur —',
                'constraints' => [new NotNull()],
            ]);
        }

        $builder
            ->add('montantDemande', IntegerType::class, [
                'label' => 'Montant demandé (F CFA)',
                'help' => 'Ce que le planteur veut reprendre sur son épargne. L\'administrateur peut en accorder moins.',
                'constraints' => [
                    new NotNull(),
                    new Positive(message: 'Le montant demandé doit être supérieur à zéro'),
                ],
            ])
            ->add('motif', TextareaType::class, [
                'label' => 'Motif',
                'help' => 'Ce que votre administrateur lit avant de décider. Ce que le planteur vous a dit suffit.',
                'required' => false,
                'constraints' => [new Length(max: 500)],
            ])
        ;

        Justificatif::ajouter($builder, 'La demande écrite du planteur, s\'il y en a une. PDF ou photo, 5 Mo au plus.');
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'demande',
            'planteurs' => [],
            'creation' => false,
        ]);
    }
}
