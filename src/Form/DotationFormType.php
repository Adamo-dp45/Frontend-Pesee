<?php

namespace App\Form;

use App\Form\Champ\Justificatif;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Positive;

/*
    - DOTER UN PONT BASCULE : l'argent quitte une caisse de l'entreprise pour rejoindre LA MÊME
      caisse du poste. Deux écritures au grand livre — il se déplace, il ne se crée pas.

    - LE POSTE EST UN CHAMP, et c'est tout l'intérêt de cet écran. Le geste vivait sur la fiche
      d'un site : doter trois postes le matin demandait trois fiches, et la question qu'on se pose
      en les dotant — « combien me reste-t-il ? » — n'était visible sur aucune d'elles.

    - PAS DE CAISSE BANCAIRE ICI, à la différence de la recharge : un poste ne tient pas de compte
      en banque, les chèques sont tirés par l'entreprise. Le contrôleur passe donc
      'CAISSES_SITE' et non 'CAISSES_ENTREPRISE'. L'API refuse de toute façon — mais après avoir
      verrouillé l'entreprise, ce qui est tard pour une faute de menu déroulant.
*/
class DotationFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            /*
                - Le poste d'abord : c'est la question que se pose l'administrateur, et le reste du
                  formulaire n'a de sens qu'une fois qu'il est choisi.
            */
            ->add('site', ChoiceType::class, [
                'label' => 'Pont bascule à doter',
                'help' => 'Seuls les postes de votre périmètre figurent ici.',
                'choices' => array_flip($options['sites']),
                'placeholder' => '— Choisir un pont bascule —',
                'constraints' => [new NotNull(message: 'Le pont bascule est obligatoire')],
            ])
            ->add('caisse', ChoiceType::class, [
                'label' => 'Caisse à doter',
                'help' => 'Les espèces et le flotte ne se convertissent pas l\'un en l\'autre : l\'argent part de la même caisse de l\'entreprise.',
                'choices' => array_flip($options['caisses']),
                'placeholder' => '— Choisir une caisse —',
                'constraints' => [new NotNull(message: 'La caisse à doter est obligatoire')],
            ])
            ->add('montant', IntegerType::class, [
                'label' => 'Montant (F CFA)',
                'help' => 'Il est prélevé sur le solde de l\'entreprise, qui doit le couvrir.',
                'constraints' => [
                    new NotNull(),
                    new Positive(message: 'Le montant doit être supérieur à zéro'),
                ],
            ])
            ->add('motif', TextType::class, [
                'label' => 'Motif',
                'help' => 'À défaut, le grand livre portera « Dotation de » suivi du nom du poste.',
                'required' => false,
                'constraints' => [new Length(max: 500)],
            ])
        ;

        /*
            - LA DÉCHARGE SIGNÉE PAR L'OPÉRATEUR. Elle se pose sur l'écriture D'ENTRÉE, celle du
              poste : l'opérateur lit les écritures de sa caisse, jamais celles de l'entreprise, et
              c'est lui qui doit pouvoir relire le papier qu'il a signé.
        */
        Justificatif::ajouter($builder, 'La décharge signée par l\'opérateur, le reçu de remise des fonds.');
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'caisse',
            'caisses' => [],
            'sites' => [],
        ]);
    }
}
