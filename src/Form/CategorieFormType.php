<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/*
    - La catégorie elle-même : un nom, et sur quelle base on y entre. AUCUN champ de périmètre —
      l'entreprise se déduit du compte qui crée, côté API. AUCUN tarif non plus : la grille se
      saisit d'un bloc sur la fiche, parce qu'elle revalorise des pesées et doit s'annoncer avant.

    - LA DESCRIPTION N'EST PAS DÉCORATIVE, même si elle est facultative. C'est elle que lit celui
      qui classe un planteur : « Catégorie B » ne répond pas tout seul à « pourquoi celui-là et pas
      l'autre », et c'est pourtant la décision qui change ce qu'un homme touche au guichet.
*/
class CategorieFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('libelle', TextType::class, [
                'label' => 'Libellé',
                'help' => 'Le nom que les opérateurs verront dans la liste déroulante du planteur.',
                'constraints' => [
                    new NotBlank(message: 'Le libellé est obligatoire'),
                    new Length(max: 255),
                ],
            ])
            /*
                - SON BARÈME DE TRANSPORT : ses planteurs qui n'en ont pas un à eux le suivent.
                  C'est le second saut de la résolution du transport, et le seul endroit où on le
                  décide pour un groupe entier.
            */
            ->add('baremeTransport', ChoiceType::class, [
                'label' => 'Tarif transport',
                'help' => 'Suivi par ses planteurs qui n\'ont pas de tarif propre. Vide, on ne leur paie pas de transport.',
                'choices' => array_flip($options['baremes']),
                'placeholder' => '— Aucun —',
                'required' => false,
            ])
            ->add('description', TextareaType::class, [
                'label' => 'Sur quelle base on y entre',
                'help' => 'Par exemple : « les planteurs qui livrent plus de dix tonnes par passage ».',
                'required' => false,
                'constraints' => [new Length(max: 1000)],
                'attr' => ['rows' => 3],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'categorie',
            'baremes' => [],
        ]);
    }
}
